<?php
/**
 * Unified External Data Sources CLI / Cron Dispatcher.
 *
 * Usage:
 *   php root/run_external_sources.php --scheduled
 *   php root/run_external_sources.php --source=gohofstra [--dry-run] [--force]
 *   php root/run_external_sources.php --all [--dry-run] [--force]
 *   php root/run_external_sources.php --list
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

function showUsage(): void
{
    echo "External Data Sources Dispatcher (pi-encoder-scheduler)\n\n";
    echo "Usage:\n";
    echo "  php root/run_external_sources.php [options]\n\n";
    echo "Modes (pick one):\n";
    echo "  --scheduled           Run all enabled sources whose next_run_at is due\n";
    echo "  --source=KEY          Run a specific external source by key (e.g. gohofstra)\n";
    echo "  --all                 Run all enabled sources regardless of schedule\n";
    echo "  --list                List discovered sources, enabled state, and intervals\n\n";
    echo "Options:\n";
    echo "  --dry-run             Preview changes without modifying events, assets, or schedule\n";
    echo "  --force               Force update of all matched future events\n";
    echo "  --uploads-dir=PATH    Override uploads directory (default: /uploads)\n";
    echo "  --quiet               Suppress non-error output\n";
    echo "  --help                Show this help\n";
}

$options = getopt('', [
    'scheduled',
    'source:',
    'all',
    'list',
    'dry-run',
    'force',
    'uploads-dir:',
    'quiet',
    'help',
]);

if (isset($options['help'])) {
    showUsage();
    exit(0);
}

$modeScheduled = isset($options['scheduled']);
$modeSource = isset($options['source']) ? trim((string) $options['source']) : null;
$modeAll = isset($options['all']);
$modeList = isset($options['list']);

if (!$modeScheduled && $modeSource === null && !$modeAll && !$modeList) {
    $modeScheduled = true;
}

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$uploadsDir = $options['uploads-dir'] ?? '/uploads';

date_default_timezone_set('America/New_York');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/includes/external_sources/ExternalSourceManager.php';

$lockHandle = null;
if ($modeScheduled && !$dryRun) {
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pi-encoder-scheduler-ext-sources.lock';
    $lockHandle = @fopen($lockFile, 'c+');
    if ($lockHandle !== false && !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        if (!$quiet) {
            echo '[' . date('Y-m-d H:i:s T') . "] Another scheduled external sources run is already active; exiting.\n";
        }
        fclose($lockHandle);
        exit(0);
    }
}

try {
    $manager = new ExternalSourceManager($pdo);
    $manager->ensureSchema();

    if ($modeList) {
        $states = $manager->listSourcesWithState();
        foreach ($states as $st) {
            $meta = $st['metadata'];
            echo sprintf(
                "%-16s | %-32s | enabled=%s | interval=%dm | last_status=%s | next_run_utc=%s\n",
                $st['id'],
                $meta['name'],
                $st['enabled'] ? 'yes' : 'no',
                $st['interval_minutes'],
                $st['last_status'] ?? 'never',
                $st['next_run_at'] ?? ($st['enabled'] ? 'due_now' : 'disabled')
            );
        }
        exit(0);
    }

    $runOpts = [
        'dry_run' => $dryRun,
        'force' => $force,
        'uploads_dir' => $uploadsDir,
        'trigger_type' => $modeScheduled ? 'scheduled' : 'cli',
        'triggered_by' => $modeScheduled ? 'cron' : 'run_external_sources.php',
    ];

    $results = [];
    if ($modeSource !== null) {
        try {
            $results[$modeSource] = $manager->runSource($modeSource, $runOpts);
        } catch (Throwable $e) {
            $results[$modeSource] = [
                'source' => $modeSource,
                'status' => 'error',
                'error' => $e->getMessage(),
            ];
        }
    } elseif ($modeAll) {
        $results = $manager->runAllEnabledSources($runOpts);
    } else {
        $results = $manager->runDueSources($runOpts);
    }

    $hasErrors = false;
    $prefix = $dryRun ? '[DRY-RUN] ' : '';

    if (empty($results) && !$quiet) {
        echo sprintf("%s[%s] No external sources due to run.\n", $prefix, date('Y-m-d H:i:s T'));
    }

    foreach ($results as $key => $res) {
        if (($res['status'] ?? '') === 'error') {
            $hasErrors = true;
            fwrite(
                STDERR,
                sprintf(
                    "%s[%s] [ERROR] External source '%s' failed: %s\n",
                    $prefix,
                    date('Y-m-d H:i:s T'),
                    $key,
                    $res['error'] ?? 'Unknown error'
                )
            );
            continue;
        }

        if (!$quiet) {
            $s = $res['summary'];
            echo sprintf(
                "%s[%s] [%s] Sync complete (%dms): feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, merged=%d, deleted=%d, unchanged=%d, skipped_past=%d, assets_imported=%d\n",
                $prefix,
                date('Y-m-d H:i:s T'),
                $key,
                (int) ($res['duration_ms'] ?? 0),
                $s['total_feed_items'],
                $s['matched_events'],
                $s['created'],
                $s['updated'],
                $s['adopted'],
                $s['merged_duplicates'],
                $s['deleted'],
                $s['unchanged'],
                $s['skipped_past'],
                $s['assets_imported']
            );
        }
    }

    exit($hasErrors ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s T') . '] [ERROR] ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($lockHandle !== null && $lockHandle !== false) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}
