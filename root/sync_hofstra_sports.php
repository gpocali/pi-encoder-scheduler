<?php
/**
 * Daily Hofstra Sports -> WRHU / HAWC Encoder Scheduler Sync Script
 *
 * Delegates to ExternalSourceManager ('gohofstra') so UI-configured options
 * are respected while preserving CLI flags and output formatting.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

function showUsage(): void
{
    echo "Hofstra Sports Broadcast Sync (WRHU 88.7 FM & HAWC)\n\n";
    echo "Usage:\n";
    echo "  php root/sync_hofstra_sports.php [options]\n\n";
    echo "Options:\n";
    echo "  --dry-run              Preview creates/updates/deletes without DB or file changes\n";
    echo "  --months=N             Calendar months to fetch starting this month (default: configured)\n";
    echo "  --pregame=N            Minutes to start event before scheduled game time\n";
    echo "  --force                Force update of all matched future events\n";
    echo "  --create-missing-tags  Create WRHU and HAWC tags automatically if absent\n";
    echo "  --import-graphics-only Import all 20 sport graphics without syncing schedule\n";
    echo "  --uploads-dir=PATH     Target uploads directory (default: /uploads)\n";
    echo "  --graphics-dir=PATH    Source sport PNGs directory (default: root/assets/hofstra_sports)\n";
    echo "  --fixture=PATH         Use local calendar JSON file instead of live HTTP\n";
    echo "  --quiet                Suppress non-error output\n";
    echo "  --help                 Show this help\n";
}

$options = getopt('', [
    'dry-run',
    'months:',
    'pregame:',
    'force',
    'create-missing-tags',
    'import-graphics-only',
    'uploads-dir:',
    'graphics-dir:',
    'fixture:',
    'quiet',
    'help',
]);

if (isset($options['help'])) {
    showUsage();
    exit(0);
}

$quiet = isset($options['quiet']);
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);
$createMissingTags = isset($options['create-missing-tags']);
$importGraphicsOnly = isset($options['import-graphics-only']);
$uploadsDir = $options['uploads-dir'] ?? '/uploads';
$graphicsDir = $options['graphics-dir'] ?? (__DIR__ . '/assets/hofstra_sports');
$fixturePath = $options['fixture'] ?? null;

$config = require __DIR__ . '/includes/hofstra_sports_config.php';
date_default_timezone_set($config['timezone'] ?? 'America/New_York');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/includes/HofstraSportsSync.php';
require_once __DIR__ . '/includes/external_sources/ExternalSourceManager.php';

$settingsOverride = [];
if (isset($options['months'])) {
    $settingsOverride['months_ahead'] = max(1, (int) $options['months']);
}
if (isset($options['pregame'])) {
    $settingsOverride['pregame_minutes'] = max(0, (int) $options['pregame']);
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
    'triggered_by' => 'sync_hofstra_sports.php',
    'settings_override' => $settingsOverride,
];

if ($fixturePath !== null) {
    if (!is_file($fixturePath)) {
        fwrite(STDERR, "[ERROR] Fixture file not found: $fixturePath\n");
        exit(1);
    }
    $rawFixture = file_get_contents($fixturePath);
    $decoded = json_decode((string) $rawFixture, true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "[ERROR] Invalid JSON in fixture file: $fixturePath\n");
        exit(1);
    }

    $tzLocal = new DateTimeZone($config['timezone'] ?? 'America/New_York');
    $tzUtc = new DateTimeZone('UTC');
    $eventsById = [];
    $minDayUtc = null;
    $maxDayEndUtc = null;

    foreach ($decoded as $dayEntry) {
        if (!is_array($dayEntry) || empty($dayEntry['date'])) {
            continue;
        }
        $dayStartLocal = new DateTimeImmutable((string) $dayEntry['date'], $tzLocal);
        $dStartUtc = $dayStartLocal->setTime(0, 0, 0)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
        $dEndUtc = $dayStartLocal->setTime(0, 0, 0)->modify('+1 day')->setTimezone($tzUtc)->format('Y-m-d H:i:s');
        if ($minDayUtc === null || $dStartUtc < $minDayUtc) {
            $minDayUtc = $dStartUtc;
        }
        if ($maxDayEndUtc === null || $dEndUtc > $maxDayEndUtc) {
            $maxDayEndUtc = $dEndUtc;
        }
        if (!empty($dayEntry['events']) && is_array($dayEntry['events'])) {
            foreach ($dayEntry['events'] as $ev) {
                if (is_array($ev) && isset($ev['id'])) {
                    $eventsById[(string) $ev['id']] = $ev;
                }
            }
        }
    }

    $runOptions['schedule_data'] = [
        'days' => $decoded,
        'events_by_id' => $eventsById,
        'window_start_utc' => $minDayUtc ?? gmdate('Y-m-d H:i:s'),
        'window_end_utc' => $maxDayEndUtc ?? gmdate('Y-m-d H:i:s', strtotime('+90 days')),
    ];
}

try {
    if ($importGraphicsOnly) {
        $syncer = new HofstraSportsSync($pdo, $config);
        $res = $syncer->importAllGraphics([
            'dry_run' => $dryRun,
            'create_missing_tags' => $createMissingTags,
            'uploads_dir' => $uploadsDir,
            'graphics_dir' => $graphicsDir,
        ]);
        if (!$quiet) {
            $prefix = $dryRun ? '[DRY-RUN] ' : '';
            echo sprintf(
                "%s[%s] Hofstra Sport Graphics check complete: total=%d, assets_imported=%d\n",
                $prefix,
                date('Y-m-d H:i:s T'),
                $res['total_sports'],
                $res['assets_imported']
            );
        }
        exit(0);
    }

    $manager = new ExternalSourceManager($pdo);
    $manager->ensureSchema();
    $result = $manager->runSource('gohofstra', $runOptions);
    $summary = $result['summary'];

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] Hofstra Sports Sync complete: feed=%d, matched=%d, created=%d, updated=%d, adopted=%d, deleted=%d, unchanged=%d, skipped_past=%d, assets_imported=%d\n",
            $prefix,
            date('Y-m-d H:i:s T'),
            $summary['total_feed_items'],
            $summary['matched_events'],
            $summary['created'],
            $summary['updated'],
            $summary['adopted'],
            $summary['deleted'],
            $summary['unchanged'],
            $summary['skipped_past'],
            $summary['assets_imported']
        );

        foreach ($summary['actions'] as $act) {
            if ($act['action'] === 'deleted') {
                echo sprintf(
                    "  - DELETED [%s] %s (%s)\n",
                    $act['external_id'],
                    $act['event_name'],
                    $act['reason']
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
