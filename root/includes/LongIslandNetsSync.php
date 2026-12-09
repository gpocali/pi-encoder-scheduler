<?php

class LongIslandNetsSync
{
    private PDO $pdo;
    private array $config;
    /** @var callable */
    private $httpFetcher;
    /** @var callable */
    private $clock;
    private array $assetCache = [];

    public function __construct(
        PDO $pdo,
        array $config,
        ?callable $httpFetcher = null,
        ?callable $clock = null
    ) {
        $this->pdo = $pdo;
        $this->config = $config;
        $this->httpFetcher = $httpFetcher ?? [$this, 'defaultHttpGet'];
        $this->clock = $clock ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        };
    }

    /**
     * Ensure the external_event_sync tracking table exists.
     */
    public function ensureSchema(): void
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS external_event_sync (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    source TEXT NOT NULL,
                    external_id TEXT NOT NULL,
                    event_id INTEGER NOT NULL,
                    sport_key TEXT NOT NULL,
                    source_hash TEXT NOT NULL,
                    last_synced_at TEXT NOT NULL,
                    UNIQUE (source, external_id),
                    UNIQUE (event_id),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
                )"
            );
            return;
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS `external_event_sync` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `source` VARCHAR(64) NOT NULL,
                `external_id` VARCHAR(64) NOT NULL,
                `event_id` INT NOT NULL,
                `sport_key` VARCHAR(64) NOT NULL,
                `source_hash` CHAR(64) NOT NULL,
                `last_synced_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_source_external` (`source`, `external_id`),
                UNIQUE KEY `uniq_event_id` (`event_id`),
                CONSTRAINT `fk_external_sync_event`
                    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /**
     * Determine the active NBA G League season string (e.g. "2026-27") from local date.
     */
    public function detectCurrentSeason(?DateTimeImmutable $nowLocal = null): string
    {
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        if ($nowLocal === null) {
            $nowLocal = ($this->clock)()->setTimezone($tzLocal);
        } else {
            $nowLocal = $nowLocal->setTimezone($tzLocal);
        }

        $year = (int) $nowLocal->format('Y');
        $month = (int) $nowLocal->format('n');
        $startYear = $month >= 7 ? $year : ($year - 1);
        $endTwoDigit = ($startYear + 1) % 100;

        return sprintf('%d-%02d', $startYear, $endTwoDigit);
    }

    /**
     * Compute the following season string (e.g. "2026-27" -> "2027-28").
     */
    public function nextSeasonString(string $season): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', trim($season), $m) === 1) {
            $nextStart = (int) $m[1] + 1;
            return sprintf('%d-%02d', $nextStart, ($nextStart + 1) % 100);
        }
        return $season;
    }

    /**
     * Fetch the G League schedule from stats.gleague.nba.com.
     *
     * @return array{
     *     games_by_id: array<string, array>,
     *     seasons: string[],
     *     season_codes: string[],
     *     window_start_utc: ?string,
     *     window_end_utc: ?string
     * }
     */
    public function fetchSchedule(string $season = 'auto', ?bool $nassauColiseumOnly = null): array
    {
        $isAuto = ($season === '' || strtolower($season) === 'auto');
        $resolvedSeason = $isAuto ? $this->detectCurrentSeason() : trim($season);

        $url = $this->buildScheduleUrl($resolvedSeason);
        $rawBody = ($this->httpFetcher)($url);
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || !isset($decoded['leagueSchedule']['gameDates']) || !is_array($decoded['leagueSchedule']['gameDates'])) {
            throw new RuntimeException("Invalid JSON schedule response from $url");
        }

        $payload = $this->parseSchedulePayload($decoded);

        // During the offseason/summer, the active season may only contain completed games while the next season is already published.
        if ($isAuto) {
            $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $checkNassau = $nassauColiseumOnly ?? (bool) ($this->config['nassau_coliseum_only'] ?? true);
            $parsed = $this->parseGames($payload['games_by_id'], null, null, null, $checkNassau);
            $hasFutureHomeGame = false;
            foreach ($parsed['desired'] as $item) {
                if ($item['end_time'] > $nowUtc) {
                    $hasFutureHomeGame = true;
                    break;
                }
            }

            if (!$hasFutureHomeGame) {
                $nextSeason = $this->nextSeasonString($resolvedSeason);
                if ($nextSeason !== $resolvedSeason) {
                    try {
                        $nextUrl = $this->buildScheduleUrl($nextSeason);
                        $nextRaw = ($this->httpFetcher)($nextUrl);
                        $nextDecoded = json_decode($nextRaw, true);
                        if (is_array($nextDecoded) && isset($nextDecoded['leagueSchedule']['gameDates']) && is_array($nextDecoded['leagueSchedule']['gameDates'])) {
                            $nextPayload = $this->parseSchedulePayload($nextDecoded);
                            $payload = $this->mergeSchedulePayloads($payload, $nextPayload);
                        }
                    } catch (Throwable $e) {
                        // Ignore next-season fetch errors when the upcoming season schedule is not published yet.
                    }
                }
            }
        }

        return $payload;
    }

    /**
     * Normalize a decoded stats.gleague.nba.com scheduleleaguev2 payload.
     */
    public function parseSchedulePayload(array $decoded): array
    {
        if (!isset($decoded['leagueSchedule']['gameDates']) || !is_array($decoded['leagueSchedule']['gameDates'])) {
            throw new RuntimeException('G League schedule payload missing leagueSchedule.gameDates array.');
        }

        $tzUtc = new DateTimeZone('UTC');
        $gamesById = [];
        $seasons = [];
        $seasonCodes = [];
        $minStartUtc = null;
        $maxEndUtc = null;

        $seasonYear = trim((string) ($decoded['leagueSchedule']['seasonYear'] ?? ''));
        if ($seasonYear !== '') {
            $seasons[$seasonYear] = true;
            $code = $this->seasonYearToTwoDigitCode($seasonYear);
            if ($code !== '') {
                $seasonCodes[$code] = true;
            }
        }

        foreach ($decoded['leagueSchedule']['gameDates'] as $dayEntry) {
            if (!is_array($dayEntry) || empty($dayEntry['games']) || !is_array($dayEntry['games'])) {
                continue;
            }
            foreach ($dayEntry['games'] as $game) {
                if (!is_array($game) || !isset($game['gameId'])) {
                    continue;
                }
                $extId = trim((string) $game['gameId']);
                if ($extId === '') {
                    continue;
                }
                $gamesById[$extId] = $game;

                $gameCode = $this->extractGameIdSeasonCode($extId);
                if ($gameCode !== '') {
                    $seasonCodes[$gameCode] = true;
                }

                $startRaw = trim((string) ($game['gameDateTimeUTC'] ?? ''));
                if ($startRaw !== '' && strpos($startRaw, '1900-') !== 0 && strpos($startRaw, '0000-') !== 0) {
                    try {
                        $startUtc = (new DateTimeImmutable($startRaw, $tzUtc))->setTimezone($tzUtc);
                        $startStr = $startUtc->format('Y-m-d H:i:s');
                        $endStr = $startUtc->modify('+1 day')->format('Y-m-d H:i:s');
                        if ($minStartUtc === null || $startStr < $minStartUtc) {
                            $minStartUtc = $startStr;
                        }
                        if ($maxEndUtc === null || $endStr > $maxEndUtc) {
                            $maxEndUtc = $endStr;
                        }
                    } catch (Exception $e) {
                        // Ignore unparseable timestamp when computing window bounds
                    }
                }
            }
        }

        return [
            'games_by_id' => $gamesById,
            'seasons' => array_keys($seasons),
            'season_codes' => array_keys($seasonCodes),
            'window_start_utc' => $minStartUtc,
            'window_end_utc' => $maxEndUtc,
        ];
    }

    /**
     * Determine whether a game is a Long Island Nets home game.
     */
    public function isLongIslandHomeGame(array $game): bool
    {
        $homeTeam = is_array($game['homeTeam'] ?? null) ? $game['homeTeam'] : [];
        $targetTricode = strtoupper((string) ($this->config['team_tricode'] ?? 'LIN'));
        $targetTeamId = (int) ($this->config['team_id'] ?? 1612709921);

        $tricode = strtoupper(trim((string) ($homeTeam['teamTricode'] ?? '')));
        $teamId = (int) ($homeTeam['teamId'] ?? 0);

        return ($tricode !== '' && $tricode === $targetTricode)
            || ($targetTeamId > 0 && $teamId === $targetTeamId);
    }

    /**
     * Determine whether a game is played at Nassau Veterans Memorial Coliseum (non-neutral home site).
     */
    public function isNassauColiseumVenue(array $game): bool
    {
        if (!empty($game['isNeutral'])) {
            return false;
        }

        $arenaName = trim((string) ($game['arenaName'] ?? ''));
        $patterns = $this->config['home_arena_patterns'] ?? ['/\bnassau\b/i', '/\bcoliseum\b/i'];
        foreach ($patterns as $pattern) {
            if ($arenaName !== '' && preg_match($pattern, $arenaName) === 1) {
                return true;
            }
        }

        $expectedCity = strtolower(trim((string) ($this->config['home_arena_city'] ?? 'Uniondale')));
        $expectedState = strtoupper(trim((string) ($this->config['home_arena_state'] ?? 'NY')));
        $arenaCity = strtolower(trim((string) ($game['arenaCity'] ?? '')));
        $arenaState = strtoupper(trim((string) ($game['arenaState'] ?? '')));

        return $expectedCity !== '' && $arenaCity === $expectedCity
            && ($expectedState === '' || $arenaState === $expectedState);
    }

    /**
     * Resolve canonical full team name (e.g. "Westchester Knicks", "Long Island Nets").
     */
    public function resolveTeamFullName(array $teamData): string
    {
        $tricode = strtoupper(trim((string) ($teamData['teamTricode'] ?? '')));
        $teams = $this->config['teams'] ?? [];
        if ($tricode !== '' && isset($teams[$tricode]['full_name'])) {
            return (string) $teams[$tricode]['full_name'];
        }

        $city = trim((string) ($teamData['teamCity'] ?? ''));
        $name = trim((string) ($teamData['teamName'] ?? ''));

        if ($city !== '' && $name !== '') {
            if (stripos($city, $name) !== false) {
                return $city;
            }
            return $city . ' ' . $name;
        }
        if ($city !== '') {
            return $city;
        }
        if ($name !== '') {
            return $name;
        }
        return $tricode !== '' ? $tricode : 'Unknown';
    }

    /**
     * Build normalized lowercase tokens used to match pre-existing team names/abbreviations.
     *
     * @return string[]
     */
    public function buildTeamMatchTokens(array $teamData): array
    {
        $tokens = [];
        $tricode = strtoupper(trim((string) ($teamData['teamTricode'] ?? '')));
        $teams = $this->config['teams'] ?? [];

        if ($tricode !== '' && isset($teams[$tricode])) {
            if (!empty($teams[$tricode]['full_name'])) {
                $tokens[] = (string) $teams[$tricode]['full_name'];
            }
            foreach (($teams[$tricode]['aliases'] ?? []) as $alias) {
                $tokens[] = (string) $alias;
            }
        }

        if ($tricode !== '') {
            $tokens[] = $tricode;
        }

        $city = trim((string) ($teamData['teamCity'] ?? ''));
        $name = trim((string) ($teamData['teamName'] ?? ''));

        if ($city !== '') {
            $tokens[] = $city;
        }
        if ($name !== '') {
            $tokens[] = $name;
        }
        if ($city !== '' && $name !== '') {
            $tokens[] = stripos($city, $name) !== false ? $city : ($city . ' ' . $name);
        }

        $normalized = [];
        foreach ($tokens as $token) {
            $norm = $this->normalizeMatchToken($token);
            if ($norm !== '') {
                $normalized[$norm] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * Format event name as "[Visiting Team] @ [Home Team]".
     */
    public function formatEventName(array $awayTeam, array $homeTeam): string
    {
        $awayName = $this->resolveTeamFullName($awayTeam);
        $homeName = $this->resolveTeamFullName($homeTeam);
        $name = trim((string) preg_replace('/\s+/', ' ', "{$awayName} @ {$homeName}"));

        if (function_exists('mb_substr')) {
            return mb_substr($name, 0, 255);
        }
        return substr($name, 0, 255);
    }

    /**
     * Check whether an existing event_name matches a parsed G League matchup.
     * Supports both "[Away] @ [Home]" / "[Away] at [Home]" and "[Home] vs [Away]".
     *
     * @param string[] $awayTokens
     * @param string[] $homeTokens
     */
    public function eventNameMatchesGame(string $eventName, array $awayTokens, array $homeTokens): bool
    {
        $trimmed = trim($eventName);
        if ($trimmed === '') {
            return false;
        }

        $awaySet = array_flip($awayTokens);
        $homeSet = array_flip($homeTokens);

        $atParts = preg_split('/\s*(?:@|\bat\b)\s*/i', $trimmed, 2);
        if (is_array($atParts) && count($atParts) === 2) {
            $leftNorm = $this->normalizeMatchToken($atParts[0]);
            $rightNorm = $this->normalizeMatchToken($atParts[1]);
            if ($leftNorm !== '' && $rightNorm !== '' && isset($awaySet[$leftNorm]) && isset($homeSet[$rightNorm])) {
                return true;
            }
        }

        $vsParts = preg_split('/\s*\bvs\.?\b\s*/i', $trimmed, 2);
        if (is_array($vsParts) && count($vsParts) === 2) {
            $leftNorm = $this->normalizeMatchToken($vsParts[0]);
            $rightNorm = $this->normalizeMatchToken($vsParts[1]);
            if ($leftNorm !== '' && $rightNorm !== '') {
                if ((isset($homeSet[$leftNorm]) && isset($awaySet[$rightNorm]))
                    || (isset($awaySet[$leftNorm]) && isset($homeSet[$rightNorm]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Parse raw G League game objects into desired LIN home events and cancelled/TBD/relocated IDs.
     *
     * @param array<string, array> $gamesById
     * @return array{
     *     desired: array<string, array>,
     *     cancelled_or_tbd_ids: array<string, bool>,
     *     cancelled_games: array<string, array>
     * }
     */
    public function parseGames(
        array $gamesById,
        ?int $pregameMinutes = null,
        ?int $durationMinutes = null,
        ?int $priority = null,
        ?bool $nassauColiseumOnly = null
    ): array {
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $pregame = $pregameMinutes ?? (int) ($this->config['pregame_minutes'] ?? 15);
        $duration = $durationMinutes ?? (int) ($this->config['duration_minutes'] ?? 150);
        $prio = $priority ?? (int) ($this->config['priority'] ?? 1);
        $filterNassau = $nassauColiseumOnly ?? (bool) ($this->config['nassau_coliseum_only'] ?? true);
        $tags = array_values($this->config['tags'] ?? ['WRHU', 'HAWC']);
        $sportKey = (string) ($this->config['sport_key'] ?? 'gleague_lin');

        $desired = [];
        $cancelledOrTbdIds = [];
        $cancelledGames = [];

        foreach ($gamesById as $key => $game) {
            if (!is_array($game)) {
                continue;
            }
            $extId = trim((string) ($game['gameId'] ?? $key));
            if ($extId === '') {
                continue;
            }

            if (!$this->isLongIslandHomeGame($game)) {
                continue;
            }

            if ($filterNassau && !$this->isNassauColiseumVenue($game)) {
                $cancelledOrTbdIds[$extId] = true;
                continue;
            }

            $awayTeam = is_array($game['awayTeam'] ?? null) ? $game['awayTeam'] : [];
            $homeTeam = is_array($game['homeTeam'] ?? null) ? $game['homeTeam'] : [];
            $awayTokens = $this->buildTeamMatchTokens($awayTeam);
            $homeTokens = $this->buildTeamMatchTokens($homeTeam);
            $eventName = $this->formatEventName($awayTeam, $homeTeam);

            $postponedStatus = strtoupper(trim((string) ($game['postponedStatus'] ?? 'N')));
            $statusText = trim((string) ($game['gameStatusText'] ?? ''));

            $isPostponedOrCancelled = ($postponedStatus !== '' && $postponedStatus !== 'N')
                || preg_match('/\b(PPD|POSTPONED|CNCL|CANC(?:EL(?:LED|ED))?)\b/i', $statusText) === 1;
            $isTbd = preg_match('/\b(TBD|TBA)\b/i', $statusText) === 1;

            $startRaw = trim((string) ($game['gameDateTimeUTC'] ?? ''));
            $hasValidRawTime = ($startRaw !== '' && strpos($startRaw, '1900-') !== 0 && strpos($startRaw, '0000-') !== 0);

            if ($isPostponedOrCancelled) {
                $cancelledOrTbdIds[$extId] = true;
                if ($hasValidRawTime) {
                    try {
                        $gameStartUtc = (new DateTimeImmutable($startRaw, $tzUtc))->setTimezone($tzUtc);
                        $eventStartUtc = $pregame > 0
                            ? $gameStartUtc->modify("-{$pregame} minutes")
                            : $gameStartUtc;
                        $cancelledGames[$extId] = [
                            'external_id' => $extId,
                            'event_name' => $eventName,
                            'start_time' => $eventStartUtc->format('Y-m-d H:i:s'),
                            'game_start_utc' => $gameStartUtc->format('Y-m-d H:i:s'),
                            'game_date_local' => $gameStartUtc->setTimezone($tzLocal)->format('Y-m-d'),
                            'away_tokens' => $awayTokens,
                            'home_tokens' => $homeTokens,
                        ];
                    } catch (Exception $e) {
                        // Ignore unparseable timestamp on cancelled entry
                    }
                }
                continue;
            }

            if ($isTbd || !$hasValidRawTime) {
                $cancelledOrTbdIds[$extId] = true;
                continue;
            }

            try {
                $gameStartUtc = (new DateTimeImmutable($startRaw, $tzUtc))->setTimezone($tzUtc);
            } catch (Exception $e) {
                $cancelledOrTbdIds[$extId] = true;
                continue;
            }

            $eventStartUtc = $pregame > 0
                ? $gameStartUtc->modify("-{$pregame} minutes")
                : $gameStartUtc;
            $eventEndUtc = $eventStartUtc->modify("+{$duration} minutes");

            $eventStartLocal = $eventStartUtc->setTimezone($tzLocal);
            $eventEndLocal = $eventEndUtc->setTimezone($tzLocal);

            $desired[$extId] = [
                'external_id' => $extId,
                'event_name' => $eventName,
                'start_time' => $eventStartUtc->format('Y-m-d H:i:s'),
                'end_time' => $eventEndUtc->format('Y-m-d H:i:s'),
                'game_start_utc' => $gameStartUtc->format('Y-m-d H:i:s'),
                'start_local' => $eventStartLocal->format('Y-m-d H:i:s'),
                'end_local' => $eventEndLocal->format('Y-m-d H:i:s'),
                'game_date_local' => $gameStartUtc->setTimezone($tzLocal)->format('Y-m-d'),
                'arena_name' => trim((string) ($game['arenaName'] ?? '')),
                'tag_names' => $tags,
                'priority' => $prio,
                'sport_key' => $sportKey,
                'away_tokens' => $awayTokens,
                'home_tokens' => $homeTokens,
            ];
        }

        return [
            'desired' => $desired,
            'cancelled_or_tbd_ids' => $cancelledOrTbdIds,
            'cancelled_games' => $cancelledGames,
        ];
    }

    /**
     * Ensure the Long Island Nets broadcast graphic exists in assets and /uploads/,
     * and is linked to all required tag IDs in asset_tags.
     *
     * @param int[] $tagIds
     * @return array{asset_id: int, imported: bool}
     */
    public function ensureGraphicAsset(
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        ?int $assetIdOverride = null,
        bool $dryRun = false
    ): array {
        if ($assetIdOverride !== null && $assetIdOverride > 0) {
            $stmt = $this->pdo->prepare("SELECT id FROM assets WHERE id = ? LIMIT 1");
            $stmt->execute([$assetIdOverride]);
            $found = $stmt->fetchColumn();
            if ($found === false) {
                throw new RuntimeException("Asset ID $assetIdOverride not found in assets table.");
            }
            $assetId = (int) $found;
            if (!$dryRun && !empty($tagIds)) {
                $this->ensureAssetTags($assetId, $tagIds);
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $filename = (string) ($this->config['graphic_filename'] ?? 'long_island_nets_wrhu.png');
        $sourcePath = rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($sourcePath)) {
            throw new RuntimeException("Long Island Nets graphic not found: $sourcePath");
        }

        $header = @file_get_contents($sourcePath, false, null, 0, 8);
        if ($header !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException("Source graphic is not a valid PNG (corrupted header): $sourcePath");
        }

        $md5 = md5_file($sourcePath);
        if ($md5 === false) {
            throw new RuntimeException("Failed computing MD5 for $sourcePath");
        }

        if (isset($this->assetCache[$md5])) {
            $assetId = $this->assetCache[$md5];
            if (!$dryRun && $assetId > 0) {
                $this->ensureAssetTags($assetId, $tagIds);
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $stmtCheck = $this->pdo->prepare("SELECT id, filename_disk FROM assets WHERE md5_hash = ? LIMIT 1");
        $stmtCheck->execute([$md5]);
        $existingRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existingRow !== false) {
            $assetId = (int) $existingRow['id'];
            $this->assetCache[$md5] = $assetId;
            if (!$dryRun) {
                $uploadsClean = rtrim($uploadsDir, '/\\');
                $existingDiskPath = $uploadsClean . DIRECTORY_SEPARATOR . $existingRow['filename_disk'];
                if (!is_file($existingDiskPath)) {
                    if (!is_dir($uploadsClean) && !mkdir($uploadsClean, 0775, true) && !is_dir($uploadsClean)) {
                        throw new RuntimeException("Failed to create uploads directory: $uploadsClean");
                    }
                    if (!copy($sourcePath, $existingDiskPath)) {
                        throw new RuntimeException("Failed restoring missing asset file $existingDiskPath");
                    }
                    $this->setUploadPermissions($existingDiskPath);
                }
                $this->ensureAssetTags($assetId, $tagIds);
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $originalName = basename($sourcePath);
        $displayName = (string) ($this->config['asset_display_name'] ?? 'Long Island Nets - Powered by WRHU');
        $mimeType = 'image/png';

        $stmtByOrig = $this->pdo->prepare(
            "SELECT id, filename_disk, md5_hash FROM assets WHERE filename_original = ? AND uploaded_by IS NULL LIMIT 1"
        );
        $stmtByOrig->execute([$originalName]);
        $repairRow = $stmtByOrig->fetch(PDO::FETCH_ASSOC);

        if ($repairRow !== false) {
            $assetId = (int) $repairRow['id'];
            if ($dryRun) {
                $this->assetCache[$md5] = $assetId;
                return ['asset_id' => $assetId, 'imported' => true];
            }

            $uploadsClean = rtrim($uploadsDir, '/\\');
            if (!is_dir($uploadsClean) && !mkdir($uploadsClean, 0775, true) && !is_dir($uploadsClean)) {
                throw new RuntimeException("Failed to create uploads directory: $uploadsClean");
            }
            $destPath = $uploadsClean . DIRECTORY_SEPARATOR . $repairRow['filename_disk'];
            if (!copy($sourcePath, $destPath)) {
                throw new RuntimeException("Failed repairing asset file $destPath");
            }
            $this->setUploadPermissions($destPath);

            $sizeBytes = filesize($destPath);
            $oldMd5 = (string) ($repairRow['md5_hash'] ?? '');
            if ($oldMd5 !== '') {
                $staleCache = $uploadsClean . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $oldMd5 . '_1080p.jpg';
                if (is_file($staleCache)) {
                    @unlink($staleCache);
                }
            }

            try {
                $stmtUpd = $this->pdo->prepare(
                    "UPDATE assets SET display_name = ?, mime_type = ?, md5_hash = ?, size_bytes = ? WHERE id = ?"
                );
                $stmtUpd->execute([$displayName, $mimeType, $md5, $sizeBytes, $assetId]);
            } catch (PDOException $e) {
                if (stripos($e->getMessage(), 'display_name') === false) {
                    throw $e;
                }
                $stmtUpd = $this->pdo->prepare(
                    "UPDATE assets SET mime_type = ?, md5_hash = ?, size_bytes = ? WHERE id = ?"
                );
                $stmtUpd->execute([$mimeType, $md5, $sizeBytes, $assetId]);
            }

            $this->assetCache[$md5] = $assetId;
            $this->ensureAssetTags($assetId, $tagIds);
            return ['asset_id' => $assetId, 'imported' => true];
        }

        if ($dryRun) {
            $this->assetCache[$md5] = 0;
            return ['asset_id' => 0, 'imported' => true];
        }

        $uploadsClean = rtrim($uploadsDir, '/\\');
        if (!is_dir($uploadsClean) && !mkdir($uploadsClean, 0775, true) && !is_dir($uploadsClean)) {
            throw new RuntimeException("Failed to create uploads directory: $uploadsClean");
        }

        $safeOriginal = preg_replace('/[^a-zA-Z0-9\._-]/', '', $originalName);
        $diskName = uniqid('asset_', true) . '_' . $safeOriginal;
        $destPath = $uploadsClean . DIRECTORY_SEPARATOR . $diskName;

        if (!copy($sourcePath, $destPath)) {
            throw new RuntimeException("Failed copying $sourcePath to $destPath");
        }
        $this->setUploadPermissions($destPath);

        $sizeBytes = filesize($destPath);

        try {
            $stmtIns = $this->pdo->prepare(
                "INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                 VALUES (?, ?, ?, ?, ?, NULL, ?)"
            );
            $stmtIns->execute([$diskName, $originalName, $displayName, $mimeType, $md5, $sizeBytes]);
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'display_name') === false) {
                throw $e;
            }
            $stmtIns = $this->pdo->prepare(
                "INSERT INTO assets (filename_disk, filename_original, mime_type, md5_hash, uploaded_by, size_bytes)
                 VALUES (?, ?, ?, ?, NULL, ?)"
            );
            $stmtIns->execute([$diskName, $originalName, $mimeType, $md5, $sizeBytes]);
        }

        $assetId = (int) $this->pdo->lastInsertId();
        $this->assetCache[$md5] = $assetId;
        $this->ensureAssetTags($assetId, $tagIds);

        return ['asset_id' => $assetId, 'imported' => true];
    }

    /**
     * Import and tag the bundled Long Island Nets graphic without fetching the schedule.
     */
    public function importGraphicOnly(array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/long_island_nets');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';
        $assetIdOverride = isset($options['asset_id']) ? (int) $options['asset_id'] : null;

        $requiredTagNames = array_values($this->config['tags'] ?? ['WRHU', 'HAWC']);
        $tagMap = $this->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);
        $targetTagIds = array_values(array_filter($tagMap, static fn ($id): bool => $id > 0));

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $res = $this->ensureGraphicAsset($targetTagIds, $graphicsDir, $uploadsDir, $assetIdOverride, $dryRun);
            if ($startedTx) {
                $this->pdo->commit();
            }
            return $res;
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Synchronize Long Island Nets home schedule with pi-encoder-scheduler.
     *
     * Options:
     *   - season (string, default 'auto')
     *   - dry_run (bool, default false)
     *   - force (bool, default false)
     *   - create_missing_tags (bool, default false)
     *   - pregame_minutes (int, default 15)
     *   - duration_minutes (int, default 150)
     *   - priority (int, default 1)
     *   - nassau_coliseum_only (bool, default true)
     *   - asset_id (int|null, optional override)
     *   - graphics_dir (string, default __DIR__ . '/../assets/long_island_nets')
     *   - uploads_dir (string, default '/uploads')
     *   - schedule_data (array|null, optional pre-fetched/fixture payload)
     */
    public function sync(array $options = []): array
    {
        $season = (string) ($options['season'] ?? 'auto');
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $pregameMinutes = isset($options['pregame_minutes'])
            ? (int) $options['pregame_minutes']
            : (int) ($this->config['pregame_minutes'] ?? 15);
        $durationMinutes = isset($options['duration_minutes'])
            ? (int) $options['duration_minutes']
            : (int) ($this->config['duration_minutes'] ?? 150);
        $priority = isset($options['priority'])
            ? (int) $options['priority']
            : (int) ($this->config['priority'] ?? 1);
        $nassauColiseumOnly = array_key_exists('nassau_coliseum_only', $options)
            ? (bool) $options['nassau_coliseum_only']
            : (bool) ($this->config['nassau_coliseum_only'] ?? true);
        $assetIdOverride = isset($options['asset_id']) ? (int) $options['asset_id'] : null;
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/long_island_nets');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';

        if (!$dryRun) {
            $this->ensureSchema();
        }

        // 1. Fetch remote schedule BEFORE starting any DB transaction so network failures abort cleanly.
        if (isset($options['schedule_data']) && is_array($options['schedule_data'])) {
            $schedule = $options['schedule_data'];
        } else {
            $schedule = $this->fetchSchedule($season, $nassauColiseumOnly);
        }

        $gamesById = $schedule['games_by_id'] ?? [];
        $parsed = $this->parseGames($gamesById, $pregameMinutes, $durationMinutes, $priority, $nassauColiseumOnly);
        $desiredEvents = $parsed['desired'];
        $cancelledOrTbdIds = $parsed['cancelled_or_tbd_ids'];
        $cancelledGames = $parsed['cancelled_games'];

        $windowStartUtc = $schedule['window_start_utc'] ?? null;
        $windowEndUtc = $schedule['window_end_utc'] ?? null;
        $fetchedSeasonCodes = array_flip($schedule['season_codes'] ?? []);

        $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $source = (string) ($this->config['source'] ?? 'gleague_lin');

        // 2. Resolve required stream tags ('WRHU', 'HAWC')
        $requiredTagNames = array_values($this->config['tags'] ?? ['WRHU', 'HAWC']);
        $tagMap = $this->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);
        $targetTagIds = [];
        foreach ($requiredTagNames as $tName) {
            if (isset($tagMap[$tName]) && $tagMap[$tName] > 0) {
                $targetTagIds[] = $tagMap[$tName];
            }
        }
        sort($targetTagIds);

        if (!$dryRun && count($targetTagIds) !== count($requiredTagNames)) {
            throw new RuntimeException('Failed resolving all required output tags: ' . implode(', ', $requiredTagNames));
        }

        $summary = [
            'created' => 0,
            'updated' => 0,
            'adopted' => 0,
            'merged_duplicates' => 0,
            'deleted' => 0,
            'unchanged' => 0,
            'skipped_past' => 0,
            'total_feed_games' => count($gamesById),
            'matched_games' => count($desiredEvents),
            'asset_id' => 0,
            'asset_imported' => false,
            'actions' => [],
        ];

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            // 3. Ensure broadcast graphic exists in assets + /uploads and is linked to WRHU & HAWC
            $assetResult = $this->ensureGraphicAsset(
                $targetTagIds,
                $graphicsDir,
                $uploadsDir,
                $assetIdOverride,
                $dryRun
            );
            $assetId = $assetResult['asset_id'];
            $summary['asset_id'] = $assetId;
            $summary['asset_imported'] = $assetResult['imported'];

            $tracked = $this->loadTrackedEvents($source, $dryRun);
            $claimedEventIds = [];
            foreach ($tracked as $row) {
                $claimedEventIds[(int) $row['event_id']] = true;
            }

            // 4. Upsert desired future/active home games
            foreach ($desiredEvents as $extId => $item) {
                if ($item['end_time'] <= $nowUtc) {
                    $summary['skipped_past']++;
                    continue;
                }

                $sourceHash = $this->computeSourceHash($item, $targetTagIds, $assetId);

                if (isset($tracked[$extId])) {
                    $existing = $tracked[$extId];
                    if ($existing['end_time'] <= $nowUtc) {
                        $summary['skipped_past']++;
                        continue;
                    }

                    $tagsMatch = $this->eventTagsMatch((int) $existing['event_id'], $targetTagIds);
                    if (!$force && $existing['source_hash'] === $sourceHash && $tagsMatch) {
                        $summary['unchanged']++;
                        continue;
                    }

                    if (!$dryRun) {
                        $this->updateExistingEvent(
                            (int) $existing['event_id'],
                            (int) $existing['sync_id'],
                            $item,
                            $targetTagIds,
                            $assetId,
                            $sourceHash,
                            $nowUtc
                        );
                    }
                    $summary['updated']++;
                    $summary['actions'][] = [
                        'action' => 'updated',
                        'external_id' => $extId,
                        'event_name' => $item['event_name'],
                        'tags' => $item['tag_names'],
                        'start_local' => $item['start_local'],
                        'end_local' => $item['end_local'],
                    ];
                } else {
                    $found = $this->findAdoptableEvents($item, $targetTagIds, $claimedEventIds, $dryRun);
                    $primary = $found['primary'];
                    $duplicates = $found['duplicates'];

                    if ($primary !== null) {
                        $adoptedId = (int) $primary['id'];
                        $claimedEventIds[$adoptedId] = true;
                        foreach ($duplicates as $dup) {
                            $claimedEventIds[(int) $dup['id']] = true;
                        }

                        if (!$dryRun) {
                            $this->updateExistingEvent(
                                $adoptedId,
                                null,
                                $item,
                                $targetTagIds,
                                $assetId,
                                $sourceHash,
                                $nowUtc
                            );
                            $this->insertSyncRecord(
                                $source,
                                $extId,
                                $adoptedId,
                                $item['sport_key'],
                                $sourceHash,
                                $nowUtc
                            );
                            foreach ($duplicates as $dup) {
                                $this->deleteUntrackedEvent((int) $dup['id']);
                            }
                        }

                        $mergedCount = count($duplicates);
                        $summary['adopted']++;
                        $summary['merged_duplicates'] += $mergedCount;
                        $summary['actions'][] = [
                            'action' => 'adopted',
                            'external_id' => $extId,
                            'event_name' => $item['event_name'],
                            'previous_name' => $primary['event_name'],
                            'merged_duplicates' => $mergedCount,
                            'tags' => $item['tag_names'],
                            'start_local' => $item['start_local'],
                            'end_local' => $item['end_local'],
                        ];
                    } else {
                        if (!$dryRun) {
                            $newEventId = $this->insertNewEvent($item, $targetTagIds, $assetId);
                            $this->insertSyncRecord(
                                $source,
                                $extId,
                                $newEventId,
                                $item['sport_key'],
                                $sourceHash,
                                $nowUtc
                            );
                        }
                        $summary['created']++;
                        $summary['actions'][] = [
                            'action' => 'created',
                            'external_id' => $extId,
                            'event_name' => $item['event_name'],
                            'tags' => $item['tag_names'],
                            'start_local' => $item['start_local'],
                            'end_local' => $item['end_local'],
                        ];
                    }
                }
            }

            // 5. Delete future tracked events that were cancelled, postponed, TBD, relocated away from Nassau Coliseum, or removed
            foreach ($tracked as $extId => $existing) {
                if (isset($desiredEvents[$extId])) {
                    continue;
                }
                // Never delete past or currently airing events
                if ($existing['start_time'] <= $nowUtc) {
                    continue;
                }

                $inCancelled = isset($cancelledOrTbdIds[$extId]);
                $gameSeasonCode = $this->extractGameIdSeasonCode((string) $extId);
                $inFetchedSeason = $gameSeasonCode !== '' && isset($fetchedSeasonCodes[$gameSeasonCode]);
                $inWindow = ($windowStartUtc !== null && $windowEndUtc !== null
                    && $existing['start_time'] >= $windowStartUtc
                    && $existing['start_time'] < $windowEndUtc);

                if ($inCancelled || $inFetchedSeason || $inWindow) {
                    if (!$dryRun) {
                        $this->deleteTrackedEvent((int) $existing['event_id'], (int) $existing['sync_id']);
                    }
                    $summary['deleted']++;
                    $summary['actions'][] = [
                        'action' => 'deleted',
                        'external_id' => $extId,
                        'event_name' => $existing['event_name'],
                        'reason' => $inCancelled ? 'cancelled_tbd_or_venue_excluded' : 'removed_from_schedule',
                    ];
                }
            }

            // 6. Also delete any future untracked WRHU/HAWC-only events matching explicitly cancelled/postponed games
            foreach ($cancelledGames as $cExtId => $cGame) {
                if (isset($tracked[$cExtId]) || $cGame['game_start_utc'] <= $nowUtc) {
                    continue;
                }
                $found = $this->findAdoptableEvents($cGame, $targetTagIds, $claimedEventIds, $dryRun);
                $candidates = [];
                if ($found['primary'] !== null) {
                    $candidates[] = $found['primary'];
                }
                foreach ($found['duplicates'] as $dup) {
                    $candidates[] = $dup;
                }

                foreach ($candidates as $cand) {
                    if ($cand['start_time'] <= $nowUtc) {
                        continue;
                    }
                    if (!empty(array_diff($cand['tag_ids'], $targetTagIds))) {
                        continue;
                    }
                    $claimedEventIds[(int) $cand['id']] = true;
                    if (!$dryRun) {
                        $this->deleteUntrackedEvent((int) $cand['id']);
                    }
                    $summary['deleted']++;
                    $summary['actions'][] = [
                        'action' => 'deleted',
                        'external_id' => $cExtId,
                        'event_name' => $cand['event_name'],
                        'reason' => 'cancelled_untracked',
                    ];
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $summary;
    }

    private function buildScheduleUrl(string $season): string
    {
        $template = (string) ($this->config['schedule_endpoint_template']
            ?? 'https://stats.gleague.nba.com/stats/scheduleleaguev2?LeagueID=20&Season={season}');
        return str_replace('{season}', rawurlencode($season), $template);
    }

    private function seasonYearToTwoDigitCode(string $seasonYear): string
    {
        if (preg_match('/^\d{2}(\d{2})/', trim($seasonYear), $m) === 1) {
            return $m[1];
        }
        return '';
    }

    private function extractGameIdSeasonCode(string $gameId): string
    {
        if (strlen($gameId) >= 5) {
            $code = substr($gameId, 3, 2);
            if (preg_match('/^\d{2}$/', $code) === 1) {
                return $code;
            }
        }
        return '';
    }

    private function mergeSchedulePayloads(array $base, array $extra): array
    {
        $gamesById = $base['games_by_id'] ?? [];
        foreach (($extra['games_by_id'] ?? []) as $id => $game) {
            $gamesById[$id] = $game;
        }

        $seasons = array_values(array_unique(array_merge($base['seasons'] ?? [], $extra['seasons'] ?? [])));
        $seasonCodes = array_values(array_unique(array_merge($base['season_codes'] ?? [], $extra['season_codes'] ?? [])));

        $minStart = $base['window_start_utc'] ?? null;
        if (!empty($extra['window_start_utc']) && ($minStart === null || $extra['window_start_utc'] < $minStart)) {
            $minStart = $extra['window_start_utc'];
        }

        $maxEnd = $base['window_end_utc'] ?? null;
        if (!empty($extra['window_end_utc']) && ($maxEnd === null || $extra['window_end_utc'] > $maxEnd)) {
            $maxEnd = $extra['window_end_utc'];
        }

        return [
            'games_by_id' => $gamesById,
            'seasons' => $seasons,
            'season_codes' => $seasonCodes,
            'window_start_utc' => $minStart,
            'window_end_utc' => $maxEnd,
        ];
    }

    private function normalizeMatchToken(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $value = preg_replace('/\s*\([^)]*\)\s*$/', '', $value);
        $value = strtolower((string) $value);
        $value = str_replace('.', '', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return trim((string) $value);
    }

    private function setUploadPermissions(string $path): void
    {
        @chmod($path, 0664);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, 'nginx');
            @chgrp($path, 'nginx');
        }
    }

    private function defaultHttpGet(string $url): string
    {
        $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
        $headers = [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: en-US,en;q=0.9',
            'Origin: https://stats.gleague.nba.com',
            'Referer: https://stats.gleague.nba.com/',
            'x-nba-stats-origin: stats',
            'x-nba-stats-token: true',
        ];

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING => '',
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $body = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body !== false && $httpCode >= 200 && $httpCode < 300) {
                return (string) $body;
            }
            throw new RuntimeException("HTTP GET failed for $url (status=$httpCode): $err");
        }

        $headerBlock = "User-Agent: $userAgent\r\n" . implode("\r\n", $headers) . "\r\n";
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 30,
                'header' => $headerBlock,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body !== false) {
            return $body;
        }

        throw new RuntimeException("Failed fetching URL (no curl extension and stream fetch failed): $url");
    }

    /**
     * @param string[] $tagNames
     * @return array<string, int>
     */
    private function resolveTagIds(array $tagNames, bool $createMissing, bool $dryRun): array
    {
        $rows = $this->pdo->query("SELECT id, tag_name FROM tags")->fetchAll(PDO::FETCH_ASSOC);
        $existingByLower = [];
        foreach ($rows as $row) {
            $existingByLower[strtolower((string) $row['tag_name'])] = (int) $row['id'];
        }

        $resolved = [];
        $missing = [];

        foreach ($tagNames as $name) {
            $lower = strtolower($name);
            if (isset($existingByLower[$lower])) {
                $resolved[$name] = $existingByLower[$lower];
            } elseif ($createMissing) {
                if ($dryRun) {
                    $resolved[$name] = 0;
                } else {
                    $stmt = $this->pdo->prepare("INSERT INTO tags (tag_name) VALUES (?)");
                    $stmt->execute([$name]);
                    $resolved[$name] = (int) $this->pdo->lastInsertId();
                }
            } else {
                $missing[] = $name;
            }
        }

        if (!empty($missing)) {
            throw new RuntimeException(
                'Missing required output tag(s) in tags table: ' . implode(', ', $missing) .
                '. Create them in Admin -> Manage Tags or pass --create-missing-tags.'
            );
        }

        return $resolved;
    }

    private function loadTrackedEvents(string $source, bool $dryRun): array
    {
        $sql = "SELECT s.id AS sync_id, s.external_id, s.event_id, s.sport_key, s.source_hash,
                       e.event_name, e.start_time, e.end_time, e.asset_id, e.priority, e.tag_id
                FROM external_event_sync s
                JOIN events e ON s.event_id = e.id
                WHERE s.source = ?";

        if ($dryRun) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$source]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                return [];
            }
        } else {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$source]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $byExternalId = [];
        foreach ($rows as $row) {
            $byExternalId[(string) $row['external_id']] = $row;
        }
        return $byExternalId;
    }

    private function computeSourceHash(array $item, array $tagIds, int $assetId): string
    {
        $payload = json_encode([
            'event_name' => $item['event_name'],
            'start_time' => $item['start_time'],
            'end_time' => $item['end_time'],
            'sport_key' => $item['sport_key'],
            'tag_ids' => $tagIds,
            'priority' => $item['priority'],
            'asset_id' => $assetId,
        ]);
        return hash('sha256', (string) $payload);
    }

    private function eventTagsMatch(int $eventId, array $desiredTagIds): bool
    {
        $stmt = $this->pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ? ORDER BY tag_id ASC");
        $stmt->execute([$eventId]);
        $current = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        sort($current);
        $sortedDesired = array_values($desiredTagIds);
        sort($sortedDesired);
        return $current === $sortedDesired;
    }

    private function ensureAssetTags(int $assetId, array $tagIds): void
    {
        if (empty($tagIds)) {
            return;
        }
        $stmtCheck = $this->pdo->prepare("SELECT tag_id FROM asset_tags WHERE asset_id = ?");
        $stmtCheck->execute([$assetId]);
        $existing = array_flip(array_map('intval', $stmtCheck->fetchAll(PDO::FETCH_COLUMN)));

        $stmtIns = $this->pdo->prepare("INSERT INTO asset_tags (asset_id, tag_id) VALUES (?, ?)");
        foreach ($tagIds as $tid) {
            if (!isset($existing[$tid])) {
                $stmtIns->execute([$assetId, $tid]);
                $existing[$tid] = true;
            }
        }
    }

    /**
     * Find pre-existing untracked event(s) on WRHU/HAWC matching a Long Island Nets home game.
     *
     * @param int[] $requiredTagIds
     * @param array<int, bool> $claimedEventIds
     * @return array{primary: ?array, duplicates: array}
     */
    private function findAdoptableEvents(
        array $item,
        array $requiredTagIds,
        array $claimedEventIds,
        bool $dryRun
    ): array {
        if (empty($requiredTagIds)) {
            return ['primary' => null, 'duplicates' => []];
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        $gameStartDt = new DateTimeImmutable($item['game_start_utc'], $tzUtc);
        $windowStart = $gameStartDt->modify('-18 hours')->format('Y-m-d H:i:s');
        $windowEnd = $gameStartDt->modify('+18 hours')->format('Y-m-d H:i:s');

        $placeholders = implode(',', array_fill(0, count($requiredTagIds), '?'));
        $params = array_merge([$windowStart, $windowEnd], $requiredTagIds, $requiredTagIds);

        $sqlWithSync = "SELECT e.id, e.event_name, e.start_time, e.end_time, e.tag_id
                        FROM events e
                        LEFT JOIN external_event_sync s ON s.event_id = e.id
                        WHERE s.id IS NULL
                          AND e.start_time BETWEEN ? AND ?
                          AND (e.tag_id IN ($placeholders)
                               OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id IN ($placeholders)))
                        ORDER BY e.id ASC";

        $sqlNoSync = "SELECT e.id, e.event_name, e.start_time, e.end_time, e.tag_id
                      FROM events e
                      WHERE e.start_time BETWEEN ? AND ?
                        AND (e.tag_id IN ($placeholders)
                             OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id IN ($placeholders)))
                      ORDER BY e.id ASC";

        try {
            $stmt = $this->pdo->prepare($sqlWithSync);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!$dryRun) {
                throw $e;
            }
            $stmt = $this->pdo->prepare($sqlNoSync);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $gameStartTs = $gameStartDt->getTimestamp();
        $desiredStartTs = strtotime($item['start_time'] . ' UTC');
        $matches = [];

        foreach ($rows as $row) {
            $evId = (int) $row['id'];
            if (isset($claimedEventIds[$evId])) {
                continue;
            }

            $candStartDt = new DateTimeImmutable((string) $row['start_time'], $tzUtc);
            $candLocalDate = $candStartDt->setTimezone($tzLocal)->format('Y-m-d');
            $candTs = $candStartDt->getTimestamp();

            $sameLocalDate = ($candLocalDate === $item['game_date_local']);
            $withinSixHours = abs($candTs - $gameStartTs) <= 6 * 3600;
            if (!$sameLocalDate && !$withinSixHours) {
                continue;
            }

            if (!$this->eventNameMatchesGame((string) $row['event_name'], $item['away_tokens'], $item['home_tokens'])) {
                continue;
            }

            $stmtTags = $this->pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ? ORDER BY tag_id ASC");
            $stmtTags->execute([$evId]);
            $candTagIds = array_map('intval', $stmtTags->fetchAll(PDO::FETCH_COLUMN));
            if (empty($candTagIds) && (int) $row['tag_id'] > 0) {
                $candTagIds[] = (int) $row['tag_id'];
            }
            $candTagIds = array_values(array_unique($candTagIds));

            $matches[] = [
                'id' => $evId,
                'event_name' => (string) $row['event_name'],
                'start_time' => (string) $row['start_time'],
                'end_time' => (string) $row['end_time'],
                'tag_ids' => $candTagIds,
                'cand_ts' => $candTs,
            ];
        }

        if (empty($matches)) {
            return ['primary' => null, 'duplicates' => []];
        }

        $requiredCount = count($requiredTagIds);
        usort($matches, static function (array $a, array $b) use ($desiredStartTs, $requiredTagIds, $requiredCount): int {
            $diffA = abs($a['cand_ts'] - $desiredStartTs);
            $diffB = abs($b['cand_ts'] - $desiredStartTs);
            if ($diffA !== $diffB) {
                return $diffA <=> $diffB;
            }
            $hasAllA = count(array_intersect($requiredTagIds, $a['tag_ids'])) === $requiredCount ? 1 : 0;
            $hasAllB = count(array_intersect($requiredTagIds, $b['tag_ids'])) === $requiredCount ? 1 : 0;
            if ($hasAllA !== $hasAllB) {
                return $hasAllB <=> $hasAllA;
            }
            return $a['id'] <=> $b['id'];
        });

        $primary = array_shift($matches);
        $duplicates = [];
        foreach ($matches as $cand) {
            if (abs($cand['cand_ts'] - $primary['cand_ts']) > 3600) {
                continue;
            }
            if (empty(array_diff($cand['tag_ids'], $requiredTagIds)) && count($cand['tag_ids']) < $requiredCount) {
                $duplicates[] = $cand;
            }
        }

        return ['primary' => $primary, 'duplicates' => $duplicates];
    }

    private function insertNewEvent(array $item, array $tagIds, int $assetId): int
    {
        $primaryTagId = $tagIds[0];
        $stmt = $this->pdo->prepare(
            "INSERT INTO events (event_name, start_time, end_time, asset_id, priority, tag_id)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $item['event_name'],
            $item['start_time'],
            $item['end_time'],
            $assetId,
            $item['priority'],
            $primaryTagId,
        ]);
        $eventId = (int) $this->pdo->lastInsertId();

        $stmtTag = $this->pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
        foreach ($tagIds as $tid) {
            $stmtTag->execute([$eventId, $tid]);
        }

        return $eventId;
    }

    private function updateExistingEvent(
        int $eventId,
        ?int $syncId,
        array $item,
        array $tagIds,
        int $assetId,
        string $sourceHash,
        string $nowUtc
    ): void {
        $primaryTagId = $tagIds[0];
        $stmt = $this->pdo->prepare(
            "UPDATE events
             SET event_name = ?, start_time = ?, end_time = ?, asset_id = ?, priority = ?, tag_id = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $item['event_name'],
            $item['start_time'],
            $item['end_time'],
            $assetId,
            $item['priority'],
            $primaryTagId,
            $eventId,
        ]);

        $this->pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$eventId]);
        $stmtTag = $this->pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
        foreach ($tagIds as $tid) {
            $stmtTag->execute([$eventId, $tid]);
        }

        if ($syncId !== null) {
            $stmtSync = $this->pdo->prepare(
                "UPDATE external_event_sync
                 SET sport_key = ?, source_hash = ?, last_synced_at = ?
                 WHERE id = ?"
            );
            $stmtSync->execute([$item['sport_key'], $sourceHash, $nowUtc, $syncId]);
        }
    }

    private function insertSyncRecord(
        string $source,
        string $externalId,
        int $eventId,
        string $sportKey,
        string $sourceHash,
        string $nowUtc
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO external_event_sync (source, external_id, event_id, sport_key, source_hash, last_synced_at)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$source, $externalId, $eventId, $sportKey, $sourceHash, $nowUtc]);
    }

    private function deleteTrackedEvent(int $eventId, int $syncId): void
    {
        $this->pdo->prepare("DELETE FROM external_event_sync WHERE id = ?")->execute([$syncId]);
        $this->pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$eventId]);
        $this->pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$eventId]);
    }

    private function deleteUntrackedEvent(int $eventId): void
    {
        $this->pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$eventId]);
        $this->pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$eventId]);
    }
}
