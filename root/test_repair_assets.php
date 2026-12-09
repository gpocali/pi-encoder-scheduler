<?php
/**
 * Unit and integration tests for AssetRepairer.
 * Run with: php root/test_repair_assets.php
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/AssetRepairer.php';

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(
            STDERR,
            "FAIL: $message\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n"
        );
        exit(1);
    }
}

function createRepairTestPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE assets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename_disk TEXT NOT NULL,
        filename_original TEXT NOT NULL,
        display_name TEXT NULL,
        mime_type TEXT NOT NULL,
        md5_hash TEXT NOT NULL,
        uploaded_by INTEGER NULL,
        size_bytes INTEGER NULL
    )");
    return $pdo;
}

function makeTempDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'asset_repair_test_' . uniqid();
    mkdir($dir, 0777, true);
    return $dir;
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$graphicsDir = __DIR__ . '/assets/hofstra_sports';
$linGraphicsDir = __DIR__ . '/assets/long_island_nets';
$uploadsDir = makeTempDir();
$cacheDir = $uploadsDir . DIRECTORY_SEPARATOR . 'cache';
mkdir($cacheDir, 0777, true);

try {
    $pdo = createRepairTestPdo();

    // 1. Corrupted Hofstra graphic on disk + stale cached preview + stale MD5/size
    $corruptDisk = 'asset_corrupt_wbb.png';
    file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $corruptDisk, "bad-png-data");
    file_put_contents($cacheDir . DIRECTORY_SEPARATOR . 'oldbadmd5_1080p.jpg', "stale-jpg");
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('$corruptDisk', 'hofstra_womens_basketball.png', 'Hofstra Women\'s Basketball', 'image/png', 'oldbadmd5', NULL, 12)");
    $wbbId = (int) $pdo->lastInsertId();

    // 2. Missing Hofstra graphic on disk (system-imported) -> auto-restore from bundled PNG
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('asset_missing_baseball.png', 'hofstra_baseball.png', '', 'application/octet-stream', '', NULL, NULL)");
    $baseballId = (int) $pdo->lastInsertId();

    // 2b. Missing Long Island Nets graphic on disk (system-imported) -> auto-restore from bundled PNG
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('asset_missing_lin.png', 'long_island_nets_wrhu.png', 'Long Island Nets - Powered by WRHU', 'image/png', '', NULL, NULL)");
    $linAssetId = (int) $pdo->lastInsertId();

    // 3. Valid custom PNG with wrong mime_type, empty display_name, wrong size_bytes
    $customDisk = 'asset_custom_logo.png';
    copy($graphicsDir . DIRECTORY_SEPARATOR . 'hofstra_wrestling.png', $uploadsDir . DIRECTORY_SEPARATOR . $customDisk);
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('$customDisk', 'custom_wrestling.png', '', 'application/octet-stream', 'wronghash', 1, 1)");
    $customId = (int) $pdo->lastInsertId();

    // 4. Missing non-Hofstra asset (unrecoverable -> reported without deleting DB row)
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('missing_custom.jpg', 'missing_custom.jpg', 'Missing Custom', 'image/jpeg', 'abc', 1, 123)");

    // 5. Corrupt non-Hofstra image on disk (unrecoverable -> reported without overwriting metadata)
    file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . 'broken_custom.png', 'not-a-valid-png');
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('broken_custom.png', 'broken_custom.png', 'Broken Custom', 'image/png', 'def', 1, 15)");

    // Leftover temp file in cache should be cleaned up on real run
    file_put_contents($cacheDir . DIRECTORY_SEPARATOR . '1234_1080p.jpg.tmp.999', 'partial');

    // A. Dry-run must NOT alter DB or disk
    $dryRepairer = new AssetRepairer($pdo, [
        'uploads_dir' => $uploadsDir,
        'cache_dir' => $cacheDir,
        'hofstra_graphics_dir' => $graphicsDir,
        'long_island_nets_graphics_dir' => $linGraphicsDir,
        'dry_run' => true,
    ]);
    $dryRes = $dryRepairer->repairAll();
    assertSame(6, $dryRes['scanned'], 'Dry-run scans all 6 assets');
    assertSame(3, $dryRes['repaired_files'], 'Dry-run detects 3 repairable bundled files');
    assertSame(1, $dryRes['missing_files'], 'Dry-run detects 1 unrecoverable missing file');
    assertSame(1, $dryRes['corrupt_files'], 'Dry-run detects 1 unrecoverable corrupt file');
    assertSame('oldbadmd5', $pdo->query("SELECT md5_hash FROM assets WHERE id = $wbbId")->fetchColumn(), 'Dry-run leaves DB untouched');
    assertTrue(is_file($cacheDir . DIRECTORY_SEPARATOR . 'oldbadmd5_1080p.jpg'), 'Dry-run leaves cache untouched');
    echo "[PASS] Dry-run detects issues without mutating DB or disk.\n";

    // B. Real repair run
    $repairer = new AssetRepairer($pdo, [
        'uploads_dir' => $uploadsDir,
        'cache_dir' => $cacheDir,
        'hofstra_graphics_dir' => $graphicsDir,
        'long_island_nets_graphics_dir' => $linGraphicsDir,
    ]);
    $res = $repairer->repairAll();

    assertSame(6, $res['scanned'], 'Real run scans all 6 assets');
    assertSame(3, $res['repaired_files'], 'Real run repairs/restores all 3 bundled files');
    assertSame(4, $res['repaired_metadata'], 'Real run updates metadata for all 4 valid/restored assets');
    assertSame(1, $res['missing_files'], 'Real run reports 1 missing custom file');
    assertSame(1, $res['corrupt_files'], 'Real run reports 1 corrupt custom file');
    assertTrue(!is_file($cacheDir . DIRECTORY_SEPARATOR . 'oldbadmd5_1080p.jpg'), 'Stale cache removed');
    assertTrue(!is_file($cacheDir . DIRECTORY_SEPARATOR . '1234_1080p.jpg.tmp.999'), 'Leftover tmp cache file removed');

    $wbbRow = $pdo->query("SELECT * FROM assets WHERE id = $wbbId")->fetch(PDO::FETCH_ASSOC);
    $expectedWbbMd5 = md5_file($graphicsDir . DIRECTORY_SEPARATOR . 'hofstra_womens_basketball.png');
    assertSame($expectedWbbMd5, $wbbRow['md5_hash'], 'WBB md5_hash repaired');
    assertSame(filesize($graphicsDir . DIRECTORY_SEPARATOR . 'hofstra_womens_basketball.png'), (int) $wbbRow['size_bytes'], 'WBB size_bytes repaired');

    $bbRow = $pdo->query("SELECT * FROM assets WHERE id = $baseballId")->fetch(PDO::FETCH_ASSOC);
    assertSame('image/png', $bbRow['mime_type'], 'Baseball mime_type fixed');
    assertSame('hofstra_baseball.png', $bbRow['display_name'], 'Empty display_name populated from filename_original');
    assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . 'asset_missing_baseball.png'), 'Missing baseball file restored on disk');

    $linRow = $pdo->query("SELECT * FROM assets WHERE id = $linAssetId")->fetch(PDO::FETCH_ASSOC);
    assertSame(md5_file($linGraphicsDir . DIRECTORY_SEPARATOR . 'long_island_nets_wrhu.png'), $linRow['md5_hash'], 'LIN md5_hash repaired');
    assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . 'asset_missing_lin.png'), 'Missing LIN file restored on disk');

    $customRow = $pdo->query("SELECT * FROM assets WHERE id = $customId")->fetch(PDO::FETCH_ASSOC);
    assertSame('image/png', $customRow['mime_type'], 'Custom PNG mime_type corrected');
    assertSame('custom_wrestling.png', $customRow['display_name'], 'Custom empty display_name filled');

    if (function_exists('imagecreatetruecolor')) {
        assertSame(4, $res['generated_previews'], 'GD generated 4 cached 1080p JPEG previews');
        $wbbCache = $cacheDir . DIRECTORY_SEPARATOR . $expectedWbbMd5 . '_1080p.jpg';
        $info = getimagesize($wbbCache);
        assertTrue($info !== false && $info[0] === 1920 && $info[1] === 1080, 'Generated preview cache is 1920x1080 JPEG');
    }

    // C. Second run should be clean (0 repairs for valid assets)
    $res2 = $repairer->repairAll();
    assertSame(0, $res2['repaired_files'], 'Second run performs 0 file repairs');
    assertSame(0, $res2['repaired_metadata'], 'Second run performs 0 metadata repairs');
    assertSame(0, $res2['generated_previews'], 'Second run performs 0 preview regenerations');
    assertSame(4, $res2['ok'], 'All 4 valid assets pass cleanly on second run');
    echo "[PASS] Real repair run, cache generation, and idempotent second run.\n";

    echo "\nALL ASSET REPAIR TESTS PASSED.\n";
} finally {
    removeDirRecursive($uploadsDir);
}
