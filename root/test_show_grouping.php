<?php
/**
 * Unit tests for ShowHelper (name-correlated Show grouping, update/delete plans).
 * Run with: php root/test_show_grouping.php
 */

declare(strict_types=1);

date_default_timezone_set('America/New_York');

require_once __DIR__ . '/admin/includes/ShowHelper.php';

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

// 1. normalizeShowName tests
assertSame('morning show', ShowHelper::normalizeShowName('  Morning Show  '), 'Trims and lowercases ASCII show name');
assertSame('morning show', ShowHelper::normalizeShowName('MORNING SHOW'), 'Case-insensitive normalization');
assertSame('', ShowHelper::normalizeShowName(" \t\n "), 'Whitespace-only normalizes to empty string');
if (function_exists('mb_strtolower')) {
    assertSame('café jazz', ShowHelper::normalizeShowName('  CAFÉ JAZZ '), 'UTF-8 lowercase normalization');
}

// 2. isRecurringSeriesEnded tests
assertSame(false, ShowHelper::isRecurringSeriesEnded(['start_date' => '2026-01-01', 'end_date' => null], '2026-06-01'), 'Open-ended series is active');
assertSame(false, ShowHelper::isRecurringSeriesEnded(['start_date' => '2026-01-01', 'end_date' => '2026-06-01'], '2026-06-01'), 'Series ending today is active');
assertSame(true, ShowHelper::isRecurringSeriesEnded(['start_date' => '2026-01-01', 'end_date' => '2026-05-31'], '2026-06-01'), 'Series ending yesterday is ended');
assertSame(true, ShowHelper::isRecurringSeriesEnded(['start_date' => '2026-06-10', 'end_date' => '2026-06-05'], '2026-06-01'), 'Series with end_date < start_date is ended');

// 3. formatRecurrenceSummary tests
assertSame('Daily', ShowHelper::formatRecurrenceSummary(['recurrence_type' => 'daily', 'recurrence_days' => '']), 'Daily summary');
assertSame('Weekly (Mon, Tue, Wed, Thu)', ShowHelper::formatRecurrenceSummary(['recurrence_type' => 'weekly', 'recurrence_days' => '1,2,3,4']), 'Weekly Mon-Thu summary');

// 4. groupListItemsIntoShows tests
$items = [
    [
        'id' => '10',
        'entry_key' => 'recur_10',
        'edit_id' => 'recur_10_0',
        'show_key' => 'morning drive',
        'is_series' => true,
        'is_exception' => false,
        'is_past' => false,
        'is_ended' => false,
        'status' => 'Recurring',
        'live_tags' => ['WRHU'],
        'priority' => 1,
        'prio_label' => 'Low',
        'prio_class' => 'p-1',
        'event_name' => 'Morning Drive',
        'tag_names' => 'WRHU',
        'tags_csv' => 'WRHU',
        'start_main' => '8:00 AM',
        'start_sub_lines' => ['Starts: 2026-01-05'],
        'end_main' => '10:00 AM',
        'end_sub_lines' => ['Weekly (Mon, Tue, Wed, Thu)'],
        'recurrence_summary' => 'Weekly (Mon, Tue, Wed, Thu)',
        'sort_time' => '2026-01-05 08:00:00',
        'asset_id' => 42,
        'filename_original' => 'morning_drive.png',
    ],
    [
        'id' => '11',
        'entry_key' => 'recur_11',
        'edit_id' => 'recur_11_0',
        'show_key' => 'morning drive',
        'is_series' => true,
        'is_exception' => false,
        'is_past' => false,
        'is_ended' => false,
        'status' => 'Recurring',
        'live_tags' => [],
        'priority' => 2,
        'prio_label' => 'Medium',
        'prio_class' => 'p-2',
        'event_name' => 'morning drive ',
        'tag_names' => 'HAWC',
        'tags_csv' => 'HAWC',
        'start_main' => '9:00 AM',
        'start_sub_lines' => ['Starts: 2026-01-09'],
        'end_main' => '11:00 AM',
        'end_sub_lines' => ['Weekly (Fri)'],
        'recurrence_summary' => 'Weekly (Fri)',
        'sort_time' => '2026-01-09 09:00:00',
        'asset_id' => 42,
        'filename_original' => 'morning_drive.png',
    ],
    [
        'id' => '99',
        'entry_key' => 'event_99',
        'edit_id' => '99',
        'show_key' => 'morning drive',
        'is_series' => false,
        'is_exception' => false,
        'is_past' => false,
        'is_ended' => false,
        'status' => 'Live',
        'live_tags' => ['SPEV'],
        'priority' => 3,
        'prio_label' => 'High',
        'prio_class' => 'p-3',
        'event_name' => 'Morning Drive',
        'tag_names' => 'SPEV',
        'tags_csv' => 'SPEV',
        'start_main' => 'Dec 14, 1:00 PM',
        'start_sub_lines' => [],
        'end_main' => 'Dec 14, 2:00 PM',
        'end_sub_lines' => [],
        'recurrence_summary' => 'One-off',
        'sort_time' => '2026-12-14 13:00:00',
        'asset_id' => 43,
        'filename_original' => 'morning_drive_special.png',
    ],
    [
        'id' => '50',
        'entry_key' => 'event_50',
        'edit_id' => '50',
        'show_key' => 'solo special',
        'is_series' => false,
        'is_exception' => false,
        'is_past' => true,
        'is_ended' => false,
        'status' => 'Past',
        'live_tags' => [],
        'priority' => 0,
        'prio_label' => 'Normal',
        'prio_class' => 'p-0',
        'event_name' => 'Solo Special',
        'tag_names' => 'WRHU',
        'tags_csv' => 'WRHU',
        'start_main' => 'Dec 1, 5:00 PM',
        'start_sub_lines' => [],
        'end_main' => 'Dec 1, 6:00 PM',
        'end_sub_lines' => [],
        'recurrence_summary' => 'One-off',
        'sort_time' => '2026-12-01 17:00:00',
        'asset_id' => 55,
        'filename_original' => 'solo_cover.png',
    ],
];

// All types
$showsAll = ShowHelper::groupListItemsIntoShows($items, 'all', '', 'start_time', 'asc', true);
assertSame(2, count($showsAll), 'Groups 4 entries into 2 shows');

$mdShow = null;
$soloShow = null;
foreach ($showsAll as $s) {
    if ($s['show_key'] === 'morning drive') $mdShow = $s;
    if ($s['show_key'] === 'solo special') $soloShow = $s;
}
assertTrue($mdShow !== null && $soloShow !== null, 'Both expected shows present');
assertSame(3, $mdShow['entry_count'], 'Morning Drive has 3 correlated entries');
assertSame(3, $mdShow['active_count'], 'Morning Drive has 3 active entries');
assertSame(0, $mdShow['past_count'], 'Morning Drive has 0 past entries');
assertSame(2, $mdShow['recurring_count'], 'Morning Drive has 2 recurring entries');
assertSame(1, $mdShow['one_off_count'], 'Morning Drive has 1 one-off entry');
assertSame('Live', $mdShow['status'], 'Morning Drive status is Live');
assertSame(['SPEV', 'WRHU'], $mdShow['live_tags'], 'Live tags aggregated across recurring and one-off entries');
assertSame(3, $mdShow['priority'], 'Show priority takes max across entries');
assertSame(true, $mdShow['has_mixed_priorities'], 'Detects mixed priorities');
assertSame('HAWC, SPEV, WRHU', $mdShow['tag_names'], 'Aggregates unique sorted tags across entries');
assertSame(true, $mdShow['has_mixed_assets'], 'Detects mixed graphics across entries');
assertSame(false, $mdShow['is_read_only'], 'Active show is not read-only');
assertSame('recur_10', $mdShow['entries'][0]['entry_key'], 'First live entry sorted first inside show');
assertSame('event_99', $mdShow['entries'][1]['entry_key'], 'Second live entry sorted before non-live recurring entry');
assertSame('recur_11', $mdShow['entries'][2]['entry_key'], 'Non-live recurring entry sorted after live entries');
assertSame('HAWC', $mdShow['entries'][2]['tag_names'], 'Unique tags preserved per child entry');

// Non-live earlier recurring vs live later one-off: live one-off must sort first
$liveVsNonLive = ShowHelper::groupListItemsIntoShows([
    [
        'id' => '1',
        'entry_key' => 'recur_1',
        'is_series' => true,
        'is_past' => false,
        'is_ended' => false,
        'status' => 'Recurring',
        'live_tags' => [],
        'priority' => 0,
        'event_name' => 'Late Night',
        'tag_names' => 'WRHU',
        'sort_time' => '2026-01-01 22:00:00',
        'asset_id' => 1,
        'filename_original' => 'ln.png',
    ],
    [
        'id' => '2',
        'entry_key' => 'event_2',
        'is_series' => false,
        'is_past' => false,
        'is_ended' => false,
        'status' => 'Live',
        'live_tags' => ['WRHU'],
        'priority' => 0,
        'event_name' => 'Late Night',
        'tag_names' => 'WRHU',
        'sort_time' => '2026-12-14 22:00:00',
        'asset_id' => 1,
        'filename_original' => 'ln.png',
    ],
]);
assertSame('event_2', $liveVsNonLive[0]['entries'][0]['entry_key'], 'Live one-off sorts ahead of non-live recurring entry');

assertSame(1, $soloShow['entry_count'], 'Solo Special has 1 entry');
assertSame(true, $soloShow['is_read_only'], 'Past-only show is read-only');
assertSame('Past', $soloShow['status'], 'Past-only show status is Past');

// Type filters
$showsRecurring = ShowHelper::groupListItemsIntoShows($items, 'recurring', '', 'start_time', 'asc', true);
assertSame(1, count($showsRecurring), 'Recurring filter leaves only Morning Drive');
assertSame(2, $showsRecurring[0]['entry_count'], 'Recurring filter keeps 2 recurring entries in Morning Drive');

$showsOneOff = ShowHelper::groupListItemsIntoShows($items, 'one_off', '', 'start_time', 'asc', true);
assertSame(2, count($showsOneOff), 'One-off filter keeps both shows with one-off entries');
assertSame(1, $showsOneOff[0]['entry_count'], 'One-off filter keeps only 1 one-off entry per show');

// Fuzzy search across child tags and alternate asset filename
$searchByTag = ShowHelper::groupListItemsIntoShows($items, 'all', 'hawc');
assertSame(1, count($searchByTag), 'Fuzzy search by child tag matches Morning Drive');
assertSame('morning drive', $searchByTag[0]['show_key'], 'Matched Morning Drive by HAWC tag');

$searchByAltAsset = ShowHelper::groupListItemsIntoShows($items, 'all', 'morning_drive_special');
assertSame(1, count($searchByAltAsset), 'Fuzzy search matches alternate child graphic filename');

// Sorting by name DESC and priority DESC
$sortedNameDesc = ShowHelper::groupListItemsIntoShows($items, 'all', '', 'name', 'desc', true);
assertSame('solo special', $sortedNameDesc[0]['show_key'], 'Sort name DESC puts Solo Special first');

$sortedPrioDesc = ShowHelper::groupListItemsIntoShows($items, 'all', '', 'priority', 'desc', true);
assertSame('morning drive', $sortedPrioDesc[0]['show_key'], 'Sort priority DESC puts Morning Drive (3) first');

// 5. computeRecurringUpdatePlan tests
// Case A: Series starting today -> no prior history -> in_place
$planSameDay = ShowHelper::computeRecurringUpdatePlan(
    ['start_date' => '2026-12-14', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => ''],
    '2026-12-14',
    '2026-12-14'
);
assertSame('in_place', $planSameDay['mode'], 'Series starting today updates in place');

// Case B: Weekly series starting 2026-12-10 (Thu) on Mondays only ('1'), today is 2026-12-13 (Sun) -> no Mondays in [Dec 10..Dec 12] -> in_place
$planNoPriorMatch = ShowHelper::computeRecurringUpdatePlan(
    ['start_date' => '2026-12-10', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '1'],
    '2026-12-13',
    '2026-12-13'
);
assertSame('in_place', $planNoPriorMatch['mode'], 'Weekly series with no prior matching weekday updates in place');

// Case C: Series started 2026-11-01 daily, today is 2026-12-14 -> must split
$planSplit = ShowHelper::computeRecurringUpdatePlan(
    ['start_date' => '2026-11-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => ''],
    '2026-12-14',
    '2026-12-14'
);
assertSame('split', $planSplit['mode'], 'Series with prior occurrences splits to preserve history');
assertSame('2026-12-13', $planSplit['old_end_date'], 'Old series ends yesterday');
assertSame('2026-12-14', $planSplit['new_start_date'], 'New series starts today');
assertSame('2026-12-14 05:00:00', $planSplit['exception_cutoff_utc'], 'Exception cutoff matches EST midnight in UTC');

// 6. computeRecurringDeletePlan tests
$delNoHistory = ShowHelper::computeRecurringDeletePlan(
    ['start_date' => '2026-12-20', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => ''],
    '2026-12-20 14:00:00',
    '2026-12-14'
);
assertSame(true, $delNoHistory['hard_delete'], 'Future-only series is hard deleted');

$delWithHistory = ShowHelper::computeRecurringDeletePlan(
    ['start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => ''],
    '2026-12-01 14:00:00',
    '2026-12-14'
);
assertSame(false, $delWithHistory['hard_delete'], 'Series with history is soft-ended');
assertSame('2026-12-13', $delWithHistory['new_end_date'], 'Series with history ends yesterday');

// 7. normalizeDescription and descriptionLength tests
assertSame(null, ShowHelper::normalizeDescription(null), 'Null description normalizes to null');
assertSame(null, ShowHelper::normalizeDescription(" \r\n\t "), 'Whitespace-only description normalizes to null');
assertSame("Line A\nLine B", ShowHelper::normalizeDescription("  Line A\r\nLine B\r "), 'Normalizes CRLF/CR and trims description');
assertSame(2000, ShowHelper::MAX_DESCRIPTION_LENGTH, 'Max description length constant is 2000');
assertSame(5, ShowHelper::descriptionLength('hello'), 'ASCII description length');
if (function_exists('mb_strlen')) {
    assertSame(4, ShowHelper::descriptionLength('café'), 'UTF-8 multibyte description length');
}

echo "All ShowHelper tests passed.\n";
