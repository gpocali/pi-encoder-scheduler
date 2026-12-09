<?php
/**
 * Scan and repair existing assets, metadata, permissions, and 1920x1080 preview snapshots.
 *
 * Usage:
 *   php root/repair_assets.php [options]
 *
 * Options:
 *   --dry-run             Preview repairs without modifying DB or files
 *   --rebuild-cache       Regenerate all 1080p cached preview JPEGs even if present
 *   --uploads-dir=PATH    Override uploads directory (default: /uploads)
 *   --graphics-dir=PATH   Override bundled Hofstra graphics directory
 *   --strict              Exit non-zero if any missing or corrupt files cannot be repaired
 *   --quiet               Only print warnings/errors
 *   --help                Show this help message
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

function showRepairUsage(): void
{
    echo "WRHU Encoder Scheduler - Asset Scan & Preview Repair\n\n";
    echo "Usage:\n";
    echo "  php root/repair_assets.php [options]\n\n";
    echo "Options:\n";
    echo "  --dry-run             Preview repairs without modifying DB or files\n";
    echo "  --rebuild-cache       Regenerate all 1080p preview snapshots\n";
    echo "  --uploads-dir=PATH    Target uploads directory (default: /uploads)\n";
    echo "  --graphics-dir=PATH   Bundled Hofstra graphics directory\n";
    echo "  --strict              Exit with code 1 if unrecoverable missing/corrupt files remain\n";
    echo "  --quiet               Suppress informational output\n";
    echo "  --help                Show this help\n";
}

$options = getopt('', [
    'dry-run',
    'rebuild-cache',
    'uploads-dir:',
    'graphics-dir:',
    'strict',
    'quiet',
    'help',
]);

if (isset($options['help'])) {
    showRepairUsage();
    exit(0);
}

$dryRun = isset($options['dry-run']);
$rebuildCache = isset($options['rebuild-cache']);
$strict = isset($options['strict']);
$quiet = isset($options['quiet']);
$uploadsDir = $options['uploads-dir'] ?? '/uploads';
$graphicsDir = $options['graphics-dir'] ?? (__DIR__ . '/assets/hofstra_sports');

date_default_timezone_set('America/New_York');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/includes/AssetRepairer.php';

try {
    $repairer = new AssetRepairer($pdo, [
        'uploads_dir' => $uploadsDir,
        'hofstra_graphics_dir' => $graphicsDir,
        'dry_run' => $dryRun,
        'rebuild_cache' => $rebuildCache,
    ]);
    $summary = $repairer->repairAll();

    if (!$quiet) {
        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        echo sprintf(
            "%s[%s] Asset Repair complete: scanned=%d, ok=%d, repaired_files=%d, repaired_metadata=%d, repaired_permissions=%d, generated_previews=%d, missing=%d, corrupt=%d\n",
            $prefix,
            date('Y-m-d H:i:s T'),
            $summary['scanned'],
            $summary['ok'],
            $summary['repaired_files'],
            $summary['repaired_metadata'],
            $summary['repaired_permissions'],
            $summary['generated_previews'],
            $summary['missing_files'],
            $summary['corrupt_files']
        );

        foreach ($summary['actions'] as $action) {
            echo "  * $action\n";
        }
    }

    foreach ($summary['issues'] as $issue) {
        fwrite(STDERR, "[WARNING] $issue\n");
    }

    if ($strict && ($summary['missing_files'] > 0 || $summary['corrupt_files'] > 0)) {
        exit(1);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s T') . '] [ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}
