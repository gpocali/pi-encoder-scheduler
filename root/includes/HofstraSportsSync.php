<?php

class HofstraSportsSync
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
     * Fetch N consecutive calendar months from GoHofstra's responsive-calendar endpoint.
     *
     * @return array{days: array, events_by_id: array, window_start_utc: string, window_end_utc: string}
     */
    public function fetchScheduleMonths(int $months = 3, ?DateTimeImmutable $anchorLocal = null): array
    {
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        if ($anchorLocal === null) {
            $nowUtc = ($this->clock)();
            $anchorLocal = $nowUtc->setTimezone($tzLocal);
        }

        $firstOfMonth = $anchorLocal->setDate(
            (int) $anchorLocal->format('Y'),
            (int) $anchorLocal->format('n'),
            1
        )->setTime(0, 0, 0);

        $endpoint = $this->config['calendar_endpoint'];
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
            $rawBody = ($this->httpFetcher)($url);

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
     * Parse raw GoHofstra calendar days or event list into desired scheduler events
     * and cancelled/unbroadcast external IDs.
     *
     * @param array $eventsById Map of external_id => raw event array
     * @return array{desired: array, cancelled_or_unbroadcast_ids: array<string, bool>}
     */
    public function parseEvents(array $eventsById, ?int $pregameMinutes = null): array
    {
        $tzLocal = new DateTimeZone($this->config['timezone'] ?? 'America/New_York');
        $tzUtc = new DateTimeZone('UTC');
        $pregame = $pregameMinutes ?? (int) ($this->config['default_pregame_minutes'] ?? 0);
        $priority = (int) ($this->config['priority'] ?? 1);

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
            $matchedTags = $this->matchRadioTags($radioRaw);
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

            $sportInfo = $this->resolveSportConfig($ev['sport'] ?? []);
            $durationMinutes = (int) $sportInfo['duration_minutes'];

            $startLocal = $pregame > 0
                ? $gameStartLocal->modify("-{$pregame} minutes")
                : $gameStartLocal;
            $endLocal = $gameStartLocal->modify("+{$durationMinutes} minutes");

            $startUtc = $startLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s');
            $endUtc = $endLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s');

            $eventName = $this->formatEventName($sportInfo['label'], $ev);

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
     * Match GoHofstra media.radio text against configured WRHU/HAWC stream patterns.
     *
     * @return string[]
     */
    public function matchRadioTags(string $radioRaw): array
    {
        $clean = trim(strip_tags(html_entity_decode($radioRaw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($clean === '') {
            return [];
        }

        $matched = [];
        foreach (($this->config['stream_patterns'] ?? []) as $tagName => $pattern) {
            if (preg_match($pattern, $clean) === 1) {
                $matched[] = $tagName;
            }
        }
        return $matched;
    }

    /**
     * Resolve a GoHofstra sport object to our configured sport definition.
     */
    public function resolveSportConfig($sportData): array
    {
        $sports = $this->config['sports'] ?? [];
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

    /**
     * Ensure the graphic for a sport exists in the assets table and /uploads/ directory,
     * and is linked in asset_tags to all specified tag IDs.
     *
     * @param int[] $tagIds
     * @return array{asset_id: int, imported: bool}
     */
    public function ensureSportAsset(
        string $sportKey,
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        bool $dryRun = false
    ): array {
        $sports = $this->config['sports'] ?? [];
        $sport = $sports[$sportKey] ?? $sports['general'];

        $sourcePath = rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $sport['graphic_filename'];
        if (!is_file($sourcePath)) {
            $fallback = $sports['general']['graphic_filename'];
            $sourcePath = rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $fallback;
            if (!is_file($sourcePath)) {
                throw new RuntimeException("Sport graphic not found: $sourcePath");
            }
        }

        // Validate PNG signature so corrupted checkouts (e.g., CRLF/LF mangling) fail loudly instead of importing broken images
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
        $displayName = $sport['display_name'] ?? $originalName;
        $mimeType = 'image/png';

        // Repair in-place if a system-imported asset with the same filename_original already exists (e.g., corrupted checkout replaced)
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
     * Ensure all configured Hofstra sport graphics are imported into assets and /uploads/.
     *
     * @param int[] $tagIds
     */
    public function ensureAllSportAssets(
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        bool $dryRun = false
    ): int {
        $imported = 0;
        foreach (array_keys($this->config['sports'] ?? []) as $sportKey) {
            $res = $this->ensureSportAsset((string) $sportKey, $tagIds, $graphicsDir, $uploadsDir, $dryRun);
            if ($res['imported']) {
                $imported++;
            }
        }
        return $imported;
    }

    /**
     * Import all configured sport graphics without fetching or syncing the schedule.
     */
    public function importAllGraphics(array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/hofstra_sports');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';

        $requiredTagNames = array_keys($this->config['stream_patterns'] ?? ['WRHU' => '', 'HAWC' => '']);
        $tagMap = $this->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);
        $allStreamTagIds = array_values(array_filter($tagMap, static fn ($id): bool => $id > 0));

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $imported = $this->ensureAllSportAssets($allStreamTagIds, $graphicsDir, $uploadsDir, $dryRun);
            if ($startedTx) {
                $this->pdo->commit();
            }
            return [
                'total_sports' => count($this->config['sports'] ?? []),
                'assets_imported' => $imported,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Synchronize GoHofstra broadcast events with pi-encoder-scheduler.
     *
     * Options:
     *   - months (int, default 3)
     *   - dry_run (bool, default false)
     *   - force (bool, default false)
     *   - create_missing_tags (bool, default false)
     *   - pregame_minutes (int, default 0)
     *   - graphics_dir (string, default __DIR__ . '/../assets/hofstra_sports')
     *   - uploads_dir (string, default '/uploads')
     *   - schedule_data (array|null, optional pre-fetched/fixture schedule payload)
     */
    public function sync(array $options = []): array
    {
        $months = (int) ($options['months'] ?? ($this->config['default_months_ahead'] ?? 3));
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $pregameMinutes = isset($options['pregame_minutes'])
            ? (int) $options['pregame_minutes']
            : (int) ($this->config['default_pregame_minutes'] ?? 0);
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/hofstra_sports');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';

        if (!$dryRun) {
            $this->ensureSchema();
        }

        // 1. Fetch remote schedule BEFORE starting any DB transaction so network failures abort cleanly.
        if (isset($options['schedule_data']) && is_array($options['schedule_data'])) {
            $schedule = $options['schedule_data'];
        } else {
            $schedule = $this->fetchScheduleMonths($months);
        }

        $parsed = $this->parseEvents($schedule['events_by_id'] ?? [], $pregameMinutes);
        $desiredEvents = $parsed['desired'];
        $cancelledIds = $parsed['cancelled_or_unbroadcast_ids'];
        $windowStartUtc = $schedule['window_start_utc'];
        $windowEndUtc = $schedule['window_end_utc'];

        $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $source = (string) ($this->config['source'] ?? 'gohofstra');

        // 2. Resolve required stream tags ('WRHU', 'HAWC')
        $requiredTagNames = array_keys($this->config['stream_patterns'] ?? ['WRHU' => '', 'HAWC' => '']);
        $tagMap = $this->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);

        $summary = [
            'created' => 0,
            'updated' => 0,
            'deleted' => 0,
            'unchanged' => 0,
            'adopted' => 0,
            'skipped_past' => 0,
            'assets_imported' => 0,
            'total_feed_events' => count($schedule['events_by_id'] ?? []),
            'matched_broadcasts' => count($desiredEvents),
            'actions' => [],
        ];

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $tracked = $this->loadTrackedEvents($source, $dryRun);

            // Eagerly ensure the full complement of Hofstra sport graphics are imported and tagged
            $allStreamTagIds = array_values(array_filter($tagMap, static fn ($id): bool => $id > 0));
            $summary['assets_imported'] += $this->ensureAllSportAssets(
                $allStreamTagIds,
                $graphicsDir,
                $uploadsDir,
                $dryRun
            );

            // 3. Upsert desired events (skip events that have already ended)
            foreach ($desiredEvents as $extId => $item) {
                if ($item['end_time'] <= $nowUtc) {
                    $summary['skipped_past']++;
                    continue;
                }

                $targetTagIds = [];
                foreach ($item['tag_names'] as $tName) {
                    if (isset($tagMap[$tName]) && $tagMap[$tName] > 0) {
                        $targetTagIds[] = $tagMap[$tName];
                    }
                }
                sort($targetTagIds);

                if (!$dryRun && empty($targetTagIds)) {
                    throw new RuntimeException("No resolved tag IDs for event $extId");
                }

                $assetResult = $this->ensureSportAsset(
                    $item['sport_key'],
                    $targetTagIds,
                    $graphicsDir,
                    $uploadsDir,
                    $dryRun
                );
                if ($assetResult['imported']) {
                    $summary['assets_imported']++;
                }
                $assetId = $assetResult['asset_id'];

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
                    $adoptedId = $this->findAdoptableEvent(
                        $item['event_name'],
                        $item['start_time'],
                        $targetTagIds[0] ?? 0,
                        $dryRun
                    );

                    if ($adoptedId !== null) {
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
                        }
                        $summary['adopted']++;
                        $summary['actions'][] = [
                            'action' => 'adopted',
                            'external_id' => $extId,
                            'event_name' => $item['event_name'],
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

            // 4. Delete future tracked events that were cancelled, postponed, TBA, dropped radio, or removed from the feed window
            foreach ($tracked as $extId => $existing) {
                if (isset($desiredEvents[$extId])) {
                    continue;
                }
                // Never delete past or currently airing events
                if ($existing['start_time'] <= $nowUtc) {
                    continue;
                }

                $inCancelled = isset($cancelledIds[$extId]);
                $inWindow = ($existing['start_time'] >= $windowStartUtc && $existing['start_time'] < $windowEndUtc);

                if ($inCancelled || $inWindow) {
                    if (!$dryRun) {
                        $this->deleteTrackedEvent((int) $existing['event_id'], (int) $existing['sync_id']);
                    }
                    $summary['deleted']++;
                    $summary['actions'][] = [
                        'action' => 'deleted',
                        'external_id' => $extId,
                        'event_name' => $existing['event_name'],
                        'reason' => $inCancelled ? 'cancelled_or_unbroadcast' : 'removed_from_schedule',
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
        $userAgent = 'pi-encoder-scheduler/1.0 (WRHU Hofstra Sports Sync)';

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

        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if (function_exists('mb_substr')) {
            return mb_substr($name, 0, 255);
        }
        return substr($name, 0, 255);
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
        if ($dryRun) {
            // Table might not exist yet during a first-ever dry run
            try {
                $check = $this->pdo->prepare(
                    "SELECT s.id AS sync_id, s.external_id, s.event_id, s.sport_key, s.source_hash,
                            e.event_name, e.start_time, e.end_time, e.asset_id, e.priority, e.tag_id
                     FROM external_event_sync s
                     JOIN events e ON s.event_id = e.id
                     WHERE s.source = ?"
                );
                $check->execute([$source]);
            } catch (PDOException $e) {
                return [];
            }
            $rows = $check->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT s.id AS sync_id, s.external_id, s.event_id, s.sport_key, s.source_hash,
                        e.event_name, e.start_time, e.end_time, e.asset_id, e.priority, e.tag_id
                 FROM external_event_sync s
                 JOIN events e ON s.event_id = e.id
                 WHERE s.source = ?"
            );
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

    private function findAdoptableEvent(string $eventName, string $startUtc, int $primaryTagId, bool $dryRun = false): ?int
    {
        if ($primaryTagId <= 0) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT e.id
                 FROM events e
                 LEFT JOIN external_event_sync s ON s.event_id = e.id
                 WHERE s.id IS NULL
                   AND e.event_name = ?
                   AND e.start_time = ?
                   AND (e.tag_id = ? OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id = ?))
                 LIMIT 1"
            );
            $stmt->execute([$eventName, $startUtc, $primaryTagId, $primaryTagId]);
            $found = $stmt->fetchColumn();
            return $found !== false ? (int) $found : null;
        } catch (PDOException $e) {
            if (!$dryRun) {
                throw $e;
            }
            $stmt = $this->pdo->prepare(
                "SELECT e.id
                 FROM events e
                 WHERE e.event_name = ?
                   AND e.start_time = ?
                   AND (e.tag_id = ? OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id = ?))
                 LIMIT 1"
            );
            $stmt->execute([$eventName, $startUtc, $primaryTagId, $primaryTagId]);
            $found = $stmt->fetchColumn();
            return $found !== false ? (int) $found : null;
        }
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
        // Delete child rows explicitly so behavior is consistent even if FK cascade is disabled (e.g. SQLite default)
        $this->pdo->prepare("DELETE FROM external_event_sync WHERE id = ?")->execute([$syncId]);
        $this->pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$eventId]);
        $this->pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$eventId]);
    }
}
