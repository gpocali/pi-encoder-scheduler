<?php
/**
 * Orchestration layer for External Data Sources:
 *   - Persists per-source enable/disable state, sync intervals, and settings JSON
 *   - Enforces concurrency locking and records run history in external_source_runs
 *   - Evaluates scheduled due runs for unified cron execution
 *   - Provides upcoming synced event queries for the Admin UI
 */

require_once __DIR__ . '/ExternalSourceRegistry.php';
require_once __DIR__ . '/ExternalSourceSyncEngine.php';
require_once __DIR__ . '/AbstractExternalSource.php';

class ExternalSourceManager
{
    public const MIN_INTERVAL_MINUTES = 15;
    public const MAX_INTERVAL_MINUTES = 43200; // 30 days
    private const STALE_LOCK_SECONDS = 900;  // 15 minutes
    private const MAX_STORED_ACTIONS = 200;
    private const MAX_HISTORY_PER_SOURCE = 100;

    private PDO $pdo;
    private ExternalSourceRegistry $registry;
    private ExternalSourceSyncEngine $engine;
    /** @var callable */
    private $clock;

    public function __construct(
        PDO $pdo,
        ?ExternalSourceRegistry $registry = null,
        ?ExternalSourceSyncEngine $engine = null,
        ?callable $clock = null
    ) {
        $this->pdo = $pdo;
        $this->registry = $registry ?? new ExternalSourceRegistry();
        $this->engine = $engine ?? new ExternalSourceSyncEngine($pdo);
        $this->clock = $clock ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        };
    }

    public function getRegistry(): ExternalSourceRegistry
    {
        return $this->registry;
    }

    public function getEngine(): ExternalSourceSyncEngine
    {
        return $this->engine;
    }

    /**
     * Create external_event_sync, external_sources, and external_source_runs tables if missing.
     */
    public function ensureSchema(): void
    {
        $this->engine->ensureSchema();
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS external_sources (
                    source_key TEXT PRIMARY KEY,
                    enabled INTEGER NOT NULL DEFAULT 1,
                    interval_minutes INTEGER NOT NULL DEFAULT 1440,
                    settings_json TEXT NULL,
                    last_run_at TEXT NULL,
                    next_run_at TEXT NULL,
                    last_status TEXT NULL,
                    last_summary_json TEXT NULL,
                    last_error TEXT NULL,
                    is_running INTEGER NOT NULL DEFAULT 0,
                    running_since TEXT NULL,
                    updated_at TEXT NOT NULL
                )"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS external_source_runs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    source_key TEXT NOT NULL,
                    trigger_type TEXT NOT NULL,
                    triggered_by TEXT NULL,
                    dry_run INTEGER NOT NULL DEFAULT 0,
                    status TEXT NOT NULL,
                    started_at TEXT NOT NULL,
                    finished_at TEXT NOT NULL,
                    duration_ms INTEGER NOT NULL DEFAULT 0,
                    summary_json TEXT NULL,
                    error_message TEXT NULL
                )"
            );
            $this->pdo->exec(
                "CREATE INDEX IF NOT EXISTS idx_ext_runs_source_started ON external_source_runs (source_key, started_at)"
            );
            return;
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS `external_sources` (
                `source_key` VARCHAR(64) NOT NULL,
                `enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `interval_minutes` INT NOT NULL DEFAULT 1440,
                `settings_json` LONGTEXT NULL,
                `last_run_at` DATETIME NULL,
                `next_run_at` DATETIME NULL,
                `last_status` VARCHAR(32) NULL,
                `last_summary_json` LONGTEXT NULL,
                `last_error` TEXT NULL,
                `is_running` TINYINT(1) NOT NULL DEFAULT 0,
                `running_since` DATETIME NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`source_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS `external_source_runs` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `source_key` VARCHAR(64) NOT NULL,
                `trigger_type` VARCHAR(24) NOT NULL,
                `triggered_by` VARCHAR(64) NULL,
                `dry_run` TINYINT(1) NOT NULL DEFAULT 0,
                `status` VARCHAR(24) NOT NULL,
                `started_at` DATETIME NOT NULL,
                `finished_at` DATETIME NOT NULL,
                `duration_ms` INT NOT NULL DEFAULT 0,
                `summary_json` LONGTEXT NULL,
                `error_message` TEXT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ext_runs_source_started` (`source_key`, `started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /**
     * Seed DB rows in external_sources for any newly discovered plugin sources.
     */
    public function syncRegistryWithDb(): void
    {
        $sources = $this->registry->getAll();
        if (empty($sources)) {
            return;
        }

        $existingRows = $this->pdo->query("SELECT source_key FROM external_sources")->fetchAll(PDO::FETCH_COLUMN);
        $existingMap = array_flip(array_map('strval', $existingRows));

        $nowUtc = $this->nowUtcString();
        $stmtInsert = $this->pdo->prepare(
            "INSERT INTO external_sources
             (source_key, enabled, interval_minutes, settings_json, next_run_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)"
        );

        foreach ($sources as $key => $source) {
            if (isset($existingMap[$key])) {
                continue;
            }
            $meta = $source->getMetadata();
            $enabled = array_key_exists('default_enabled', $meta) ? (bool) $meta['default_enabled'] : true;
            $interval = $this->clampInterval((int) ($meta['default_interval_minutes'] ?? 1440));
            $defaults = $source instanceof AbstractExternalSource
                ? $source->getDefaultSettings()
                : [];
            $settingsJson = json_encode($defaults);
            $nextRunAt = $enabled ? $nowUtc : null;

            $stmtInsert->execute([
                $key,
                $enabled ? 1 : 0,
                $interval,
                $settingsJson !== false ? $settingsJson : '{}',
                $nextRunAt,
                $nowUtc,
            ]);
        }
    }

    /**
     * Return full merged metadata, schema, DB schedule state, and normalized settings for all registered sources.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSourcesWithState(): array
    {
        $this->syncRegistryWithDb();
        $sources = $this->registry->getAll();
        $rows = $this->pdo->query("SELECT * FROM external_sources")->fetchAll(PDO::FETCH_ASSOC);
        $rowsByKey = [];
        foreach ($rows as $row) {
            $rowsByKey[(string) $row['source_key']] = $row;
        }

        $nowUtc = $this->nowUtcString();
        $upcomingCounts = $this->fetchUpcomingCounts($nowUtc);

        $result = [];
        foreach ($sources as $key => $source) {
            $row = $rowsByKey[$key] ?? [];
            $result[] = $this->buildSourceState($source, $row, (int) ($upcomingCounts[$key] ?? 0));
        }
        return $result;
    }

    /**
     * Return merged state for a single source key.
     *
     * @return array<string, mixed>
     */
    public function getSourceState(string $sourceKey): array
    {
        $source = $this->requireSource($sourceKey);
        $this->syncRegistryWithDb();

        $stmt = $this->pdo->prepare("SELECT * FROM external_sources WHERE source_key = ? LIMIT 1");
        $stmt->execute([$sourceKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $nowUtc = $this->nowUtcString();
        $counts = $this->fetchUpcomingCounts($nowUtc, $sourceKey);
        return $this->buildSourceState($source, $row, (int) ($counts[$sourceKey] ?? 0));
    }

    /**
     * Save enable/disable state, sync interval, and validated settings for a source.
     *
     * @param array<string, mixed> $rawSettings
     * @return array<string, mixed>
     */
    public function saveSourceConfig(string $sourceKey, bool $enabled, int $intervalMinutes, array $rawSettings): array
    {
        $source = $this->requireSource($sourceKey);
        $this->syncRegistryWithDb();

        $interval = $this->clampInterval($intervalMinutes);
        $normalizedSettings = $this->normalizeSettingsForSource($source, $rawSettings);
        $settingsJson = json_encode($normalizedSettings);
        if ($settingsJson === false) {
            throw new RuntimeException('Failed encoding source settings as JSON.');
        }

        $stmtRow = $this->pdo->prepare("SELECT last_run_at FROM external_sources WHERE source_key = ? LIMIT 1");
        $stmtRow->execute([$sourceKey]);
        $lastRunAt = $stmtRow->fetchColumn();
        $lastRunStr = is_string($lastRunAt) && $lastRunAt !== '' ? $lastRunAt : null;

        $nextRunAt = $this->computeNextRunAt($enabled, $interval, $lastRunStr);
        $nowUtc = $this->nowUtcString();

        $stmtUpd = $this->pdo->prepare(
            "UPDATE external_sources
             SET enabled = ?, interval_minutes = ?, settings_json = ?, next_run_at = ?, updated_at = ?
             WHERE source_key = ?"
        );
        $stmtUpd->execute([
            $enabled ? 1 : 0,
            $interval,
            $settingsJson,
            $nextRunAt,
            $nowUtc,
            $sourceKey,
        ]);

        return $this->getSourceState($sourceKey);
    }

    /**
     * Toggle only the enabled flag while keeping existing settings and interval intact.
     *
     * @return array<string, mixed>
     */
    public function setEnabled(string $sourceKey, bool $enabled): array
    {
        $this->requireSource($sourceKey);
        $this->syncRegistryWithDb();

        $stmtRow = $this->pdo->prepare(
            "SELECT interval_minutes, last_run_at FROM external_sources WHERE source_key = ? LIMIT 1"
        );
        $stmtRow->execute([$sourceKey]);
        $row = $stmtRow->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("Source configuration row missing for '$sourceKey'.");
        }

        $interval = $this->clampInterval((int) $row['interval_minutes']);
        $lastRunStr = is_string($row['last_run_at'] ?? null) && $row['last_run_at'] !== '' ? $row['last_run_at'] : null;
        $nextRunAt = $this->computeNextRunAt($enabled, $interval, $lastRunStr);
        $nowUtc = $this->nowUtcString();

        $stmtUpd = $this->pdo->prepare(
            "UPDATE external_sources
             SET enabled = ?, next_run_at = ?, updated_at = ?
             WHERE source_key = ?"
        );
        $stmtUpd->execute([
            $enabled ? 1 : 0,
            $nextRunAt,
            $nowUtc,
            $sourceKey,
        ]);

        return $this->getSourceState($sourceKey);
    }

    /**
     * Execute a sync run for a single external source with concurrency locking & run history logging.
     *
     * Options:
     *   - dry_run (bool, default false)
     *   - force (bool, default false)
     *   - trigger_type (string: 'manual'|'scheduled'|'cli', default 'manual')
     *   - triggered_by (?string, username or 'cron'/'cli')
     *   - settings_override (array, optional overrides merged on top of DB settings)
     *   - create_missing_tags (bool, optional)
     *   - uploads_dir (string, optional)
     *   - graphics_dir (string, optional)
     *   - http_fetcher (callable, optional)
     *   - clock (callable, optional)
     *   - schedule_data (array, optional)
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runSource(string $sourceKey, array $options = []): array
    {
        $source = $this->requireSource($sourceKey);
        $this->syncRegistryWithDb();

        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $triggerType = (string) ($options['trigger_type'] ?? 'manual');
        $triggeredBy = isset($options['triggered_by']) ? (string) $options['triggered_by'] : null;

        $state = $this->getSourceState($sourceKey);
        $rawMergedSettings = $state['settings'];
        if (!empty($options['settings_override']) && is_array($options['settings_override'])) {
            $rawMergedSettings = array_merge($rawMergedSettings, $options['settings_override']);
        }
        $effectiveSettings = $this->normalizeSettingsForSource($source, $rawMergedSettings);

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockName = 'pi_sched_ext_' . $sourceKey;
        $acquiredAdvisoryLock = false;

        if ($driver === 'mysql') {
            $stmtLock = $this->pdo->prepare("SELECT GET_LOCK(?, 0)");
            $stmtLock->execute([$lockName]);
            $lockResult = $stmtLock->fetchColumn();
            if ((int) $lockResult !== 1) {
                throw new RuntimeException("Source '$sourceKey' is already running in another process.");
            }
            $acquiredAdvisoryLock = true;
        }

        $startedUtcDt = $this->nowUtcDt();
        $startedAt = $startedUtcDt->format('Y-m-d H:i:s');
        $wallStart = microtime(true);

        try {
            // Check DB running flag (guards SQLite/non-advisory environments & visible UI state)
            $stmtRunCheck = $this->pdo->prepare(
                "SELECT is_running, running_since FROM external_sources WHERE source_key = ? LIMIT 1"
            );
            $stmtRunCheck->execute([$sourceKey]);
            $runRow = $stmtRunCheck->fetch(PDO::FETCH_ASSOC);
            if ($runRow && (int) $runRow['is_running'] === 1 && !empty($runRow['running_since'])) {
                $runningAge = $startedUtcDt->getTimestamp() - strtotime((string) $runRow['running_since'] . ' UTC');
                if ($runningAge >= 0 && $runningAge < self::STALE_LOCK_SECONDS) {
                    throw new RuntimeException("Source '$sourceKey' is currently marked as running (started {$runRow['running_since']} UTC).");
                }
            }

            $this->pdo->prepare(
                "UPDATE external_sources SET is_running = 1, running_since = ?, updated_at = ? WHERE source_key = ?"
            )->execute([$startedAt, $startedAt, $sourceKey]);

            $engineOptions = [
                'dry_run' => $dryRun,
                'force' => $force,
                'create_missing_tags' => !empty($options['create_missing_tags']) || !empty($effectiveSettings['create_missing_tags']),
                'uploads_dir' => $options['uploads_dir'] ?? '/uploads',
                'graphics_dir' => $options['graphics_dir'] ?? null,
                'http_fetcher' => $options['http_fetcher'] ?? null,
                'clock' => $options['clock'] ?? $this->clock,
                'schedule_data' => $options['schedule_data'] ?? null,
            ];

            $summary = $this->engine->sync($source, $effectiveSettings, $engineOptions);

            $finishedDt = $this->nowUtcDt();
            $finishedAt = $finishedDt->format('Y-m-d H:i:s');
            $durationMs = max(0, (int) round((microtime(true) - $wallStart) * 1000));

            $storedSummary = $this->capSummaryForStorage($summary);
            $summaryJson = json_encode($storedSummary);

            $this->insertRunRecord(
                $sourceKey,
                $triggerType,
                $triggeredBy,
                $dryRun,
                'success',
                $startedAt,
                $finishedAt,
                $durationMs,
                $summaryJson !== false ? $summaryJson : null,
                null
            );

            if (!$dryRun) {
                $nextRunAt = $state['enabled']
                    ? $finishedDt->modify('+' . (int) $state['interval_minutes'] . ' minutes')->format('Y-m-d H:i:s')
                    : null;

                $this->pdo->prepare(
                    "UPDATE external_sources
                     SET last_run_at = ?, next_run_at = ?, last_status = 'success',
                         last_summary_json = ?, last_error = NULL, updated_at = ?
                     WHERE source_key = ?"
                )->execute([
                    $finishedAt,
                    $nextRunAt,
                    $summaryJson !== false ? $summaryJson : null,
                    $finishedAt,
                    $sourceKey,
                ]);
            }

            return [
                'source' => $sourceKey,
                'status' => 'success',
                'dry_run' => $dryRun,
                'duration_ms' => $durationMs,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'summary' => $summary,
                'state' => $this->getSourceState($sourceKey),
            ];
        } catch (Throwable $e) {
            $finishedDt = $this->nowUtcDt();
            $finishedAt = $finishedDt->format('Y-m-d H:i:s');
            $durationMs = max(0, (int) round((microtime(true) - $wallStart) * 1000));

            try {
                $this->insertRunRecord(
                    $sourceKey,
                    $triggerType,
                    $triggeredBy,
                    $dryRun,
                    'error',
                    $startedAt,
                    $finishedAt,
                    $durationMs,
                    null,
                    $e->getMessage()
                );

                if (!$dryRun) {
                    $nextRunAt = $state['enabled']
                        ? $finishedDt->modify('+' . (int) $state['interval_minutes'] . ' minutes')->format('Y-m-d H:i:s')
                        : null;

                    $this->pdo->prepare(
                        "UPDATE external_sources
                         SET last_run_at = ?, next_run_at = ?, last_status = 'error',
                             last_error = ?, updated_at = ?
                         WHERE source_key = ?"
                    )->execute([
                        $finishedAt,
                        $nextRunAt,
                        $e->getMessage(),
                        $finishedAt,
                        $sourceKey,
                    ]);
                }
            } catch (Throwable $inner) {
                // Preserve original exception even if logging run failure fails
            }

            throw $e;
        } finally {
            try {
                $this->pdo->prepare(
                    "UPDATE external_sources SET is_running = 0, running_since = NULL WHERE source_key = ?"
                )->execute([$sourceKey]);
            } catch (Throwable $ignore) {
            }

            if ($acquiredAdvisoryLock && $driver === 'mysql') {
                try {
                    $stmtUnlock = $this->pdo->prepare("SELECT RELEASE_LOCK(?)");
                    $stmtUnlock->execute([$lockName]);
                } catch (Throwable $ignore) {
                }
            }
        }
    }

    /**
     * Run all enabled sources whose next_run_at is NULL or <= nowUtc.
     * Errors on one source are caught and recorded without aborting remaining sources.
     *
     * @param array<string, mixed> $options
     * @return array<string, array<string, mixed>>
     */
    public function runDueSources(array $options = []): array
    {
        $this->syncRegistryWithDb();
        $nowUtc = $this->nowUtcString();
        $results = [];

        foreach ($this->listSourcesWithState() as $state) {
            $key = $state['id'];
            if (!$state['enabled']) {
                continue;
            }
            $nextRun = $state['next_run_at'];
            if ($nextRun !== null && $nextRun > $nowUtc) {
                continue;
            }

            try {
                $results[$key] = $this->runSource($key, array_merge($options, [
                    'trigger_type' => $options['trigger_type'] ?? 'scheduled',
                    'triggered_by' => $options['triggered_by'] ?? 'cron',
                ]));
            } catch (Throwable $e) {
                $results[$key] = [
                    'source' => $key,
                    'status' => 'error',
                    'dry_run' => !empty($options['dry_run']),
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Run all enabled sources regardless of next_run_at (e.g. "Run All Enabled" button or --all).
     *
     * @param array<string, mixed> $options
     * @return array<string, array<string, mixed>>
     */
    public function runAllEnabledSources(array $options = []): array
    {
        $this->syncRegistryWithDb();
        $results = [];

        foreach ($this->listSourcesWithState() as $state) {
            $key = $state['id'];
            if (!$state['enabled']) {
                continue;
            }
            try {
                $results[$key] = $this->runSource($key, $options);
            } catch (Throwable $e) {
                $results[$key] = [
                    'source' => $key,
                    'status' => 'error',
                    'dry_run' => !empty($options['dry_run']),
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Fetch recent run history entries for a source.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRunHistory(string $sourceKey, int $limit = 20): array
    {
        $this->requireSource($sourceKey);
        $limitInt = max(1, min(100, $limit));

        $stmt = $this->pdo->prepare(
            "SELECT id, source_key, trigger_type, triggered_by, dry_run, status,
                    started_at, finished_at, duration_ms, summary_json, error_message
             FROM external_source_runs
             WHERE source_key = ?
             ORDER BY id DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $sourceKey, PDO::PARAM_STR);
        $stmt->bindValue(2, $limitInt, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['dry_run'] = ((int) $row['dry_run']) === 1;
            $row['duration_ms'] = (int) $row['duration_ms'];
            $decoded = !empty($row['summary_json']) ? json_decode((string) $row['summary_json'], true) : null;
            $row['summary'] = is_array($decoded) ? $decoded : null;
            unset($row['summary_json']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Fetch upcoming (and currently airing) events managed by a given source.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUpcomingSyncedEvents(string $sourceKey, int $limit = 50): array
    {
        $this->requireSource($sourceKey);
        $limitInt = max(1, min(200, $limit));
        $nowUtc = $this->nowUtcString();

        $sql = "SELECT e.id AS event_id, e.event_name, e.start_time, e.end_time, e.priority, e.asset_id,
                       s.external_id, s.sport_key, s.last_synced_at,
                       a.display_name AS asset_display_name, a.filename_original AS asset_filename
                FROM external_event_sync s
                JOIN events e ON s.event_id = e.id
                LEFT JOIN assets a ON e.asset_id = a.id
                WHERE s.source = ?
                  AND e.end_time > ?
                ORDER BY e.start_time ASC
                LIMIT ?";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(1, $sourceKey, PDO::PARAM_STR);
        $stmt->bindValue(2, $nowUtc, PDO::PARAM_STR);
        $stmt->bindValue(3, $limitInt, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [];
        }

        $eventIds = array_map(static fn ($r): int => (int) $r['event_id'], $rows);
        $placeholders = implode(',', array_fill(0, count($eventIds), '?'));
        $tagStmt = $this->pdo->prepare(
            "SELECT et.event_id, t.tag_name
             FROM event_tags et
             JOIN tags t ON t.id = et.tag_id
             WHERE et.event_id IN ($placeholders)
             ORDER BY t.tag_name ASC"
        );
        $tagStmt->execute($eventIds);
        $tagsByEvent = [];
        foreach ($tagStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
            $tagsByEvent[(int) $tr['event_id']][] = (string) $tr['tag_name'];
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzEt = new DateTimeZone('America/New_York');

        foreach ($rows as &$row) {
            $evId = (int) $row['event_id'];
            $row['event_id'] = $evId;
            $row['priority'] = (int) $row['priority'];
            $row['asset_id'] = (int) $row['asset_id'];
            $row['tags'] = $tagsByEvent[$evId] ?? [];
            $row['asset_label'] = !empty($row['asset_display_name'])
                ? (string) $row['asset_display_name']
                : (string) ($row['asset_filename'] ?? ('Asset #' . $row['asset_id']));
            $row['start_local'] = (new DateTimeImmutable((string) $row['start_time'], $tzUtc))
                ->setTimezone($tzEt)
                ->format('Y-m-d g:i A T');
            $row['end_local'] = (new DateTimeImmutable((string) $row['end_time'], $tzUtc))
                ->setTimezone($tzEt)
                ->format('Y-m-d g:i A T');
        }
        unset($row);

        return $rows;
    }

    private function requireSource(string $sourceKey): ExternalSourceInterface
    {
        $source = $this->registry->get($sourceKey);
        if ($source === null) {
            throw new InvalidArgumentException("Unknown external source: '$sourceKey'");
        }
        return $source;
    }

    /**
     * @param array<string, mixed> $rawSettings
     * @return array<string, mixed>
     */
    private function normalizeSettingsForSource(ExternalSourceInterface $source, array $rawSettings): array
    {
        if ($source instanceof AbstractExternalSource) {
            return $source->validateAndNormalizeSettings($rawSettings);
        }
        return $rawSettings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function buildSourceState(ExternalSourceInterface $source, array $row, int $upcomingCount): array
    {
        $meta = $source->getMetadata();
        $schema = $source->getSettingsSchema();

        $decodedSettings = [];
        if (!empty($row['settings_json'])) {
            $parsed = json_decode((string) $row['settings_json'], true);
            if (is_array($parsed)) {
                $decodedSettings = $parsed;
            }
        }
        $normalizedSettings = $this->normalizeSettingsForSource($source, $decodedSettings);

        $enabled = array_key_exists('enabled', $row)
            ? (((int) $row['enabled']) === 1)
            : (bool) ($meta['default_enabled'] ?? true);

        $intervalMinutes = array_key_exists('interval_minutes', $row)
            ? $this->clampInterval((int) $row['interval_minutes'])
            : $this->clampInterval((int) ($meta['default_interval_minutes'] ?? 1440));

        $lastSummary = null;
        if (!empty($row['last_summary_json'])) {
            $parsedSummary = json_decode((string) $row['last_summary_json'], true);
            if (is_array($parsedSummary)) {
                $lastSummary = $parsedSummary;
            }
        }

        $isRunning = !empty($row['is_running']);
        if ($isRunning && !empty($row['running_since'])) {
            $age = $this->nowUtcDt()->getTimestamp() - strtotime((string) $row['running_since'] . ' UTC');
            if ($age >= self::STALE_LOCK_SECONDS) {
                $isRunning = false;
            }
        }

        return [
            'id' => (string) $meta['id'],
            'metadata' => $meta,
            'schema' => $schema,
            'defaults' => $source instanceof AbstractExternalSource ? $source->getDefaultSettings() : [],
            'enabled' => $enabled,
            'interval_minutes' => $intervalMinutes,
            'settings' => $normalizedSettings,
            'last_run_at' => $row['last_run_at'] ?? null,
            'next_run_at' => $row['next_run_at'] ?? null,
            'last_status' => $row['last_status'] ?? null,
            'last_summary' => $lastSummary,
            'last_error' => $row['last_error'] ?? null,
            'is_running' => $isRunning,
            'running_since' => $row['running_since'] ?? null,
            'upcoming_event_count' => $upcomingCount,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function fetchUpcomingCounts(string $nowUtc, ?string $onlySourceKey = null): array
    {
        try {
            if ($onlySourceKey !== null) {
                $stmt = $this->pdo->prepare(
                    "SELECT s.source, COUNT(*) AS cnt
                     FROM external_event_sync s
                     JOIN events e ON s.event_id = e.id
                     WHERE s.source = ? AND e.end_time > ?
                     GROUP BY s.source"
                );
                $stmt->execute([$onlySourceKey, $nowUtc]);
            } else {
                $stmt = $this->pdo->prepare(
                    "SELECT s.source, COUNT(*) AS cnt
                     FROM external_event_sync s
                     JOIN events e ON s.event_id = e.id
                     WHERE e.end_time > ?
                     GROUP BY s.source"
                );
                $stmt->execute([$nowUtc]);
            }

            $counts = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[(string) $row['source']] = (int) $row['cnt'];
            }
            return $counts;
        } catch (PDOException $e) {
            return [];
        }
    }

    private function clampInterval(int $minutes): int
    {
        return max(self::MIN_INTERVAL_MINUTES, min(self::MAX_INTERVAL_MINUTES, $minutes));
    }

    private function computeNextRunAt(bool $enabled, int $intervalMinutes, ?string $lastRunAt): ?string
    {
        if (!$enabled) {
            return null;
        }
        $tzUtc = new DateTimeZone('UTC');
        if ($lastRunAt === null) {
            return $this->nowUtcDt()->format('Y-m-d H:i:s');
        }
        $base = new DateTimeImmutable($lastRunAt, $tzUtc);
        return $base->modify("+{$intervalMinutes} minutes")->format('Y-m-d H:i:s');
    }

    private function nowUtcDt(): DateTimeImmutable
    {
        $dt = ($this->clock)();
        if ($dt instanceof DateTimeImmutable) {
            return $dt->setTimezone(new DateTimeZone('UTC'));
        }
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function nowUtcString(): string
    {
        return $this->nowUtcDt()->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private function capSummaryForStorage(array $summary): array
    {
        $copy = $summary;
        if (isset($copy['actions']) && is_array($copy['actions']) && count($copy['actions']) > self::MAX_STORED_ACTIONS) {
            $copy['actions_total'] = count($copy['actions']);
            $copy['actions_truncated'] = true;
            $copy['actions'] = array_slice($copy['actions'], 0, self::MAX_STORED_ACTIONS);
        }
        return $copy;
    }

    private function insertRunRecord(
        string $sourceKey,
        string $triggerType,
        ?string $triggeredBy,
        bool $dryRun,
        string $status,
        string $startedAt,
        string $finishedAt,
        int $durationMs,
        ?string $summaryJson,
        ?string $errorMessage
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO external_source_runs
             (source_key, trigger_type, triggered_by, dry_run, status, started_at, finished_at, duration_ms, summary_json, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $sourceKey,
            $triggerType,
            $triggeredBy,
            $dryRun ? 1 : 0,
            $status,
            $startedAt,
            $finishedAt,
            $durationMs,
            $summaryJson,
            $errorMessage,
        ]);

        // Prune older runs beyond MAX_HISTORY_PER_SOURCE
        $stmtPruneThreshold = $this->pdo->prepare(
            "SELECT id FROM external_source_runs WHERE source_key = ? ORDER BY id DESC LIMIT 1 OFFSET ?"
        );
        $stmtPruneThreshold->bindValue(1, $sourceKey, PDO::PARAM_STR);
        $stmtPruneThreshold->bindValue(2, self::MAX_HISTORY_PER_SOURCE, PDO::PARAM_INT);
        $stmtPruneThreshold->execute();
        $cutoffId = $stmtPruneThreshold->fetchColumn();
        if ($cutoffId !== false) {
            $stmtDel = $this->pdo->prepare(
                "DELETE FROM external_source_runs WHERE source_key = ? AND id <= ?"
            );
            $stmtDel->execute([$sourceKey, (int) $cutoffId]);
        }
    }
}
