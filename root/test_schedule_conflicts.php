<?php
/**
 * Unit tests for equal-priority, shared-tag schedule conflict detection.
 * Run with: php root/test_schedule_conflicts.php
 */

declare(strict_types=1);

date_default_timezone_set('America/New_York');

require_once __DIR__ . '/admin/ScheduleLogic.php';

$passCount = 0;
$failCount = 0;

function assertTrue(bool $condition, string $message): void
{
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        return;
    }
    $failCount++;
    fwrite(STDERR, "FAIL: $message\n");
}

function assertSame($expected, $actual, string $message): void
{
    global $passCount, $failCount;
    if ($expected === $actual) {
        $passCount++;
        return;
    }
    $failCount++;
    fwrite(
        STDERR,
        "FAIL: $message\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n"
    );
}

$tagMap = [
    1 => 'WRHU',
    2 => 'HAWC',
    3 => 'SPEV',
];

$nowUtc = '2026-12-14 18:00:00'; // 1:00 PM EST

// 1. One-off vs One-off same tag & same priority overlap -> detected with exact overlap start/end
$c1 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Show Alpha', 'priority' => 2, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Show Beta', 'priority' => 2, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 22:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(1, count($c1), 'One-off same tag & priority overlap detected');
if (count($c1) === 1) {
    assertSame('2026-12-14 20:00:00', $c1[0]['overlap_start'], 'Exact overlap start');
    assertSame('2026-12-14 21:00:00', $c1[0]['overlap_end'], 'Exact overlap end');
    assertSame('WRHU', $c1[0]['tags_display'], 'Shared tag name');
    assertSame('Medium', $c1[0]['prio_label'], 'Priority label');
    assertSame(false, $c1[0]['is_live'], 'Future overlap is not live');
}

// 2. One-off vs One-off same tag & different priority -> NOT flagged
$c2 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Normal Show', 'priority' => 0, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High Show', 'priority' => 3, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 22:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(0, count($c2), 'Different priorities on same tag do not conflict');

// 3. One-off vs One-off different tags & same priority -> NOT flagged
$c3 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'WRHU Show', 'priority' => 1, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 2, 'tag_id' => 2, 'event_name' => 'HAWC Show', 'priority' => 1, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 22:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(0, count($c3), 'Different tags with same priority do not conflict');

// 4. Touching (adjacent, non-overlapping) intervals -> NOT flagged
$c4 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Show 1', 'priority' => 0, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 20:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Show 2', 'priority' => 0, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 21:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(0, count($c4), 'Adjacent touching intervals do not overlap');

// 5. Multi-tag exact match -> consolidated into 1 conflict listing HAWC, WRHU
$c5 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 10, 'tag_id' => 1, 'event_name' => 'Multi A', 'priority' => 1, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 10, 'tag_id' => 2, 'event_name' => 'Multi A', 'priority' => 1, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 11, 'tag_id' => 1, 'event_name' => 'Multi B', 'priority' => 1, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 22:00:00'],
    ['id' => 11, 'tag_id' => 2, 'event_name' => 'Multi B', 'priority' => 1, 'start_time' => '2026-12-14 20:00:00', 'end_time' => '2026-12-14 22:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(1, count($c5), 'Multi-tag exact match consolidated into 1 conflict');
if (count($c5) === 1) {
    assertSame('HAWC, WRHU', $c5[0]['tags_display'], 'Consolidated shared tags sorted alphabetically');
    assertSame([1, 2], $c5[0]['tag_ids'], 'Shared tag IDs sorted numerically');
}

// 6. Multi-tag partial overlap (WRHU, HAWC vs WRHU) -> 1 conflict listing only WRHU
$c6 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 12, 'tag_ids' => '1,2', 'event_name' => 'Dual Tag Show', 'priority' => 2, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 13, 'tag_id' => 1, 'event_name' => 'Single Tag Show', 'priority' => 2, 'start_time' => '2026-12-14 19:30:00', 'end_time' => '2026-12-14 20:30:00'],
], [], [], $tagMap, $nowUtc);
assertSame(1, count($c6), 'Multi-tag partial overlap produces 1 conflict');
if (count($c6) === 1) {
    assertSame('WRHU', $c6[0]['tags_display'], 'Only shared tag WRHU is listed');
}

// 7. Single event with multiple tags -> never conflicts with itself
$c7 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 14, 'tag_id' => 1, 'event_name' => 'Solo Multi', 'priority' => 3, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 14, 'tag_id' => 2, 'event_name' => 'Solo Multi', 'priority' => 3, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 14, 'tag_ids' => '1,2', 'event_name' => 'Solo Multi', 'priority' => 3, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(0, count($c7), 'Single event never conflicts with itself');

// 8. Past overlap excluded when $nowUtc >= $overlapEnd (even if one event continues past $nowUtc)
$c8 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 15, 'tag_id' => 1, 'event_name' => 'Already Ended', 'priority' => 0, 'start_time' => '2026-12-14 15:00:00', 'end_time' => '2026-12-14 17:00:00'],
    ['id' => 16, 'tag_id' => 1, 'event_name' => 'Still Running', 'priority' => 0, 'start_time' => '2026-12-14 16:00:00', 'end_time' => '2026-12-14 20:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(0, count($c8), 'Past overlap window excluded when overlap ended before nowUtc');

// 9. Currently live overlap sets is_live = true and sorts ahead of upcoming conflicts; upcoming sort soonest first
$c9 = ScheduleLogic::detectScheduleConflicts([
    // Upcoming later (22:00-23:00)
    ['id' => 20, 'tag_id' => 1, 'event_name' => 'Later A', 'priority' => 3, 'start_time' => '2026-12-14 22:00:00', 'end_time' => '2026-12-14 23:00:00'],
    ['id' => 21, 'tag_id' => 1, 'event_name' => 'Later B', 'priority' => 3, 'start_time' => '2026-12-14 22:00:00', 'end_time' => '2026-12-14 23:00:00'],
    // Upcoming sooner (19:00-20:00)
    ['id' => 22, 'tag_id' => 2, 'event_name' => 'Sooner A', 'priority' => 0, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 20:00:00'],
    ['id' => 23, 'tag_id' => 2, 'event_name' => 'Sooner B', 'priority' => 0, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 20:00:00'],
    // Live right now (17:30-18:30, now is 18:00)
    ['id' => 24, 'tag_id' => 3, 'event_name' => 'Live A', 'priority' => 1, 'start_time' => '2026-12-14 17:30:00', 'end_time' => '2026-12-14 18:30:00'],
    ['id' => 25, 'tag_id' => 3, 'event_name' => 'Live B', 'priority' => 1, 'start_time' => '2026-12-14 17:45:00', 'end_time' => '2026-12-14 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(3, count($c9), 'All 3 live/upcoming conflicts detected');
if (count($c9) === 3) {
    assertSame(true, $c9[0]['is_live'], 'Live conflict sorts first');
    assertSame('SPEV', $c9[0]['tags_display'], 'First item is live SPEV conflict');
    assertSame(false, $c9[1]['is_live'], 'Second item is upcoming');
    assertSame('HAWC', $c9[1]['tags_display'], 'Soonest upcoming conflict (19:00) sorts before later (22:00)');
    assertSame('WRHU', $c9[2]['tags_display'], 'Later upcoming conflict sorts third');
}

// 10. Recurring vs One-off overlap detected (including overnight wrap-around)
// Series runs daily 23:00 EST for 2 hours (23:00 - 01:00 EST next day).
// On 2026-12-14 (EST = UTC-5): 23:00 EST = 2026-12-15 04:00:00 UTC -> 2026-12-15 06:00:00 UTC.
// One-off runs 2026-12-15 04:30:00 UTC -> 05:30:00 UTC (11:30 PM - 12:30 AM EST).
$c10 = ScheduleLogic::detectScheduleConflicts([
    ['id' => 30, 'tag_id' => 1, 'event_name' => 'Late One-Off', 'priority' => 0, 'start_time' => '2026-12-15 04:30:00', 'end_time' => '2026-12-15 05:30:00'],
], [
    ['id' => 5, 'tag_id' => 1, 'event_name' => 'Overnight Daily', 'start_time' => '23:00:00', 'duration' => 7200, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame(1, count($c10), 'Overnight recurring vs one-off conflict detected');
if (count($c10) === 1) {
    assertSame('2026-12-15 04:30:00', $c10[0]['overlap_start'], 'Overnight overlap start');
    assertSame('2026-12-15 05:30:00', $c10[0]['overlap_end'], 'Overnight overlap end');
    assertSame(false, $c10[0]['is_recurring_pair'], 'Recurring vs one-off is not a recurring pair');
}

// 11. Recurring vs One-off exception suppressing its replaced recurring instance -> NOT a false conflict;
// moved exception colliding with another show -> IS detected.
$replacedSlotUtc = '2026-12-14 20:00:00'; // 3:00 PM EST on Mon Dec 14
$c11a = ScheduleLogic::detectScheduleConflicts([
    [
        'id' => 31,
        'tag_id' => 1,
        'event_name' => 'Afternoon Show (Rescheduled)',
        'priority' => 0,
        'start_time' => '2026-12-14 20:00:00',
        'end_time' => '2026-12-14 21:00:00',
        'is_exception' => 1,
        'recurring_event_id' => 6,
        'original_start_time' => $replacedSlotUtc,
    ],
], [
    ['id' => 6, 'tag_id' => 1, 'event_name' => 'Afternoon Show', 'start_time' => '15:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [
    '6_' . $replacedSlotUtc => true,
], $tagMap, $nowUtc);
assertSame(0, count($c11a), 'Exception replacing its own recurring instance is not a false conflict');

$c11b = ScheduleLogic::detectScheduleConflicts([
    [
        'id' => 32,
        'tag_id' => 1,
        'event_name' => 'Afternoon Show (Moved)',
        'priority' => 0,
        'start_time' => '2026-12-14 22:00:00',
        'end_time' => '2026-12-14 23:00:00',
        'is_exception' => 1,
        'recurring_event_id' => 6,
        'original_start_time' => $replacedSlotUtc,
    ],
    [
        'id' => 33,
        'tag_id' => 1,
        'event_name' => 'Evening Clash',
        'priority' => 0,
        'start_time' => '2026-12-14 22:30:00',
        'end_time' => '2026-12-14 23:30:00',
        'is_exception' => 0,
        'recurring_event_id' => null,
        'original_start_time' => null,
    ],
], [
    ['id' => 6, 'tag_id' => 1, 'event_name' => 'Afternoon Show', 'start_time' => '15:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [
    '6_' . $replacedSlotUtc => true,
], $tagMap, $nowUtc);
assertSame(1, count($c11b), 'Moved exception colliding with another show IS detected');

// 12. Recurring vs Recurring overlap (daily/weekly, future-starting series, overnight wrap-around) -> consolidated into 1 conflict with is_recurring_pair = true
// Dec 14, 2026 is Monday (w=1). Future-starting series starts 2026-12-21 (Mon).
$c12 = ScheduleLogic::detectScheduleConflicts([], [
    ['id' => 7, 'tag_id' => 1, 'event_name' => 'Weekly Show A', 'start_time' => '23:00:00', 'duration' => 7200, 'start_date' => '2026-12-21', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '1', 'priority' => 2],
    ['id' => 7, 'tag_id' => 2, 'event_name' => 'Weekly Show A', 'start_time' => '23:00:00', 'duration' => 7200, 'start_date' => '2026-12-21', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '1', 'priority' => 2],
    ['id' => 8, 'tag_id' => 1, 'event_name' => 'Daily Overnight B', 'start_time' => '23:30:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 2],
    ['id' => 8, 'tag_id' => 2, 'event_name' => 'Daily Overnight B', 'start_time' => '23:30:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 2],
], [], $tagMap, $nowUtc);
assertSame(1, count($c12), 'Future-starting weekly vs daily overnight recurring pair consolidated into 1 conflict');
if (count($c12) === 1) {
    assertSame(true, $c12[0]['is_recurring_pair'], 'Marked as is_recurring_pair = true');
    assertSame('HAWC, WRHU', $c12[0]['tags_display'], 'Both shared tags reported');
    // 2026-12-21 23:30 EST = 2026-12-22 04:30:00 UTC
    assertSame('2026-12-22 04:30:00', $c12[0]['overlap_start'], 'First overlapping date is 2026-12-21 local');
}

// 13. Recurring vs Recurring where first occurrence is excepted -> still detects conflict on a later week
// Dec 14, 2026 (Mon) 16:00 EST = 2026-12-14 21:00:00 UTC. Dec 21, 2026 (Mon) and Dec 28, 2026 (Mon) also excepted; Jan 4, 2027 (Mon) is week 4 (within 56 days)!
$c13 = ScheduleLogic::detectScheduleConflicts([], [
    ['id' => 9, 'tag_id' => 1, 'event_name' => 'Mon Weekly 1', 'start_time' => '16:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '1', 'priority' => 0],
    ['id' => 10, 'tag_id' => 1, 'event_name' => 'Mon Weekly 2', 'start_time' => '16:30:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '1', 'priority' => 0],
], [
    '9_2026-12-14 21:00:00' => true,
    '9_2026-12-21 21:00:00' => true,
    '9_2026-12-28 21:00:00' => true,
], $tagMap, $nowUtc);
assertSame(1, count($c13), 'Recurring pair masked by exceptions in first 3 weeks still detected within extended 8-week scan');
if (count($c13) === 1) {
    assertSame('2027-01-04 21:30:00', $c13[0]['overlap_start'], 'Detects Jan 4, 2027 non-excepted occurrence');
}

// 14. Ended recurring series -> ignored
$c14 = ScheduleLogic::detectScheduleConflicts([], [
    ['id' => 11, 'tag_id' => 1, 'event_name' => 'Ended Series', 'start_time' => '15:00:00', 'duration' => 3600, 'start_date' => '2026-01-01', 'end_date' => '2026-12-10', 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
    ['id' => 12, 'tag_id' => 1, 'event_name' => 'Active Series', 'start_time' => '15:00:00', 'duration' => 3600, 'start_date' => '2026-01-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame(0, count($c14), 'Ended recurring series is ignored');

// 15. formatConflictTimeWindow same-day, cross-day, and cross-year formatting
$winSameDay = ScheduleLogic::formatConflictTimeWindow('2026-12-14 19:00:00', '2026-12-14 20:30:00', 'America/New_York', $nowUtc);
assertSame('Mon, Dec 14, 2:00 PM – 3:30 PM', $winSameDay, 'Same-day local time formatting');

$winCrossDay = ScheduleLogic::formatConflictTimeWindow('2026-12-15 04:30:00', '2026-12-15 05:30:00', 'America/New_York', $nowUtc);
// 2026-12-15 04:30 UTC is Mon Dec 14 11:30 PM EST -> Tue Dec 15 12:30 AM EST
assertSame('Mon, Dec 14, 11:30 PM – Tue, Dec 15, 12:30 AM', $winCrossDay, 'Cross-day local time formatting');

$winCrossYear = ScheduleLogic::formatConflictTimeWindow('2027-01-04 21:30:00', '2027-01-04 22:00:00', 'America/New_York', $nowUtc);
assertSame('Mon, Jan 4, 2027, 4:30 PM – 5:00 PM', $winCrossYear, 'Cross-year local time formatting includes year');

// 16. Touching & identical-id synthetic segments via findSameTagPriorityOverlaps directly
$c16 = ScheduleLogic::findSameTagPriorityOverlaps([
    ['id' => 'default_1', 'type' => 'default_gap', 'tag_id' => 1, 'event_name' => 'Default - Unscheduled', 'priority' => -1, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
    ['id' => 99, 'tag_id' => 1, 'event_name' => 'Real Show', 'priority' => -1, 'start_time' => '2026-12-14 19:00:00', 'end_time' => '2026-12-14 21:00:00'],
], $tagMap, $nowUtc);
assertSame(0, count($c16), 'default_gap entries are excluded from conflict detection');

echo "Summary: {$passCount} passed, {$failCount} failed\n";
if ($failCount > 0) {
    exit(1);
}
