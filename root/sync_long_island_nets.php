<?php
/**
 * Daily Long Island Nets -> WRHU / HAWC Encoder Scheduler Sync Script
 *
 * Delegates to ExternalSourceManager ('gleague_lin') so UI-configured options
 * are respected while preserving CLI flags and output formatting.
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
    echo "  --season=YYYY-YY       Season string (e.g. 2026-27) or 'auto' (default: configured)\n";
    echo "  --pregame=N            Minutes before scheduled tipoff to start event\n";
    echo "  --duration=N           Event duration in minutes\n";
    echo "  --priority=N           Priority level: 0=Normal, 1=Low, 2=Medium, 3=High\n";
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
require_once __DIR__ . '/includes/external_sources/ExternalSourceManager.php';

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$createMissingTags = isset($options['create-missing-tags']);
$importGraphicOnly = isset($options['import-graphic-only']);
$uploadsDir = $options['uploads-dir'] ?? '/uploads';
$graphicsDir = $options['graphics-dir'] ?? (__DIR__ . '/assets/long_island_nets');
$fixturePath = $options['fixture'] ?? null;

$settingsOverride = [];
if (isset($options['season'])) {
    $settingsOverride['season'] = trim((string) $options['season']);
}
if (isset($options['pregame'])) {
    $settingsOverride['pregame_minutes'] = max(0, (int) $options['pregame']);
}
if (isset($options['duration'])) {
    $settingsOverride['duration_minutes'] = max(1, (int) $options['duration']);
}
if (isset($options['priority'])) {
    $settingsOverride['priority'] = (int) $options['priority'];
}
if (isset($options['all-home-venues'])) {
    $settingsOverride['nassau_coliseum_only'] = false;
}
if (isset($options['asset-id'])) {
    $settingsOverride['asset_id'] = (int) $options['asset-id'];
}
if ($createMissingTags) {
    $settingsOverride['create_missing_tags'] = true;
}

$runOptions = [
    'dry_run' => $dryRun,
    'force' => $force,
    'create_missing_tags' => $createMissingTags,
    'uploads_dir' => $uploadsDir,
    'graphics_dir' => $graphicsDir,
    'trigger_type' => 'cli',
    'triggered_by' => 'sync_long_island_nets.php',
    'settings_override' => $settingsOverride,
];

try {
    if ($importGraphicOnly) {
        $syncer = new LongIslandNetsSync($pdo, $config);
        $res = $syncer->importGraphicOnly([
            'dry_run' => $dryRun,
            'create_missing_tags' => $createMissingTags,
            'uploads_dir' => $uploadsDir,
            'graphics_dir' => $graphicsDir,
            'asset_id' => isset($options['asset-id']) ? (int) $options['asset-id'] : null,
        ]);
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

    $manager = new ExternalSourceManager($pdo);
    $manager->ensureSchema();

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
        /** @var LongIslandNetsSource $source */
        $source = $manager->getRegistry()->get('gleague_lin');
        $runOptions['schedule_data'] = $source->parseSchedulePayload($decoded);
    }

    $result = $manager->runSource('gleague_lin', $runOptions);
    $summary = $result['summary'];

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] Long Island Nets Sync complete: feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, merged=%d, deleted=%d, unchanged=%d, skipped_past=%d, asset_id=%d, asset_imported=%s\n",
            $prefix,
            date('Y-m-d H:i:s T'),
            $summary['total_feed_items'],
            $summary['matched_events'],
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
