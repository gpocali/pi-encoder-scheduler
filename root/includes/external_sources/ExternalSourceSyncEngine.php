<?php
/**
 * Unified, transaction-safe sync engine for ExternalSourceInterface plugins.
 *
 * Handles:
 *   - external_event_sync schema creation (MariaDB & SQLite)
 *   - Output tag resolution (and optional auto-creation)
 *   - Graphic asset resolution, bundled PNG import/repair, and asset_tags linking
 *   - Event creation, source-hash diff updates, untracked event adoption,
 *     duplicate single-tag merging, and scoped future event deletion
 */

require_once __DIR__ . '/ExternalSourceInterface.php';

class ExternalSourceSyncEngine
{
    private PDO $pdo;
    /** @var array<string, int> */
    private array $assetCache = [];
    /** @var array<string, bool> */
    private array $assetImportedCache = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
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
     * Execute a full sync for the given external source plugin and normalized settings.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sync(ExternalSourceInterface $source, array $settings, array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $createMissingTags = !empty($options['create_missing_tags']) || !empty($settings['create_missing_tags']);
        $uploadsDir = (string) ($options['uploads_dir'] ?? '/uploads');

        $meta = $source->getMetadata();
        $sourceKey = (string) ($meta['id'] ?? '');
        if ($sourceKey === '') {
            throw new RuntimeException('External source returned empty metadata id.');
        }

        if (!$dryRun) {
            $this->ensureSchema();
        }

        // 1. Fetch & normalize remote schedule BEFORE starting any DB transaction.
        $context = [
            'http_fetcher' => $options['http_fetcher'] ?? null,
            'clock' => $options['clock'] ?? null,
            'schedule_data' => $options['schedule_data'] ?? null,
            'graphics_dir' => $options['graphics_dir'] ?? null,
            'uploads_dir' => $uploadsDir,
            'dry_run' => $dryRun,
        ];
        $normalized = $source->fetchNormalizedSchedule($settings, $context);

        $desiredList = is_array($normalized['events'] ?? null) ? $normalized['events'] : [];
        $cancelledIds = is_array($normalized['cancelled_ids'] ?? null) ? $normalized['cancelled_ids'] : [];
        $cancelledMatchups = is_array($normalized['cancelled_matchups'] ?? null) ? $normalized['cancelled_matchups'] : [];
        $windowStartUtc = $normalized['window_start_utc'] ?? null;
        $windowEndUtc = $normalized['window_end_utc'] ?? null;
        $deletionScopeMatcher = $normalized['deletion_scope_matcher'] ?? null;
        $feedTotalCount = (int) ($normalized['feed_total_count'] ?? count($desiredList));
        $preImportAssets = is_array($normalized['pre_import_bundled_assets'] ?? null) ? $normalized['pre_import_bundled_assets'] : [];
        $defaultAssetSpec = is_array($normalized['default_asset'] ?? null) ? $normalized['default_asset'] : null;

        // Collect all tag names required across the payload
        $allTagNamesMap = [];
        foreach (($normalized['required_tags'] ?? []) as $tName) {
            $tClean = trim((string) $tName);
            if ($tClean !== '') {
                $allTagNamesMap[$tClean] = true;
            }
        }
        foreach ($desiredList as $ev) {
            foreach (($ev['tag_names'] ?? []) as $tName) {
                $tClean = trim((string) $tName);
                if ($tClean !== '') {
                    $allTagNamesMap[$tClean] = true;
                }
            }
        }
        foreach ($preImportAssets as $assetEntry) {
            foreach (($assetEntry['tag_names'] ?? []) as $tName) {
                $tClean = trim((string) $tName);
                if ($tClean !== '') {
                    $allTagNamesMap[$tClean] = true;
                }
            }
        }
        $allTagNames = array_keys($allTagNamesMap);

        // 2. Resolve tag IDs upfront
        $tagMap = $this->resolveTagIds($allTagNames, $createMissingTags, $dryRun);

        $nowUtcDt = $this->resolveNowUtc($options['clock'] ?? null);
        $nowUtc = $nowUtcDt->format('Y-m-d H:i:s');

        $summary = [
            'source' => $sourceKey,
            'dry_run' => $dryRun,
            'created' => 0,
            'updated' => 0,
            'adopted' => 0,
            'merged_duplicates' => 0,
            'deleted' => 0,
            'unchanged' => 0,
            'skipped_past' => 0,
            'assets_imported' => 0,
            'total_feed_items' => $feedTotalCount,
            'matched_events' => count($desiredList),
            'asset_id' => 0,
            'asset_imported' => false,
            'actions' => [],
        ];

        // Reset per-sync asset caches so consecutive runs in the same PHP process stay accurate
        $this->assetCache = [];
        $this->assetImportedCache = [];

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            // 3. Eagerly import/repair any pre-declared bundled assets
            foreach ($preImportAssets as $preAsset) {
                if (!is_array($preAsset)) {
                    continue;
                }
                $preTagIds = $this->mapTagNamesToIds($preAsset['tag_names'] ?? [], $tagMap);
                $res = $this->resolveAssetSpec($preAsset, $preTagIds, $uploadsDir, $dryRun);
                if ($res['imported']) {
                    $summary['assets_imported']++;
                }
            }

            // Optionally resolve source-level default asset (useful when 0 events match in a feed)
            if ($defaultAssetSpec !== null) {
                $defTagIds = $this->mapTagNamesToIds($defaultAssetSpec['tag_names'] ?? ($normalized['required_tags'] ?? []), $tagMap);
                $defRes = $this->resolveAssetSpec($defaultAssetSpec, $defTagIds, $uploadsDir, $dryRun);
                $summary['asset_id'] = $defRes['asset_id'];
                if ($defRes['imported']) {
                    $summary['asset_imported'] = true;
                    $summary['assets_imported']++;
                }
            }

            // 4. Load currently tracked events for this source
            $tracked = $this->loadTrackedEvents($sourceKey, $dryRun);
            $claimedEventIds = [];
            foreach ($tracked as $row) {
                $claimedEventIds[(int) $row['event_id']] = true;
            }

            // Index desired events by external_id while preserving order
            $desiredById = [];
            foreach ($desiredList as $item) {
                if (!is_array($item) || empty($item['external_id'])) {
                    continue;
                }
                $desiredById[(string) $item['external_id']] = $item;
            }

            // 5. Upsert desired future/active events
            foreach ($desiredById as $extId => $item) {
                if ((string) $item['end_time'] <= $nowUtc) {
                    $summary['skipped_past']++;
                    continue;
                }

                $targetTagNames = array_values($item['tag_names'] ?? []);
                $targetTagIds = $this->mapTagNamesToIds($targetTagNames, $tagMap);
                if (!$dryRun && empty($targetTagIds)) {
                    throw new RuntimeException("No resolved tag IDs for event $extId");
                }

                $assetSpec = is_array($item['asset'] ?? null) ? $item['asset'] : [];
                $assetRes = $this->resolveAssetSpec($assetSpec, $targetTagIds, $uploadsDir, $dryRun);
                $assetId = $assetRes['asset_id'];
                if ($summary['asset_id'] === 0 && $assetId > 0) {
                    $summary['asset_id'] = $assetId;
                }
                if ($assetRes['imported']) {
                    $summary['assets_imported']++;
                    $summary['asset_imported'] = true;
                }

                $categoryKey = (string) ($item['category_key'] ?? $sourceKey);
                $priority = (int) ($item['priority'] ?? 0);
                $sourceHash = $this->computeSourceHash(
                    (string) $item['event_name'],
                    (string) $item['start_time'],
                    (string) $item['end_time'],
                    $categoryKey,
                    $targetTagIds,
                    $priority,
                    $assetId
                );

                $startLocal = (string) ($item['start_local'] ?? $item['start_time']);
                $endLocal = (string) ($item['end_local'] ?? $item['end_time']);

                if (isset($tracked[$extId])) {
                    $existing = $tracked[$extId];
                    if ((string) $existing['end_time'] <= $nowUtc) {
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
                            (string) $item['event_name'],
                            (string) $item['start_time'],
                            (string) $item['end_time'],
                            $categoryKey,
                            $priority,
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
                        'event_name' => (string) $item['event_name'],
                        'tags' => $targetTagNames,
                        'start_local' => $startLocal,
                        'end_local' => $endLocal,
                    ];
                } else {
                    $adoptCfg = is_array($item['adopt'] ?? null) ? $item['adopt'] : ['mode' => 'exact'];
                    $adoptMode = (string) ($adoptCfg['mode'] ?? 'exact');

                    if ($adoptMode === 'matchup') {
                        $found = $this->findAdoptableMatchupEvents($item, $adoptCfg, $targetTagIds, $claimedEventIds, $dryRun);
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
                                    (string) $item['event_name'],
                                    (string) $item['start_time'],
                                    (string) $item['end_time'],
                                    $categoryKey,
                                    $priority,
                                    $targetTagIds,
                                    $assetId,
                                    $sourceHash,
                                    $nowUtc
                                );
                                $this->insertSyncRecord(
                                    $sourceKey,
                                    $extId,
                                    $adoptedId,
                                    $categoryKey,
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
                                'event_name' => (string) $item['event_name'],
                                'previous_name' => (string) $primary['event_name'],
                                'merged_duplicates' => $mergedCount,
                                'tags' => $targetTagNames,
                                'start_local' => $startLocal,
                                'end_local' => $endLocal,
                            ];
                            continue;
                        }
                    } elseif ($adoptMode === 'exact') {
                        $adoptedId = $this->findExactAdoptableEvent(
                            (string) $item['event_name'],
                            (string) $item['start_time'],
                            $targetTagIds[0] ?? 0,
                            $claimedEventIds,
                            $dryRun
                        );
                        if ($adoptedId !== null) {
                            $claimedEventIds[$adoptedId] = true;
                            if (!$dryRun) {
                                $this->updateExistingEvent(
                                    $adoptedId,
                                    null,
                                    (string) $item['event_name'],
                                    (string) $item['start_time'],
                                    (string) $item['end_time'],
                                    $categoryKey,
                                    $priority,
                                    $targetTagIds,
                                    $assetId,
                                    $sourceHash,
                                    $nowUtc
                                );
                                $this->insertSyncRecord(
                                    $sourceKey,
                                    $extId,
                                    $adoptedId,
                                    $categoryKey,
                                    $sourceHash,
                                    $nowUtc
                                );
                            }
                            $summary['adopted']++;
                            $summary['actions'][] = [
                                'action' => 'adopted',
                                'external_id' => $extId,
                                'event_name' => (string) $item['event_name'],
                                'tags' => $targetTagNames,
                                'start_local' => $startLocal,
                                'end_local' => $endLocal,
                            ];
                            continue;
                        }
                    }

                    // Not adopted -> insert new event
                    if (!$dryRun) {
                        $newEventId = $this->insertNewEvent(
                            (string) $item['event_name'],
                            (string) $item['start_time'],
                            (string) $item['end_time'],
                            $priority,
                            $targetTagIds,
                            $assetId
                        );
                        $this->insertSyncRecord(
                            $sourceKey,
                            $extId,
                            $newEventId,
                            $categoryKey,
                            $sourceHash,
                            $nowUtc
                        );
                        $claimedEventIds[$newEventId] = true;
                    }
                    $summary['created']++;
                    $summary['actions'][] = [
                        'action' => 'created',
                        'external_id' => $extId,
                        'event_name' => (string) $item['event_name'],
                        'tags' => $targetTagNames,
                        'start_local' => $startLocal,
                        'end_local' => $endLocal,
                    ];
                }
            }

            // 6. Delete future tracked events that were cancelled, excluded, or removed from the feed scope
            foreach ($tracked as $extId => $existing) {
                if (isset($desiredById[$extId])) {
                    continue;
                }
                // Never delete past or currently airing events
                if ((string) $existing['start_time'] <= $nowUtc) {
                    continue;
                }

                $inCancelled = !empty($cancelledIds[$extId]);
                $inCustomScope = is_callable($deletionScopeMatcher) && (bool) $deletionScopeMatcher((string) $extId, $existing);
                $inWindow = ($windowStartUtc !== null && $windowEndUtc !== null
                    && (string) $existing['start_time'] >= (string) $windowStartUtc
                    && (string) $existing['start_time'] < (string) $windowEndUtc);

                if ($inCancelled || $inCustomScope || $inWindow) {
                    if (!$dryRun) {
                        $this->deleteTrackedEvent((int) $existing['event_id'], (int) $existing['sync_id']);
                    }
                    $summary['deleted']++;
                    $summary['actions'][] = [
                        'action' => 'deleted',
                        'external_id' => (string) $extId,
                        'event_name' => (string) $existing['event_name'],
                        'reason' => $inCancelled ? 'cancelled_or_excluded' : 'removed_from_schedule',
                    ];
                }
            }

            // 7. Delete any future untracked events matching explicitly cancelled/postponed matchups
            foreach ($cancelledMatchups as $cGame) {
                if (!is_array($cGame)) {
                    continue;
                }
                $cExtId = (string) ($cGame['external_id'] ?? '');
                $cGameStartUtc = (string) ($cGame['game_start_utc'] ?? '');
                if ($cExtId === '' || $cGameStartUtc === '' || isset($tracked[$cExtId]) || $cGameStartUtc <= $nowUtc) {
                    continue;
                }

                $cTagIds = $this->mapTagNamesToIds($cGame['tag_names'] ?? [], $tagMap);
                if (empty($cTagIds)) {
                    continue;
                }

                $found = $this->findAdoptableMatchupEvents($cGame, $cGame, $cTagIds, $claimedEventIds, $dryRun);
                $candidates = [];
                if ($found['primary'] !== null) {
                    $candidates[] = $found['primary'];
                }
                foreach ($found['duplicates'] as $dup) {
                    $candidates[] = $dup;
                }

                foreach ($candidates as $cand) {
                    if ((string) $cand['start_time'] <= $nowUtc) {
                        continue;
                    }
                    if (!empty(array_diff($cand['tag_ids'], $cTagIds))) {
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
                        'event_name' => (string) $cand['event_name'],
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

    /**
     * Resolve an asset spec (explicit asset_id, asset_name lookup, or bundled PNG import/repair).
     *
     * @param array<string, mixed> $assetSpec
     * @param int[] $tagIds
     * @return array{asset_id: int, imported: bool}
     */
    public function resolveAssetSpec(array $assetSpec, array $tagIds, string $uploadsDir, bool $dryRun = false): array
    {
        $assetIdOverride = isset($assetSpec['asset_id']) ? (int) $assetSpec['asset_id'] : 0;
        if ($assetIdOverride > 0) {
            $stmt = $this->pdo->prepare("SELECT id FROM assets WHERE id = ? LIMIT 1");
            $stmt->execute([$assetIdOverride]);
            $found = $stmt->fetchColumn();
            if ($found === false) {
                throw new RuntimeException("Configured asset ID $assetIdOverride not found in assets table.");
            }
            $assetId = (int) $found;
            if (!$dryRun && !empty($tagIds)) {
                $this->ensureAssetTags($assetId, $tagIds);
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $assetName = trim((string) ($assetSpec['asset_name'] ?? ''));
        if ($assetName !== '') {
            $assetId = $this->lookupAssetIdByName($assetName);
            if (!$dryRun && !empty($tagIds)) {
                $this->ensureAssetTags($assetId, $tagIds);
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $bundledPath = (string) ($assetSpec['bundled_path'] ?? '');
        $fallbackPath = (string) ($assetSpec['fallback_bundled_path'] ?? '');
        if ($bundledPath === '' && $fallbackPath === '') {
            throw new RuntimeException('Event asset specification missing asset_id, asset_name, and bundled_path.');
        }

        $sourcePath = $bundledPath;
        if ($sourcePath === '' || !is_file($sourcePath)) {
            if ($fallbackPath !== '' && is_file($fallbackPath)) {
                $sourcePath = $fallbackPath;
            } else {
                throw new RuntimeException("Bundled graphic not found: " . ($bundledPath !== '' ? $bundledPath : $fallbackPath));
            }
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
            if (!$dryRun && $assetId > 0 && !empty($tagIds)) {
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
                if (!empty($tagIds)) {
                    $this->ensureAssetTags($assetId, $tagIds);
                }
            }
            return ['asset_id' => $assetId, 'imported' => false];
        }

        $originalName = basename($sourcePath);
        $displayName = trim((string) ($assetSpec['display_name'] ?? $originalName));
        if ($displayName === '') {
            $displayName = $originalName;
        }
        $mimeType = 'image/png';

        // Repair in-place if a system-imported asset with the same filename_original exists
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
            if (!empty($tagIds)) {
                $this->ensureAssetTags($assetId, $tagIds);
            }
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
        if (!empty($tagIds)) {
            $this->ensureAssetTags($assetId, $tagIds);
        }

        return ['asset_id' => $assetId, 'imported' => true];
    }

    /**
     * Resolve tag IDs by name, optionally creating missing tags.
     *
     * @param string[] $tagNames
     * @return array<string, int>
     */
    public function resolveTagIds(array $tagNames, bool $createMissing, bool $dryRun): array
    {
        if (empty($tagNames)) {
            return [];
        }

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
                    $newId = (int) $this->pdo->lastInsertId();
                    $resolved[$name] = $newId;
                    $existingByLower[$lower] = $newId;
                }
            } else {
                $missing[] = $name;
            }
        }

        if (!empty($missing)) {
            throw new RuntimeException(
                'Missing required output tag(s) in tags table: ' . implode(', ', $missing) .
                '. Create them in Admin -> Manage Tags or enable "Create missing tags".'
            );
        }

        return $resolved;
    }

    private function lookupAssetIdByName(string $assetName): int
    {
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
                "Required asset '$assetName' not found in assets table. Upload it in Admin -> Assets or select an explicit asset override."
            );
        }

        return (int) $found;
    }

    /**
     * @param string[] $tagNames
     * @param array<string, int> $tagMap
     * @return int[]
     */
    private function mapTagNamesToIds(array $tagNames, array $tagMap): array
    {
        $ids = [];
        foreach ($tagNames as $name) {
            $clean = trim((string) $name);
            if ($clean !== '' && isset($tagMap[$clean]) && $tagMap[$clean] > 0) {
                $ids[] = (int) $tagMap[$clean];
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    private function resolveNowUtc(?callable $clock): DateTimeImmutable
    {
        if ($clock !== null) {
            $dt = $clock();
            if ($dt instanceof DateTimeImmutable) {
                return $dt->setTimezone(new DateTimeZone('UTC'));
            }
        }
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function setUploadPermissions(string $path): void
    {
        @chmod($path, 0664);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, 'nginx');
            @chgrp($path, 'nginx');
        }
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

    private function computeSourceHash(
        string $eventName,
        string $startTime,
        string $endTime,
        string $sportKey,
        array $tagIds,
        int $priority,
        int $assetId
    ): string {
        $payload = json_encode([
            'event_name' => $eventName,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'sport_key' => $sportKey,
            'tag_ids' => $tagIds,
            'priority' => $priority,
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
     * Exact adoption: untracked event with identical event_name, start_time, and primary tag.
     *
     * @param array<int, bool> $claimedEventIds
     */
    private function findExactAdoptableEvent(
        string $eventName,
        string $startUtc,
        int $primaryTagId,
        array $claimedEventIds,
        bool $dryRun
    ): ?int {
        if ($primaryTagId <= 0) {
            return null;
        }

        $sqlWithSync = "SELECT e.id
                        FROM events e
                        LEFT JOIN external_event_sync s ON s.event_id = e.id
                        WHERE s.id IS NULL
                          AND e.event_name = ?
                          AND e.start_time = ?
                          AND (e.tag_id = ? OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id = ?))
                        ORDER BY e.id ASC";

        $sqlNoSync = "SELECT e.id
                      FROM events e
                      WHERE e.event_name = ?
                        AND e.start_time = ?
                        AND (e.tag_id = ? OR EXISTS (SELECT 1 FROM event_tags et WHERE et.event_id = e.id AND et.tag_id = ?))
                      ORDER BY e.id ASC";

        try {
            $stmt = $this->pdo->prepare($sqlWithSync);
            $stmt->execute([$eventName, $startUtc, $primaryTagId, $primaryTagId]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if (!$dryRun) {
                throw $e;
            }
            $stmt = $this->pdo->prepare($sqlNoSync);
            $stmt->execute([$eventName, $startUtc, $primaryTagId, $primaryTagId]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        foreach ($rows as $id) {
            $evId = (int) $id;
            if (!isset($claimedEventIds[$evId])) {
                return $evId;
            }
        }
        return null;
    }

    /**
     * Matchup-based adoption: finds untracked events within ±18 hours matching custom
     * matchup callback, preferring closest start time and full tag coverage, plus
     * identifying strict-subset duplicate tag entries within 1 hour to merge.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $adoptCfg
     * @param int[] $requiredTagIds
     * @param array<int, bool> $claimedEventIds
     * @return array{primary: ?array, duplicates: array<int, array>}
     */
    private function findAdoptableMatchupEvents(
        array $item,
        array $adoptCfg,
        array $requiredTagIds,
        array $claimedEventIds,
        bool $dryRun
    ): array {
        $matcher = $adoptCfg['matcher'] ?? null;
        $gameStartUtc = (string) ($adoptCfg['game_start_utc'] ?? ($item['start_time'] ?? ''));
        $gameDateLocal = (string) ($adoptCfg['game_date_local'] ?? '');
        $timezoneName = (string) ($adoptCfg['timezone'] ?? 'America/New_York');

        if (empty($requiredTagIds) || !is_callable($matcher) || $gameStartUtc === '') {
            return ['primary' => null, 'duplicates' => []];
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezoneName);
        $gameStartDt = new DateTimeImmutable($gameStartUtc, $tzUtc);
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
        $desiredStartTs = strtotime((string) $item['start_time'] . ' UTC');
        $matches = [];

        foreach ($rows as $row) {
            $evId = (int) $row['id'];
            if (isset($claimedEventIds[$evId])) {
                continue;
            }

            $candStartDt = new DateTimeImmutable((string) $row['start_time'], $tzUtc);
            $candLocalDate = $candStartDt->setTimezone($tzLocal)->format('Y-m-d');
            $candTs = $candStartDt->getTimestamp();

            $sameLocalDate = ($gameDateLocal !== '' && $candLocalDate === $gameDateLocal);
            $withinSixHours = abs($candTs - $gameStartTs) <= 6 * 3600;
            if (!$sameLocalDate && !$withinSixHours) {
                continue;
            }

            if (!$matcher((string) $row['event_name'])) {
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

    private function insertNewEvent(
        string $eventName,
        string $startTime,
        string $endTime,
        int $priority,
        array $tagIds,
        int $assetId
    ): int {
        $primaryTagId = $tagIds[0];
        $stmt = $this->pdo->prepare(
            "INSERT INTO events (event_name, start_time, end_time, asset_id, priority, tag_id)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $eventName,
            $startTime,
            $endTime,
            $assetId,
            $priority,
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
        string $eventName,
        string $startTime,
        string $endTime,
        string $sportKey,
        int $priority,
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
            $eventName,
            $startTime,
            $endTime,
            $assetId,
            $priority,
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
            $stmtSync->execute([$sportKey, $sourceHash, $nowUtc, $syncId]);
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
