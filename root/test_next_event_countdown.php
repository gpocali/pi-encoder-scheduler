<?php
/**
 * Unit tests for per-tag next-event resolution and countdown formatting.
 * Run with: php root/test_next_event_countdown.php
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

// 2026-12-16 17:00:00 UTC = 12:00 PM EST on Wed Dec 16, 2026
$nowUtc = '2026-12-16 17:00:00';

// 1. No events, past-only events, live-only event -> null
$r1 = ScheduleLogic::findNextEventsByTag([1, 2, 3], [
    // Past event on tag 1
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Past Show', 'priority' => 0, 'start_time' => '2026-12-16 14:00:00', 'end_time' => '2026-12-16 16:00:00'],
    // Live-only event on tag 2
    ['id' => 2, 'tag_id' => 2, 'event_name' => 'Live Show', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 18:00:00'],
    // default_gap should be ignored
    ['id' => 'default_1', 'type' => 'default_gap', 'tag_id' => 3, 'event_name' => 'Default', 'priority' => -1, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(null, $r1[1], 'Past-only event yields null next event');
assertSame(null, $r1[2], 'Live-only event yields null next event');
assertSame(null, $r1[3], 'Tag with only default_gap yields null next event');

// 2. Upcoming one-off event metadata and formatting
$r2 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 10, 'tag_id' => 1, 'event_name' => 'Afternoon Jazz', 'priority' => 2, 'start_time' => '2026-12-16 18:05:09', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertTrue(is_array($r2[1]), 'Upcoming one-off event found');
if (is_array($r2[1])) {
    assertSame('Afternoon Jazz', $r2[1]['event_name'], 'Upcoming event name matches');
    assertSame('WRHU', $r2[1]['tag_name'], 'Tag name matches');
    assertSame('2026-12-16T18:05:09Z', $r2[1]['start_iso_utc'], 'ISO UTC timestamp matches');
    assertSame(3909, $r2[1]['remaining_seconds'], 'Remaining seconds calculated accurately');
    assertSame('Today, 1:05 PM', $r2[1]['start_local_label'], 'Today local label matches');
    assertSame('01:05:09', $r2[1]['initial_countdown_text'], 'Initial digital countdown matches');
    assertSame('PT1H5M9S', $r2[1]['initial_iso_duration'], 'Initial ISO duration matches');
}

// 3. Live event preempted mid-show by higher-priority event -> selects preempting event
$r3 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 11, 'tag_id' => 1, 'event_name' => 'Regular Show', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 19:00:00'],
    ['id' => 12, 'tag_id' => 1, 'event_name' => 'Breaking Sports', 'priority' => 3, 'start_time' => '2026-12-16 17:30:00', 'end_time' => '2026-12-16 18:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('Breaking Sports', $r3[1]['event_name'] ?? null, 'Preempting mid-show event selected as next event');
assertSame(1800, $r3[1]['remaining_seconds'] ?? null, 'Countdown targets preempting start time');

// 4. Live high-priority event completely preempting lower-priority event -> skips preempted event
$r4 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 13, 'tag_id' => 1, 'event_name' => 'Live High Event', 'priority' => 3, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 19:00:00'],
    ['id' => 14, 'tag_id' => 1, 'event_name' => 'Completely Covered Low', 'priority' => 0, 'start_time' => '2026-12-16 17:30:00', 'end_time' => '2026-12-16 18:30:00'],
    ['id' => 15, 'tag_id' => 1, 'event_name' => 'Later Show', 'priority' => 0, 'start_time' => '2026-12-16 20:00:00', 'end_time' => '2026-12-16 21:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('Later Show', $r4[1]['event_name'] ?? null, 'Completely preempted lower-priority event is skipped');

// 5. Live high-priority event partially preempting lower-priority event -> returns shifted start time
$r5 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 16, 'tag_id' => 1, 'event_name' => 'Live High Preemptor', 'priority' => 3, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 18:30:00'],
    ['id' => 17, 'tag_id' => 1, 'event_name' => 'Partially Preempted Show', 'priority' => 1, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 19:30:00'],
], [], [], $tagMap, $nowUtc);
assertSame('Partially Preempted Show', $r5[1]['event_name'] ?? null, 'Partially preempted event selected');
assertSame('2026-12-16T18:30:00Z', $r5[1]['start_iso_utc'] ?? null, 'Partially preempted event start shifted to preemptor end');
assertSame(true, $r5[1]['is_modified'] ?? null, 'Shifted event marked is_modified');

// 6. Daily & weekly recurring events including overnight wrap-around
// Dec 16, 2026 is Wednesday (w=3). Weekly on Wed (3) at 23:00 EST = 2026-12-17 04:00:00 UTC.
$r6 = ScheduleLogic::findNextEventsByTag([1, 2], [], [
    ['id' => 20, 'tag_id' => 1, 'event_name' => 'Overnight Weekly', 'start_time' => '23:00:00', 'duration' => 7200, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '3', 'priority' => 0],
    ['id' => 21, 'tag_id' => 2, 'event_name' => 'Daily Morning', 'start_time' => '09:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame('Overnight Weekly', $r6[1]['event_name'] ?? null, 'Weekly recurring event picked');
assertSame('2026-12-17T04:00:00Z', $r6[1]['start_iso_utc'] ?? null, 'Overnight EST 23:00 converts to 04:00Z next UTC day');
assertSame('Today, 11:00 PM', $r6[1]['start_local_label'] ?? null, 'Overnight EST 23:00 still labeled Today in local time');
assertSame('Daily Morning', $r6[2]['event_name'] ?? null, 'Daily recurring event picked for tomorrow');
assertSame('2026-12-17T14:00:00Z', $r6[2]['start_iso_utc'] ?? null, 'Tomorrow 9:00 AM EST converts to 14:00Z');
assertSame('Tomorrow, 9:00 AM', $r6[2]['start_local_label'] ?? null, 'Tomorrow local label matches');

// 7. Recurring exceptions: suppressed occurrence skipped, rescheduled occurrence picked
$suppressedUtc = '2026-12-17 14:00:00'; // Thu Dec 17 9:00 AM EST
$r7a = ScheduleLogic::findNextEventsByTag([1], [], [
    ['id' => 22, 'tag_id' => 1, 'event_name' => 'Daily 9AM', 'start_time' => '09:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [
    '22_' . $suppressedUtc => true,
], $tagMap, $nowUtc);
assertSame('2026-12-18T14:00:00Z', $r7a[1]['start_iso_utc'] ?? null, 'Suppressed recurring occurrence skipped to next day');

$r7b = ScheduleLogic::findNextEventsByTag([1], [
    [
        'id' => 30,
        'tag_id' => 1,
        'event_name' => 'Daily 9AM (Moved)',
        'priority' => 0,
        'start_time' => '2026-12-17 16:00:00',
        'end_time' => '2026-12-17 17:00:00',
        'is_exception' => 1,
        'recurring_event_id' => 22,
        'original_start_time' => $suppressedUtc,
    ],
], [
    ['id' => 22, 'tag_id' => 1, 'event_name' => 'Daily 9AM', 'start_time' => '09:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [
    '22_' . $suppressedUtc => true,
], $tagMap, $nowUtc);
assertSame('Daily 9AM (Moved)', $r7b[1]['event_name'] ?? null, 'Rescheduled exception picked');
assertSame('2026-12-17T16:00:00Z', $r7b[1]['start_iso_utc'] ?? null, 'Rescheduled exception start time used');

// 8. Far-future events (>14 days and >366 days away)
$r8 = ScheduleLogic::findNextEventsByTag([1, 2, 3], [
    // 20 days out
    ['id' => 40, 'tag_id' => 1, 'event_name' => 'Three Week Special', 'priority' => 0, 'start_time' => '2027-01-05 17:00:00', 'end_time' => '2027-01-05 18:00:00'],
    // >366 days out (400 days)
    ['id' => 41, 'tag_id' => 2, 'event_name' => 'Next Year Gala', 'priority' => 0, 'start_time' => '2028-01-20 17:00:00', 'end_time' => '2028-01-20 19:00:00'],
], [
    // Recurring series starting >366 days out
    ['id' => 42, 'tag_id' => 3, 'event_name' => 'Future Weekly', 'start_time' => '15:00:00', 'duration' => 3600, 'start_date' => '2028-02-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame('Three Week Special', $r8[1]['event_name'] ?? null, 'Event >14 days away resolved');
assertSame(20 * 86400, $r8[1]['remaining_seconds'] ?? null, '20-day countdown seconds accurate');
assertSame('20d, 00:00:00', $r8[1]['initial_countdown_text'] ?? null, '20-day digital countdown text accurate');
assertSame('P20D', $r8[1]['initial_iso_duration'] ?? null, '20-day ISO duration omits bare T');
assertSame('Next Year Gala', $r8[2]['event_name'] ?? null, 'One-off >366 days away resolved via far-future fallback');
assertSame('Future Weekly', $r8[3]['event_name'] ?? null, 'Recurring >366 days away resolved via far-future fallback');

// 9. Multi-tag isolation & per-tag independent preemption
$r9 = ScheduleLogic::findNextEventsByTag([1, 2], [
    // Shared multi-tag future event on WRHU & HAWC
    ['id' => 50, 'tag_ids' => '1,2', 'event_name' => 'Simulcast Show', 'priority' => 1, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 20:00:00'],
    // Live High priority preemptor ONLY on WRHU (tag 1)
    ['id' => 51, 'tag_id' => 1, 'event_name' => 'WRHU Override', 'priority' => 3, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('2026-12-16T19:00:00Z', $r9[1]['start_iso_utc'] ?? null, 'WRHU start shifted due to WRHU-only preemptor');
assertSame('2026-12-16T18:00:00Z', $r9[2]['start_iso_utc'] ?? null, 'HAWC keeps unpreempted 18:00Z start');

// 10. Exact boundary: start_time === nowUtc is already live (excluded); +1s is included
$r10 = ScheduleLogic::findNextEventsByTag([1, 2], [
    ['id' => 60, 'tag_id' => 1, 'event_name' => 'Starting At Exact Now', 'priority' => 0, 'start_time' => '2026-12-16 17:00:00', 'end_time' => '2026-12-16 18:00:00'],
    ['id' => 61, 'tag_id' => 2, 'event_name' => 'Starting In 1s', 'priority' => 0, 'start_time' => '2026-12-16 17:00:01', 'end_time' => '2026-12-16 18:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(null, $r10[1], 'Event with start_time === nowUtc is treated as already live, not next');
assertSame(1, $r10[2]['remaining_seconds'] ?? null, 'Event 1 second after nowUtc is included');

// 11. Formatting helpers
assertSame('Starting now', ScheduleLogic::formatCountdownDuration(0), 'Zero seconds formats as Starting now');
assertSame('Starting now', ScheduleLogic::formatCountdownDuration(-5), 'Negative seconds formats as Starting now');
assertSame('00:00:45', ScheduleLogic::formatCountdownDuration(45), '45 seconds digital format');
assertSame('01:02:03', ScheduleLogic::formatCountdownDuration(3723), 'HMS digital format');
assertSame('2d, 03:04:05', ScheduleLogic::formatCountdownDuration(2 * 86400 + 3 * 3600 + 4 * 60 + 5), 'Multi-day digital format');

assertSame('PT0S', ScheduleLogic::formatIsoDuration(0), 'Zero ISO duration');
assertSame('P2D', ScheduleLogic::formatIsoDuration(2 * 86400), 'Exact days ISO duration omits T');
assertSame('PT45S', ScheduleLogic::formatIsoDuration(45), 'Seconds-only ISO duration');
assertSame('P2DT3H4M5S', ScheduleLogic::formatIsoDuration(2 * 86400 + 3 * 3600 + 4 * 60 + 5), 'Full ISO duration');

assertSame('Today, 1:30 PM', ScheduleLogic::formatNextEventTimeLabel('2026-12-16 18:30:00', 'America/New_York', $nowUtc), 'Today label');
assertSame('Tomorrow, 8:00 AM', ScheduleLogic::formatNextEventTimeLabel('2026-12-17 13:00:00', 'America/New_York', $nowUtc), 'Tomorrow label');
assertSame('Sun, Dec 20, 4:00 PM', ScheduleLogic::formatNextEventTimeLabel('2026-12-20 21:00:00', 'America/New_York', $nowUtc), 'Same-year label');
assertSame('Mon, Jan 4, 2027, 2:00 PM', ScheduleLogic::formatNextEventTimeLabel('2027-01-04 19:00:00', 'America/New_York', $nowUtc), 'Cross-year label');

echo "Summary: {$passCount} passed, {$failCount} failed\n";
if ($failCount > 0) {
    exit(1);
}
