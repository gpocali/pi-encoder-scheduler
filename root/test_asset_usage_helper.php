<?php
/**
 * Unit tests for AssetUsageHelper.
 * Run with: php root/test_asset_usage_helper.php
 */

declare(strict_types=1);

require_once __DIR__ . '/admin/includes/AssetUsageHelper.php';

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

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

// 1. normalizeEvents: ordering, schedule formatting in America/New_York, edit_url, and malformed date handling
$recurRows = [
    [
        'id' => 12,
        'event_name' => 'zebra Show',
        'start_time' => '14:30:00',
        'recurrence_type' => 'daily',
        'recurrence_days' => '',
        'end_date' => null,
    ],
    [
        'id' => 5,
        'event_name' => 'Alpha Morning',
        'start_time' => '09:05:00',
        'recurrence_type' => 'weekly',
        'recurrence_days' => '1,3,5',
        'end_date' => '2026-12-31',
    ],
    [
        'id' => 3,
        'event_name' => 'alpha morning',
        'start_time' => '08:00:00',
        'recurrence_type' => 'weekly',
        'recurrence_days' => '2',
        'end_date' => 'not-a-date',
    ],
];

$singleRows = [
    [
        'id' => 20,
        'event_name' => 'Evening Broadcast',
        // 2026-07-15 23:00:00 UTC -> EDT (-04:00) = Jul 15, 2026 7:00 PM to Jul 16, 2026 1:00 AM
        'start_time' => '2026-07-15 23:00:00',
        'end_time' => '2026-07-16 05:00:00',
    ],
    [
        'id' => 10,
        'event_name' => 'Hofstra vs. Stony Brook',
        // 2026-01-10 19:00:00 UTC -> EST (-05:00) = Jan 10, 2026 2:00 PM - 4:30 PM
        'start_time' => '2026-01-10 19:00:00',
        'end_time' => '2026-01-10 21:30:00',
    ],
    [
        'id' => 11,
        'event_name' => 'Start Only Event',
        'start_time' => '2026-01-10 19:00:00',
        'end_time' => '',
    ],
    [
        'id' => 99,
        'event_name' => 'Malformed Timestamp Show',
        'start_time' => 'not-a-timestamp',
        'end_time' => 'also-bad',
    ],
];

$normalized = AssetUsageHelper::normalizeEvents($recurRows, $singleRows);
assertSame(7, count($normalized), 'normalizeEvents returns all recurring and single rows');

// Recurring events first, case-insensitive name asc then id asc
assertSame('recurring', $normalized[0]['type'], 'First item is recurring');
assertSame(3, $normalized[0]['id'], 'Tie-break by smaller id first for case-insensitive equal names');
assertSame('Weekly (Tue) · 8:00 AM', $normalized[0]['schedule_summary'], 'Malformed recurring end_date is ignored gracefully');
assertSame('edit_event.php?show=alpha%20morning&edit_entry=recur_3', $normalized[0]['edit_url'], 'Recurring edit_url format');

assertSame(5, $normalized[1]['id'], 'Second recurring item is id 5');
assertSame('Weekly (Mon, Wed, Fri) · 9:05 AM · until Dec 31, 2026', $normalized[1]['schedule_summary'], 'Recurring weekly summary with end_date');

assertSame(12, $normalized[2]['id'], 'Third recurring item is zebra Show');
assertSame('Daily · 2:30 PM', $normalized[2]['schedule_summary'], 'Daily recurring summary');

// Single events next, sorted by start_time asc then id asc
assertSame('single', $normalized[3]['type'], 'Single events follow recurring events');
assertSame(10, $normalized[3]['id'], 'Earlier start_time and lower id first');
assertSame('Jan 10, 2026 · 2:00 PM – 4:30 PM', $normalized[3]['schedule_summary'], 'Same-day single event formatted in America/New_York');
assertSame('edit_event.php?show=Hofstra%20vs.%20Stony%20Brook&edit_entry=event_10', $normalized[3]['edit_url'], 'Single edit_url format');

assertSame(11, $normalized[4]['id'], 'Tie-break on same start_time puts id 11 after id 10');
assertSame('Jan 10, 2026 · 2:00 PM', $normalized[4]['schedule_summary'], 'Single event without end_time');

assertSame(20, $normalized[5]['id'], 'Cross-midnight EDT event');
assertSame('Jul 15, 2026 7:00 PM – Jul 16, 2026 1:00 AM', $normalized[5]['schedule_summary'], 'Multi-day single event includes both dates in EDT');

assertSame(99, $normalized[6]['id'], 'Malformed single timestamp is last alphabetically/lexicographically');
assertSame('', $normalized[6]['schedule_summary'], 'Malformed single timestamp degrades to empty string');

// Fallback edit_url edge cases
$edgeNormalized = AssetUsageHelper::normalizeEvents(
    [['id' => 7, 'event_name' => '', 'recurrence_type' => 'daily', 'start_time' => 'bad-time']],
    [['id' => 0, 'event_name' => 'No Id', 'start_time' => '2026-01-10 19:00:00']]
);
assertSame('edit_event.php?id=recur_7', $edgeNormalized[0]['edit_url'], 'Fallback recurring edit_url when name is empty');
assertSame('', $edgeNormalized[1]['edit_url'], 'Empty edit_url when id is 0');

// 2. condenseForCard: 0, 1, 2, 3, 4, 10 items
$makeItems = static function (int $count): array {
    $items = [];
    for ($i = 1; $i <= $count; $i++) {
        $items[] = [
            'type' => 'single',
            'id' => $i,
            'event_name' => "Event $i",
            'label' => "Event $i (Single)",
            'schedule_summary' => '',
            'edit_url' => "edit_event.php?show=Event%20$i&edit_entry=event_$i",
        ];
    }
    return $items;
};

$c0 = AssetUsageHelper::condenseForCard($makeItems(0));
assertSame(0, count($c0['visible']), '0 events -> 0 visible');
assertSame(0, $c0['hidden_count'], '0 events -> 0 hidden');
assertSame(0, $c0['total_count'], '0 events -> 0 total');

$c1 = AssetUsageHelper::condenseForCard($makeItems(1));
assertSame(1, count($c1['visible']), '1 event -> 1 visible');
assertSame(0, $c1['hidden_count'], '1 event -> 0 hidden');

$c2 = AssetUsageHelper::condenseForCard($makeItems(2));
assertSame(2, count($c2['visible']), '2 events -> 2 visible');
assertSame(0, $c2['hidden_count'], '2 events -> 0 hidden');

$c3 = AssetUsageHelper::condenseForCard($makeItems(3));
assertSame(3, count($c3['visible']), '3 events -> 3 visible');
assertSame(0, $c3['hidden_count'], '3 events -> 0 hidden (no +1 more waste)');

$c4 = AssetUsageHelper::condenseForCard($makeItems(4));
assertSame(2, count($c4['visible']), '4 events -> 2 visible + "+2 more" line');
assertSame(2, $c4['hidden_count'], '4 events -> 2 hidden');
assertSame(4, $c4['total_count'], '4 events -> 4 total');

$c10 = AssetUsageHelper::condenseForCard($makeItems(10));
assertSame(2, count($c10['visible']), '10 events -> 2 visible');
assertSame(8, $c10['hidden_count'], '10 events -> 8 hidden');
assertSame(10, $c10['total_count'], '10 events -> 10 total');

$cCustom = AssetUsageHelper::condenseForCard($makeItems(5), 0);
assertSame(1, count($cCustom['visible']), 'maxLines < 1 clamps to 1 visible');
assertSame(4, $cCustom['hidden_count'], 'maxLines < 1 leaves 4 hidden');

// 3. buildSearchText covers all uncondensed events
assertSame('', AssetUsageHelper::buildSearchText([]), 'Empty events -> empty search string');
$search10 = AssetUsageHelper::buildSearchText($makeItems(10));
assertTrue(strpos($search10, 'Event 10 (Single)') !== false, 'buildSearchText includes hidden events');
assertTrue(strpos($search10, 'Event 1 (Single)') !== false, 'buildSearchText includes visible events');

// 4. buildProtectionTooltip
assertSame('', AssetUsageHelper::buildProtectionTooltip(null, []), 'Unprotected asset returns empty tooltip');
assertSame('', AssetUsageHelper::buildProtectionTooltip('  ', []), 'Whitespace-only default tags returns empty tooltip');
assertSame(
    'Cannot delete: Default Asset (WRHU)',
    AssetUsageHelper::buildProtectionTooltip('WRHU', []),
    'Default-only protection tooltip'
);
assertSame(
    'Cannot delete: Assigned to Event 1 (Single), Event 2 (Single), Event 3 (Single)',
    AssetUsageHelper::buildProtectionTooltip(null, $makeItems(3)),
    'Tooltip with <= 5 events lists all'
);
assertSame(
    'Cannot delete: Assigned to Event 1 (Single), Event 2 (Single), Event 3 (Single), Event 4 (Single), Event 5 (Single)',
    AssetUsageHelper::buildProtectionTooltip('', $makeItems(5)),
    'Tooltip with exactly 5 events lists all without +more'
);
assertSame(
    'Cannot delete: Default Asset (WRHU, HAWC); Assigned to Event 1 (Single), Event 2 (Single), Event 3 (Single), Event 4 (Single), Event 5 (Single) (+4 more)',
    AssetUsageHelper::buildProtectionTooltip('WRHU, HAWC', $makeItems(9)),
    'Tooltip with default and > 5 events caps at 5 and appends (+N more)'
);

echo "All AssetUsageHelper tests passed.\n";
