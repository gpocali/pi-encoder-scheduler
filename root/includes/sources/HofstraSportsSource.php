<?php
/**
 * External Source plugin for Hofstra Pride Athletics (GoHofstra composite calendar).
 */

require_once __DIR__ . '/../external_sources/AbstractExternalSource.php';

class HofstraSportsSource extends AbstractExternalSource
{
    /** @var array<string, mixed> */
    private array $baseConfig;

    public function __construct(?array $baseConfig = null)
    {
        $this->baseConfig = $baseConfig ?? (require __DIR__ . '/../hofstra_sports_config.php');
    }

    public function getBaseConfig(): array
    {
        return $this->baseConfig;
    }

    public function getMetadata(): array
    {
        return [
            'id' => (string) ($this->baseConfig['source'] ?? 'gohofstra'),
            'name' => 'Hofstra Pride Athletics',
            'description' => 'Syncs Hofstra University varsity sports broadcasts from GoHofstra for WRHU 88.7 FM and HAWC.',
            'category' => 'Sports Broadcasts',
            'icon' => 'bi-broadcast-pin',
            'default_enabled' => true,
            'default_interval_minutes' => 1440,
            'version' => '2.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        $sportItems = [];
        foreach (($this->baseConfig['sports'] ?? []) as $sportKey => $sportCfg) {
            $sportItems[(string) $sportKey] = [
                'label' => (string) ($sportCfg['label'] ?? $sportKey),
                'default_duration' => (int) ($sportCfg['duration_minutes'] ?? 120),
                'default_graphic_filename' => (string) ($sportCfg['graphic_filename'] ?? 'hofstra_athletics.png'),
                'default_display_name' => (string) ($sportCfg['display_name'] ?? $sportKey),
            ];
        }

        return [
            [
                'key' => 'priority',
                'type' => 'priority',
                'label' => 'Event Priority',
                'group' => 'Event Integration',
                'description' => 'Priority tier assigned to synced Hofstra Athletics events.',
                'default' => (int) ($this->baseConfig['priority'] ?? 2),
            ],
            [
                'key' => 'wrhu_tag',
                'type' => 'tag_single',
                'label' => 'WRHU 88.7 FM Output Tag',
                'group' => 'Event Integration',
                'description' => 'Output channel tag used when GoHofstra lists WRHU (88.7 FM).',
                'default' => 'WRHU',
            ],
            [
                'key' => 'hawc_tag',
                'type' => 'tag_single',
                'label' => 'HAWC Output Tag',
                'group' => 'Event Integration',
                'description' => 'Output channel tag used when GoHofstra lists WRHU (HAWC).',
                'default' => 'HAWC',
            ],
            [
                'key' => 'pregame_minutes',
                'type' => 'number',
                'label' => 'Pregame Buffer',
                'group' => 'Event Integration',
                'description' => 'Minutes to start events before scheduled game start time.',
                'default' => (int) ($this->baseConfig['default_pregame_minutes'] ?? 0),
                'min' => 0,
                'max' => 120,
                'step' => 5,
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
                'key' => 'months_ahead',
                'type' => 'number',
                'label' => 'Calendar Months Ahead',
                'group' => 'Feed Options',
                'description' => 'Number of calendar months starting with the current month to fetch.',
                'default' => (int) ($this->baseConfig['default_months_ahead'] ?? 3),
                'min' => 1,
                'max' => 12,
                'step' => 1,
                'unit' => 'months',
            ],
            [
                'key' => 'calendar_endpoint',
                'type' => 'text',
                'label' => 'Calendar Endpoint URL',
                'group' => 'Feed Options',
                'description' => 'GoHofstra responsive-calendar JSON endpoint.',
                'default' => (string) ($this->baseConfig['calendar_endpoint'] ?? 'https://gohofstra.com/services/responsive-calendar.ashx'),
                'required' => true,
            ],
            [
                'key' => 'timezone',
                'type' => 'text',
                'label' => 'Source Timezone',
                'group' => 'Feed Options',
                'description' => 'IANA timezone used by the GoHofstra calendar feed.',
                'default' => (string) ($this->baseConfig['timezone'] ?? 'America/New_York'),
                'required' => true,
            ],
            [
                'key' => 'sports_config',
                'type' => 'asset_map',
                'label' => 'Sport Durations & Associated Assets',
                'group' => 'Sports & Associated Assets',
                'description' => 'Customize duration and graphic asset per sport. Leave asset unset to use the bundled 1920x1080 PNG.',
                'items' => $sportItems,
                'min_duration' => 30,
                'max_duration' => 720,
            ],
        ];
    }

    public function fetchNormalizedSchedule(array $settings, array $context = []): array
    {
        $effectiveConfig = $this->buildEffectiveConfig($settings);
        $months = max(1, (int) ($settings['months_ahead'] ?? ($effectiveConfig['default_months_ahead'] ?? 3)));
        $pregameMinutes = max(0, (int) ($settings['pregame_minutes'] ?? ($effectiveConfig['default_pregame_minutes'] ?? 0)));
        $graphicsDir = (string) ($context['graphics_dir'] ?? (__DIR__ . '/../../assets/hofstra_sports'));

        if (isset($context['schedule_data']) && is_array($context['schedule_data'])) {
            $schedule = $context['schedule_data'];
        } else {
            $schedule = $this->fetchScheduleMonths($months, null, $context, $effectiveConfig);
        }

        $parsed = $this->parseEvents($schedule['events_by_id'] ?? [], $pregameMinutes, $effectiveConfig);
        $requiredTags = array_keys($effectiveConfig['stream_patterns'] ?? ['WRHU' => '', 'HAWC' => '']);

        $sportsMap = $effectiveConfig['sports'] ?? [];
        $fallbackGraphic = (string) ($sportsMap['general']['graphic_filename'] ?? 'hofstra_athletics.png');
        $fallbackBundledPath = rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $fallbackGraphic;

        // Pre-import all bundled sport graphics for sports that do not override to a custom asset_id
        $preImportBundledAssets = [];
        foreach ($sportsMap as $sportCfg) {
            if (!empty($sportCfg['asset_id'])) {
                continue;
            }
            $preImportBundledAssets[] = [
                'bundled_path' => rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . (string) $sportCfg['graphic_filename'],
                'fallback_bundled_path' => $fallbackBundledPath,
                'display_name' => (string) ($sportCfg['display_name'] ?? $sportCfg['graphic_filename']),
                'tag_names' => $requiredTags,
            ];
        }

        $events = [];
        foreach ($parsed['desired'] as $item) {
            $sportKey = (string) $item['sport_key'];
            $sportCfg = $sportsMap[$sportKey] ?? ($sportsMap['general'] ?? []);
            $customAssetId = isset($sportCfg['asset_id']) && (int) $sportCfg['asset_id'] > 0
                ? (int) $sportCfg['asset_id']
                : null;

            $assetSpec = $customAssetId !== null
                ? ['asset_id' => $customAssetId]
                : [
                    'bundled_path' => rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . (string) $item['graphic_filename'],
                    'fallback_bundled_path' => $fallbackBundledPath,
                    'display_name' => (string) ($sportCfg['display_name'] ?? $item['graphic_filename']),
                ];

            $events[] = [
                'external_id' => (string) $item['external_id'],
                'event_name' => (string) $item['event_name'],
                'start_time' => (string) $item['start_time'],
                'end_time' => (string) $item['end_time'],
                'start_local' => (string) $item['start_local'],
                'end_local' => (string) $item['end_local'],
                'tag_names' => $item['tag_names'],
                'priority' => (int) $item['priority'],
                'category_key' => $sportKey,
                'asset' => $assetSpec,
                'adopt' => ['mode' => 'exact'],
            ];
        }

        return [
            'events' => $events,
            'cancelled_ids' => $parsed['cancelled_or_unbroadcast_ids'],
            'cancelled_matchups' => [],
            'window_start_utc' => $schedule['window_start_utc'],
            'window_end_utc' => $schedule['window_end_utc'],
            'deletion_scope_matcher' => null,
            'feed_total_count' => count($schedule['events_by_id'] ?? []),
            'required_tags' => $requiredTags,
            'pre_import_bundled_assets' => $preImportBundledAssets,
            'default_asset' => null,
        ];
    }

    /**
     * Build an effective config array combining baseConfig with UI/CLI settings.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function buildEffectiveConfig(array $settings): array
    {
        $cfg = $this->baseConfig;

        if (isset($settings['priority'])) {
            $cfg['priority'] = (int) $settings['priority'];
        }
        if (isset($settings['pregame_minutes'])) {
            $cfg['default_pregame_minutes'] = max(0, (int) $settings['pregame_minutes']);
        }
        if (isset($settings['months_ahead'])) {
            $cfg['default_months_ahead'] = max(1, (int) $settings['months_ahead']);
        }
        if (!empty($settings['calendar_endpoint'])) {
            $cfg['calendar_endpoint'] = trim((string) $settings['calendar_endpoint']);
        }
        if (!empty($settings['timezone'])) {
            $cfg['timezone'] = trim((string) $settings['timezone']);
        }

        // Remap stream_patterns keys when custom WRHU / HAWC tag names are configured
        $basePatterns = $this->baseConfig['stream_patterns'] ?? [
            'WRHU' => '/\bWRHU\s*\(\s*88\.7\s*FM\s*\)/i',
            'HAWC' => '/\bWRHU\s*\(\s*HAWC\s*\)/i',
        ];
        $wrhuTag = trim((string) ($settings['wrhu_tag'] ?? ''));
        $hawcTag = trim((string) ($settings['hawc_tag'] ?? ''));
        $remappedPatterns = [];
        foreach ($basePatterns as $origTag => $regex) {
            if ($origTag === 'WRHU' && $wrhuTag !== '') {
                $remappedPatterns[$wrhuTag] = $regex;
            } elseif ($origTag === 'HAWC' && $hawcTag !== '') {
                $remappedPatterns[$hawcTag] = $regex;
            } else {
                $remappedPatterns[$origTag] = $regex;
            }
        }
        $cfg['stream_patterns'] = $remappedPatterns;

        if (!empty($settings['sports_config']) && is_array($settings['sports_config'])) {
            foreach ($settings['sports_config'] as $sportKey => $override) {
                if (!isset($cfg['sports'][$sportKey]) || !is_array($override)) {
                    continue;
                }
                if (isset($override['duration_minutes']) && is_numeric($override['duration_minutes'])) {
                    $cfg['sports'][$sportKey]['duration_minutes'] = max(15, (int) $override['duration_minutes']);
                }
                if (isset($override['asset_id']) && is_numeric($override['asset_id']) && (int) $override['asset_id'] > 0) {
                    $cfg['sports'][$sportKey]['asset_id'] = (int) $override['asset_id'];
                } else {
                    unset($cfg['sports'][$sportKey]['asset_id']);
                }
            }
        }

        return $cfg;
    }

    /**
     * Fetch N consecutive calendar months from GoHofstra's responsive-calendar endpoint.
     *
     * @return array{days: array, events_by_id: array, window_start_utc: string, window_end_utc: string}
     */
    public function fetchScheduleMonths(
        int $months = 3,
        ?DateTimeImmutable $anchorLocal = null,
        array $context = [],
        ?array $configOverride = null
    ): array {
        $cfg = $configOverride ?? $this->baseConfig;
        $tzLocal = new DateTimeZone($cfg['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        if ($anchorLocal === null) {
            $anchorLocal = $this->nowUtc($context)->setTimezone($tzLocal);
        }

        $firstOfMonth = $anchorLocal->setDate(
            (int) $anchorLocal->format('Y'),
            (int) $anchorLocal->format('n'),
            1
        )->setTime(0, 0, 0);

        $endpoint = (string) $cfg['calendar_endpoint'];
        $allDays = [];
        $eventsById = [];
        $minDayUtc = null;
        $maxDayEndUtc = null;

        for ($i = 0; $i < max(1, $months); $i++) {
            $targetMonth = $firstOfMonth->modify("+{$i} months");
            $query = http_build_query([
                'type' => 'month',
                'sport' => 0,
                'location' => 'all',
                'date' => $targetMonth->format('n/j/Y') . ' 12:00:00 AM',
            ]);
            $url = $endpoint . '?' . $query;
            $rawBody = $this->httpGet(
                $url,
                $context,
                ['Accept: application/json'],
                'pi-encoder-scheduler/1.0 (WRHU Hofstra Sports Sync)',
                20
            );

            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                throw new RuntimeException("Invalid JSON schedule response from $url");
            }

            foreach ($decoded as $dayEntry) {
                if (!is_array($dayEntry) || empty($dayEntry['date'])) {
                    continue;
                }
                $allDays[] = $dayEntry;
                $dayStartLocal = new DateTimeImmutable((string) $dayEntry['date'], $tzLocal);
                $dayStartUtc = $dayStartLocal->setTime(0, 0, 0)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                $dayEndUtc = $dayStartLocal->setTime(0, 0, 0)->modify('+1 day')->setTimezone($tzUtc)->format('Y-m-d H:i:s');

                if ($minDayUtc === null || $dayStartUtc < $minDayUtc) {
                    $minDayUtc = $dayStartUtc;
                }
                if ($maxDayEndUtc === null || $dayEndUtc > $maxDayEndUtc) {
                    $maxDayEndUtc = $dayEndUtc;
                }

                if (!empty($dayEntry['events']) && is_array($dayEntry['events'])) {
                    foreach ($dayEntry['events'] as $ev) {
                        if (!is_array($ev) || !isset($ev['id'])) {
                            continue;
                        }
                        $extId = trim((string) $ev['id']);
                        if ($extId !== '') {
                            $eventsById[$extId] = $ev;
                        }
                    }
                }
            }
        }

        if ($minDayUtc === null || $maxDayEndUtc === null) {
            throw new RuntimeException('GoHofstra schedule response contained no calendar dates.');
        }

        return [
            'days' => $allDays,
            'events_by_id' => $eventsById,
            'window_start_utc' => $minDayUtc,
            'window_end_utc' => $maxDayEndUtc,
        ];
    }

    /**
     * Parse raw GoHofstra event list into desired scheduler events and cancelled/unbroadcast IDs.
     *
     * @param array<string|int, array> $eventsById
     * @return array{desired: array<string, array>, cancelled_or_unbroadcast_ids: array<string, bool>}
     */
    public function parseEvents(array $eventsById, ?int $pregameMinutes = null, ?array $configOverride = null): array
    {
        $cfg = $configOverride ?? $this->baseConfig;
        $tzLocal = new DateTimeZone($cfg['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');
        $pregame = $pregameMinutes ?? (int) ($cfg['default_pregame_minutes'] ?? 0);
        $priority = (int) ($cfg['priority'] ?? 2);

        $desired = [];
        $cancelledOrUnbroadcastIds = [];

        foreach ($eventsById as $key => $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $extId = trim((string) ($ev['id'] ?? $key));
            if ($extId === '') {
                continue;
            }

            $radioRaw = (string) ($ev['media']['radio'] ?? '');
            $matchedTags = $this->matchRadioTags($radioRaw, $cfg);
            $isCancelled = $this->isEventCancelled($ev);
            $isTba = $this->isEventTimeTba($ev);

            if ($isCancelled || $isTba || empty($matchedTags)) {
                $cancelledOrUnbroadcastIds[$extId] = true;
                continue;
            }

            $dateRaw = trim((string) ($ev['date'] ?? ''));
            if ($dateRaw === '') {
                $cancelledOrUnbroadcastIds[$extId] = true;
                continue;
            }

            $gameStartLocal = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $dateRaw, $tzLocal);
            if ($gameStartLocal === false) {
                try {
                    $gameStartLocal = new DateTimeImmutable($dateRaw, $tzLocal);
                } catch (Exception $e) {
                    $cancelledOrUnbroadcastIds[$extId] = true;
                    continue;
                }
            }

            $sportInfo = $this->resolveSportConfig($ev['sport'] ?? [], $cfg);
            $durationMinutes = (int) $sportInfo['duration_minutes'];

            $startLocal = $pregame > 0
                ? $gameStartLocal->modify("-{$pregame} minutes")
                : $gameStartLocal;
            $endLocal = $gameStartLocal->modify("+{$durationMinutes} minutes");

            $startUtc = $startLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s');
            $endUtc = $endLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s');

            $eventName = $this->formatEventName((string) $sportInfo['label'], $ev);

            $desired[$extId] = [
                'external_id' => $extId,
                'event_name' => $eventName,
                'start_time' => $startUtc,
                'end_time' => $endUtc,
                'start_local' => $startLocal->format('Y-m-d H:i:s'),
                'end_local' => $endLocal->format('Y-m-d H:i:s'),
                'sport_key' => $sportInfo['key'],
                'sport_label' => $sportInfo['label'],
                'graphic_filename' => $sportInfo['graphic_filename'],
                'tag_names' => $matchedTags,
                'priority' => $priority,
                'radio_raw' => trim(strip_tags(html_entity_decode($radioRaw, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            ];
        }

        return [
            'desired' => $desired,
            'cancelled_or_unbroadcast_ids' => $cancelledOrUnbroadcastIds,
        ];
    }

    /**
     * Match GoHofstra media.radio text against configured stream patterns.
     *
     * @return string[]
     */
    public function matchRadioTags(string $radioRaw, ?array $configOverride = null): array
    {
        $cfg = $configOverride ?? $this->baseConfig;
        $clean = trim(strip_tags(html_entity_decode($radioRaw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($clean === '') {
            return [];
        }

        $matched = [];
        foreach (($cfg['stream_patterns'] ?? []) as $tagName => $pattern) {
            if (preg_match($pattern, $clean) === 1) {
                $matched[] = (string) $tagName;
            }
        }
        return $matched;
    }

    /**
     * Resolve a GoHofstra sport object to our configured sport definition.
     *
     * @param mixed $sportData
     * @return array<string, mixed>
     */
    public function resolveSportConfig($sportData, ?array $configOverride = null): array
    {
        $cfg = $configOverride ?? $this->baseConfig;
        $sports = $cfg['sports'] ?? [];
        $candidates = [];

        if (is_array($sportData)) {
            foreach (['shortname', 'global_sport_shortname', 'abbreviation', 'short_display', 'title'] as $field) {
                if (!empty($sportData[$field])) {
                    $candidates[] = $this->normalizeSportToken((string) $sportData[$field]);
                }
            }
        } elseif (is_string($sportData) && $sportData !== '') {
            $candidates[] = $this->normalizeSportToken($sportData);
        }

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            if (isset($sports[$candidate])) {
                return $sports[$candidate];
            }
            foreach ($sports as $sport) {
                foreach (($sport['aliases'] ?? []) as $alias) {
                    if ($candidate === $this->normalizeSportToken((string) $alias)) {
                        return $sport;
                    }
                }
            }
        }

        return $sports['general'];
    }

    private function isEventCancelled(array $ev): bool
    {
        $noPlay = trim((string) ($ev['noplay_text'] ?? ''));
        if ($noPlay !== '') {
            return true;
        }

        if (!empty($ev['result']) && is_array($ev['result'])) {
            $resStatus = trim((string) ($ev['result']['status'] ?? ''));
            if ($resStatus !== '' && preg_match('/cancel|postpon|ppd|forfeit/i', $resStatus) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isEventTimeTba(array $ev): bool
    {
        $time = trim((string) ($ev['time'] ?? ''));
        if ($time === '') {
            return true;
        }
        return preg_match('/^(TBA|TBD|All\s*Day)$/i', $time) === 1;
    }

    private function normalizeSportToken(string $value): string
    {
        $value = strtolower(trim($value));
        $value = str_replace(['&amp;', '&'], ['and', 'and'], $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return (string) $value;
    }

    private function formatEventName(string $sportLabel, array $ev): string
    {
        $opponent = '';
        if (!empty($ev['opponent']['title'])) {
            $opponent = trim(strip_tags(html_entity_decode((string) $ev['opponent']['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }
        $atVs = trim((string) ($ev['at_vs'] ?? ''));

        if ($opponent !== '') {
            $connector = $atVs !== '' ? $atVs : 'vs';
            $name = "Hofstra {$sportLabel} {$connector} {$opponent}";
        } else {
            $name = "Hofstra {$sportLabel}";
        }

        return $this->truncateEventName($name);
    }
}
