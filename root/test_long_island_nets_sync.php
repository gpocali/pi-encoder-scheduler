<?php
/**
 * Unit and integration tests for LongIslandNetsSync.
 * Run with: php root/test_long_island_nets_sync.php
 */

declare(strict_types=1);

$config = require __DIR__ . '/includes/long_island_nets_config.php';
require_once __DIR__ . '/includes/LongIslandNetsSync.php';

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
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lin_sync_test_' . uniqid();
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

$graphicsDir = __DIR__ . '/assets/long_island_nets';
$graphicPath = $graphicsDir . DIRECTORY_SEPARATOR . $config['graphic_filename'];

// 1. Graphic file exists, valid PNG signature, exact 1920x1080 dimensions
assertTrue(is_file($graphicPath), "Long Island Nets graphic exists: $graphicPath");
$hdr = file_get_contents($graphicPath, false, null, 0, 8);
assertSame("\x89PNG\r\n\x1a\n", $hdr, 'Graphic has valid PNG header');
$info = getimagesize($graphicPath);
assertTrue($info !== false && $info[0] === 1920 && $info[1] === 1080, 'Graphic is 1920x1080 PNG');
echo "[PASS] 1920x1080 PNG broadcast graphic verified.\n";

$fixedClock = static function (): DateTimeImmutable {
    return new DateTimeImmutable('2026-12-09 18:00:00', new DateTimeZone('UTC'));
};

$uploadsDir = makeTempDir();

try {
    // 2. Season auto-detection, team name formatting, and adoption title matching
    $pdoUnit = createTestPdo();
    $syncUnit = new LongIslandNetsSync($pdoUnit, $config, null, $fixedClock);

    assertSame('2026-27', $syncUnit->detectCurrentSeason(new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('America/New_York'))), 'Fall maps to YYYY-(YY+1)');
    assertSame('2026-27', $syncUnit->detectCurrentSeason(new DateTimeImmutable('2027-03-10 12:00:00', new DateTimeZone('America/New_York'))), 'Winter/Spring maps to (YYYY-1)-YY');
    assertSame('2027-28', $syncUnit->detectCurrentSeason(new DateTimeImmutable('2027-07-05 12:00:00', new DateTimeZone('America/New_York'))), 'July rolls over to next season');

    assertSame(
        'Raptors 905 @ Long Island Nets',
        $syncUnit->formatEventName(
            ['teamTricode' => 'RAP', 'teamCity' => 'Raptors', 'teamName' => '905'],
            ['teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets']
        ),
        'Formats Raptors 905 @ Long Island Nets cleanly'
    );
    assertSame(
        'Westchester Knicks @ Long Island Nets',
        $syncUnit->formatEventName(
            ['teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks'],
            ['teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets']
        ),
        'Formats Westchester Knicks @ Long Island Nets cleanly'
    );
    assertSame(
        'Expansion City Owls',
        $syncUnit->resolveTeamFullName(['teamTricode' => 'EXP', 'teamCity' => 'Expansion City', 'teamName' => 'Owls']),
        'Unknown team falls back to teamCity + teamName'
    );

    $awayTokens = $syncUnit->buildTeamMatchTokens(['teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks']);
    $homeTokens = $syncUnit->buildTeamMatchTokens(['teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets']);
    assertTrue($syncUnit->eventNameMatchesGame('WES@LIN', $awayTokens, $homeTokens), 'Matches Away@Home abbreviation');
    assertTrue($syncUnit->eventNameMatchesGame('Long Island Nets vs Westchester Knicks', $awayTokens, $homeTokens), 'Matches Home vs Away format');
    echo "[PASS] Season detection, team resolution, and adoption name matching.\n";

    // 3. Integration: home & Nassau Coliseum filtering, dry-run, graphic import/repair, Low priority, WRHU+HAWC, adoption, EST/EDT
    $pdo = createTestPdo();
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                VALUES ('old_dummy.png', 'old_dummy.png', 'Old Dummy', 'image/png', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 100)");
    $oldAssetId = (int) $pdo->lastInsertId();

    // Corrupted system-imported graphic asset (should be repaired in-place on live sync)
    $corruptDisk = 'asset_corrupt_lin.png';
    file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . $corruptDisk, 'corrupted-lin-bytes');
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes)
                VALUES ('$corruptDisk', 'long_island_nets_wrhu.png', 'Old LIN Display', 'image/png', 'deadbeefdeadbeefdeadbeefdeadbeef', NULL, 19)");
    $linAssetId = (int) $pdo->lastInsertId();

    // Existing untracked WRHU + HAWC single-tag duplicate entries for WES @ LIN on Dec 17 (should adopt & merge)
    $pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
                VALUES ('Long Island Nets vs Westchester Knicks', '2026-12-17 00:00:00', '2026-12-17 02:30:00', $oldAssetId, 1, 0)");
    $adoptPrimaryId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptPrimaryId, 1)");

    $pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
                VALUES ('WES@LIN', '2026-12-17 00:00:00', '2026-12-17 02:30:00', $oldAssetId, 2, 0)");
    $adoptDupId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($adoptDupId, 2)");

    // Existing untracked event for an explicitly postponed home game (should be deleted)
    $pdo->exec("INSERT INTO events (event_name, start_time, end_time, asset_id, tag_id, priority)
                VALUES ('MNE@LIN', '2026-12-22 00:00:00', '2026-12-22 02:30:00', $oldAssetId, 1, 0)");
    $untrackedCancelledId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO event_tags (event_id, tag_id) VALUES ($untrackedCancelledId, 1)");

    $schedulePayload1 = [
        'leagueSchedule' => [
            'seasonYear' => '2026-27',
            'leagueId' => '20',
            'gameDates' => [
                [
                    'gameDate' => '2026-12-08T00:00:00Z',
                    'games' => [
                        // Past Nassau Coliseum home game -> skipped_past
                        [
                            'gameId' => '2052600169',
                            'gameStatus' => 3,
                            'gameStatusText' => 'Final',
                            'gameDateTimeUTC' => '2026-12-09T00:00:00Z',
                            'arenaName' => 'Nassau Veterans Memorial Coliseum',
                            'arenaCity' => 'Uniondale',
                            'arenaState' => 'NY',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709919, 'teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks'],
                        ],
                    ],
                ],
                [
                    'gameDate' => '2026-12-16T00:00:00Z',
                    'games' => [
                        // Future Nassau Coliseum home game (EST 7:00 PM -> 2026-12-17 00:00:00Z) -> adopts & merges duplicate
                        [
                            'gameId' => '2052600214',
                            'gameStatus' => 1,
                            'gameStatusText' => '7:00 pm ET',
                            'gameDateTimeUTC' => '2026-12-17T00:00:00Z',
                            'arenaName' => 'Nassau Veterans Memorial Coliseum',
                            'arenaCity' => 'Uniondale',
                            'arenaState' => 'NY',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709919, 'teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks'],
                        ],
                        // Away LIN game -> ignored
                        [
                            'gameId' => '2052600215',
                            'gameStatus' => 1,
                            'gameStatusText' => '7:00 pm ET',
                            'gameDateTimeUTC' => '2026-12-17T00:00:00Z',
                            'arenaName' => 'Total Mortgage Arena',
                            'arenaCity' => 'Bridgeport',
                            'arenaState' => 'CT',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709919, 'teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks'],
                            'awayTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                        ],
                        // Non-LIN game -> ignored
                        [
                            'gameId' => '2052600216',
                            'gameStatus' => 1,
                            'gameStatusText' => '7:00 pm ET',
                            'gameDateTimeUTC' => '2026-12-17T00:00:00Z',
                            'arenaName' => 'Chase Fieldhouse',
                            'arenaCity' => 'Wilmington',
                            'arenaState' => 'DE',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709909, 'teamTricode' => 'DEL', 'teamCity' => 'Delaware', 'teamName' => 'Blue Coats'],
                            'awayTeam' => ['teamId' => 1612709928, 'teamTricode' => 'CCG', 'teamCity' => 'Capital City', 'teamName' => 'Go-Go'],
                        ],
                    ],
                ],
                [
                    'gameDate' => '2026-12-21T00:00:00Z',
                    'games' => [
                        // Explicitly postponed home game -> deletes $untrackedCancelledId
                        [
                            'gameId' => '2052600240',
                            'gameStatus' => 1,
                            'gameStatusText' => 'PPD',
                            'gameDateTimeUTC' => '2026-12-22T00:00:00Z',
                            'arenaName' => 'Nassau Veterans Memorial Coliseum',
                            'arenaCity' => 'Uniondale',
                            'arenaState' => 'NY',
                            'postponedStatus' => 'Y',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709915, 'teamTricode' => 'MNE', 'teamCity' => 'Maine', 'teamName' => 'Celtics'],
                        ],
                    ],
                ],
                [
                    'gameDate' => '2027-01-08T00:00:00Z',
                    'games' => [
                        // Place Bell home game (Laval, QC) -> excluded by default, included when nassau_coliseum_only=false
                        [
                            'gameId' => '2022600109',
                            'gameStatus' => 1,
                            'gameStatusText' => '7:00 pm ET',
                            'gameDateTimeUTC' => '2027-01-09T00:00:00Z',
                            'arenaName' => 'Place Bell',
                            'arenaCity' => 'Laval',
                            'arenaState' => 'QC',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709920, 'teamTricode' => 'RAP', 'teamCity' => 'Raptors', 'teamName' => '905'],
                        ],
                    ],
                ],
                [
                    'gameDate' => '2027-03-16T00:00:00Z',
                    'games' => [
                        // EDT Nassau Coliseum home game (7:00 PM EDT -> 2027-03-16T23:00:00Z) -> 22:45 UTC to 01:15 UTC next day
                        [
                            'gameId' => '2022600480',
                            'gameStatus' => 1,
                            'gameStatusText' => '7:00 pm ET',
                            'gameDateTimeUTC' => '2027-03-16T23:00:00Z',
                            'arenaName' => 'Nassau Veterans Memorial Coliseum',
                            'arenaCity' => 'Uniondale',
                            'arenaState' => 'NY',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709919, 'teamTricode' => 'WES', 'teamCity' => 'Westchester', 'teamName' => 'Knicks'],
                        ],
                    ],
                ],
                [
                    'gameDate' => '2027-03-27T00:00:00Z',
                    'games' => [
                        // Second future Nassau Coliseum home game (to test removal later)
                        [
                            'gameId' => '2022600549',
                            'gameStatus' => 1,
                            'gameStatusText' => '6:00 pm ET',
                            'gameDateTimeUTC' => '2027-03-27T22:00:00Z',
                            'arenaName' => 'Nassau Veterans Memorial Coliseum',
                            'arenaCity' => 'Uniondale',
                            'arenaState' => 'NY',
                            'postponedStatus' => 'N',
                            'isNeutral' => false,
                            'homeTeam' => ['teamId' => 1612709921, 'teamTricode' => 'LIN', 'teamCity' => 'Long Island', 'teamName' => 'Nets'],
                            'awayTeam' => ['teamId' => 1612709932, 'teamTricode' => 'MCC', 'teamCity' => 'Motor City', 'teamName' => 'Cruise'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $fetcher1 = static function (string $url) use ($schedulePayload1): string {
        return json_encode($schedulePayload1);
    };
    $sync = new LongIslandNetsSync($pdo, $config, $fetcher1, $fixedClock);

    // Check Place Bell override option in parseGames
    $parsedAllVenues = $sync->parseGames($sync->parseSchedulePayload($schedulePayload1)['games_by_id'], 15, 150, 1, false);
    assertTrue(isset($parsedAllVenues['desired']['2022600109']), 'Place Bell included when nassau_coliseum_only=false');

    // Fresh DB dry-run must not create external_event_sync or mutate DB/disk
    $dryRes = $sync->sync(['dry_run' => true, 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(2, $dryRes['created'], 'Dry-run previews 2 creates (2022600480, 2022600549)');
    assertSame(1, $dryRes['adopted'], 'Dry-run previews 1 adoption (2052600214)');
    assertSame(1, $dryRes['merged_duplicates'], 'Dry-run previews 1 merged duplicate');
    assertSame(1, $dryRes['deleted'], 'Dry-run previews 1 cancelled untracked deletion');
    assertSame(1, $dryRes['skipped_past'], 'Dry-run previews 1 past game skipped');
    assertSame(true, $dryRes['asset_imported'], 'Dry-run previews repairing corrupted graphic');
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='external_event_sync'")->fetchColumn(), 'Dry-run does not create external_event_sync');
    assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM events")->fetchColumn(), 'Dry-run leaves events untouched');
    assertSame('corrupted-lin-bytes', file_get_contents($uploadsDir . DIRECTORY_SEPARATOR . $corruptDisk), 'Dry-run leaves corrupted file untouched');
    echo "[PASS] Dry-run previews changes without DB or file mutations.\n";

    // Live Run 1
    $res1 = $sync->sync(['graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(2, $res1['created'], 'Run 1 creates 2 new Nassau Coliseum events');
    assertSame(1, $res1['adopted'], 'Run 1 adopts 1 pre-existing event');
    assertSame(1, $res1['merged_duplicates'], 'Run 1 merges 1 single-tag duplicate');
    assertSame(1, $res1['deleted'], 'Run 1 deletes 1 postponed untracked event');
    assertSame(1, $res1['skipped_past'], 'Run 1 skips 1 past game');
    assertSame($linAssetId, $res1['asset_id'], 'Run 1 repairs and reuses LIN graphic asset');

    // Verify repaired asset file, metadata, and WRHU+HAWC asset_tags
    $repairedAsset = $pdo->query("SELECT * FROM assets WHERE id = $linAssetId")->fetch(PDO::FETCH_ASSOC);
    assertSame(md5_file($graphicPath), $repairedAsset['md5_hash'], 'LIN asset md5_hash repaired in place');
    assertSame(filesize($graphicPath), (int) $repairedAsset['size_bytes'], 'LIN asset size_bytes repaired in place');
    assertSame("\x89PNG\r\n\x1a\n", file_get_contents($uploadsDir . DIRECTORY_SEPARATOR . $repairedAsset['filename_disk'], false, null, 0, 8), 'Repaired asset file has valid PNG header');
    $assetTags = $pdo->query("SELECT tag_id FROM asset_tags WHERE asset_id = $linAssetId ORDER BY tag_id ASC")->fetchAll(PDO::FETCH_COLUMN);
    assertSame([1, 2], array_map('intval', $assetTags), 'LIN graphic tagged to WRHU (1) and HAWC (2)');

    // Verify adopted Dec 16 game (EST): Low priority=1, 15m pregame, 150m duration, WRHU+HAWC tags
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE id = $adoptDupId")->fetchColumn(), 'Duplicate WES@LIN event merged/deleted');
    $dec16Row = $pdo->query("SELECT * FROM events WHERE id = $adoptPrimaryId")->fetch(PDO::FETCH_ASSOC);
    assertSame('Westchester Knicks @ Long Island Nets', $dec16Row['event_name'], 'Adopted event renamed to Away @ Home');
    assertSame('2026-12-16 23:45:00', $dec16Row['start_time'], 'EST start shifted 15 min earlier');
    assertSame('2026-12-17 02:15:00', $dec16Row['end_time'], 'EST duration set to 2.5 hours (150 min)');
    assertSame(1, (int) $dec16Row['priority'], 'Priority set to Low (1)');
    assertSame(1, (int) $dec16Row['tag_id'], 'Primary tag_id set to WRHU (1)');
    assertSame($linAssetId, (int) $dec16Row['asset_id'], 'Asset set to LIN graphic');
    $dec16Tags = $pdo->query("SELECT tag_id FROM event_tags WHERE event_id = $adoptPrimaryId ORDER BY tag_id ASC")->fetchAll(PDO::FETCH_COLUMN);
    assertSame([1, 2], array_map('intval', $dec16Tags), 'Event tagged to WRHU and HAWC');

    // Verify Place Bell (2022600109) was excluded
    $placeBellCount = (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync WHERE external_id = '2022600109'")->fetchColumn();
    assertSame(0, $placeBellCount, 'Place Bell home game excluded by default');

    // Verify EDT game (2022600480): 7:00 PM EDT (23:00 UTC) -> 22:45 UTC to 01:15 UTC next day
    $edtRow = $pdo->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = '2022600480'")->fetch(PDO::FETCH_ASSOC);
    assertSame('2027-03-16 22:45:00', $edtRow['start_time'], 'EDT game starts 15 min before 23:00 UTC');
    assertSame('2027-03-17 01:15:00', $edtRow['end_time'], 'EDT game ends 2.5 hours later');
    assertSame(1, (int) $edtRow['priority'], 'EDT game priority is Low (1)');
    echo "[PASS] Live sync, graphic repair, Low priority, WRHU+HAWC tags, Place Bell filter, and EST/EDT timing.\n";

    // 4. Idempotency check
    $res2 = $sync->sync(['graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(0, $res2['created'], 'Repeat run creates 0 events');
    assertSame(0, $res2['updated'], 'Repeat run updates 0 events');
    assertSame(0, $res2['adopted'], 'Repeat run adopts 0 events');
    assertSame(0, $res2['deleted'], 'Repeat run deletes 0 events');
    assertSame(3, $res2['unchanged'], 'Repeat run leaves all 3 tracked events unchanged');
    assertSame(false, $res2['asset_imported'], 'Repeat run does not re-import asset');
    echo "[PASS] Idempotent repeat run.\n";

    // 5. Reschedule, TBD, venue relocation to Place Bell, and removed game
    $schedulePayload2 = $schedulePayload1;
    // Move Dec 16 game (gameDates[1].games[0]) 1 hour later
    $schedulePayload2['leagueSchedule']['gameDates'][1]['games'][0]['gameDateTimeUTC'] = '2026-12-17T01:00:00Z';
    // Relocate Mar 16 game (gameDates[4].games[0]) to Place Bell (should delete tracked event!)
    $schedulePayload2['leagueSchedule']['gameDates'][4]['games'][0]['arenaName'] = 'Place Bell';
    $schedulePayload2['leagueSchedule']['gameDates'][4]['games'][0]['arenaCity'] = 'Laval';
    $schedulePayload2['leagueSchedule']['gameDates'][4]['games'][0]['arenaState'] = 'QC';
    // Remove Mar 27 game (gameDates[5]) completely from schedule (should delete tracked event!)
    unset($schedulePayload2['leagueSchedule']['gameDates'][5]);
    $schedulePayload2['leagueSchedule']['gameDates'] = array_values($schedulePayload2['leagueSchedule']['gameDates']);

    $fetcher2 = static function (string $url) use ($schedulePayload2): string {
        return json_encode($schedulePayload2);
    };
    $sync2 = new LongIslandNetsSync($pdo, $config, $fetcher2, $fixedClock);
    $res3 = $sync2->sync(['graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);

    assertSame(0, $res3['created'], 'Run 3 creates 0 events');
    assertSame(1, $res3['updated'], 'Run 3 updates moved Dec 16 game in place');
    assertSame(2, $res3['deleted'], 'Run 3 deletes relocated Place Bell game and removed Mar 27 game');

    $movedRow = $pdo->query("SELECT * FROM events WHERE id = $adoptPrimaryId")->fetch(PDO::FETCH_ASSOC);
    assertSame('2026-12-17 00:45:00', $movedRow['start_time'], 'Rescheduled Dec 16 game updated start time in place');
    assertSame('2026-12-17 03:15:00', $movedRow['end_time'], 'Rescheduled Dec 16 game updated end time in place');
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), 'Only 1 tracked event remains');
    echo "[PASS] Rescheduled update in place, venue relocation deletion, and removed-game deletion.\n";

    // 6. Past-event protection and network-failure rollback safety
    $laterClock = static function (): DateTimeImmutable {
        return new DateTimeImmutable('2026-12-18 05:00:00', new DateTimeZone('UTC'));
    };
    $emptySeasonFetcher = static function (): string {
        return json_encode([
            'leagueSchedule' => [
                'seasonYear' => '2026-27',
                'leagueId' => '20',
                'gameDates' => [],
            ],
        ]);
    };
    $syncPast = new LongIslandNetsSync($pdo, $config, $emptySeasonFetcher, $laterClock);
    $res4 = $syncPast->sync(['season' => '2026-27', 'graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    assertSame(0, $res4['deleted'], 'Past Dec 16 event is never deleted even when schedule is empty');
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE id = $adoptPrimaryId")->fetchColumn(), 'Past event remains in events table');

    $failingFetcher = static function (): string {
        throw new RuntimeException('Simulated stats.gleague.nba.com timeout');
    };
    $syncFail = new LongIslandNetsSync($pdo, $config, $failingFetcher, $fixedClock);
    $threwNet = false;
    try {
        $syncFail->sync(['graphics_dir' => $graphicsDir, 'uploads_dir' => $uploadsDir]);
    } catch (RuntimeException $e) {
        $threwNet = true;
    }
    assertTrue($threwNet, 'Network failure throws RuntimeException');
    assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM external_event_sync")->fetchColumn(), 'Network failure preserves existing DB state');
    echo "[PASS] Past-event protection and network-failure rollback safety.\n";

    echo "\nALL TESTS PASSED.\n";
} finally {
    removeDirRecursive($uploadsDir);
}
