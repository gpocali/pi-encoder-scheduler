<?php
/**
 * External Source plugin for New York Islanders NHL Broadcasts (nhle.com API).
 */

require_once __DIR__ . '/../external_sources/AbstractExternalSource.php';

class IslandersSource extends AbstractExternalSource
{
    /** @var array<string, mixed> */
    private array $baseConfig;

    public function __construct(?array $baseConfig = null)
    {
        $this->baseConfig = $baseConfig ?? (require __DIR__ . '/../islanders_config.php');
    }

    public function getBaseConfig(): array
    {
        return $this->baseConfig;
    }

    public function getMetadata(): array
    {
        return [
            'id' => (string) ($this->baseConfig['source'] ?? 'nhl_nyi'),
            'name' => 'NY Islanders NHL Broadcasts',
            'description' => 'Syncs NY Islanders preseason, regular season, and playoff games from the NHL schedule API.',
            'category' => 'Sports Broadcasts',
            'icon' => 'bi-trophy-fill',
            'default_enabled' => true,
            'default_interval_minutes' => 1440,
            'version' => '2.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        $defaultGameTypes = array_map('strval', $this->baseConfig['game_types'] ?? [1, 2, 3]);

        return [
            [
                'key' => 'priority',
                'type' => 'priority',
                'label' => 'Event Priority',
                'group' => 'Event Integration',
                'description' => 'Priority tier assigned to NY Islanders broadcast events.',
                'default' => (int) ($this->baseConfig['priority'] ?? 3),
            ],
            [
                'key' => 'tags',
                'type' => 'tags',
                'label' => 'Output Tags',
                'group' => 'Event Integration',
                'description' => 'Output channels where Islanders games are scheduled.',
                'default' => array_values($this->baseConfig['tags'] ?? ['WRHU', 'SPEV']),
                'required' => true,
            ],
            [
                'key' => 'pregame_minutes',
                'type' => 'number',
                'label' => 'Pregame Buffer',
                'group' => 'Event Integration',
                'description' => 'Minutes before scheduled puck drop to start the event.',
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
                'default' => (int) ($this->baseConfig['duration_minutes'] ?? 210),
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
                'description' => 'Optional explicit asset selection. Leave unset to auto-match by asset filename.',
                'default' => null,
                'auto_label' => 'Auto-match by asset filename below',
            ],
            [
                'key' => 'asset_name',
                'type' => 'text',
                'label' => 'Fallback Asset Filename',
                'group' => 'Associated Assets',
                'description' => 'Filename or display name looked up in Assets when no explicit asset override is set.',
                'default' => (string) ($this->baseConfig['asset_filename'] ?? 'Islanders-Powered-By-WRHU.jpg'),
                'required' => true,
            ],
            [
                'key' => 'season',
                'type' => 'text',
                'label' => 'NHL Season',
                'group' => 'Feed Options',
                'description' => "NHL season ID (e.g. '20262027') or 'now' for active/upcoming season.",
                'default' => 'now',
                'required' => true,
            ],
            [
                'key' => 'game_types',
                'type' => 'multiselect',
                'label' => 'Game Types',
                'group' => 'Feed Options',
                'description' => 'Which NHL game types to include when syncing.',
                'options' => [
                    '1' => 'Preseason',
                    '2' => 'Regular Season',
                    '3' => 'Playoffs',
                ],
                'default' => $defaultGameTypes,
                'required' => true,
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
        $season = trim((string) ($settings['season'] ?? 'now'));
        if ($season === '') {
            $season = 'now';
        }
        $pregameMinutes = max(0, (int) ($settings['pregame_minutes'] ?? ($effectiveConfig['pregame_minutes'] ?? 15)));
        $durationMinutes = max(1, (int) ($settings['duration_minutes'] ?? ($effectiveConfig['duration_minutes'] ?? 210)));
        $priority = (int) ($settings['priority'] ?? ($effectiveConfig['priority'] ?? 3));
        $gameTypes = array_map('intval', $settings['game_types'] ?? ($effectiveConfig['game_types'] ?? [1, 2, 3]));
        $tags = array_values($effectiveConfig['tags'] ?? ['WRHU', 'SPEV']);
        $tzName = (string) ($effectiveConfig['timezone'] ?? 'America/New_York');

        $assetIdOverride = isset($settings['asset_id']) && (int) $settings['asset_id'] > 0
            ? (int) $settings['asset_id']
            : null;
        $assetName = trim((string) ($settings['asset_name'] ?? ($effectiveConfig['asset_filename'] ?? 'Islanders-Powered-By-WRHU.jpg')));
        $assetSpec = $assetIdOverride !== null
            ? ['asset_id' => $assetIdOverride, 'tag_names' => $tags]
            : ['asset_name' => $assetName, 'tag_names' => $tags];

        if (isset($context['schedule_data']) && is_array($context['schedule_data'])) {
            $schedule = $context['schedule_data'];
        } else {
            $schedule = $this->fetchSchedule($season, $context, $effectiveConfig);
        }

        $gamesById = $schedule['games_by_id'] ?? [];
        $parsed = $this->parseGames($gamesById, $pregameMinutes, $durationMinutes, $priority, $gameTypes, $effectiveConfig);

        $fetchedSeasonPrefixes = [];
        foreach (($schedule['seasons'] ?? []) as $s) {
            $sStr = trim((string) $s);
            if (strlen($sStr) >= 4) {
                $fetchedSeasonPrefixes[substr($sStr, 0, 4)] = true;
            }
        }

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

        $deletionScopeMatcher = static function (string $extId) use ($fetchedSeasonPrefixes): bool {
            $seasonPrefix = substr($extId, 0, 4);
            return $seasonPrefix !== '' && isset($fetchedSeasonPrefixes[$seasonPrefix]);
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
        if (!empty($settings['asset_name'])) {
            $cfg['asset_filename'] = trim((string) $settings['asset_name']);
        }
        if (!empty($settings['game_types']) && is_array($settings['game_types'])) {
            $cfg['game_types'] = array_map('intval', $settings['game_types']);
        }
        if (!empty($settings['timezone'])) {
            $cfg['timezone'] = trim((string) $settings['timezone']);
        }
        return $cfg;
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
    public function fetchSchedule(string $season = 'now', array $context = [], ?array $configOverride = null): array
    {
        $cfg = $configOverride ?? $this->baseConfig;
        $url = $this->buildScheduleUrl($season, $cfg);
        $rawBody = $this->httpGet(
            $url,
            $context,
            ['Accept: application/json'],
            'pi-encoder-scheduler/1.0 (WRHU NY Islanders Sync)',
            20
        );
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || !isset($decoded['games']) || !is_array($decoded['games'])) {
            throw new RuntimeException("Invalid JSON schedule response from $url");
        }

        $payload = $this->parseSchedulePayload($decoded);

        // During the offseason, 'now' may only contain completed games while nextSeason is already published.
        if ($season === 'now' && !empty($decoded['nextSeason'])) {
            $nowUtc = $this->nowUtc($context)->format('Y-m-d H:i:s');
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
                    $nextUrl = $this->buildScheduleUrl($nextSeason, $cfg);
                    $nextRaw = $this->httpGet(
                        $nextUrl,
                        $context,
                        ['Accept: application/json'],
                        'pi-encoder-scheduler/1.0 (WRHU NY Islanders Sync)',
                        20
                    );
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

    public function resolveTeamFullName(array $teamData): string
    {
        $abbrev = strtoupper(trim((string) ($teamData['abbrev'] ?? '')));
        $teams = $this->baseConfig['teams'] ?? [];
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
     * @return string[]
     */
    public function buildTeamMatchTokens(array $teamData): array
    {
        $tokens = [];
        $abbrev = strtoupper(trim((string) ($teamData['abbrev'] ?? '')));
        $teams = $this->baseConfig['teams'] ?? [];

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
        ?array $allowedGameTypes = null,
        ?array $configOverride = null
    ): array {
        $cfg = $configOverride ?? $this->baseConfig;
        $tzLocal = new DateTimeZone($cfg['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $pregame = $pregameMinutes ?? (int) ($cfg['pregame_minutes'] ?? 15);
        $duration = $durationMinutes ?? (int) ($cfg['duration_minutes'] ?? 210);
        $prio = $priority ?? (int) ($cfg['priority'] ?? 3);
        $allowedTypes = array_map('intval', $allowedGameTypes ?? ($cfg['game_types'] ?? [1, 2, 3]));
        $tags = array_values($cfg['tags'] ?? ['WRHU', 'SPEV']);
        $sportKey = (string) ($cfg['sport_key'] ?? 'nhl_islanders');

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

    private function buildScheduleUrl(string $season, array $cfg): string
    {
        $template = (string) ($cfg['schedule_endpoint_template'] ?? 'https://api-web.nhle.com/v1/club-schedule-season/{team}/{season}');
        $team = (string) ($cfg['team_abbrev'] ?? 'NYI');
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
}
