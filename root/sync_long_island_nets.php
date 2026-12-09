<?php
/**
 * Daily Long Island Nets -> WRHU / HAWC Encoder Scheduler Sync Script
 *
 * Usage:
 *   php root/sync_long_island_nets.php [options]
 *
 * Options:
 *   --dry-run              Fetch and diff schedule without modifying DB or /uploads
 *   --season=YYYY-YY       G League season (e.g. 2026-27) or 'auto' (default: auto)
 *   --pregame=N            Minutes to start event before tipoff (default: 15)
 *   --duration=N           Event duration in minutes (default: 150 = 2.5 hours)
 *   --priority=N           Event priority: 0=Normal, 1=Low, 2=Medium, 3=High (default: 1)
 *   --all-home-venues      Include non-Nassau Coliseum home games (e.g. Place Bell)
 *   --asset-id=ID          Explicit asset ID override in assets table
 *   --uploads-dir=PATH     Override uploads directory (default: /uploads)
 *   --graphics-dir=PATH    Override Long Island Nets graphics directory
 *   --import-graphic-only  Import the 1920x1080 graphic into assets and exit
 *   --force                Re-update tracked events even if source hash is unchanged
 *   --create-missing-tags  Auto-create WRHU / HAWC rows in tags if missing
 *   --fixture=PATH         Load stats.gleague.nba.com scheduleleaguev2 JSON file instead of HTTP
 *   --quiet                Only print warnings/errors
 *   --help                 Show this help message
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

function showUsage(): void
{
    echo "Long Island Nets Home Broadcast Sync (WRHU & HAWC)\n\n";
    echo "Usage:\n";
    echo "  php root/sync_long_island_nets.php [options]\n\n";
    echo "Options:\n";
    echo "  --dry-run              Preview creates/updates/adoptions/deletes without DB or file changes\n";
    echo "  --season=YYYY-YY       Season string (e.g. 2026-27) or 'auto' (default: auto)\n";
    echo "  --pregame=N            Minutes before scheduled tipoff to start event (default: 15)\n";
    echo "  --duration=N           Event duration in minutes (default: 150)\n";
    echo "  --priority=N           Priority level: 0=Normal, 1=Low, 2=Medium, 3=High (default: 1)\n";
    echo "  --all-home-venues      Sync all designated LIN home games (not just Nassau Coliseum)\n";
    echo "  --asset-id=ID          Explicit assets.id override\n";
    echo "  --uploads-dir=PATH     Target uploads directory (default: /uploads)\n";
    echo "  --graphics-dir=PATH    Source graphic directory (default: root/assets/long_island_nets)\n";
    echo "  --import-graphic-only  Import bundled Long Island Nets graphic without syncing schedule\n";
    echo "  --force                Force update of all matched future events\n";
    echo "  --create-missing-tags  Create WRHU and HAWC tags automatically if absent\n";
    echo "  --fixture=PATH         Use local scheduleleaguev2 JSON file instead of live HTTP\n";
    echo "  --quiet                Suppress non-error output\n";
    echo "  --help                 Show this help\n";
}

$options = getopt('', [
    'dry-run',
    'season:',
    'pregame:',
    'duration:',
    'priority:',
    'all-home-venues',
    'asset-id:',
    'uploads-dir:',
    'graphics-dir:',
    'import-graphic-only',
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

$config = require __DIR__ . '/includes/long_island_nets_config.php';
date_default_timezone_set($config['timezone'] ?? 'America/New_York');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/includes/LongIslandNetsSync.php';

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$createMissingTags = isset($options['create-missing-tags']);
$importGraphicOnly = isset($options['import-graphic-only']);
$season = isset($options['season']) ? trim((string) $options['season']) : 'auto';
$pregame = isset($options['pregame']) ? max(0, (int) $options['pregame']) : (int) ($config['pregame_minutes'] ?? 15);
$duration = isset($options['duration']) ? max(1, (int) $options['duration']) : (int) ($config['duration_minutes'] ?? 150);
$priority = isset($options['priority']) ? (int) $options['priority'] : (int) ($config['priority'] ?? 1);
$nassauColiseumOnly = isset($options['all-home-venues']) ? false : (bool) ($config['nassau_coliseum_only'] ?? true);
$assetId = isset($options['asset-id']) ? (int) $options['asset-id'] : null;
$uploadsDir = $options['uploads-dir'] ?? '/uploads';
$graphicsDir = $options['graphics-dir'] ?? (__DIR__ . '/assets/long_island_nets');
$fixturePath = $options['fixture'] ?? null;

$syncOptions = [
    'season' => $season,
    'dry_run' => $dryRun,
    'force' => $force,
    'create_missing_tags' => $createMissingTags,
    'pregame_minutes' => $pregame,
    'duration_minutes' => $duration,
    'priority' => $priority,
    'nassau_coliseum_only' => $nassauColiseumOnly,
    'asset_id' => $assetId,
    'uploads_dir' => $uploadsDir,
    'graphics_dir' => $graphicsDir,
];

try {
    $syncer = new LongIslandNetsSync($pdo, $config);

    if ($importGraphicOnly) {
        $res = $syncer->importGraphicOnly($syncOptions);
        if (!$quiet) {
            $prefix = $dryRun ? '[DRY-RUN] ' : '';
            echo sprintf(
                "%s[%s] Long Island Nets graphic check complete: asset_id=%d, imported=%s\n",
                $prefix,
                date('Y-m-d H:i:s T'),
                $res['asset_id'],
                $res['imported'] ? 'yes' : 'no'
            );
        }
        exit(0);
    }

    if ($fixturePath !== null) {
        if (!is_file($fixturePath)) {
            fwrite(STDERR, "[ERROR] Fixture file not found: $fixturePath\n");
            exit(1);
        }
        $rawFixture = file_get_contents($fixturePath);
        $decoded = json_decode((string) $rawFixture, true);
        if (!is_array($decoded) || !isset($decoded['leagueSchedule']['gameDates']) || !is_array($decoded['leagueSchedule']['gameDates'])) {
            fwrite(STDERR, "[ERROR] Invalid G League schedule JSON in fixture file: $fixturePath\n");
            exit(1);
        }
        $syncOptions['schedule_data'] = $syncer->parseSchedulePayload($decoded);
    }

    $summary = $syncer->sync($syncOptions);

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] Long Island Nets Sync complete: feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, merged=%d, deleted=%d, unchanged=%d, skipped_past=%d, asset_id=%d, asset_imported=%s\n",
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
            $summary['asset_id'],
            $summary['asset_imported'] ? 'yes' : 'no'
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
