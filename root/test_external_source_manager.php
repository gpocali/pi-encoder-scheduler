<?php
/**
 * Integration and unit tests for ExternalSourceRegistry, ExternalSourceSyncEngine,
 * ExternalSourceManager, and the adapted sports source plugins.
 *
 * Run with: php root/test_external_source_manager.php
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/TestDbHelper.php';
require_once __DIR__ . '/includes/external_sources/ExternalSourceManager.php';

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
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ext_mgr_test_' . uniqid();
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
 * Custom sample external source plugin used to test extensibility and every schema field type.
 */
class InlineTestFeedSource extends AbstractExternalSource
{
    public function getMetadata(): array
    {
        return [
            'id' => 'custom_test_feed',
            'name' => 'Custom Test Feed',
            'description' => 'Inline test plugin exercising all schema field types.',
            'category' => 'Custom Feeds',
            'icon' => 'bi-rss',
            'default_enabled' => true,
            'default_interval_minutes' => 60,
            'version' => '1.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        return [
            [
                'key' => 'priority',
                'type' => 'priority',
                'label' => 'Priority',
                'group' => 'Event Integration',
                'default' => 1,
            ],
            [
                'key' => 'tags',
                'type' => 'tags',
                'label' => 'Tags',
                'group' => 'Event Integration',
                'default' => ['WRHU'],
                'required' => true,
            ],
            [
                'key' => 'fallback_tag',
                'type' => 'tag_single',
                'label' => 'Fallback Tag',
                'group' => 'Event Integration',
                'default' => 'HAWC',
            ],
            [
                'key' => 'asset_id',
                'type' => 'asset',
                'label' => 'Asset',
                'group' => 'Associated Assets',
                'default' => null,
            ],
            [
                'key' => 'categories',
                'type' => 'asset_map',
                'label' => 'Categories',
                'group' => 'Associated Assets',
                'items' => [
                    'talk' => ['label' => 'Talk Show', 'default_duration' => 60],
                ],
            ],
            [
                'key' => 'duration_minutes',
                'type' => 'number',
                'label' => 'Duration',
                'group' => 'Feed Options',
                'default' => 90,
                'min' => 15,
                'max' => 300,
            ],
            [
                'key' => 'include_specials',
                'type' => 'boolean',
                'label' => 'Include Specials',
                'group' => 'Feed Options',
                'default' => false,
            ],
            [
                'key' => 'mode',
                'type' => 'select',
                'label' => 'Mode',
                'group' => 'Feed Options',
                'options' => ['live' => 'Live', 'replay' => 'Replay'],
                'default' => 'live',
            ],
            [
                'key' => 'regions',
                'type' => 'multiselect',
                'label' => 'Regions',
                'group' => 'Feed Options',
                'options' => ['ny' => 'New York', 'li' => 'Long Island'],
                'default' => ['ny'],
                'required' => true,
            ],
            [
                'key' => 'endpoint',
                'type' => 'text',
                'label' => 'Endpoint',
                'group' => 'Feed Options',
                'default' => 'https://example.invalid/feed.json',
                'required' => true,
            ],
        ];
    }

    public function fetchNormalizedSchedule(array $settings, array $context = []): array
    {
        $raw = $this->httpGet((string) $settings['endpoint'], $context);
        $items = json_decode($raw, true);
        if (!is_array($items)) {
            throw new RuntimeException('Invalid JSON from custom test feed.');
        }

        $tzUtc = new DateTimeZone('UTC');
        $events = [];
        $cancelledIds = [];

        foreach ($items as $row) {
            $extId = (string) ($row['id'] ?? '');
            if ($extId === '') {
                continue;
            }
            if (!empty($row['cancelled'])) {
                $cancelledIds[$extId] = true;
                continue;
            }
            if (!empty($row['is_special']) && empty($settings['include_specials'])) {
                continue;
            }

            $startUtc = (new DateTimeImmutable((string) $row['start_utc'], $tzUtc))->setTimezone($tzUtc);
            $dur = (int) ($settings['categories']['talk']['duration_minutes'] ?? $settings['duration_minutes']);
            $endUtc = $startUtc->modify("+{$dur} minutes");
            $catAsset = $settings['categories']['talk']['asset_id'] ?? null;
            $effectiveAssetId = $catAsset ?: $settings['asset_id'];

            $events[] = [
                'external_id' => $extId,
                'event_name' => $this->truncateEventName((string) $row['title']),
                'start_time' => $startUtc->format('Y-m-d H:i:s'),
                'end_time' => $endUtc->format('Y-m-d H:i:s'),
                'tag_names' => $settings['tags'],
                'priority' => (int) $settings['priority'],
                'category_key' => 'talk',
                'asset' => ['asset_id' => (int) $effectiveAssetId],
                'adopt' => ['mode' => 'exact'],
            ];
        }

        return [
            'events' => $events,
            'cancelled_ids' => $cancelledIds,
            'window_start_utc' => '2026-12-09 00:00:00',
            'window_end_utc' => '2026-12-20 00:00:00',
            'feed_total_count' => count($items),
            'required_tags' => $settings['tags'],
        ];
    }
}

/**
 * Second inline source that intentionally throws to test error isolation in runDueSources().
 */
class FailingTestFeedSource extends AbstractExternalSource
{
    public function getMetadata(): array
    {
        return [
            'id' => 'failing_test_feed',
            'name' => 'Failing Test Feed',
            'description' => 'Always fails to verify error isolation.',
            'category' => 'Custom Feeds',
            'icon' => 'bi-exclamation-octagon',
            'default_enabled' => true,
            'default_interval_minutes' => 30,
            'version' => '1.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        return [];
    }

    public function fetchNormalizedSchedule(array $settings, array $context = []): array
    {
        throw new RuntimeException('Simulated upstream 503 failure');
    }
}

$uploadsDir = makeTempDir();

try {
    // 1. Registry auto-discovery of built-in sports sources
    $registry = new ExternalSourceRegistry();
    $allSources = $registry->getAll();
    assertTrue(isset($allSources['gohofstra']), 'Auto-discovers gohofstra');
    assertTrue(isset($allSources['nhl_nyi']), 'Auto-discovers nhl_nyi');
    assertTrue(isset($allSources['gleague_lin']), 'Auto-discovers gleague_lin');
    foreach ($allSources as $id => $src) {
        $meta = $src->getMetadata();
        assertSame($id, $meta['id'], "Metadata ID matches key for $id");
        assertTrue(!empty($src->getSettingsSchema()), "Settings schema is non-empty for $id");
    }
    echo "[PASS] Auto-discovery and schema validation for built-in sports plugins.\n";

    // 2. End-to-end extensibility, settings validation, dry-run, live upsert, config-change update, cancellation, past protection
    $pdo = TestDbHelper::createIsolatedSchedulerDb(true);
    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                VALUES ('asset_a.png', 'asset_a.png', 'Graphic A', 'image/png', '11111111111111111111111111111111', 100)");
    $assetAId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                VALUES ('asset_b.png', 'asset_b.png', 'Graphic B', 'image/png', '22222222222222222222222222222222', 100)");
    $assetBId = (int) $pdo->lastInsertId();

    $clockTime = '2026-12-09 18:00:00';
    $clock = static function () use (&$clockTime): DateTimeImmutable {
        return new DateTimeImmutable($clockTime, new DateTimeZone('UTC'));
    };

    $customRegistry = new ExternalSourceRegistry();
    $customSource = new InlineTestFeedSource();
    $customRegistry->register($customSource);

    $manager = new ExternalSourceManager($pdo, $customRegistry, null, $clock);
    $manager->ensureSchema();
    $manager->syncRegistryWithDb();

    // Verify schema validation clamps/normalizes out-of-range settings
    $validated = $customSource->validateAndNormalizeSettings([
        'priority' => 99,
        'tags' => ['WRHU', 'WRHU', 'SPEV'],
        'duration_minutes' => 5,
        'include_specials' => 'true',
        'mode' => 'invalid_choice',
        'regions' => ['li', 'unknown'],
        'categories' => ['talk' => ['duration_minutes' => 9999, 'asset_id' => $assetAId]],
    ]);
    assertSame(3, $validated['priority'], 'Priority clamped to 3');
    assertSame(['WRHU', 'SPEV'], $validated['tags'], 'Tags deduplicated');
    assertSame(15, $validated['duration_minutes'], 'Number clamped to min 15');
    assertSame(true, $validated['include_specials'], 'Boolean parsed from string true');
    assertSame('live', $validated['mode'], 'Invalid select falls back to default');
    assertSame(['li'], $validated['regions'], 'Multiselect filters invalid options');
    assertSame(720, $validated['categories']['talk']['duration_minutes'], 'asset_map duration clamped to max 720');

    // Save initial config
    $savedState = $manager->saveSourceConfig('custom_test_feed', true, 5, [
        'priority' => 1,
        'tags' => ['WRHU'],
        'asset_id' => $assetAId,
        'include_specials' => false,
        'categories' => ['talk' => ['duration_minutes' => 90, 'asset_id' => null]],
    ]);
    assertSame(15, $savedState['interval_minutes'], 'Interval clamped to minimum 15 minutes');
    assertSame('2026-12-09 18:00:00', $savedState['next_run_at'], 'New enabled source is due immediately');

    $feedItems1 = [
        ['id' => 'past-1', 'title' => 'Past Event', 'start_utc' => '2026-12-09 10:00:00'],
        ['id' => 'ev-1', 'title' => 'Main Broadcast', 'start_utc' => '2026-12-10 20:00:00'],
        ['id' => 'ev-2', 'title' => 'Special Broadcast', 'start_utc' => '2026-12-11 20:00:00', 'is_special' => true],
    ];
    $fetcher1 = static function () use (&$feedItems1): string {
        return json_encode($feedItems1);
    };

    // Dry-run must not create events or advance next_run_at
    $dryRes = $manager->runSource('custom_test_feed', [
        'dry_run' => true,
        'http_fetcher' => $fetcher1,
        'triggered_by' => 'tester',
    ]);
    assertSame(1, $dryRes['summary']['created'], 'Dry-run previews 1 created event');
    assertSame(1, $dryRes['summary']['skipped_past'], 'Dry-run skips 1 past event');
    assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM events")->fetchColumn(), 'Dry-run inserts 0 events');
    $stateAfterDry = $manager->getSourceState('custom_test_feed');
    assertSame(null, $stateAfterDry['last_run_at'], 'Dry-run does not update last_run_at');
    assertSame('2026-12-09 18:00:00', $stateAfterDry['next_run_at'], 'Dry-run does not advance next_run_at');

    // Live run creates ev-1
    $liveRes1 = $manager->runSource('custom_test_feed', [
        'http_fetcher' => $fetcher1,
        'triggered_by' => 'tester',
    ]);
    assertSame(1, $liveRes1['summary']['created'], 'Live run creates 1 event');
    assertSame('2026-12-09 18:15:00', $liveRes1['state']['next_run_at'], 'Live run schedules next_run_at +15m');
    assertSame(1, $liveRes1['state']['upcoming_event_count'], 'Upcoming synced event count is 1');

    $upcoming = $manager->getUpcomingSyncedEvents('custom_test_feed');
    assertSame(1, count($upcoming), 'getUpcomingSyncedEvents returns 1 event');
    assertSame('Main Broadcast', $upcoming[0]['event_name'], 'Upcoming event title matches');
    assertSame(['WRHU'], $upcoming[0]['tags'], 'Upcoming event tag matches');

    // Update UI config (priority 3, tags WRHU+HAWC, asset B, include_specials=true) -> updates ev-1 & creates ev-2
    $manager->saveSourceConfig('custom_test_feed', true, 30, [
        'priority' => 3,
        'tags' => ['WRHU', 'HAWC'],
        'asset_id' => $assetBId,
        'include_specials' => true,
        'categories' => ['talk' => ['duration_minutes' => 120, 'asset_id' => $assetBId]],
    ]);
    $liveRes2 = $manager->runSource('custom_test_feed', ['http_fetcher' => $fetcher1]);
    assertSame(1, $liveRes2['summary']['created'], 'Enabling include_specials creates ev-2');
    assertSame(1, $liveRes2['summary']['updated'], 'Changing config updates ev-1 in place');

    $ev1Row = $pdo->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.external_id = 'ev-1'")->fetch(PDO::FETCH_ASSOC);
    assertSame(3, (int) $ev1Row['priority'], 'ev-1 priority updated from UI config');
    assertSame($assetBId, (int) $ev1Row['asset_id'], 'ev-1 asset updated from UI config');
    assertSame('2026-12-10 22:00:00', $ev1Row['end_time'], 'ev-1 duration updated from UI asset_map config');

    // Cancel ev-2 -> deleted; advance clock past ev-1 -> past-event protection preserves ev-1 even if omitted
    $feedItems1[2]['cancelled'] = true;
    $liveRes3 = $manager->runSource('custom_test_feed', ['http_fetcher' => $fetcher1]);
    assertSame(1, $liveRes3['summary']['deleted'], 'Cancelled ev-2 is deleted');

    $clockTime = '2026-12-11 00:00:00';
    $feedItems1 = [];
    $liveRes4 = $manager->runSource('custom_test_feed', ['http_fetcher' => $fetcher1]);
    assertSame(0, $liveRes4['summary']['deleted'], 'Past/started ev-1 is protected from deletion');

    $history = $manager->getRunHistory('custom_test_feed', 10);
    assertSame(5, count($history), 'All 5 runs (1 dry-run + 4 live) recorded in external_source_runs');
    echo "[PASS] Extensible plugin validation, config updates, dry-run, live sync, and run history.\n";

    // 3. Interval scheduling, enable/disable, and error isolation in runDueSources()
    $pdoSched = TestDbHelper::createIsolatedSchedulerDb(true);
    $pdoSched->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                     VALUES ('asset_a.png', 'asset_a.png', 'Graphic A', 'image/png', '11111111111111111111111111111111', 100)");
    $schedAssetId = (int) $pdoSched->lastInsertId();

    $schedClockTime = '2026-12-09 18:00:00';
    $schedClock = static function () use (&$schedClockTime): DateTimeImmutable {
        return new DateTimeImmutable($schedClockTime, new DateTimeZone('UTC'));
    };

    $schedRegistry = new ExternalSourceRegistry();
    $schedRegistry->register(new InlineTestFeedSource());
    $schedRegistry->register(new FailingTestFeedSource());

    $schedManager = new ExternalSourceManager($pdoSched, $schedRegistry, null, $schedClock);
    $schedManager->ensureSchema();
    $schedManager->saveSourceConfig('custom_test_feed', true, 60, ['asset_id' => $schedAssetId]);

    $schedFetcher = static fn (): string => json_encode([
        ['id' => 's-1', 'title' => 'Scheduled Show', 'start_utc' => '2026-12-12 20:00:00'],
    ]);

    // Both due: failing_test_feed fails without aborting custom_test_feed
    $due1 = $schedManager->runDueSources(['http_fetcher' => $schedFetcher]);
    assertSame('error', $due1['failing_test_feed']['status'], 'Failing source reports error status');
    assertSame('success', $due1['custom_test_feed']['status'], 'Healthy source still runs despite sibling error');
    assertSame(1, $due1['custom_test_feed']['summary']['created'], 'Healthy source created 1 event');

    // Disable failing source; advance 20m -> custom_test_feed (interval 60m) is NOT due yet
    $schedManager->setEnabled('failing_test_feed', false);
    $schedClockTime = '2026-12-09 18:20:00';
    $due2 = $schedManager->runDueSources(['http_fetcher' => $schedFetcher]);
    assertSame(0, count($due2), 'No sources run when disabled or not yet due');

    // Advance past 60m interval -> custom_test_feed runs again
    $schedClockTime = '2026-12-09 19:05:00';
    $due3 = $schedManager->runDueSources(['http_fetcher' => $schedFetcher]);
    assertTrue(isset($due3['custom_test_feed']), 'Enabled source runs once interval elapses');
    assertTrue(!isset($due3['failing_test_feed']), 'Disabled source stays skipped');
    echo "[PASS] Interval scheduling, enable/disable toggling, and error isolation.\n";

    // 4. Integration tests for the 3 adapted sports plugins via ExternalSourceManager
    $pdoSports = TestDbHelper::createIsolatedSchedulerDb(true);
    $pdoSports->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                      VALUES ('nyi.jpg', 'Islanders-Powered-By-WRHU.jpg', 'Islanders-Powered-By-WRHU.jpg', 'image/jpeg', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 1000)");
    $nyiDefaultAsset = (int) $pdoSports->lastInsertId();

    $pdoSports->exec("INSERT INTO assets (filename_disk, filename_original, display_name, mime_type, md5_hash, size_bytes)
                      VALUES ('custom_override.png', 'custom_override.png', 'Custom Override', 'image/png', 'cccccccccccccccccccccccccccccccc', 1000)");
    $customOverrideAsset = (int) $pdoSports->lastInsertId();

    $sportsClock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-09 18:00:00', new DateTimeZone('UTC'));
    $sportsMgr = new ExternalSourceManager($pdoSports, new ExternalSourceRegistry(), null, $sportsClock);
    $sportsMgr->ensureSchema();
    $sportsMgr->syncRegistryWithDb();

    // 4a. Hofstra Sports with per-sport asset_map & priority override
    $hofstraState = $sportsMgr->getSourceState('gohofstra');
    $hofstraSettings = $hofstraState['settings'];
    $hofstraSettings['priority'] = 3; // Override default Medium(2) -> High(3)
    $hofstraSettings['sports_config']['mbball'] = [
        'duration_minutes' => 180,
        'asset_id' => $customOverrideAsset,
    ];
    $sportsMgr->saveSourceConfig('gohofstra', true, 1440, $hofstraSettings);

    $hofstraPayload = [
        [
            'date' => '2026-12-10T00:00:00',
            'events' => [
                [
                    'id' => 99001,
                    'date' => '2026-12-10T19:00:00',
                    'time' => '7 PM',
                    'noplay_text' => null,
                    'at_vs' => 'vs',
                    'sport' => ['shortname' => 'mbball', 'title' => "Men's Basketball"],
                    'opponent' => ['title' => 'Drexel'],
                    'media' => ['radio' => 'WRHU (88.7 FM)'],
                ],
            ],
        ],
    ];
    $hofstraRes = $sportsMgr->runSource('gohofstra', [
        'uploads_dir' => $uploadsDir,
        'http_fetcher' => static fn (): string => json_encode($hofstraPayload),
    ]);
    assertSame(1, $hofstraRes['summary']['created'], 'Hofstra manager run creates 1 event');
    $hRow = $pdoSports->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.source = 'gohofstra' AND s.external_id = '99001'")->fetch(PDO::FETCH_ASSOC);
    assertSame(3, (int) $hRow['priority'], 'Hofstra event uses overridden priority 3');
    assertSame($customOverrideAsset, (int) $hRow['asset_id'], 'Hofstra mbball event uses overridden custom asset');
    assertSame('2026-12-11 03:00:00', $hRow['end_time'], 'Hofstra mbball event uses overridden 180m duration');

    // 4b. NY Islanders with custom asset_id & game_types=[2] (excludes preseason)
    $sportsMgr->saveSourceConfig('nhl_nyi', true, 1440, [
        'priority' => 2,
        'tags' => ['WRHU', 'SPEV'],
        'asset_id' => $customOverrideAsset,
        'game_types' => ['2'],
    ]);
    $nyiPayload = [
        'currentSeason' => 20262027,
        'games' => [
            [
                'id' => 2026010001,
                'season' => 20262027,
                'gameType' => 1, // Preseason -> filtered out by game_types=['2']
                'startTimeUTC' => '2026-12-14T00:00:00Z',
                'gameScheduleState' => 'OK',
                'awayTeam' => ['abbrev' => 'NYR'],
                'homeTeam' => ['abbrev' => 'NYI'],
            ],
            [
                'id' => 2026020500,
                'season' => 20262027,
                'gameType' => 2,
                'startTimeUTC' => '2026-12-15T00:00:00Z',
                'gameScheduleState' => 'OK',
                'awayTeam' => ['abbrev' => 'BOS'],
                'homeTeam' => ['abbrev' => 'NYI'],
            ],
        ],
    ];
    $nyiRes = $sportsMgr->runSource('nhl_nyi', [
        'http_fetcher' => static fn (): string => json_encode($nyiPayload),
    ]);
    assertSame(1, $nyiRes['summary']['created'], 'Islanders manager run creates only regular-season game');
    $nyiRow = $pdoSports->query("SELECT e.* FROM events e JOIN external_event_sync s ON s.event_id = e.id WHERE s.source = 'nhl_nyi' AND s.external_id = '2026020500'")->fetch(PDO::FETCH_ASSOC);
    assertSame($customOverrideAsset, (int) $nyiRow['asset_id'], 'Islanders event uses UI asset override');
    assertSame(2, (int) $nyiRow['priority'], 'Islanders event uses UI priority override');

    // 4c. Long Island Nets with nassau_coliseum_only=false includes Place Bell
    $sportsMgr->saveSourceConfig('gleague_lin', true, 1440, [
        'nassau_coliseum_only' => false,
    ]);
    $linPayload = [
        'leagueSchedule' => [
            'seasonYear' => '2026-27',
            'gameDates' => [
                [
                    'gameDate' => '2027-01-08T00:00:00Z',
                    'games' => [
                        [
                            'gameId' => '2022600109',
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
            ],
        ],
    ];
    $linRes = $sportsMgr->runSource('gleague_lin', [
        'uploads_dir' => $uploadsDir,
        'http_fetcher' => static fn (): string => json_encode($linPayload),
    ]);
    assertSame(1, $linRes['summary']['created'], 'LIN manager run includes Place Bell when nassau_coliseum_only=false');
    echo "[PASS] Adapted Hofstra, Islanders, and Long Island Nets plugins work through ExternalSourceManager.\n";

    $elapsedMs = (int) round((microtime(true) - $testStartAt) * 1000);
    echo "\nALL EXTERNAL SOURCE MANAGER TESTS PASSED (MariaDB pdo_mysql, {$elapsedMs} ms).\n";
} finally {
    TestDbHelper::cleanupAll();
    removeDirRecursive($uploadsDir);
}
