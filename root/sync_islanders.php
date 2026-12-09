<?php
/**
 * Daily NY Islanders -> WRHU / SPEV Encoder Scheduler Sync Script
 *
 * Usage:
 *   php root/sync_islanders.php [options]
 *
 * Options:
 *   --dry-run              Fetch and diff schedule without modifying DB
 *   --season=YYYYYYYY      NHL season ID or 'now' (default: now)
 *   --pregame=N            Minutes to start event before puck drop (default: 15)
 *   --duration=N           Event duration in minutes (default: 210 = 3.5 hours)
 *   --priority=N           Event priority: 0=Normal, 1=Low, 2=Medium, 3=High (default: 3)
 *   --asset-name=NAME      Graphic filename/display name (default: Islanders-Powered-By-WRHU.jpg)
 *   --asset-id=ID          Explicit asset ID override in assets table
 *   --force                Re-update tracked events even if source hash is unchanged
 *   --create-missing-tags  Auto-create WRHU / SPEV rows in tags if missing
 *   --fixture=PATH         Load nhle.com club-schedule-season JSON file instead of HTTP
 *   --quiet                Only print warnings/errors
 *   --help                 Show this help message
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

function showUsage(): void
{
    echo "NY Islanders Broadcast Sync (WRHU & SPEV)\n\n";
    echo "Usage:\n";
    echo "  php root/sync_islanders.php [options]\n\n";
    echo "Options:\n";
    echo "  --dry-run              Preview creates/updates/adoptions/deletes without DB changes\n";
    echo "  --season=YYYYYYYY      Season ID (e.g. 20262027) or 'now' (default: now)\n";
    echo "  --pregame=N            Minutes before scheduled puck drop to start event (default: 15)\n";
    echo "  --duration=N           Event duration in minutes (default: 210)\n";
    echo "  --priority=N           Priority level: 0=Normal, 1=Low, 2=Medium, 3=High (default: 3)\n";
    echo "  --asset-name=NAME      Graphic asset filename (default: Islanders-Powered-By-WRHU.jpg)\n";
    echo "  --asset-id=ID          Explicit assets.id override\n";
    echo "  --force                Force update of all matched future events\n";
    echo "  --create-missing-tags  Create WRHU and SPEV tags automatically if absent\n";
    echo "  --fixture=PATH         Use local club-schedule-season JSON file instead of live HTTP\n";
    echo "  --quiet                Suppress non-error output\n";
    echo "  --help                 Show this help\n";
}

$options = getopt('', [
    'dry-run',
    'season:',
    'pregame:',
    'duration:',
    'priority:',
    'asset-name:',
    'asset-id:',
    'force',
    'create-missing-tags',
    'fixture:',
    'quiet',
    'help',
]);

if (isset($options['help'])) {
    showUsage();
    exit(0);
}

$config = require __DIR__ . '/includes/islanders_config.php';
date_default_timezone_set($config['timezone'] ?? 'America/New_York');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/includes/IslandersSync.php';

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$createMissingTags = isset($options['create-missing-tags']);
$season = isset($options['season']) ? trim((string) $options['season']) : 'now';
$pregame = isset($options['pregame']) ? max(0, (int) $options['pregame']) : (int) ($config['pregame_minutes'] ?? 15);
$duration = isset($options['duration']) ? max(1, (int) $options['duration']) : (int) ($config['duration_minutes'] ?? 210);
$priority = isset($options['priority']) ? (int) $options['priority'] : (int) ($config['priority'] ?? 3);
$assetName = isset($options['asset-name']) ? trim((string) $options['asset-name']) : (string) ($config['asset_filename'] ?? 'Islanders-Powered-By-WRHU.jpg');
$assetId = isset($options['asset-id']) ? (int) $options['asset-id'] : null;
$fixturePath = $options['fixture'] ?? null;

$syncOptions = [
    'season' => $season,
    'dry_run' => $dryRun,
    'force' => $force,
    'create_missing_tags' => $createMissingTags,
    'pregame_minutes' => $pregame,
    'duration_minutes' => $duration,
    'priority' => $priority,
    'asset_name' => $assetName,
    'asset_id' => $assetId,
];

try {
    $syncer = new IslandersSync($pdo, $config);

    if ($fixturePath !== null) {
        if (!is_file($fixturePath)) {
            fwrite(STDERR, "[ERROR] Fixture file not found: $fixturePath\n");
            exit(1);
        }
        $rawFixture = file_get_contents($fixturePath);
        $decoded = json_decode((string) $rawFixture, true);
        if (!is_array($decoded) || !isset($decoded['games']) || !is_array($decoded['games'])) {
            fwrite(STDERR, "[ERROR] Invalid NHL schedule JSON in fixture file: $fixturePath\n");
            exit(1);
        }
        $syncOptions['schedule_data'] = $syncer->parseSchedulePayload($decoded);
    }

    $summary = $syncer->sync($syncOptions);

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] NY Islanders Sync complete: feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, merged=%d, deleted=%d, unchanged=%d, skipped_past=%d, asset_id=%d\n",
            $prefix,
            date('Y-m-d H:i:s T'),
            $summary['total_feed_games'],
            $summary['matched_games'],
            $summary['created'],
            $summary['updated'],
            $summary['adopted'],
            $summary['merged_duplicates'],
            $summary['deleted'],
            $summary['unchanged'],
            $summary['skipped_past'],
            $summary['asset_id']
        );

        foreach ($summary['actions'] as $act) {
            if ($act['action'] === 'deleted') {
                echo sprintf(
                    "  - DELETED [%s] %s (%s)\n",
                    $act['external_id'],
                    $act['event_name'],
                    $act['reason']
                );
            } elseif ($act['action'] === 'adopted') {
                $prev = $act['previous_name'] ?? '';
                $mergedNote = !empty($act['merged_duplicates']) ? " | merged_duplicates={$act['merged_duplicates']}" : '';
                echo sprintf(
                    "  - ADOPTED [%s] %s (was: %s) | tags=%s | %s -> %s ET%s\n",
                    $act['external_id'],
                    $act['event_name'],
                    $prev,
                    implode(',', $act['tags']),
                    $act['start_local'],
                    $act['end_local'],
                    $mergedNote
                );
            } else {
                echo sprintf(
                    "  - %s [%s] %s | tags=%s | %s -> %s ET\n",
                    strtoupper($act['action']),
                    $act['external_id'],
                    $act['event_name'],
                    implode(',', $act['tags']),
                    $act['start_local'],
                    $act['end_local']
                );
            }
        }
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s T') . '] [ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}
