<?php
/**
 * Daily NY Islanders -> WRHU / SPEV Encoder Scheduler Sync Script
 *
 * Delegates to ExternalSourceManager ('nhl_nyi') so UI-configured options
 * are respected while preserving CLI flags and output formatting.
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
    echo "  --season=YYYYYYYY      Season ID (e.g. 20262027) or 'now' (default: configured)\n";
    echo "  --pregame=N            Minutes before scheduled puck drop to start event\n";
    echo "  --duration=N           Event duration in minutes\n";
    echo "  --priority=N           Priority level: 0=Normal, 1=Low, 2=Medium, 3=High\n";
    echo "  --asset-name=NAME      Graphic asset filename\n";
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
require_once __DIR__ . '/includes/external_sources/ExternalSourceManager.php';

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$createMissingTags = isset($options['create-missing-tags']);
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
if (isset($options['asset-name'])) {
    $settingsOverride['asset_name'] = trim((string) $options['asset-name']);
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
    'trigger_type' => 'cli',
    'triggered_by' => 'sync_islanders.php',
    'settings_override' => $settingsOverride,
];

try {
    $manager = new ExternalSourceManager($pdo);
    $manager->ensureSchema();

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
        /** @var IslandersSource $source */
        $source = $manager->getRegistry()->get('nhl_nyi');
        $runOptions['schedule_data'] = $source->parseSchedulePayload($decoded);
    }

    $result = $manager->runSource('nhl_nyi', $runOptions);
    $summary = $result['summary'];

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] NY Islanders Sync complete: feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, merged=%d, deleted=%d, unchanged=%d, skipped_past=%d, asset_id=%d\n",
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
