<?php
/**
 * External Source plugin for Long Island Nets Home Broadcasts (NBA G League API).
 */

require_once __DIR__ . '/../external_sources/AbstractExternalSource.php';

class LongIslandNetsSource extends AbstractExternalSource
{
    /** @var array<string, mixed> */
    private array $baseConfig;

    public function __construct(?array $baseConfig = null)
    {
        $this->baseConfig = $baseConfig ?? (require __DIR__ . '/../long_island_nets_config.php');
    }

    public function getBaseConfig(): array
    {
        return $this->baseConfig;
    }

    public function getMetadata(): array
    {
        return [
            'id' => (string) ($this->baseConfig['source'] ?? 'gleague_lin'),
            'name' => 'Long Island Nets Home Broadcasts',
            'description' => 'Syncs Long Island Nets home games from the NBA G League schedule API for WRHU and HAWC.',
            'category' => 'Sports Broadcasts',
            'icon' => 'bi-dribbble',
            'default_enabled' => true,
            'default_interval_minutes' => 1440,
            'version' => '2.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        return [
            [
                'key' => 'priority',
                'type' => 'priority',
                'label' => 'Event Priority',
                'group' => 'Event Integration',
                'description' => 'Priority tier assigned to Long Island Nets home game events.',
                'default' => (int) ($this->baseConfig['priority'] ?? 1),
            ],
            [
                'key' => 'tags',
                'type' => 'tags',
                'label' => 'Output Tags',
                'group' => 'Event Integration',
                'description' => 'Output channels where Long Island Nets games are scheduled.',
                'default' => array_values($this->baseConfig['tags'] ?? ['WRHU', 'HAWC']),
                'required' => true,
            ],
            [
                'key' => 'pregame_minutes',
                'type' => 'number',
                'label' => 'Pregame Buffer',
                'group' => 'Event Integration',
                'description' => 'Minutes before scheduled tipoff to start the event.',
                'default' => (int) ($this->baseConfig['pregame_minutes'] ?? 15),
                'min' => 0,
                'max' => 120,
                'step' => 5,
                'unit' => 'minutes',
            ],
            [
                'key' => 'duration_minutes',
                'type' => 'number',
                'label' => 'Event Duration',
                'group' => 'Event Integration',
                'description' => 'Total scheduled event duration from event start (pregame + game).',
                'default' => (int) ($this->baseConfig['duration_minutes'] ?? 150),
                'min' => 30,
                'max' => 480,
                'step' => 15,
                'unit' => 'minutes',
            ],
            [
                'key' => 'create_missing_tags',
                'type' => 'boolean',
                'label' => 'Auto-Create Missing Tags',
                'group' => 'Event Integration',
                'description' => 'Automatically create configured output tags if they do not exist yet.',
                'default' => false,
            ],
            [
                'key' => 'asset_id',
                'type' => 'asset',
                'label' => 'Broadcast Graphic Override',
                'group' => 'Associated Assets',
                'description' => 'Optional explicit asset selection. Leave unset to auto-import the bundled 1920x1080 Long Island Nets PNG.',
                'default' => null,
                'auto_label' => 'Auto-import bundled long_island_nets_wrhu.png',
            ],
            [
                'key' => 'season',
                'type' => 'text',
                'label' => 'G League Season',
                'group' => 'Feed Options',
                'description' => "Season string (e.g. '2026-27') or 'auto' to detect the active season.",
                'default' => 'auto',
                'required' => true,
            ],
            [
                'key' => 'nassau_coliseum_only',
                'type' => 'boolean',
                'label' => 'Nassau Coliseum Home Games Only',
                'group' => 'Feed Options',
                'description' => 'Exclude neutral-site or alternate home arenas (such as Place Bell).',
                'default' => (bool) ($this->baseConfig['nassau_coliseum_only'] ?? true),
            ],
            [
                'key' => 'timezone',
                'type' => 'text',
                'label' => 'Display Timezone',
                'group' => 'Feed Options',
                'description' => 'Local broadcast IANA timezone.',
                'default' => (string) ($this->baseConfig['timezone'] ?? 'America/New_York'),
                'required' => true,
            ],
        ];
    }

    public function fetchNormalizedSchedule(array $settings, array $context = []): array
    {
        $effectiveConfig = $this->buildEffectiveConfig($settings);
        $season = trim((string) ($settings['season'] ?? 'auto'));
        if ($season === '') {
            $season = 'auto';
        }
        $pregameMinutes = max(0, (int) ($settings['pregame_minutes'] ?? ($effectiveConfig['pregame_minutes'] ?? 15)));
        $durationMinutes = max(1, (int) ($settings['duration_minutes'] ?? ($effectiveConfig['duration_minutes'] ?? 150)));
        $priority = (int) ($settings['priority'] ?? ($effectiveConfig['priority'] ?? 1));
        $nassauColiseumOnly = array_key_exists('nassau_coliseum_only', $settings)
            ? (bool) $settings['nassau_coliseum_only']
            : (bool) ($effectiveConfig['nassau_coliseum_only'] ?? true);
        $tags = array_values($effectiveConfig['tags'] ?? ['WRHU', 'HAWC']);
        $tzName = (string) ($effectiveConfig['timezone'] ?? 'America/New_York');

        $graphicsDir = (string) ($context['graphics_dir'] ?? (__DIR__ . '/../../assets/long_island_nets'));
        $graphicFilename = (string) ($effectiveConfig['graphic_filename'] ?? 'long_island_nets_wrhu.png');
        $bundledPath = rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $graphicFilename;
        $displayName = (string) ($effectiveConfig['asset_display_name'] ?? 'Long Island Nets - Powered by WRHU');

        $assetIdOverride = isset($settings['asset_id']) && (int) $settings['asset_id'] > 0
            ? (int) $settings['asset_id']
            : null;
        $assetSpec = $assetIdOverride !== null
            ? ['asset_id' => $assetIdOverride, 'tag_names' => $tags]
            : [
                'bundled_path' => $bundledPath,
                'display_name' => $displayName,
                'tag_names' => $tags,
            ];

        if (isset($context['schedule_data']) && is_array($context['schedule_data'])) {
            $schedule = $context['schedule_data'];
        } else {
            $schedule = $this->fetchSchedule($season, $nassauColiseumOnly, $context, $effectiveConfig);
        }

        $gamesById = $schedule['games_by_id'] ?? [];
        $parsed = $this->parseGames(
            $gamesById,
            $pregameMinutes,
            $durationMinutes,
            $priority,
            $nassauColiseumOnly,
            $effectiveConfig
        );

        $fetchedSeasonCodes = array_flip($schedule['season_codes'] ?? []);

        $events = [];
        foreach ($parsed['desired'] as $item) {
            $awayTokens = $item['away_tokens'];
            $homeTokens = $item['home_tokens'];
            $events[] = [
                'external_id' => (string) $item['external_id'],
                'event_name' => (string) $item['event_name'],
                'start_time' => (string) $item['start_time'],
                'end_time' => (string) $item['end_time'],
                'start_local' => (string) $item['start_local'],
                'end_local' => (string) $item['end_local'],
                'tag_names' => $item['tag_names'],
                'priority' => (int) $item['priority'],
                'category_key' => (string) $item['sport_key'],
                'asset' => $assetSpec,
                'adopt' => [
                    'mode' => 'matchup',
                    'game_start_utc' => (string) $item['game_start_utc'],
                    'game_date_local' => (string) $item['game_date_local'],
                    'timezone' => $tzName,
                    'matcher' => function (string $candidateName) use ($awayTokens, $homeTokens): bool {
                        return $this->eventNameMatchesGame($candidateName, $awayTokens, $homeTokens);
                    },
                ],
            ];
        }

        $cancelledMatchups = [];
        foreach ($parsed['cancelled_games'] as $cGame) {
            $awayTokens = $cGame['away_tokens'];
            $homeTokens = $cGame['home_tokens'];
            $cancelledMatchups[] = [
                'external_id' => (string) $cGame['external_id'],
                'event_name' => (string) $cGame['event_name'],
                'start_time' => (string) $cGame['start_time'],
                'game_start_utc' => (string) $cGame['game_start_utc'],
                'game_date_local' => (string) $cGame['game_date_local'],
                'timezone' => $tzName,
                'tag_names' => $tags,
                'matcher' => function (string $candidateName) use ($awayTokens, $homeTokens): bool {
                    return $this->eventNameMatchesGame($candidateName, $awayTokens, $homeTokens);
                },
            ];
        }

        $deletionScopeMatcher = function (string $extId) use ($fetchedSeasonCodes): bool {
            $code = $this->extractGameIdSeasonCode($extId);
            return $code !== '' && isset($fetchedSeasonCodes[$code]);
        };

        return [
            'events' => $events,
            'cancelled_ids' => $parsed['cancelled_or_tbd_ids'],
            'cancelled_matchups' => $cancelledMatchups,
            'window_start_utc' => $schedule['window_start_utc'] ?? null,
            'window_end_utc' => $schedule['window_end_utc'] ?? null,
            'deletion_scope_matcher' => $deletionScopeMatcher,
            'feed_total_count' => count($gamesById),
            'required_tags' => $tags,
            'pre_import_bundled_assets' => [],
            'default_asset' => $assetSpec,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function buildEffectiveConfig(array $settings): array
    {
        $cfg = $this->baseConfig;
        if (isset($settings['priority'])) {
            $cfg['priority'] = (int) $settings['priority'];
        }
        if (!empty($settings['tags']) && is_array($settings['tags'])) {
            $cfg['tags'] = array_values($settings['tags']);
        }
        if (isset($settings['pregame_minutes'])) {
            $cfg['pregame_minutes'] = max(0, (int) $settings['pregame_minutes']);
        }
        if (isset($settings['duration_minutes'])) {
            $cfg['duration_minutes'] = max(1, (int) $settings['duration_minutes']);
        }
        if (array_key_exists('nassau_coliseum_only', $settings)) {
            $cfg['nassau_coliseum_only'] = (bool) $settings['nassau_coliseum_only'];
        }
        if (!empty($settings['timezone'])) {
            $cfg['timezone'] = trim((string) $settings['timezone']);
        }
        return $cfg;
    }

    public function detectCurrentSeason(?DateTimeImmutable $nowLocal = null, array $context = [], ?array $configOverride = null): string
    {
        $cfg = $configOverride ?? $this->baseConfig;
        $tzLocal = new DateTimeZone($cfg['timezone'] ?? 'America/New_York');
        if ($nowLocal === null) {
            $nowLocal = $this->nowUtc($context)->setTimezone($tzLocal);
        } else {
            $nowLocal = $nowLocal->setTimezone($tzLocal);
        }

        $year = (int) $nowLocal->format('Y');
        $month = (int) $nowLocal->format('n');
        $startYear = $month >= 7 ? $year : ($year - 1);
        $endTwoDigit = ($startYear + 1) % 100;

        return sprintf('%d-%02d', $startYear, $endTwoDigit);
    }

    public function nextSeasonString(string $season): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', trim($season), $m) === 1) {
            $nextStart = (int) $m[1] + 1;
            return sprintf('%d-%02d', $nextStart, ($nextStart + 1) % 100);
        }
        return $season;
    }

    public function fetchSchedule(
        string $season = 'auto',
        ?bool $nassauColiseumOnly = null,
        array $context = [],
        ?array $configOverride = null
    ): array {
        $cfg = $configOverride ?? $this->baseConfig;
        $isAuto = ($season === '' || strtolower($season) === 'auto');
        $resolvedSeason = $isAuto ? $this->detectCurrentSeason(null, $context, $cfg) : trim($season);

        $url = $this->buildScheduleUrl($resolvedSeason, $cfg);
        $rawBody = $this->httpGetSchedule($url, $context);
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || !isset($decoded['leagueSchedule']['gameDates']) || !is_array($decoded['leagueSchedule']['gameDates'])) {
            throw new RuntimeException("Invalid JSON schedule response from $url");
        }

        $payload = $this->parseSchedulePayload($decoded);

        if ($isAuto) {
            $nowUtc = $this->nowUtc($context)->format('Y-m-d H:i:s');
            $checkNassau = $nassauColiseumOnly ?? (bool) ($cfg['nassau_coliseum_only'] ?? true);
            $parsed = $this->parseGames($payload['games_by_id'], null, null, null, $checkNassau, $cfg);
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
                        $nextUrl = $this->buildScheduleUrl($nextSeason, $cfg);
                        $nextRaw = $this->httpGetSchedule($nextUrl, $context);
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

    public function isLongIslandHomeGame(array $game): bool
    {
        $homeTeam = is_array($game['homeTeam'] ?? null) ? $game['homeTeam'] : [];
        $targetTricode = strtoupper((string) ($this->baseConfig['team_tricode'] ?? 'LIN'));
        $targetTeamId = (int) ($this->baseConfig['team_id'] ?? 1612709921);

        $tricode = strtoupper(trim((string) ($homeTeam['teamTricode'] ?? '')));
        $teamId = (int) ($homeTeam['teamId'] ?? 0);

        return ($tricode !== '' && $tricode === $targetTricode)
            || ($targetTeamId > 0 && $teamId === $targetTeamId);
    }

    public function isNassauColiseumVenue(array $game): bool
    {
        if (!empty($game['isNeutral'])) {
            return false;
        }

        $arenaName = trim((string) ($game['arenaName'] ?? ''));
        $patterns = $this->baseConfig['home_arena_patterns'] ?? ['/\bnassau\b/i', '/\bcoliseum\b/i'];
        foreach ($patterns as $pattern) {
            if ($arenaName !== '' && preg_match($pattern, $arenaName) === 1) {
                return true;
            }
        }

        $expectedCity = strtolower(trim((string) ($this->baseConfig['home_arena_city'] ?? 'Uniondale')));
        $expectedState = strtoupper(trim((string) ($this->baseConfig['home_arena_state'] ?? 'NY')));
        $arenaCity = strtolower(trim((string) ($game['arenaCity'] ?? '')));
        $arenaState = strtoupper(trim((string) ($game['arenaState'] ?? '')));

        return $expectedCity !== '' && $arenaCity === $expectedCity
            && ($expectedState === '' || $arenaState === $expectedState);
    }

    public function resolveTeamFullName(array $teamData): string
    {
        $tricode = strtoupper(trim((string) ($teamData['teamTricode'] ?? '')));
        $teams = $this->baseConfig['teams'] ?? [];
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
     * @return string[]
     */
    public function buildTeamMatchTokens(array $teamData): array
    {
        $tokens = [];
        $tricode = strtoupper(trim((string) ($teamData['teamTricode'] ?? '')));
        $teams = $this->baseConfig['teams'] ?? [];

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

    public function formatEventName(array $awayTeam, array $homeTeam): string
    {
        $awayName = $this->resolveTeamFullName($awayTeam);
        $homeName = $this->resolveTeamFullName($homeTeam);
        return $this->truncateEventName("{$awayName} @ {$homeName}");
    }

    /**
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
        ?bool $nassauColiseumOnly = null,
        ?array $configOverride = null
    ): array {
        $cfg = $configOverride ?? $this->baseConfig;
        $tzLocal = new DateTimeZone($cfg['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $pregame = $pregameMinutes ?? (int) ($cfg['pregame_minutes'] ?? 15);
        $duration = $durationMinutes ?? (int) ($cfg['duration_minutes'] ?? 150);
        $prio = $priority ?? (int) ($cfg['priority'] ?? 1);
        $filterNassau = $nassauColiseumOnly ?? (bool) ($cfg['nassau_coliseum_only'] ?? true);
        $tags = array_values($cfg['tags'] ?? ['WRHU', 'HAWC']);
        $sportKey = (string) ($cfg['sport_key'] ?? 'gleague_lin');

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

    private function httpGetSchedule(string $url, array $context): string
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
        return $this->httpGet($url, $context, $headers, $userAgent, 30);
    }

    private function buildScheduleUrl(string $season, array $cfg): string
    {
        $template = (string) ($cfg['schedule_endpoint_template']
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
}
