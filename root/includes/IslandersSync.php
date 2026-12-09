<?php

class IslandersSync
{
    private PDO $pdo;
    private array $config;
    /** @var callable */
    private $httpFetcher;
    /** @var callable */
    private $clock;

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
     * Fetch the NY Islanders club schedule from nhle.com.
     *
     * @return array{
     *     games_by_id: array<string, array>,
     *     seasons: string[],
     *     window_start_utc: ?string,
     *     window_end_utc: ?string
     * }
     */
    public function fetchSchedule(string $season = 'now'): array
    {
        $url = $this->buildScheduleUrl($season);
        $rawBody = ($this->httpFetcher)($url);
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || !isset($decoded['games']) || !is_array($decoded['games'])) {
            throw new RuntimeException("Invalid JSON schedule response from $url");
        }

        $payload = $this->parseSchedulePayload($decoded);

        // During the offseason, 'now' may only contain completed games while nextSeason is already published.
        if ($season === 'now' && !empty($decoded['nextSeason'])) {
            $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $hasFutureGame = false;
            $tzUtc = new DateTimeZone('UTC');
            foreach ($payload['games_by_id'] as $game) {
                $startRaw = trim((string) ($game['startTimeUTC'] ?? ''));
                if ($startRaw === '') {
                    continue;
                }
                try {
                    $dt = (new DateTimeImmutable($startRaw, $tzUtc))->setTimezone($tzUtc);
                    if ($dt->format('Y-m-d H:i:s') > $nowUtc) {
                        $hasFutureGame = true;
                        break;
                    }
                } catch (Exception $e) {
                    continue;
                }
            }

            if (!$hasFutureGame) {
                $nextSeason = (string) $decoded['nextSeason'];
                try {
                    $nextUrl = $this->buildScheduleUrl($nextSeason);
                    $nextRaw = ($this->httpFetcher)($nextUrl);
                    $nextDecoded = json_decode($nextRaw, true);
                    if (is_array($nextDecoded) && isset($nextDecoded['games']) && is_array($nextDecoded['games'])) {
                        $nextPayload = $this->parseSchedulePayload($nextDecoded);
                        $payload = $this->mergeSchedulePayloads($payload, $nextPayload);
                    }
                } catch (Throwable $e) {
                    // Ignore nextSeason fetch errors when the upcoming season schedule is not published yet.
                }
            }
        }

        return $payload;
    }

    /**
     * Normalize a decoded nhle.com club-schedule-season JSON payload into schedule_data structure.
     */
    public function parseSchedulePayload(array $decoded): array
    {
        if (!isset($decoded['games']) || !is_array($decoded['games'])) {
            throw new RuntimeException('NHL schedule payload missing games array.');
        }

        $tzUtc = new DateTimeZone('UTC');
        $gamesById = [];
        $seasons = [];
        $minStartUtc = null;
        $maxEndUtc = null;

        if (!empty($decoded['currentSeason'])) {
            $seasons[(string) $decoded['currentSeason']] = true;
        }

        foreach ($decoded['games'] as $game) {
            if (!is_array($game) || !isset($game['id'])) {
                continue;
            }
            $extId = trim((string) $game['id']);
            if ($extId === '') {
                continue;
            }
            $gamesById[$extId] = $game;

            if (!empty($game['season'])) {
                $seasons[(string) $game['season']] = true;
            }

            $startRaw = trim((string) ($game['startTimeUTC'] ?? ''));
            if ($startRaw !== '') {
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

        return [
            'games_by_id' => $gamesById,
            'seasons' => array_keys($seasons),
            'window_start_utc' => $minStartUtc,
            'window_end_utc' => $maxEndUtc,
        ];
    }

    /**
     * Resolve canonical full team name (e.g. "New York Islanders").
     */
    public function resolveTeamFullName(array $teamData): string
    {
        $abbrev = strtoupper(trim((string) ($teamData['abbrev'] ?? '')));
        $teams = $this->config['teams'] ?? [];
        if ($abbrev !== '' && isset($teams[$abbrev]['full_name'])) {
            return (string) $teams[$abbrev]['full_name'];
        }

        $place = trim((string) ($teamData['placeName']['default'] ?? ''));
        $common = trim((string) ($teamData['commonName']['default'] ?? ''));

        if ($place !== '' && $common !== '') {
            if (stripos($place, $common) !== false) {
                return $place;
            }
            return $place . ' ' . $common;
        }
        if ($place !== '') {
            return $place;
        }
        if ($common !== '') {
            return $common;
        }
        return $abbrev !== '' ? $abbrev : 'Unknown';
    }

    /**
     * Build normalized lowercase tokens used to match pre-existing team names/abbreviations.
     *
     * @return string[]
     */
    public function buildTeamMatchTokens(array $teamData): array
    {
        $tokens = [];
        $abbrev = strtoupper(trim((string) ($teamData['abbrev'] ?? '')));
        $teams = $this->config['teams'] ?? [];

        if ($abbrev !== '' && isset($teams[$abbrev])) {
            if (!empty($teams[$abbrev]['full_name'])) {
                $tokens[] = (string) $teams[$abbrev]['full_name'];
            }
            foreach (($teams[$abbrev]['aliases'] ?? []) as $alias) {
                $tokens[] = (string) $alias;
            }
        }

        if ($abbrev !== '') {
            $tokens[] = $abbrev;
        }

        $place = trim((string) ($teamData['placeName']['default'] ?? ''));
        $common = trim((string) ($teamData['commonName']['default'] ?? ''));

        if ($place !== '') {
            $tokens[] = $place;
        }
        if ($common !== '') {
            $tokens[] = $common;
        }
        if ($place !== '' && $common !== '') {
            $tokens[] = stripos($place, $common) !== false ? $place : ($place . ' ' . $common);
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
     * Parse raw nhle.com game objects into desired scheduler events and cancelled/TBD entries.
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
        ?array $allowedGameTypes = null
    ): array {
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $pregame = $pregameMinutes ?? (int) ($this->config['pregame_minutes'] ?? 15);
        $duration = $durationMinutes ?? (int) ($this->config['duration_minutes'] ?? 210);
        $prio = $priority ?? (int) ($this->config['priority'] ?? 3);
        $allowedTypes = array_map('intval', $allowedGameTypes ?? ($this->config['game_types'] ?? [1, 2, 3]));
        $tags = array_values($this->config['tags'] ?? ['WRHU', 'SPEV']);
        $sportKey = (string) ($this->config['sport_key'] ?? 'nhl_islanders');

        $desired = [];
        $cancelledOrTbdIds = [];
        $cancelledGames = [];

        foreach ($gamesById as $key => $game) {
            if (!is_array($game)) {
                continue;
            }
            $extId = trim((string) ($game['id'] ?? $key));
            if ($extId === '') {
                continue;
            }

            if (isset($game['gameType']) && !in_array((int) $game['gameType'], $allowedTypes, true)) {
                continue;
            }

            $awayTeam = is_array($game['awayTeam'] ?? null) ? $game['awayTeam'] : [];
            $homeTeam = is_array($game['homeTeam'] ?? null) ? $game['homeTeam'] : [];
            $awayTokens = $this->buildTeamMatchTokens($awayTeam);
            $homeTokens = $this->buildTeamMatchTokens($homeTeam);
            $eventName = $this->formatEventName($awayTeam, $homeTeam);

            $schedState = strtoupper(trim((string) ($game['gameScheduleState'] ?? 'OK')));
            if ($schedState === '') {
                $schedState = 'OK';
            }

            $isExplicitCancelled = in_array($schedState, ['CNCL', 'CANCELLED', 'CANCELED', 'PPD', 'POSTPONED'], true);
            $startRaw = trim((string) ($game['startTimeUTC'] ?? ''));

            if ($isExplicitCancelled) {
                $cancelledOrTbdIds[$extId] = true;
                if ($startRaw !== '') {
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

            if ($schedState !== 'OK') {
                $cancelledOrTbdIds[$extId] = true;
                continue;
            }

            if ($startRaw === '') {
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
                'season' => (string) ($game['season'] ?? ''),
                'game_type' => (int) ($game['gameType'] ?? 2),
                'event_name' => $eventName,
                'start_time' => $eventStartUtc->format('Y-m-d H:i:s'),
                'end_time' => $eventEndUtc->format('Y-m-d H:i:s'),
                'game_start_utc' => $gameStartUtc->format('Y-m-d H:i:s'),
                'start_local' => $eventStartLocal->format('Y-m-d H:i:s'),
                'end_local' => $eventEndLocal->format('Y-m-d H:i:s'),
                'game_date_local' => $gameStartUtc->setTimezone($tzLocal)->format('Y-m-d'),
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
     * Resolve the asset ID for Islanders-Powered-By-WRHU.jpg (or an explicit override)
     * and link it to the required tags in asset_tags.
     *
     * @param int[] $tagIds
     */
    public function resolveAssetId(
        array $tagIds,
        ?int $assetIdOverride,
        string $assetName,
        bool $dryRun = false
    ): int {
        $assetId = null;

        if ($assetIdOverride !== null && $assetIdOverride > 0) {
            $stmt = $this->pdo->prepare("SELECT id FROM assets WHERE id = ? LIMIT 1");
            $stmt->execute([$assetIdOverride]);
            $found = $stmt->fetchColumn();
            if ($found === false) {
                throw new RuntimeException("Asset ID $assetIdOverride not found in assets table.");
            }
            $assetId = (int) $found;
        } else {
            $stmtOrig = $this->pdo->prepare(
                "SELECT id FROM assets WHERE LOWER(filename_original) = LOWER(?) ORDER BY id ASC LIMIT 1"
            );
            $stmtOrig->execute([$assetName]);
            $found = $stmtOrig->fetchColumn();

            if ($found === false) {
                $baseName = pathinfo($assetName, PATHINFO_FILENAME);
                try {
                    $stmtDisplay = $this->pdo->prepare(
                        "SELECT id FROM assets
                         WHERE LOWER(display_name) = LOWER(?) OR LOWER(display_name) = LOWER(?)
                         ORDER BY id ASC LIMIT 1"
                    );
                    $stmtDisplay->execute([$assetName, $baseName]);
                    $found = $stmtDisplay->fetchColumn();
                } catch (PDOException $e) {
                    if (stripos($e->getMessage(), 'display_name') === false) {
                        throw $e;
                    }
                }
            }

            if ($found === false) {
                $stmtDisk = $this->pdo->prepare(
                    "SELECT id FROM assets WHERE LOWER(filename_disk) LIKE LOWER(?) ORDER BY id ASC LIMIT 1"
                );
                $stmtDisk->execute(['%' . $assetName]);
                $found = $stmtDisk->fetchColumn();
            }

            if ($found === false) {
                throw new RuntimeException(
                    "Required asset '$assetName' not found in assets table. Upload it in Admin -> Manage Assets or pass --asset-id / --asset-name."
                );
            }
            $assetId = (int) $found;
        }

        if (!$dryRun && !empty($tagIds)) {
            $this->ensureAssetTags($assetId, $tagIds);
        }

        return $assetId;
    }

    /**
     * Check whether an existing event_name matches a parsed NHL matchup.
     *
     * @param string[] $awayTokens
     * @param string[] $homeTokens
     */
    public function eventNameMatchesGame(string $eventName, array $awayTokens, array $homeTokens): bool
    {
        $parts = preg_split('/\s*(?:@|\bat\b)\s*/i', trim($eventName), 2);
        if (!is_array($parts) || count($parts) !== 2) {
            return false;
        }

        $awayNorm = $this->normalizeMatchToken($parts[0]);
        $homeNorm = $this->normalizeMatchToken($parts[1]);
        if ($awayNorm === '' || $homeNorm === '') {
            return false;
        }

        $awaySet = array_flip($awayTokens);
        $homeSet = array_flip($homeTokens);

        return isset($awaySet[$awayNorm]) && isset($homeSet[$homeNorm]);
    }

    /**
     * Synchronize NY Islanders schedule with pi-encoder-scheduler.
     *
     * Options:
     *   - season (string, default 'now')
     *   - dry_run (bool, default false)
     *   - force (bool, default false)
     *   - create_missing_tags (bool, default false)
     *   - pregame_minutes (int, default 15)
     *   - duration_minutes (int, default 210)
     *   - priority (int, default 3)
     *   - asset_name (string, default 'Islanders-Powered-By-WRHU.jpg')
     *   - asset_id (int|null, optional override)
     *   - game_types (int[], default [1, 2, 3])
     *   - schedule_data (array|null, optional pre-fetched/fixture payload)
     */
    public function sync(array $options = []): array
    {
        $season = (string) ($options['season'] ?? 'now');
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $pregameMinutes = isset($options['pregame_minutes'])
            ? (int) $options['pregame_minutes']
            : (int) ($this->config['pregame_minutes'] ?? 15);
        $durationMinutes = isset($options['duration_minutes'])
            ? (int) $options['duration_minutes']
            : (int) ($this->config['duration_minutes'] ?? 210);
        $priority = isset($options['priority'])
            ? (int) $options['priority']
            : (int) ($this->config['priority'] ?? 3);
        $assetName = (string) ($options['asset_name'] ?? ($this->config['asset_filename'] ?? 'Islanders-Powered-By-WRHU.jpg'));
        $assetIdOverride = isset($options['asset_id']) ? (int) $options['asset_id'] : null;
        $gameTypes = $options['game_types'] ?? ($this->config['game_types'] ?? [1, 2, 3]);

        if (!$dryRun) {
            $this->ensureSchema();
        }

        // 1. Fetch remote schedule BEFORE starting any DB transaction so network failures abort cleanly.
        if (isset($options['schedule_data']) && is_array($options['schedule_data'])) {
            $schedule = $options['schedule_data'];
        } else {
            $schedule = $this->fetchSchedule($season);
        }

        $gamesById = $schedule['games_by_id'] ?? [];
        $parsed = $this->parseGames($gamesById, $pregameMinutes, $durationMinutes, $priority, $gameTypes);
        $desiredEvents = $parsed['desired'];
        $cancelledOrTbdIds = $parsed['cancelled_or_tbd_ids'];
        $cancelledGames = $parsed['cancelled_games'];

        $windowStartUtc = $schedule['window_start_utc'] ?? null;
        $windowEndUtc = $schedule['window_end_utc'] ?? null;
        $fetchedSeasonPrefixes = [];
        foreach (($schedule['seasons'] ?? []) as $s) {
            $sStr = trim((string) $s);
            if (strlen($sStr) >= 4) {
                $fetchedSeasonPrefixes[substr($sStr, 0, 4)] = true;
            }
        }

        $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $source = (string) ($this->config['source'] ?? 'nhl_nyi');

        // 2. Resolve required stream tags ('WRHU', 'SPEV')
        $requiredTagNames = array_values($this->config['tags'] ?? ['WRHU', 'SPEV']);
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
            'actions' => [],
        ];

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            // 3. Resolve graphic asset inside transaction so asset_tags updates are atomic
            $assetId = $this->resolveAssetId($targetTagIds, $assetIdOverride, $assetName, $dryRun);
            $summary['asset_id'] = $assetId;

            $tracked = $this->loadTrackedEvents($source, $dryRun);
            $claimedEventIds = [];
            foreach ($tracked as $row) {
                $claimedEventIds[(int) $row['event_id']] = true;
            }

            // 4. Upsert desired future/active games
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

            // 5. Delete future tracked events that were cancelled, postponed, TBD, or removed from the schedule
            foreach ($tracked as $extId => $existing) {
                if (isset($desiredEvents[$extId])) {
                    continue;
                }
                // Never delete past or currently airing events
                if ($existing['start_time'] <= $nowUtc) {
                    continue;
                }

                $inCancelled = isset($cancelledOrTbdIds[$extId]);
                $seasonPrefix = substr((string) $extId, 0, 4);
                $inFetchedSeason = $seasonPrefix !== '' && isset($fetchedSeasonPrefixes[$seasonPrefix]);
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
                        'reason' => $inCancelled ? 'cancelled_or_tbd' : 'removed_from_schedule',
                    ];
                }
            }

            // 6. Also delete any future untracked WRHU/SPEV-only events matching explicitly cancelled/postponed games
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
        $template = (string) ($this->config['schedule_endpoint_template'] ?? 'https://api-web.nhle.com/v1/club-schedule-season/{team}/{season}');
        $team = (string) ($this->config['team_abbrev'] ?? 'NYI');
        return str_replace(
            ['{team}', '{season}'],
            [rawurlencode($team), rawurlencode($season)],
            $template
        );
    }

    private function mergeSchedulePayloads(array $base, array $extra): array
    {
        $gamesById = $base['games_by_id'] ?? [];
        foreach (($extra['games_by_id'] ?? []) as $id => $game) {
            $gamesById[$id] = $game;
        }

        $seasons = array_values(array_unique(array_merge($base['seasons'] ?? [], $extra['seasons'] ?? [])));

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
        $value = str_replace(['é', 'è', 'ê', 'É', 'È', 'Ê'], ['e', 'e', 'e', 'e', 'e', 'e'], (string) $value);
        $value = strtolower($value);
        $value = str_replace('.', '', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return trim((string) $value);
    }

    private function defaultHttpGet(string $url): string
    {
        $userAgent = 'pi-encoder-scheduler/1.0 (WRHU NY Islanders Sync)';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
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

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 20,
                'header' => "User-Agent: $userAgent\r\nAccept: application/json\r\n",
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
     * Find pre-existing untracked event(s) on WRHU/SPEV matching an NHL game.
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
            // Only merge strict-subset candidates on WRHU/SPEV so unrelated tags or full duplicates aren't blindly deleted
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
