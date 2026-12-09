<?php
/**
 * Unit and integration tests for IslandersSync.
 * Run with: php root/test_islanders_sync.php
 */

declare(strict_types=1);

$config = require __DIR__ . '/includes/islanders_config.php';
require_once __DIR__ . '/includes/IslandersSync.php';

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

$fixedClock = static function (): DateTimeImmutable {
    return new DateTimeImmutable('2026-12-09 18:00:00', new DateTimeZone('UTC'));
};

// 1. Team name resolution & formatting (including NY Islanders placeName duplication guard, Utah Mammoth, Montreal, unknown fallback)
$pdo1 = createTestPdo();
$syncUnit = new IslandersSync($pdo1, $config, null, $fixedClock);

assertSame(
    'New York Islanders @ Carolina Hurricanes',
    $syncUnit->formatEventName(
        ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
        ['abbrev' => 'CAR', 'placeName' => ['default' => 'Carolina'], 'commonName' => ['default' => 'Hurricanes']]
    ),
    'Formats away NYI @ CAR using canonical full names without NY Islanders Islanders duplication'
);
assertSame(
    'New York Rangers @ New York Islanders',
    $syncUnit->formatEventName(
        ['abbrev' => 'NYR', 'placeName' => ['default' => 'NY Rangers'], 'commonName' => ['default' => 'Rangers']],
        ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']]
    ),
    'Formats NYR @ NYI using canonical full names'
);
assertSame(
    'Utah Mammoth',
    $syncUnit->resolveTeamFullName(['abbrev' => 'UTA', 'placeName' => ['default' => 'Utah'], 'commonName' => ['default' => 'Mammoth']]),
    'Resolves UTA to Utah Mammoth'
);
assertSame(
    'Montreal Canadiens',
    $syncUnit->resolveTeamFullName(['abbrev' => 'MTL', 'placeName' => ['default' => 'Montréal'], 'commonName' => ['default' => 'Canadiens']]),
    'Resolves MTL to Montreal Canadiens'
);
assertSame(
    'Quebec Nordiques',
    $syncUnit->resolveTeamFullName(['abbrev' => 'QUE', 'placeName' => ['default' => 'Quebec'], 'commonName' => ['default' => 'Nordiques']]),
    'Unknown expansion team falls back to placeName + commonName'
);
echo "[PASS] Team full-name resolution and matchup formatting.\n";

// 2. Asset lookup (missing asset throws; case-insensitive filename_original & display_name resolve & tag WRHU+SPEV)
$threwMissingAsset = false;
try {
    $syncUnit->resolveAssetId([1, 3], null, 'Islanders-Powered-By-WRHU.jpg', false);
} catch (RuntimeException $e) {
    $threwMissingAsset = true;
}
assertTrue($threwMissingAsset, 'Missing graphic asset throws RuntimeException');

$pdo1->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
             VALUES ('asset_1_islanders.jpg', 'islanders-powered-by-wrhu.jpg', 'Islanders Powered By WRHU', 'image/jpeg', '11111111111111111111111111111111', 12345)");
$assetByOrigId = (int) $pdo1->lastInsertId();
assertSame(
    $assetByOrigId,
    $syncUnit->resolveAssetId([1, 3], null, 'Islanders-Powered-By-WRHU.jpg', false),
    'Resolves asset case-insensitively by filename_original'
);
$assetTags = $pdo1->query("SELECT tag_id FROM asset_tags WHERE asset_id = $assetByOrigId ORDER BY tag_id ASC")->fetchAll(PDO::FETCH_COLUMN);
assertSame([1, 3], array_map('intval', $assetTags), 'Asset is linked to both WRHU (1) and SPEV (3) in asset_tags');

$pdoDisplay = createTestPdo();
$syncDisplay = new IslandersSync($pdoDisplay, $config, null, $fixedClock);
$pdoDisplay->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                   VALUES ('asset_disp.jpg', 'upload_99.jpg', 'Islanders-Powered-By-WRHU', 'image/jpeg', '22222222222222222222222222222222', 12345)");
$assetByDisplayId = (int) $pdoDisplay->lastInsertId();
assertSame(
    $assetByDisplayId,
    $syncDisplay->resolveAssetId([1, 3], null, 'Islanders-Powered-By-WRHU.jpg', true),
    'Resolves asset by display_name without extension'
);
echo "[PASS] Asset lookup by filename_original/display_name, tag linking, and missing-asset failure.\n";

// 3. Full integration: dry-run, adoption & duplicate merging, split-squad preservation, EST/EDT, preseason/regular/playoffs
$pdo = createTestPdo();
$pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
            VALUES ('old_dummy.jpg', 'old_dummy.jpg', 'Old Graphic', 'image/jpeg', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 100)");
$oldAssetId = (int) $pdo->lastInsertId();

$pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
            VALUES ('asset_nyi.jpg', 'Islanders-Powered-By-WRHU.jpg', 'Islanders-Powered-By-WRHU.jpg', 'image/jpeg', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 54321)");
$islandersAssetId = (int) $pdo->lastInsertId();

// Existing entry 1: Islanders@CAR (WRHU only, wrong asset, Normal priority, puck-drop start)
$pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
            VALUES ('Islanders@CAR', '2026-12-12 00:00:00', '2026-12-12 03:00:00', $oldAssetId, 1, 0)");
$adoptCarId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptCarId, 1)");

// Existing entry 2: NYR@Islanders duplicated as separate WRHU and SPEV events (should adopt primary & merge duplicate)
$pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
            VALUES ('NYR@Islanders', '2026-12-14 00:00:00', '2026-12-14 03:00:00', $oldAssetId, 1, 1)");
$adoptNyrPrimaryId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptNyrPrimaryId, 1)");

$pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
            VALUES ('NYR @ Islanders', '2026-12-14 00:00:00', '2026-12-14 03:00:00', $oldAssetId, 3, 1)");
$adoptNyrDupId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptNyrDupId, 3)");

// Existing entry 3: Untracked future game that will become CNCL in the feed (must be deleted)
$pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
            VALUES ('Islanders@MTL', '2026-12-20 00:00:00', '2026-12-20 03:00:00', $oldAssetId, 1, 0)");
$untrackedCancelledId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($untrackedCancelledId, 1)");

// Existing entry 4: Split-squad preseason doubleheader game 1 (1 PM EDT) - must NOT merge with 7 PM EDT game 2
$pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
            VALUES ('NJD@Islanders', '2027-09-20 17:00:00', '2027-09-20 20:00:00', $oldAssetId, 1, 0)");
$splitSquad1Id = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($splitSquad1Id, 1)");

$schedulePayload1 = [
    'currentSeason' => 20262027,
    'games' => [
        // Past game (already ended before 2026-12-09 18:00:00 UTC) -> skipped_past
        [
            'id' => 2026020400,
            'season' => 20262027,
            'gameType' => 2,
            'gameDate' => '2026-12-08',
            'startTimeUTC' => '2026-12-09T00:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
            'homeTeam' => ['abbrev' => 'BOS', 'placeName' => ['default' => 'Boston'], 'commonName' => ['default' => 'Bruins']],
        ],
        // Adopts Islanders@CAR -> 2026-12-11 23:45:00 UTC to 2026-12-12 03:15:00 UTC (EST)
        [
            'id' => 2026020450,
            'season' => 20262027,
            'gameType' => 2,
            'gameDate' => '2026-12-11',
            'startTimeUTC' => '2026-12-12T00:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
            'homeTeam' => ['abbrev' => 'CAR', 'placeName' => ['default' => 'Carolina'], 'commonName' => ['default' => 'Hurricanes']],
        ],
        // Adopts NYR@Islanders and merges duplicate NYR @ Islanders
        [
            'id' => 2026020460,
            'season' => 20262027,
            'gameType' => 2,
            'gameDate' => '2026-12-13',
            'startTimeUTC' => '2026-12-14T00:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NYR', 'placeName' => ['default' => 'NY Rangers'], 'commonName' => ['default' => 'Rangers']],
            'homeTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
        ],
        // Cancelled untracked game (CNCL) -> deletes $untrackedCancelledId
        [
            'id' => 2026020470,
            'season' => 20262027,
            'gameType' => 2,
            'gameDate' => '2026-12-19',
            'startTimeUTC' => '2026-12-20T00:00:00Z',
            'gameScheduleState' => 'CNCL',
            'awayTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
            'homeTeam' => ['abbrev' => 'MTL', 'placeName' => ['default' => 'Montréal'], 'commonName' => ['default' => 'Canadiens']],
        ],
        // Playoff game (gameType=3) in EDT: 7:00 PM EDT (23:00 UTC) -> 22:45 UTC to 02:15 UTC next day
        [
            'id' => 2026030145,
            'season' => 20262027,
            'gameType' => 3,
            'gameDate' => '2027-04-20',
            'startTimeUTC' => '2027-04-20T23:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
            'homeTeam' => ['abbrev' => 'WSH', 'placeName' => ['default' => 'Washington'], 'commonName' => ['default' => 'Capitals']],
        ],
        // Unnecessary Playoff Game 6 (to be removed in run 3)
        [
            'id' => 2026030146,
            'season' => 20262027,
            'gameType' => 3,
            'gameDate' => '2027-04-22',
            'startTimeUTC' => '2027-04-22T23:30:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'WSH', 'placeName' => ['default' => 'Washington'], 'commonName' => ['default' => 'Capitals']],
            'homeTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
        ],
        // Split-squad preseason game 1 (1 PM EDT -> 17:00 UTC, adopts $splitSquad1Id)
        [
            'id' => 2027010011,
            'season' => 20272028,
            'gameType' => 1,
            'gameDate' => '2027-09-20',
            'startTimeUTC' => '2027-09-20T17:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NJD', 'placeName' => ['default' => 'New Jersey'], 'commonName' => ['default' => 'Devils']],
            'homeTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
        ],
        // Split-squad preseason game 2 same day (7 PM EDT -> 23:00 UTC, must be created separately!)
        [
            'id' => 2027010012,
            'season' => 20272028,
            'gameType' => 1,
            'gameDate' => '2027-09-20',
            'startTimeUTC' => '2027-09-20T23:00:00Z',
            'gameScheduleState' => 'OK',
            'awayTeam' => ['abbrev' => 'NJD', 'placeName' => ['default' => 'New Jersey'], 'commonName' => ['default' => 'Devils']],
            'homeTeam' => ['abbrev' => 'NYI', 'placeName' => ['default' => 'NY Islanders'], 'commonName' => ['default' => 'Islanders']],
        ],
    ],
];

$fetcher1 = static function (string $url) use ($schedulePayload1): string {
    return json_encode($schedulePayload1);
};
$sync = new IslandersSync($pdo, $config, $fetcher1, $fixedClock);

// Fresh DB dry-run must not create external_event_sync or mutate events
$dryRes = $sync->sync(['dry_run' => true]);
assertSame(3, $dryRes['created'], 'Dry-run previews 3 creates (playoff G5, G6, split-squad G2)');
assertSame(3, $dryRes['adopted'], 'Dry-run previews 3 adoptions (CAR, NYR, split-squad G1)');
assertSame(1, $dryRes['merged_duplicates'], 'Dry-run previews 1 merged duplicate');
assertSame(1, $dryRes['deleted'], 'Dry-run previews 1 cancelled untracked deletion');
assertSame(1, $dryRes['skipped_past'], 'Dry-run previews 1 past game skipped');
assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='external_event_sync'")->fetchColumn(), 'Dry-run does not create external_event_sync');
assertSame(5, (int) $pdo->query("SELECT COUNT(*) FROM events")->fetchColumn(), 'Dry-run leaves existing events untouched');
echo "[PASS] Fresh DB dry-run succeeds cleanly without mutations.\n";

// Live Run 1
$res1 = $sync->sync();
assertSame(3, $res1['created'], 'Run 1 creates 3 new events');
assertSame(3, $res1['adopted'], 'Run 1 adopts 3 existing events');
assertSame(1, $res1['merged_duplicates'], 'Run 1 merges 1 duplicate single-tag event');
assertSame(1, $res1['deleted'], 'Run 1 deletes 1 cancelled untracked event');
assertSame(1, $res1['skipped_past'], 'Run 1 skips 1 past game');
assertSame($islandersAssetId, $res1['asset_id'], 'Run 1 uses Islanders-Powered-By-WRHU.jpg asset');

// Verify adopted Islanders@CAR updated properly
$carRow = $pdo->query("SELECT * FROM events WHERE id = $adoptCarId")->fetch(PDO::FETCH_ASSOC);
assertSame('New York Islanders @ Carolina Hurricanes', $carRow['event_name'], 'Islanders@CAR renamed to full team names');
assertSame('2026-12-11 23:45:00', $carRow['start_time'], 'Islanders@CAR shifted 15 min earlier (EST)');
assertSame('2026-12-12 03:15:00', $carRow['end_time'], 'Islanders@CAR duration set to 3.5 hours');
assertSame(2, (int) $carRow['priority'], 'Islanders@CAR priority updated to High (2)');
assertSame($islandersAssetId, (int) $carRow['asset_id'], 'Islanders@CAR asset updated to Islanders-Powered-By-WRHU.jpg');
$carTags = $pdo->query("SELECT tag_id FROM event_tags WHERE event_id = $adoptCarId ORDER BY tag_id ASC")->fetchAll(PDO::FETCH_COLUMN);
assertSame([1, 3], array_map('intval', $carTags), 'Islanders@CAR tagged to WRHU and SPEV');

// Verify NYR@Islanders adopted and duplicate deleted
assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE id = $adoptNyrDupId")->fetchColumn(), 'Duplicate NYR @ Islanders event merged/deleted');
$nyrRow = $pdo->query("SELECT * FROM events WHERE id = $adoptNyrPrimaryId")->fetch(PDO::FETCH_ASSOC);
assertSame('New York Rangers @ New York Islanders', $nyrRow['event_name'], 'NYR@Islanders renamed to full team names');

// Verify CNCL untracked event deleted
assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE id = $untrackedCancelledId")->fetchColumn(), 'Cancelled untracked Islanders@MTL event deleted');

// Verify EDT Playoff Game 5
$poRow = $pdo->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = '2026030145'")->fetch(PDO::FETCH_ASSOC);
assertSame('New York Islanders @ Washington Capitals', $poRow['event_name'], 'Playoff game formatted properly');
assertSame('2027-04-20 22:45:00', $poRow['start_time'], 'EDT playoff game starts 15 min before 23:00 UTC');
assertSame('2027-04-21 02:15:00', $poRow['end_time'], 'EDT playoff game ends 3.5 hours later');

// Verify split-squad doubleheader kept as 2 distinct events
$njCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE event_name = 'New Jersey Devils @ New York Islanders'")->fetchColumn();
assertSame(2, $njCount, 'Split-squad doubleheader keeps both games as distinct events');
echo "[PASS] Live sync, adoption, duplicate merging, split-squad preservation, and EST/EDT timing.\n";

// 4. Idempotency check (Run 2 with identical payload)
$res2 = $sync->sync();
assertSame(0, $res2['created'], 'Repeat run creates 0 events');
assertSame(0, $res2['updated'], 'Repeat run updates 0 events');
assertSame(0, $res2['adopted'], 'Repeat run adopts 0 events');
assertSame(0, $res2['deleted'], 'Repeat run deletes 0 events');
assertSame(6, $res2['unchanged'], 'Repeat run leaves all 6 tracked future events unchanged');
echo "[PASS] Idempotent repeat run.\n";

// 5. Reschedule, Postpone (PPD), TBD, and Removed playoff Game 6
$schedulePayload2 = $schedulePayload1;
// Reschedule Islanders @ CAR 1 hour later
$schedulePayload2['games'][1]['startTimeUTC'] = '2026-12-12T01:00:00Z';
// Postpone NYR @ NYI (PPD)
$schedulePayload2['games'][2]['gameScheduleState'] = 'PPD';
// Set split-squad game 2 to TBD
$schedulePayload2['games'][7]['gameScheduleState'] = 'TBD';
// Remove unnecessary playoff Game 6 (index 5) from schedule
unset($schedulePayload2['games'][5]);
$schedulePayload2['games'] = array_values($schedulePayload2['games']);

$fetcher2 = static function (string $url) use ($schedulePayload2): string {
    return json_encode($schedulePayload2);
};
$sync2 = new IslandersSync($pdo, $config, $fetcher2, $fixedClock);
$res3 = $sync2->sync();

assertSame(0, $res3['created'], 'Run 3 creates 0 events');
assertSame(1, $res3['updated'], 'Run 3 updates rescheduled CAR game in place');
assertSame(3, $res3['deleted'], 'Run 3 deletes PPD NYR game, TBD split-squad G2, and removed playoff G6');

$carUpdated = $pdo->query("SELECT * FROM events WHERE id = $adoptCarId")->fetch(PDO::FETCH_ASSOC);
assertSame('2026-12-12 00:45:00', $carUpdated['start_time'], 'Rescheduled CAR game updated start time in place');
assertSame('2026-12-12 04:15:00', $carUpdated['end_time'], 'Rescheduled CAR game updated end time in place');
assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), '3 tracked events remain');
echo "[PASS] Rescheduled update in place and PPD/TBD/removed-from-schedule deletions.\n";

// 6. Past-event protection and network-failure rollback safety
$laterClock = static function (): DateTimeImmutable {
    return new DateTimeImmutable('2026-12-13 05:00:00', new DateTimeZone('UTC'));
};
$emptyFetcher = static function (): string {
    return json_encode(['currentSeason' => 20262027, 'games' => []]);
};
$syncPast = new IslandersSync($pdo, $config, $emptyFetcher, $laterClock);
$res4 = $syncPast->sync();
// Playoff G5 (2027-04-20) is future in 20262027 so deleted; CAR (2026-12-12) is past so protected; split-squad G1 (2027-09-20) is season 20272028 so outside fetched season 20262027!
assertSame(1, $res4['deleted'], 'Deletes only future 20262027 playoff G5, protecting past CAR game and other-season 20272028 game');
assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE id = $adoptCarId")->fetchColumn(), 'Past game 2026020450 is never deleted');

$failingFetcher = static function (): string {
    throw new RuntimeException('Simulated network timeout');
};
$syncFail = new IslandersSync($pdo, $config, $failingFetcher, $fixedClock);
$threwNet = false;
try {
    $syncFail->sync();
} catch (RuntimeException $e) {
    $threwNet = true;
}
assertTrue($threwNet, 'Network failure throws RuntimeException');
assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), 'Network failure preserves existing DB state');
echo "[PASS] Past-event protection, season-scoped deletion safety, and network-failure safety.\n";

echo "\nALL TESTS PASSED.\n";
