<?php
/**
 * Unit and integration tests for HofstraSportsSync.
 * Run with: php root/test_hofstra_sports_sync.php
 */

declare(strict_types=1);

$config = require __DIR__ . '/includes/hofstra_sports_config.php';
require_once __DIR__ . '/includes/HofstraSportsSync.php';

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

function createTestPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("CREATE TABLE tags (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tag_name TEXT NOT NULL UNIQUE
    )");
    $pdo->exec("CREATE TABLE assets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename_disk TEXT NOT NULL,
        filename_original TEXT NOT NULL,
        display_name TEXT NULL,
        mime_type TEXT NOT NULL,
        uploaded_at TEXT DEFAULT CURRENT_TIMESTAMP,
        md5_hash TEXT NOT NULL,
        uploaded_by INTEGER NULL,
        size_bytes INTEGER NULL
    )");
    $pdo->exec("CREATE TABLE asset_tags (
        asset_id INTEGER NOT NULL,
        tag_id INTEGER NOT NULL,
        PRIMARY KEY (asset_id, tag_id),
        FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
        FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE TABLE events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        event_name TEXT NOT NULL,
        start_time TEXT NOT NULL,
        end_time TEXT NOT NULL,
        asset_id INTEGER NOT NULL,
        tag_id INTEGER NOT NULL,
        priority INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (asset_id) REFERENCES assets(id),
        FOREIGN KEY (tag_id) REFERENCES tags(id)
    )");
    $pdo->exec("CREATE TABLE event_tags (
        event_id INTEGER NOT NULL,
        tag_id INTEGER NOT NULL,
        PRIMARY KEY (event_id, tag_id),
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
        FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
    )");

    $pdo->exec("INSERT INTO tags (tag_name) VALUES ('WRHU'), ('HAWC'), ('SPEV')");
    return $pdo;
}

function makeTempDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hofstra_sync_test_' . uniqid();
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

// 1. Verify all configured sports have valid 1920x1080 PNG graphics
foreach ($config['sports'] as $sportKey => $sportCfg) {
    $path = $graphicsDir . DIRECTORY_SEPARATOR . $sportCfg['graphic_filename'];
    assertTrue(is_file($path), "Graphic file exists for $sportKey: $path");
    $info = getimagesize($path);
    assertTrue($info !== false && $info[0] === 1920 && $info[1] === 1080, "Graphic is 1920x1080 PNG for $sportKey");
}
echo "[PASS] All 20 sport graphics exist and are 1920x1080 PNGs.\n";

$pdo = createTestPdo();
$uploadsDir = makeTempDir();

try {
    $fixedClock = static function (): DateTimeImmutable {
        return new DateTimeImmutable('2026-12-09 17:00:00', new DateTimeZone('UTC'));
    };

    // 2. Test radio pattern matching & sport duration resolution
    $sync = new HofstraSportsSync($pdo, $config, null, $fixedClock);
    assertSame(['WRHU'], $sync->matchRadioTags('WRHU (88.7FM)'), 'Matches WRHU (88.7FM) without space');
    assertSame(['WRHU'], $sync->matchRadioTags('WRHU (88.7 FM)'), 'Matches WRHU (88.7 FM) with space');
    assertSame(['HAWC'], $sync->matchRadioTags('WRHU (HAWC)'), 'Matches WRHU (HAWC)');
    assertSame(['WRHU', 'HAWC'], $sync->matchRadioTags('WRHU (88.7 FM) / WRHU (HAWC)'), 'Matches both streams');
    assertSame([], $sync->matchRadioTags('ESPN Radio'), 'Ignores non-WRHU radio');

    $wbb = $sync->resolveSportConfig(['shortname' => 'wbball', 'title' => "Women's Basketball"]);
    assertSame(120, $wbb['duration_minutes'], "Women's Basketball duration is 2 hours (120 min)");
    $unknownSport = $sync->resolveSportConfig(['shortname' => 'waterpolo', 'title' => 'Water Polo']);
    assertSame('general', $unknownSport['key'], 'Unknown sport falls back to general');
    echo "[PASS] Radio stream matching and sport duration resolution.\n";

    // 3. Initial sync (includes EST + EDT timezones, past game skip, TBA skip, cancelled skip, adoption)
    // Pre-insert an untracked matching event for ID 14490 to test adoption without duplication
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                VALUES ('dummy.png', 'dummy.png', 'Dummy', 'image/png', '00000000000000000000000000000000', 100)");
    $dummyAssetId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
                VALUES ('Hofstra Women\'s Basketball vs UAlbany', '2026-12-12 19:00:00', '2026-12-12 20:00:00', $dummyAssetId, 2, 0)");
    $adoptedEventId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptedEventId, 2)");

    // Pre-insert a corrupted system-imported asset for hofstra_baseball.png to verify in-place repair
    $corruptDisk = 'asset_corrupt_hofstra_baseball.png';
    file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $corruptDisk, "corrupted-png-bytes");
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('$corruptDisk', 'hofstra_baseball.png', 'Hofstra Baseball', 'image/png', 'deadbeefdeadbeefdeadbeefdeadbeef', NULL, 19)");
    $repairedBaseballAssetId = (int) $pdo->lastInsertId();

    $initialDays = [
        [
            'date' => '2026-12-08T00:00:00',
            'events' => [
                [
                    'id' => 14451,
                    'date' => '2026-12-08T19:00:00',
                    'time' => '7 PM',
                    'noplay_text' => null,
                    'at_vs' => 'at',
                    'sport' => ['shortname' => 'mbball', 'title' => "Men's Basketball"],
                    'opponent' => ['title' => 'Columbia'],
                    'media' => ['radio' => 'WRHU (HAWC)'],
                ],
            ],
        ],
        [
            'date' => '2026-12-09T00:00:00',
            'events' => [
                [
                    'id' => 14489,
                    'date' => '2026-12-09T18:00:00',
                    'time' => '6 PM',
                    'noplay_text' => null,
                    'at_vs' => 'vs',
                    'sport' => ['shortname' => 'wbball', 'title' => "Women's Basketball"],
                    'opponent' => ['title' => 'Wilmington (Del.)'],
                    'media' => ['radio' => 'WRHU (88.7 FM)'],
                ],
            ],
        ],
        [
            'date' => '2026-12-12T00:00:00',
            'events' => [
                [
                    'id' => 14490,
                    'date' => '2026-12-12T14:00:00',
                    'time' => '2 PM',
                    'noplay_text' => null,
                    'at_vs' => 'vs',
                    'sport' => ['shortname' => 'wbball', 'title' => "Women's Basketball"],
                    'opponent' => ['title' => 'UAlbany'],
                    'media' => ['radio' => 'WRHU (HAWC)'],
                ],
            ],
        ],
        [
            'date' => '2027-01-31T00:00:00',
            'events' => [
                [
                    'id' => 14562,
                    'date' => '2027-01-31T14:00:00',
                    'time' => '', // TBA time must be skipped
                    'noplay_text' => null,
                    'at_vs' => 'vs',
                    'sport' => ['shortname' => 'wbball', 'title' => "Women's Basketball"],
                    'opponent' => ['title' => 'Northeastern'],
                    'media' => ['radio' => 'WRHU (88.7FM)'],
                ],
            ],
        ],
        [
            'date' => '2027-04-10T00:00:00',
            'events' => [
                [
                    'id' => 15001,
                    'date' => '2027-04-10T13:00:00', // EDT (UTC-4) -> 17:00:00 UTC
                    'time' => '1 PM',
                    'noplay_text' => null,
                    'at_vs' => 'vs',
                    'sport' => ['shortname' => 'mlax', 'title' => "Men's Lacrosse"],
                    'opponent' => ['title' => 'Stony Brook'],
                    'media' => ['radio' => 'WRHU (88.7FM)'],
                ],
            ],
        ],
    ];

    $fetcher1 = static function (string $url) use ($initialDays): string {
        if (strpos($url, 'date=12%2F1%2F2026') !== false) {
            return json_encode($initialDays);
        }
        return json_encode([['date' => '2027-01-01T00:00:00', 'events' => null]]);
    };

    $sync1 = new HofstraSportsSync($pdo, $config, $fetcher1, $fixedClock);

    // Dry-run before external_event_sync exists must succeed without table-not-found errors
    $dryRes = $sync1->sync(['months' => 2, 'dry_run' => true, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(2, $dryRes['created'], 'Fresh DB dry-run previews 2 creates');
    assertSame(1, $dryRes['adopted'], 'Fresh DB dry-run previews 1 adoption');
    assertSame(count($config['sports']), $dryRes['assets_imported'], 'Fresh DB dry-run previews importing all 20 sport graphics');
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='external_event_sync'")->fetchColumn(), 'Dry-run does not create external_event_sync');
    echo "[PASS] Fresh DB dry-run succeeds without external_event_sync table.\n";

    $res1 = $sync1->sync(['months' => 2, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);

    assertSame(2, $res1['created'], 'Run 1 creates 2 new future events (14489, 15001)');
    assertSame(1, $res1['adopted'], 'Run 1 adopts 1 pre-existing event (14490)');
    assertSame(1, $res1['skipped_past'], 'Run 1 skips 1 past game (14451)');
    assertSame(count($config['sports']), $res1['assets_imported'], 'Run 1 imports all 20 sport graphics');

    // Verify all 20 sport graphics exist in assets and are tagged to both WRHU (1) and HAWC (2)
    $importedCount = (int) $pdo->query("SELECT COUNT(*) FROM assets WHERE filename_original LIKE 'hofstra_%'")->fetchColumn();
    assertSame(count($config['sports']), $importedCount, 'All 20 Hofstra sport graphics exist in assets table (no duplicate after repair)');
    $repairedRow = $pdo->query("SELECT * FROM assets WHERE id = $repairedBaseballAssetId")->fetch(PDO::FETCH_ASSOC);
    assertSame(md5_file($graphicsDir . '/hofstra_baseball.png'), $repairedRow['md5_hash'], 'Corrupted baseball asset md5_hash repaired in place');
    assertSame(filesize($graphicsDir . '/hofstra_baseball.png'), (int) $repairedRow['size_bytes'], 'Corrupted baseball asset size_bytes repaired in place');
    assertSame("\x89PNG\r\n\x1a\n", file_get_contents($uploadsDir . DIRECTORY_SEPARATOR . $repairedRow['filename_disk'], false, null, 0, 8), 'Repaired baseball asset file on disk has valid PNG header');
    $tagPairs = (int) $pdo->query("SELECT COUNT(*) FROM asset_tags at JOIN assets a ON a.id = at.asset_id WHERE a.filename_original LIKE 'hofstra_%' AND at.tag_id IN (1, 2)")->fetchColumn();
    assertSame(count($config['sports']) * 2, $tagPairs, 'All 20 Hofstra sport graphics are linked to WRHU and HAWC');

    // Verify 14489 UTC times (18:00 EST -> 23:00 UTC; 2h -> 01:00 UTC next day) and priority=2
    $row14489 = $pdo->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = '14489'")->fetch(PDO::FETCH_ASSOC);
    assertSame('2026-12-09 23:00:00', $row14489['start_time'], '14489 EST start converted to UTC');
    assertSame('2026-12-10 01:00:00', $row14489['end_time'], '14489 2-hour duration end UTC');
    assertSame(2, (int) $row14489['priority'], '14489 priority is Medium (2)');
    assertSame(1, (int) $row14489['tag_id'], '14489 primary tag_id is WRHU (1)');

    // Verify 15001 EDT times (13:00 EDT -> 17:00 UTC; 2.5h -> 19:30 UTC)
    $row15001 = $pdo->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = '15001'")->fetch(PDO::FETCH_ASSOC);
    assertSame('2027-04-10 17:00:00', $row15001['start_time'], '15001 EDT start converted to UTC');
    assertSame('2027-04-10 19:30:00', $row15001['end_time'], '15001 2.5-hour duration end UTC');

    // Verify adopted 14490 was updated to Medium priority and 2-hour duration
    $row14490 = $pdo->query("SELECT * FROM events WHERE id = $adoptedEventId")->fetch(PDO::FETCH_ASSOC);
    assertSame('2026-12-12 21:00:00', $row14490['end_time'], 'Adopted 14490 end time updated to 2 hours');
    assertSame(2, (int) $row14490['priority'], 'Adopted 14490 priority updated to Medium (2)');
    echo "[PASS] Initial sync, UTC EST/EDT conversion, priority=2, TBA skip, and adoption.\n";

    // 4. Idempotency check (Run 2 with identical payload)
    $res2 = $sync1->sync(['months' => 2, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(0, $res2['created'], 'Run 2 creates 0 events');
    assertSame(0, $res2['updated'], 'Run 2 updates 0 events');
    assertSame(0, $res2['deleted'], 'Run 2 deletes 0 events');
    assertSame(3, $res2['unchanged'], 'Run 2 leaves all 3 tracked events unchanged');
    assertSame(0, $res2['assets_imported'], 'Run 2 imports 0 duplicate assets');
    echo "[PASS] Idempotent repeat run (no duplicate events or assets).\n";

    // 5. Moved event + Cancelled event + Dropped radio event
    $updatedDays = $initialDays;
    // Move 14489 from 6 PM to 7:30 PM and switch stream WRHU -> HAWC
    $updatedDays[1]['events'][0]['date'] = '2026-12-09T19:30:00';
    $updatedDays[1]['events'][0]['time'] = '7:30 PM';
    $updatedDays[1]['events'][0]['media']['radio'] = 'WRHU (HAWC)';
    // Cancel 14490 via noplay_text
    $updatedDays[2]['events'][0]['noplay_text'] = 'Postponed';
    // Remove 15001 from radio coverage
    $updatedDays[4]['events'][0]['media']['radio'] = null;

    $fetcher2 = static function (string $url) use ($updatedDays): string {
        if (strpos($url, 'date=12%2F1%2F2026') !== false) {
            return json_encode($updatedDays);
        }
        return json_encode([['date' => '2027-01-01T00:00:00', 'events' => null]]);
    };

    $sync2 = new HofstraSportsSync($pdo, $config, $fetcher2, $fixedClock);
    $res3 = $sync2->sync(['months' => 2, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);

    assertSame(0, $res3['created'], 'Run 3 creates 0 events');
    assertSame(1, $res3['updated'], 'Run 3 updates moved event 14489 in place');
    assertSame(2, $res3['deleted'], 'Run 3 deletes cancelled 14490 and unbroadcast 15001');

    $movedRow = $pdo->query("SELECT e.*, s.external_id FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = '14489'")->fetch(PDO::FETCH_ASSOC);
    assertSame('2026-12-10 00:30:00', $movedRow['start_time'], 'Moved 14489 start updated to 00:30 UTC (7:30 PM EST)');
    assertSame('2026-12-10 02:30:00', $movedRow['end_time'], 'Moved 14489 end updated to 02:30 UTC');
    assertSame(2, (int) $movedRow['tag_id'], 'Moved 14489 tag_id switched to HAWC (2)');
    $movedTags = $pdo->query("SELECT tag_id FROM event_tags WHERE event_id = " . (int) $movedRow['id'])->fetchAll(PDO::FETCH_COLUMN);
    assertSame([2], array_map('intval', $movedTags), 'Moved 14489 event_tags switched to HAWC (2)');
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), 'Only 1 tracked event remains');
    echo "[PASS] Moved game updates in place; cancelled/unbroadcast future games deleted.\n";

    // 6. Past event protection + Network error safety
    $laterClock = static function (): DateTimeImmutable {
        return new DateTimeImmutable('2026-12-10 05:00:00', new DateTimeZone('UTC'));
    };
    $emptyFetcher = static function (): string {
        return json_encode([['date' => '2026-12-09T00:00:00', 'events' => null]]);
    };
    $syncPast = new HofstraSportsSync($pdo, $config, $emptyFetcher, $laterClock);
    $res4 = $syncPast->sync(['months' => 1, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(0, $res4['deleted'], 'Completed/past event 14489 is never deleted');

    $failingFetcher = static function (): string {
        throw new RuntimeException('Simulated network outage');
    };
    $syncFail = new HofstraSportsSync($pdo, $config, $failingFetcher, $fixedClock);
    $threw = false;
    try {
        $syncFail->sync(['months' => 1, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    assertTrue($threw, 'Network failure throws RuntimeException');
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), 'Network failure preserves existing DB state');
    echo "[PASS] Past-event protection and network-failure rollback safety.\n";

    echo "\nALL TESTS PASSED.\n";
} finally {
    removeDirRecursive($uploadsDir);
}
