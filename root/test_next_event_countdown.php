<?php
/**
 * Unit tests for per-tag next schedule change resolution and countdown formatting.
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

// 1. No events, past-only events, default_gap -> null
$r1 = ScheduleLogic::findNextEventsByTag([1, 2, 3], [
    // Past event on tag 1
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Past Show', 'priority' => 0, 'start_time' => '2026-12-16 14:00:00', 'end_time' => '2026-12-16 16:00:00'],
    // No events on tag 2
    // default_gap should be ignored on tag 3
    ['id' => 'default_1', 'type' => 'default_gap', 'tag_id' => 3, 'event_name' => 'Default', 'priority' => -1, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame(null, $r1[1], 'Past-only event yields null next change');
assertSame(null, $r1[2], 'Tag with no events yields null next change');
assertSame(null, $r1[3], 'Tag with only default_gap yields null next change');

// 2. Live-only event (no future events) -> event_end targeting live event's end_time
$r2 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Live Only Show', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 18:15:30'],
], [], [], $tagMap, $nowUtc);
assertTrue(is_array($r2[1]), 'Live-only event produces event_end countdown');
if (is_array($r2[1])) {
    assertSame('event_end', $r2[1]['change_type'], 'Change type is event_end');
    assertSame('Event Ends', $r2[1]['header_label'], 'Header label is Event Ends');
    assertSame('Returns to Default', $r2[1]['display_label'], 'Display label is Returns to Default');
    assertSame('Live Only Show', $r2[1]['event_name'], 'Retains live event name');
    assertSame('2026-12-16T18:15:30Z', $r2[1]['target_iso_utc'], 'Targets live event end_time');
    assertSame(4530, $r2[1]['remaining_seconds'], 'Remaining seconds until end_time accurate');
    assertSame('Today, 1:15 PM', $r2[1]['target_local_label'], 'Target local label formatted');
    assertSame('01:15:30', $r2[1]['initial_countdown_text'], 'Initial countdown text accurate');
    assertSame('PT1H15M30S', $r2[1]['initial_iso_duration'], 'Initial ISO duration accurate');
}

// 3. Live event followed by a gap then a later event -> event_end at live event's end_time (NOT skipping to later event)
$r3 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 3, 'tag_id' => 1, 'event_name' => 'Current Live', 'priority' => 0, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 18:00:00'],
    ['id' => 4, 'tag_id' => 1, 'event_name' => 'Evening Show', 'priority' => 0, 'start_time' => '2026-12-16 19:00:00', 'end_time' => '2026-12-16 20:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_end', $r3[1]['change_type'] ?? null, 'Gap after live event targets event_end rather than later event');
assertSame('2026-12-16T18:00:00Z', $r3[1]['target_iso_utc'] ?? null, 'Targets end of Current Live before gap');
assertSame(3600, $r3[1]['remaining_seconds'] ?? null, 'Countdown is 1 hour to end of Current Live');

// 4. Live event with a back-to-back event starting immediately at its end_time -> event_start targeting back-to-back event
$r4 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 5, 'tag_id' => 1, 'event_name' => 'Noon Show', 'priority' => 0, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 18:00:00'],
    ['id' => 6, 'tag_id' => 1, 'event_name' => '1PM Show', 'priority' => 0, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r4[1]['change_type'] ?? null, 'Back-to-back transition is event_start');
assertSame('Next Event', $r4[1]['header_label'] ?? null, 'Header label is Next Event');
assertSame('1PM Show', $r4[1]['display_label'] ?? null, 'Display label is incoming event name');
assertSame('2026-12-16T18:00:00Z', $r4[1]['target_iso_utc'] ?? null, 'Targets exact handoff time');

// 5. Live event preempted mid-show by higher-priority event -> event_start targeting preempting event
$r5 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 11, 'tag_id' => 1, 'event_name' => 'Regular Show', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 19:00:00'],
    ['id' => 12, 'tag_id' => 1, 'event_name' => 'Breaking Sports', 'priority' => 3, 'start_time' => '2026-12-16 17:30:00', 'end_time' => '2026-12-16 18:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r5[1]['change_type'] ?? null, 'Mid-show preemption is event_start');
assertSame('Breaking Sports', $r5[1]['event_name'] ?? null, 'Preempting mid-show event selected');
assertSame(1800, $r5[1]['remaining_seconds'] ?? null, 'Countdown targets preempting start time');

// 6. Live higher-priority preemptor ending while lower-priority show resumes immediately -> event_start targeting resumed show
$r6 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 13, 'tag_id' => 1, 'event_name' => 'Regular Show', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 19:00:00'],
    ['id' => 14, 'tag_id' => 1, 'event_name' => 'Live Preemptor', 'priority' => 3, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 18:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r6[1]['change_type'] ?? null, 'Resuming lower-priority show after preemptor is event_start');
assertSame('Regular Show', $r6[1]['event_name'] ?? null, 'Targets resumed Regular Show');
assertSame('2026-12-16T18:00:00Z', $r6[1]['target_iso_utc'] ?? null, 'Targets preemptor end when Regular Show resumes');

// 7. Live high-priority event completely preempting lower-priority event, followed by gap then later show -> event_end at high-priority end_time
$r7 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 15, 'tag_id' => 1, 'event_name' => 'Live High Event', 'priority' => 3, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 19:00:00'],
    ['id' => 16, 'tag_id' => 1, 'event_name' => 'Completely Covered Low', 'priority' => 0, 'start_time' => '2026-12-16 17:30:00', 'end_time' => '2026-12-16 18:30:00'],
    ['id' => 17, 'tag_id' => 1, 'event_name' => 'Later Show', 'priority' => 0, 'start_time' => '2026-12-16 20:00:00', 'end_time' => '2026-12-16 21:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_end', $r7[1]['change_type'] ?? null, 'Completely preempted show ignored; gap triggers event_end');
assertSame('Live High Event', $r7[1]['event_name'] ?? null, 'Ending event is Live High Event');
assertSame('2026-12-16T19:00:00Z', $r7[1]['target_iso_utc'] ?? null, 'Targets end of Live High Event');

// 8. Live high-priority event partially preempting lower-priority event -> event_start at shifted start time
$r8 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 18, 'tag_id' => 1, 'event_name' => 'Live High Preemptor', 'priority' => 3, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 18:30:00'],
    ['id' => 19, 'tag_id' => 1, 'event_name' => 'Partially Preempted Show', 'priority' => 1, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 19:30:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r8[1]['change_type'] ?? null, 'Partially preempted takeover is event_start');
assertSame('Partially Preempted Show', $r8[1]['event_name'] ?? null, 'Targets Partially Preempted Show');
assertSame('2026-12-16T18:30:00Z', $r8[1]['target_iso_utc'] ?? null, 'Targets shifted start time when preemptor ends');
assertSame(true, $r8[1]['is_modified'] ?? null, 'Shifted segment marked is_modified');

// 9. Equal-priority live overlapping events (A 12:00-14:00, B 12:30-15:00 at 13:00) -> switches to B at 14:00
$r9 = ScheduleLogic::findNextEventsByTag([1], [
    ['id' => 20, 'tag_id' => 1, 'event_name' => 'Show A', 'priority' => 1, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2026-12-16 18:00:00'],
    ['id' => 21, 'tag_id' => 1, 'event_name' => 'Show B', 'priority' => 1, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r9[1]['change_type'] ?? null, 'Equal-priority overlap switches to Show B when Show A ends');
assertSame('Show B', $r9[1]['event_name'] ?? null, 'Targets Show B');
assertSame('2026-12-16T18:00:00Z', $r9[1]['target_iso_utc'] ?? null, 'Targets Show A end time');

// 10. Currently live recurring event with gap after -> event_end at recurring instance's end_time
// Dec 16, 2026 12:00 PM EST (nowUtc = 17:00Z). Daily 11:00 AM EST (16:00Z) for 2h -> ends 1:00 PM EST (18:00Z).
$r10 = ScheduleLogic::findNextEventsByTag([1], [], [
    ['id' => 22, 'tag_id' => 1, 'event_name' => 'Midday Daily', 'start_time' => '11:00:00', 'duration' => 7200, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame('event_end', $r10[1]['change_type'] ?? null, 'Live recurring event with gap triggers event_end');
assertSame('Midday Daily', $r10[1]['event_name'] ?? null, 'Identifies live recurring event');
assertSame('2026-12-16T18:00:00Z', $r10[1]['target_iso_utc'] ?? null, 'Targets recurring instance end_time');

// 11. Exact boundary: start_time === nowUtc is already live -> targets its end_time (event_end); +1s is future (event_start)
$r11 = ScheduleLogic::findNextEventsByTag([1, 2], [
    ['id' => 23, 'tag_id' => 1, 'event_name' => 'Starting At Exact Now', 'priority' => 0, 'start_time' => '2026-12-16 17:00:00', 'end_time' => '2026-12-16 18:00:00'],
    ['id' => 24, 'tag_id' => 2, 'event_name' => 'Starting In 1s', 'priority' => 0, 'start_time' => '2026-12-16 17:00:01', 'end_time' => '2026-12-16 18:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_end', $r11[1]['change_type'] ?? null, 'Event with start_time === nowUtc is already live and counts down to end_time');
assertSame('2026-12-16T18:00:00Z', $r11[1]['target_iso_utc'] ?? null, 'Boundary live event targets end_time');
assertSame('event_start', $r11[2]['change_type'] ?? null, 'Event 1s after nowUtc counts down to start_time');
assertSame(1, $r11[2]['remaining_seconds'] ?? null, 'Event 1s after nowUtc has 1s remaining');

// 12. Long-running live events (>14 days and >366 days remaining) -> resolves event_end
$r12 = ScheduleLogic::findNextEventsByTag([1, 2], [
    ['id' => 25, 'tag_id' => 1, 'event_name' => '20-Day Marathon', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2027-01-05 17:00:00'],
    ['id' => 26, 'tag_id' => 2, 'event_name' => 'Multi-Year Banner', 'priority' => 0, 'start_time' => '2026-12-16 16:00:00', 'end_time' => '2028-01-20 17:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_end', $r12[1]['change_type'] ?? null, 'Live event ending >14 days out resolves event_end');
assertSame('2027-01-05T17:00:00Z', $r12[1]['target_iso_utc'] ?? null, '20-day live event targets end_time');
assertSame('event_end', $r12[2]['change_type'] ?? null, 'Live event ending >366 days out resolves via far-future fallback');
assertSame('2028-01-20T17:00:00Z', $r12[2]['target_iso_utc'] ?? null, 'Multi-year live event targets end_time');

// 13. Default-state scheduling: upcoming one-off, overnight recurring, exceptions, far-future, multi-tag isolation, and formatting helpers
$r13a = ScheduleLogic::findNextEventsByTag([1, 2], [], [
    ['id' => 30, 'tag_id' => 1, 'event_name' => 'Overnight Weekly', 'start_time' => '23:00:00', 'duration' => 7200, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'weekly', 'recurrence_days' => '3', 'priority' => 0],
    ['id' => 31, 'tag_id' => 2, 'event_name' => 'Daily Morning', 'start_time' => '09:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [], $tagMap, $nowUtc);
assertSame('event_start', $r13a[1]['change_type'] ?? null, 'Default-state weekly recurring is event_start');
assertSame('2026-12-17T04:00:00Z', $r13a[1]['target_iso_utc'] ?? null, 'Overnight EST 23:00 converts to 04:00Z next UTC day');
assertSame('Today, 11:00 PM', $r13a[1]['target_local_label'] ?? null, 'Overnight EST 23:00 still labeled Today locally');
assertSame('Tomorrow, 9:00 AM', $r13a[2]['target_local_label'] ?? null, 'Tomorrow 9AM local label matches');

$suppressedUtc = '2026-12-17 14:00:00';
$r13b = ScheduleLogic::findNextEventsByTag([1], [
    [
        'id' => 32,
        'tag_id' => 1,
        'event_name' => 'Daily 9AM (Moved)',
        'priority' => 0,
        'start_time' => '2026-12-17 16:00:00',
        'end_time' => '2026-12-17 17:00:00',
        'is_exception' => 1,
        'recurring_event_id' => 31,
        'original_start_time' => $suppressedUtc,
    ],
], [
    ['id' => 31, 'tag_id' => 1, 'event_name' => 'Daily 9AM', 'start_time' => '09:00:00', 'duration' => 3600, 'start_date' => '2026-12-01', 'end_date' => null, 'recurrence_type' => 'daily', 'recurrence_days' => '', 'priority' => 0],
], [
    '31_' . $suppressedUtc => true,
], $tagMap, $nowUtc);
assertSame('Daily 9AM (Moved)', $r13b[1]['event_name'] ?? null, 'Rescheduled exception picked');
assertSame('2026-12-17T16:00:00Z', $r13b[1]['target_iso_utc'] ?? null, 'Rescheduled exception start time used');

$r13c = ScheduleLogic::findNextEventsByTag([1, 2], [
    ['id' => 33, 'tag_ids' => '1,2', 'event_name' => 'Simulcast Show', 'priority' => 1, 'start_time' => '2026-12-16 18:00:00', 'end_time' => '2026-12-16 20:00:00'],
    ['id' => 34, 'tag_id' => 1, 'event_name' => 'WRHU Override', 'priority' => 3, 'start_time' => '2026-12-16 16:30:00', 'end_time' => '2026-12-16 19:00:00'],
], [], [], $tagMap, $nowUtc);
assertSame('event_start', $r13c[1]['change_type'] ?? null, 'WRHU transitions from Override to Simulcast at 19:00Z');
assertSame('2026-12-16T19:00:00Z', $r13c[1]['target_iso_utc'] ?? null, 'WRHU target shifted to 19:00Z');
assertSame('event_start', $r13c[2]['change_type'] ?? null, 'HAWC transitions from Default to Simulcast at 18:00Z');
assertSame('2026-12-16T18:00:00Z', $r13c[2]['target_iso_utc'] ?? null, 'HAWC keeps unpreempted 18:00Z start');

// Formatting helpers
assertSame('Starting now', ScheduleLogic::formatCountdownDuration(0), 'Zero seconds formats as Starting now by default');
assertSame('Ending now', ScheduleLogic::formatCountdownDuration(0, 'Ending now'), 'Zero seconds accepts custom Ending now label');
assertSame('01:02:03', ScheduleLogic::formatCountdownDuration(3723), 'HMS digital format');
assertSame('2d, 03:04:05', ScheduleLogic::formatCountdownDuration(2 * 86400 + 3 * 3600 + 4 * 60 + 5), 'Multi-day digital format');
assertSame('PT0S', ScheduleLogic::formatIsoDuration(0), 'Zero ISO duration');
assertSame('P2D', ScheduleLogic::formatIsoDuration(2 * 86400), 'Exact days ISO duration omits T');
assertSame('P2DT3H4M5S', ScheduleLogic::formatIsoDuration(2 * 86400 + 3 * 3600 + 4 * 60 + 5), 'Full ISO duration');
assertSame('Today, 1:30 PM', ScheduleLogic::formatNextEventTimeLabel('2026-12-16 18:30:00', 'America/New_York', $nowUtc), 'Today label');
assertSame('Tomorrow, 8:00 AM', ScheduleLogic::formatNextEventTimeLabel('2026-12-17 13:00:00', 'America/New_York', $nowUtc), 'Tomorrow label');

echo "Summary: {$passCount} passed, {$failCount} failed\n";
if ($failCount > 0) {
    exit(1);
}
