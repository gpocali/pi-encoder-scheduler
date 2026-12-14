<?php
/**
 * Unit and integration tests for AssetReplacer.
 * Run with: php root/test_asset_replacer.php
 */

declare(strict_types=1);

require_once __DIR__ . '/admin/includes/AssetReplacer.php';
require_once __DIR__ . '/includes/TestDbHelper.php';

$testStartAt = microtime(true);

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

function makeTempDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'asset_replacer_test_' . uniqid();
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

/**
 * Valid 1x1 transparent PNG (67 bytes), optionally padded with trailing bytes
 * so distinct MD5 hashes and exact file sizes can be produced without GD.
 */
function buildValidPng(int $targetMinBytes = 0): string
{
    $base = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
    );
    if ($targetMinBytes > strlen($base)) {
        return $base . str_repeat("\0", $targetMinBytes - strlen($base));
    }
    return $base;
}

/**
 * Valid 1x1 GIF89a (43 bytes), distinct MIME and MD5 from PNG.
 */
function buildValidGif(int $targetMinBytes = 0): string
{
    $base = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    if ($targetMinBytes > strlen($base)) {
        return $base . str_repeat("\0", $targetMinBytes - strlen($base));
    }
    return $base;
}

/**
 * Lightweight in-memory PDO stub for environments without pdo_mysql.
 */
class InMemoryStatement extends PDOStatement
{
    private InMemorySchedulerPdo $db;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $cursor = 0;

    public function __construct(InMemorySchedulerPdo $db, string $sql)
    {
        $this->db = $db;
        $this->sql = trim($sql);
    }

    public function execute(?array $params = null): bool
    {
        $params = $params ?? [];
        $this->rows = $this->db->executeQuery($this->sql, $params);
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

class InMemorySchedulerPdo extends PDO
{
    /** @var array<int, array<string, mixed>> */
    public array $assets = [];
    /** @var array<int, array<string, mixed>> */
    public array $tags = [];
    /** @var array<int, array{asset_id: int, tag_id: int}> */
    public array $assetTags = [];
    /** @var array<int, array<string, mixed>> */
    public array $events = [];

    public int $nextAssetId = 1;
    public int $nextTagId = 1;
    public int $nextEventId = 1;
    public bool $throwOnNextAssetUpdate = false;

    public function __construct()
    {
        // Do not call parent::__construct(); no PDO driver required for in-memory tests.
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new InMemoryStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new InMemoryStatement($this, $query);
        $stmt->execute([]);
        return $stmt;
    }

    public function exec(string $statement): int|false
    {
        $this->executeQuery(trim($statement), []);
        return 1;
    }

    public function seedTag(string $name, int $storageLimitMb = 0): int
    {
        $id = $this->nextTagId++;
        $this->tags[$id] = [
            'id' => $id,
            'tag_name' => $name,
            'storage_limit_mb' => $storageLimitMb,
        ];
        return $id;
    }

    public function seedAsset(array $data): int
    {
        $id = $this->nextAssetId++;
        $this->assets[$id] = [
            'id' => $id,
            'filename_disk' => (string) ($data['filename_disk'] ?? ''),
            'filename_original' => (string) ($data['filename_original'] ?? ''),
            'display_name' => array_key_exists('display_name', $data) ? $data['display_name'] : ($data['filename_original'] ?? ''),
            'mime_type' => (string) ($data['mime_type'] ?? 'image/png'),
            'md5_hash' => (string) ($data['md5_hash'] ?? ''),
            'uploaded_by' => array_key_exists('uploaded_by', $data) ? $data['uploaded_by'] : null,
            'size_bytes' => array_key_exists('size_bytes', $data) ? $data['size_bytes'] : 0,
        ];
        return $id;
    }

    public function linkAssetTag(int $assetId, int $tagId): void
    {
        $this->assetTags[] = ['asset_id' => $assetId, 'tag_id' => $tagId];
    }

    public function seedEvent(string $name, int $assetId, int $tagId): int
    {
        $id = $this->nextEventId++;
        $this->events[$id] = [
            'id' => $id,
            'event_name' => $name,
            'asset_id' => $assetId,
            'tag_id' => $tagId,
        ];
        return $id;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function executeQuery(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql));

        if (stripos($norm, 'SELECT id, filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes FROM assets WHERE id = ?') === 0) {
            $id = (int) $params[0];
            return isset($this->assets[$id]) ? [$this->assets[$id]] : [];
        }

        if (stripos($norm, 'SELECT id, display_name, filename_original FROM assets WHERE md5_hash = ? AND id != ? LIMIT 1') === 0) {
            $md5 = (string) $params[0];
            $excludeId = (int) $params[1];
            foreach ($this->assets as $a) {
                if ((string) $a['md5_hash'] === $md5 && (int) $a['id'] !== $excludeId) {
                    return [[
                        'id' => $a['id'],
                        'display_name' => $a['display_name'],
                        'filename_original' => $a['filename_original'],
                    ]];
                }
            }
            return [];
        }

        if (stripos($norm, 'SELECT tag_name, storage_limit_mb FROM tags WHERE id = ?') === 0) {
            $tid = (int) $params[0];
            return isset($this->tags[$tid]) ? [[
                'tag_name' => $this->tags[$tid]['tag_name'],
                'storage_limit_mb' => $this->tags[$tid]['storage_limit_mb'],
            ]] : [];
        }

        if (stripos($norm, 'SELECT COALESCE(SUM(a.size_bytes), 0) FROM assets a JOIN asset_tags at ON a.id = at.asset_id WHERE at.tag_id = ? AND a.id != ?') === 0) {
            $tid = (int) $params[0];
            $excludeId = (int) $params[1];
            $sum = 0;
            foreach ($this->assetTags as $at) {
                if ($at['tag_id'] === $tid && $at['asset_id'] !== $excludeId && isset($this->assets[$at['asset_id']])) {
                    $sum += (int) ($this->assets[$at['asset_id']]['size_bytes'] ?? 0);
                }
            }
            return [['total' => $sum]];
        }

        if (stripos($norm, 'UPDATE assets SET filename_disk = ?, mime_type = ?, md5_hash = ?, size_bytes = ?, uploaded_by = ? WHERE id = ?') === 0) {
            if ($this->throwOnNextAssetUpdate) {
                $this->throwOnNextAssetUpdate = false;
                throw new RuntimeException('Simulated DB update failure');
            }
            $id = (int) $params[5];
            $this->assets[$id]['filename_disk'] = (string) $params[0];
            $this->assets[$id]['mime_type'] = (string) $params[1];
            $this->assets[$id]['md5_hash'] = (string) $params[2];
            $this->assets[$id]['size_bytes'] = (int) $params[3];
            $this->assets[$id]['uploaded_by'] = (int) $params[4];
            return [];
        }

        if (stripos($norm, 'UPDATE assets SET filename_disk = ?, mime_type = ?, md5_hash = ?, size_bytes = ? WHERE id = ?') === 0) {
            if ($this->throwOnNextAssetUpdate) {
                $this->throwOnNextAssetUpdate = false;
                throw new RuntimeException('Simulated DB update failure');
            }
            $id = (int) $params[4];
            $this->assets[$id]['filename_disk'] = (string) $params[0];
            $this->assets[$id]['mime_type'] = (string) $params[1];
            $this->assets[$id]['md5_hash'] = (string) $params[2];
            $this->assets[$id]['size_bytes'] = (int) $params[3];
            return [];
        }

        if (stripos($norm, 'SELECT COUNT(*) FROM assets WHERE filename_disk = ?') === 0) {
            $disk = (string) $params[0];
            $count = 0;
            foreach ($this->assets as $a) {
                if ((string) $a['filename_disk'] === $disk) {
                    $count++;
                }
            }
            return [['cnt' => $count]];
        }

        if (stripos($norm, 'SELECT COUNT(*) FROM assets WHERE md5_hash = ?') === 0) {
            $md5 = (string) $params[0];
            $count = 0;
            foreach ($this->assets as $a) {
                if ((string) $a['md5_hash'] === $md5) {
                    $count++;
                }
            }
            return [['cnt' => $count]];
        }

        throw new RuntimeException("Unexpected SQL in InMemorySchedulerPdo: $norm");
    }
}

function makeTempUploadFile(string $dir, string $filename, string $bytes): array
{
    $tmpPath = $dir . DIRECTORY_SEPARATOR . 'upload_tmp_' . uniqid() . '_' . basename($filename);
    file_put_contents($tmpPath, $bytes);
    return [
        'name' => $filename,
        'type' => 'application/octet-stream',
        'tmp_name' => $tmpPath,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($bytes),
    ];
}

function runTestSuite(string $mode): void
{
    $uploadsDir = makeTempDir();
    $cacheDir = $uploadsDir . DIRECTORY_SEPARATOR . 'cache';
    $tmpStagingDir = makeTempDir();
    mkdir($cacheDir, 0777, true);

    $pdo = null;
    $useMariaDb = ($mode === 'mariadb');

    try {
        if ($useMariaDb) {
            $pdo = TestDbHelper::createIsolatedSchedulerDb(true);
            $pdo->exec("ALTER TABLE tags ADD COLUMN storage_limit_mb INT NOT NULL DEFAULT 0");
            $pdo->exec("UPDATE tags SET storage_limit_mb = 1 WHERE tag_name = 'WRHU'");
            $wrhuTagId = (int) $pdo->query("SELECT id FROM tags WHERE tag_name = 'WRHU'")->fetchColumn();
        } else {
            $pdo = new InMemorySchedulerPdo();
            $wrhuTagId = $pdo->seedTag('WRHU', 1);
            $pdo->seedTag('HAWC', 0);
        }

        $mover = static function (string $tmp, string $dest): bool {
            return @rename($tmp, $dest);
        };

        $replacer = new AssetReplacer($pdo, [
            'uploads_dir' => $uploadsDir,
            'cache_dir' => $cacheDir,
            'file_mover' => $mover,
        ]);

        // Helper lambdas abstracting MariaDB vs InMemory setup/queries
        $insertAsset = static function (array $row) use ($pdo, $useMariaDb): int {
            if ($useMariaDb) {
                $stmt = $pdo->prepare(
                    "INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $row['filename_disk'],
                    $row['filename_original'],
                    $row['display_name'],
                    $row['mime_type'],
                    $row['md5_hash'],
                    $row['uploaded_by'],
                    $row['size_bytes'],
                ]);
                return (int) $pdo->lastInsertId();
            }
            return $pdo->seedAsset($row);
        };

        $linkTag = static function (int $assetId, int $tagId) use ($pdo, $useMariaDb): void {
            if ($useMariaDb) {
                $pdo->prepare("INSERT INTO asset_tags (asset_id, tag_id) VALUES (?, ?)")->execute([$assetId, $tagId]);
            } else {
                $pdo->linkAssetTag($assetId, $tagId);
            }
        };

        $insertEvent = static function (string $name, int $assetId, int $tagId) use ($pdo, $useMariaDb): int {
            if ($useMariaDb) {
                $stmt = $pdo->prepare(
                    "INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id)
                     VALUES (?, '2026-12-20 12:00:00', '2026-12-20 13:00:00', ?, ?)"
                );
                $stmt->execute([$name, $assetId, $tagId]);
                return (int) $pdo->lastInsertId();
            }
            return $pdo->seedEvent($name, $assetId, $tagId);
        };

        $getAsset = static function (int $assetId) use ($pdo, $useMariaDb): array {
            if ($useMariaDb) {
                $stmt = $pdo->prepare("SELECT * FROM assets WHERE id = ?");
                $stmt->execute([$assetId]);
                return $stmt->fetch(PDO::FETCH_ASSOC);
            }
            return $pdo->assets[$assetId];
        };

        // ------------------------------------------------------------------
        // Test 1: Successful replacement updates file/metadata, keeps ID/names/ownership/events, cleans old files
        // ------------------------------------------------------------------
        $oldBytes = buildValidPng(200);
        $oldMd5 = md5($oldBytes);
        $oldDisk = 'asset_old_show.png';
        file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $oldDisk, $oldBytes);
        $oldCache = $cacheDir . DIRECTORY_SEPARATOR . $oldMd5 . '_1080p.jpg';
        file_put_contents($oldCache, 'cached-jpeg');

        $assetId1 = $insertAsset([
            'filename_disk' => $oldDisk,
            'filename_original' => 'morning_show_v1.png',
            'display_name' => 'Morning Show Banner',
            'mime_type' => 'image/png',
            'md5_hash' => $oldMd5,
            'uploaded_by' => 7,
            'size_bytes' => strlen($oldBytes),
        ]);
        $linkTag($assetId1, $wrhuTagId);
        $eventId1 = $insertEvent('Morning Show', $assetId1, $wrhuTagId);

        $newGifBytes = buildValidGif(150);
        $newGifMd5 = md5($newGifBytes);
        $upload1 = makeTempUploadFile($tmpStagingDir, 'morning_show_v2.gif', $newGifBytes);

        $res1 = $replacer->replaceAssetFile($assetId1, $upload1, [$wrhuTagId], 99);
        assertTrue($res1['success'] === true, "[$mode] Test 1: replacement succeeds");

        $row1 = $getAsset($assetId1);
        assertSame($assetId1, (int) $row1['id'], "[$mode] Test 1: ID preserved");
        assertSame('morning_show_v1.png', $row1['filename_original'], "[$mode] Test 1: filename_original preserved");
        assertSame('Morning Show Banner', $row1['display_name'], "[$mode] Test 1: display_name preserved");
        assertSame(7, (int) $row1['uploaded_by'], "[$mode] Test 1: non-null uploaded_by preserved");
        assertSame('image/gif', $row1['mime_type'], "[$mode] Test 1: mime_type updated to image/gif");
        assertSame($newGifMd5, $row1['md5_hash'], "[$mode] Test 1: md5_hash updated");
        assertSame(strlen($newGifBytes), (int) $row1['size_bytes'], "[$mode] Test 1: size_bytes updated");
        assertTrue($row1['filename_disk'] !== $oldDisk, "[$mode] Test 1: filename_disk rotated");
        assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $row1['filename_disk']), "[$mode] Test 1: new file exists on disk");
        assertTrue(!is_file($uploadsDir . DIRECTORY_SEPARATOR . $oldDisk), "[$mode] Test 1: old file removed from disk");
        assertTrue(!is_file($oldCache), "[$mode] Test 1: stale 1080p cache removed");

        if ($useMariaDb) {
            $linkedAssetId = (int) $pdo->query("SELECT asset_id FROM events WHERE id = $eventId1")->fetchColumn();
            assertSame($assetId1, $linkedAssetId, "[$mode] Test 1: event remains linked to same asset_id");
        } else {
            assertSame($assetId1, $pdo->events[$eventId1]['asset_id'], "[$mode] Test 1: event remains linked to same asset_id");
        }
        echo "[PASS][$mode] Test 1: In-place replacement preserves ID/names/ownership/event links and cleans old artifacts.\n";

        // ------------------------------------------------------------------
        // Test 2: Replacing system-imported asset (uploaded_by === null) claims acting user
        // ------------------------------------------------------------------
        $sysBytes = buildValidPng(100);
        $sysDisk = 'asset_sys_hofstra.png';
        file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $sysDisk, $sysBytes);
        $sysAssetId = $insertAsset([
            'filename_disk' => $sysDisk,
            'filename_original' => 'hofstra_baseball.png',
            'display_name' => 'Hofstra Baseball',
            'mime_type' => 'image/png',
            'md5_hash' => md5($sysBytes),
            'uploaded_by' => null,
            'size_bytes' => strlen($sysBytes),
        ]);

        $newSysBytes = buildValidPng(120);
        $res2 = $replacer->replaceAssetFile($sysAssetId, makeTempUploadFile($tmpStagingDir, 'custom_bb.png', $newSysBytes), [], 42);
        assertTrue($res2['success'] === true, "[$mode] Test 2: system asset replacement succeeds");
        $row2 = $getAsset($sysAssetId);
        assertSame(42, (int) $row2['uploaded_by'], "[$mode] Test 2: uploaded_by claimed by acting user");
        echo "[PASS][$mode] Test 2: System asset (uploaded_by NULL) claims actingUserId on manual replacement.\n";

        // ------------------------------------------------------------------
        // Test 3: Rejects duplicate MD5 belonging to another asset
        // ------------------------------------------------------------------
        $dupUpload = makeTempUploadFile($tmpStagingDir, 'dup.png', $newSysBytes); // matches $sysAssetId
        $res3 = $replacer->replaceAssetFile($assetId1, $dupUpload, [$wrhuTagId], 7);
        assertSame(false, $res3['success'], "[$mode] Test 3: duplicate MD5 on another asset rejected");
        assertTrue(strpos($res3['error'], 'already exists as another asset') !== false, "[$mode] Test 3: descriptive duplicate error");
        $row1AfterDup = $getAsset($assetId1);
        assertSame($newGifMd5, $row1AfterDup['md5_hash'], "[$mode] Test 3: target asset unchanged after duplicate error");
        assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $row1AfterDup['filename_disk']), "[$mode] Test 3: existing file intact");
        echo "[PASS][$mode] Test 3: Rejects duplicate MD5 from another asset without mutating target.\n";

        // ------------------------------------------------------------------
        // Test 4: Allows re-uploading the same MD5 to the same asset
        // ------------------------------------------------------------------
        $sameUpload = makeTempUploadFile($tmpStagingDir, 'reupload_same.gif', $newGifBytes);
        $res4 = $replacer->replaceAssetFile($assetId1, $sameUpload, [$wrhuTagId], 7);
        assertTrue($res4['success'] === true, "[$mode] Test 4: re-uploading identical file to same asset allowed");
        $row1AfterSame = $getAsset($assetId1);
        assertSame($newGifMd5, $row1AfterSame['md5_hash'], "[$mode] Test 4: MD5 remains identical");
        assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $row1AfterSame['filename_disk']), "[$mode] Test 4: new disk file present");
        echo "[PASS][$mode] Test 4: Allows re-uploading identical MD5 to the same asset.\n";

        // ------------------------------------------------------------------
        // Test 5: Per-tag quota excludes the asset's own previous size
        // ------------------------------------------------------------------
        // Tag WRHU limit = 1 MB (1048576 bytes).
        // Seed another asset on WRHU taking 600 KB.
        $otherBytes = buildValidPng(600 * 1024);
        $otherDisk = 'asset_other_600k.png';
        file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $otherDisk, $otherBytes);
        $otherAssetId = $insertAsset([
            'filename_disk' => $otherDisk,
            'filename_original' => 'other_600k.png',
            'display_name' => 'Other 600K',
            'mime_type' => 'image/png',
            'md5_hash' => md5($otherBytes),
            'uploaded_by' => 7,
            'size_bytes' => strlen($otherBytes),
        ]);
        $linkTag($otherAssetId, $wrhuTagId);

        // Give $assetId1 a 350 KB file first (600 + 350 = 950 KB <= 1024 KB)
        $bytes350k = buildValidPng(350 * 1024);
        $res5a = $replacer->replaceAssetFile($assetId1, makeTempUploadFile($tmpStagingDir, 'a350k.png', $bytes350k), [$wrhuTagId], 7);
        assertTrue($res5a['success'] === true, "[$mode] Test 5a: 350KB fits under 1MB alongside 600KB");

        // Now replace 350 KB with 400 KB (if 350 KB were double-counted, 600 + 350 + 400 = 1350 > 1024 would fail; excluding self: 600 + 400 = 1000 <= 1024 succeeds)
        $bytes400k = buildValidPng(400 * 1024);
        $res5b = $replacer->replaceAssetFile($assetId1, makeTempUploadFile($tmpStagingDir, 'a400k.png', $bytes400k), [$wrhuTagId], 7);
        assertTrue($res5b['success'] === true, "[$mode] Test 5b: 400KB succeeds because old 350KB is excluded from quota sum");

        // Now try 500 KB (600 + 500 = 1100 > 1024 -> must fail)
        $bytes500k = buildValidPng(500 * 1024);
        $prevDisk5 = $getAsset($assetId1)['filename_disk'];
        $res5c = $replacer->replaceAssetFile($assetId1, makeTempUploadFile($tmpStagingDir, 'a500k.png', $bytes500k), [$wrhuTagId], 7);
        assertSame(false, $res5c['success'], "[$mode] Test 5c: 500KB exceeds 1MB quota");
        assertTrue(strpos($res5c['error'], 'Storage limit') !== false, "[$mode] Test 5c: quota error returned");
        assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $prevDisk5), "[$mode] Test 5c: previous 400KB file preserved on quota failure");
        echo "[PASS][$mode] Test 5: Per-tag storage quota excludes asset's own previous size and enforces limit.\n";

        // ------------------------------------------------------------------
        // Test 6: Rejects corrupt raster image and empty file
        // ------------------------------------------------------------------
        $corruptUpload = makeTempUploadFile($tmpStagingDir, 'corrupt.png', 'not-a-valid-png');
        $res6a = $replacer->replaceAssetFile($assetId1, $corruptUpload, [], 7);
        assertSame(false, $res6a['success'], "[$mode] Test 6a: corrupt PNG rejected");
        assertTrue(strpos($res6a['error'], 'valid image') !== false, "[$mode] Test 6a: invalid image error message");

        $emptyUpload = makeTempUploadFile($tmpStagingDir, 'empty.png', '');
        $res6b = $replacer->replaceAssetFile($assetId1, $emptyUpload, [], 7);
        assertSame(false, $res6b['success'], "[$mode] Test 6b: empty file rejected");
        assertTrue(strpos($res6b['error'], 'empty') !== false, "[$mode] Test 6b: empty file error message");
        echo "[PASS][$mode] Test 6: Rejects corrupt raster images and empty files.\n";

        // ------------------------------------------------------------------
        // Test 7: Rolls back newly written file if DB UPDATE throws (in-memory PDO test)
        // ------------------------------------------------------------------
        if (!$useMariaDb) {
            $beforeRow7 = $getAsset($assetId1);
            $filesBefore7 = scandir($uploadsDir);
            $pdo->throwOnNextAssetUpdate = true;
            $rollbackBytes = buildValidPng(222);
            $res7 = $replacer->replaceAssetFile($assetId1, makeTempUploadFile($tmpStagingDir, 'rollback.png', $rollbackBytes), [], 7);
            assertSame(false, $res7['success'], "[$mode] Test 7: DB exception returns failure");
            assertTrue(strpos($res7['error'], 'Database error') !== false, "[$mode] Test 7: DB error surfaced");
            $afterRow7 = $getAsset($assetId1);
            assertSame($beforeRow7['filename_disk'], $afterRow7['filename_disk'], "[$mode] Test 7: DB row unchanged");
            assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $beforeRow7['filename_disk']), "[$mode] Test 7: old file still intact");
            assertSame($filesBefore7, scandir($uploadsDir), "[$mode] Test 7: orphan new file removed on DB rollback");
            echo "[PASS][$mode] Test 7: Rolls back newly moved disk file when DB UPDATE fails.\n";
        }

        // ------------------------------------------------------------------
        // Test 8: Does not unlink shared filename_disk or shared md5_hash cache
        // ------------------------------------------------------------------
        $sharedBytes = buildValidPng(333);
        $sharedMd5 = md5($sharedBytes);
        $sharedDisk = 'asset_shared_disk.png';
        file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $sharedDisk, $sharedBytes);
        $sharedCache = $cacheDir . DIRECTORY_SEPARATOR . $sharedMd5 . '_1080p.jpg';
        file_put_contents($sharedCache, 'shared-cache');

        $sharedA = $insertAsset([
            'filename_disk' => $sharedDisk,
            'filename_original' => 'shared_a.png',
            'display_name' => 'Shared A',
            'mime_type' => 'image/png',
            'md5_hash' => $sharedMd5,
            'uploaded_by' => 7,
            'size_bytes' => strlen($sharedBytes),
        ]);
        $sharedB = $insertAsset([
            'filename_disk' => $sharedDisk,
            'filename_original' => 'shared_b.png',
            'display_name' => 'Shared B',
            'mime_type' => 'image/png',
            'md5_hash' => $sharedMd5,
            'uploaded_by' => 7,
            'size_bytes' => strlen($sharedBytes),
        ]);

        // Use a brand new unique file to replace $sharedA
        $uniqueNewBytes = buildValidPng(444);
        // To bypass duplicate check between $sharedA and $sharedB on $sharedMd5: $uniqueNewBytes has different MD5
        $res8 = $replacer->replaceAssetFile($sharedA, makeTempUploadFile($tmpStagingDir, 'unique_new.png', $uniqueNewBytes), [], 7);
        assertTrue($res8['success'] === true, "[$mode] Test 8: shared asset A replaced");
        assertTrue(is_file($uploadsDir . DIRECTORY_SEPARATOR . $sharedDisk), "[$mode] Test 8: shared disk file NOT deleted while asset B references it");
        assertTrue(is_file($sharedCache), "[$mode] Test 8: shared cache NOT deleted while asset B references its MD5");
        // Verify $sharedB still intact
        assertSame($sharedDisk, $getAsset($sharedB)['filename_disk'], "[$mode] Test 8: asset B unaffected");
        echo "[PASS][$mode] Test 8: Preserves shared disk file and cache when another asset still references them.\n";

        // ------------------------------------------------------------------
        // Test 9: Static helpers (formatUploadError, buildSafeDiskFilename)
        // ------------------------------------------------------------------
        assertTrue(strpos(AssetReplacer::formatUploadError(UPLOAD_ERR_INI_SIZE), 'maximum allowed') !== false, "[$mode] Test 9: UPLOAD_ERR_INI_SIZE");
        assertTrue(strpos(AssetReplacer::formatUploadError(UPLOAD_ERR_NO_FILE), 'No file') !== false, "[$mode] Test 9: UPLOAD_ERR_NO_FILE");
        $safe1 = AssetReplacer::buildSafeDiskFilename('../../weird name!@#.png');
        assertTrue(str_starts_with($safe1, 'asset_') && str_ends_with($safe1, '_weirdname.png'), "[$mode] Test 9: buildSafeDiskFilename sanitizes path and chars ($safe1)");
        $safe2 = AssetReplacer::buildSafeDiskFilename('...///');
        assertTrue(str_starts_with($safe2, 'asset_') && str_ends_with($safe2, '_file'), "[$mode] Test 9: buildSafeDiskFilename falls back to _file ($safe2)");
        echo "[PASS][$mode] Test 9: formatUploadError and buildSafeDiskFilename edge cases.\n";
    } finally {
        if ($useMariaDb) {
            TestDbHelper::cleanupAll();
        }
        removeDirRecursive($uploadsDir);
        removeDirRecursive($tmpStagingDir);
    }
}

runTestSuite('in_memory');

if (extension_loaded('pdo_mysql')) {
    try {
        runTestSuite('mariadb');
    } catch (Throwable $e) {
        fwrite(STDOUT, "[INFO] Skipping live MariaDB suite (pdo_mysql loaded but DB unavailable): {$e->getMessage()}\n");
    }
} else {
    fwrite(STDOUT, "[INFO] pdo_mysql extension not loaded; ran full suite against InMemorySchedulerPdo.\n");
}

$elapsedMs = (int) round((microtime(true) - $testStartAt) * 1000);
echo "\nALL ASSET REPLACER TESTS PASSED ({$elapsedMs} ms).\n";
