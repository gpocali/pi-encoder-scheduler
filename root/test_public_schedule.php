<?php
/**
 * Unit tests for PublicScheduleHelper and public schedule auth/security isolation.
 * Run with: php root/test_public_schedule.php
 */

declare(strict_types=1);

date_default_timezone_set('America/New_York');

require_once __DIR__ . '/admin/includes/PublicScheduleHelper.php';

$passCount = 0;
$failCount = 0;

function assertSameValue($expected, $actual, string $message): void
{
    global $passCount, $failCount;
    if ($expected !== $actual) {
        $failCount++;
        fwrite(
            STDERR,
            "FAIL: $message\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n"
        );
        return;
    }
    $passCount++;
}

function assertTrueValue(bool $condition, string $message): void
{
    global $passCount, $failCount;
    if (!$condition) {
        $failCount++;
        fwrite(STDERR, "FAIL: $message\n");
        return;
    }
    $passCount++;
}

// 1. normalizeView tests
assertSameValue('day', PublicScheduleHelper::normalizeView(null), 'Null view defaults to day');
assertSameValue('day', PublicScheduleHelper::normalizeView(''), 'Empty view defaults to day');
assertSameValue('day', PublicScheduleHelper::normalizeView('list'), 'Unsupported view defaults to day');
assertSameValue('day', PublicScheduleHelper::normalizeView('  DAY '), 'Uppercase/whitespace day normalizes');
assertSameValue('week', PublicScheduleHelper::normalizeView('week'), 'Week view accepted');
assertSameValue('month', PublicScheduleHelper::normalizeView('Month'), 'Mixed-case month normalizes');

// 2. normalizeDate tests
assertSameValue('2026-12-15', PublicScheduleHelper::normalizeDate('2026-12-15', '2026-01-01'), 'Valid date preserved');
assertSameValue('2026-01-01', PublicScheduleHelper::normalizeDate(null, '2026-01-01'), 'Null date falls back to today');
assertSameValue('2026-01-01', PublicScheduleHelper::normalizeDate('not-a-date', '2026-01-01'), 'Malformed date falls back');
assertSameValue('2026-01-01', PublicScheduleHelper::normalizeDate('2026-02-30', '2026-01-01'), 'Impossible calendar date falls back');
assertSameValue('2026-01-01', PublicScheduleHelper::normalizeDate('9999-01-01', '2026-01-01'), 'Out-of-range future year falls back');
assertSameValue('2026-01-01', PublicScheduleHelper::normalizeDate('1990-01-01', '2026-01-01'), 'Out-of-range past year falls back');

// 3. normalizeTagId tests
$validTagIds = [1, 2, 5];
assertSameValue(2, PublicScheduleHelper::normalizeTagId('2', $validTagIds), 'Valid numeric tag_id accepted');
assertSameValue(null, PublicScheduleHelper::normalizeTagId('99', $validTagIds), 'Unknown tag_id rejected');
assertSameValue(null, PublicScheduleHelper::normalizeTagId('abc', $validTagIds), 'Non-numeric tag_id rejected');
assertSameValue(null, PublicScheduleHelper::normalizeTagId('', $validTagIds), 'Empty tag_id returns null');
assertSameValue(null, PublicScheduleHelper::normalizeTagId(null, $validTagIds), 'Null tag_id returns null');
assertSameValue(null, PublicScheduleHelper::normalizeTagId(['1'], $validTagIds), 'Array tag_id rejected');

// 3b. buildQueryUrl tests
assertSameValue(
    'schedule.php?view=day',
    PublicScheduleHelper::buildQueryUrl('schedule.php', ['view' => 'day', 'date' => null, 'tag_id' => null]),
    'buildQueryUrl omits null date and tag_id parameters'
);
assertSameValue(
    'schedule.php?view=week&tag_id=2',
    PublicScheduleHelper::buildQueryUrl('schedule.php', ['view' => 'week', 'tag_id' => 2]),
    'buildQueryUrl preserves view and tag_id when date is omitted'
);
assertSameValue(
    'schedule.php',
    PublicScheduleHelper::buildQueryUrl('schedule.php', ['view' => null, 'date' => '', 'tag_id' => null]),
    'buildQueryUrl returns bare path when all parameters are null or empty'
);

// 4. computePeriodMeta tests
// 4a. Day view (EST in Dec = UTC-5)
$dayEst = PublicScheduleHelper::computePeriodMeta('day', '2026-12-15', '2026-12-15');
assertSameValue('2026-12-15 05:00:00', $dayEst['range_start_utc'], 'EST day start UTC');
assertSameValue('2026-12-16 05:00:00', $dayEst['range_end_utc'], 'EST day end UTC');
assertSameValue('2026-12-14', $dayEst['prev_date'], 'Day prev_date');
assertSameValue('2026-12-16', $dayEst['next_date'], 'Day next_date');
assertSameValue('Tuesday, December 15, 2026', $dayEst['period_label'], 'Day period label');

// 4b. Day view (EDT in July = UTC-4)
$dayEdt = PublicScheduleHelper::computePeriodMeta('day', '2026-07-15', '2026-12-15');
assertSameValue('2026-07-15 04:00:00', $dayEdt['range_start_utc'], 'EDT day start UTC');
assertSameValue('2026-07-16 04:00:00', $dayEdt['range_end_utc'], 'EDT day end UTC');

// 4c. Week view (mid-week -> Sun..Sat)
$weekMid = PublicScheduleHelper::computePeriodMeta('week', '2026-12-16', '2026-12-15');
assertSameValue('2026-12-13', $weekMid['start_week'], 'Mid-week resolves Sunday start');
assertSameValue('2026-12-19', $weekMid['end_week'], 'Mid-week resolves Saturday end');
assertSameValue('2026-12-06', $weekMid['prev_date'], 'Week prev_date');
assertSameValue('2026-12-20', $weekMid['next_date'], 'Week next_date');
assertSameValue(7, count($weekMid['week_dates']), 'Week has 7 dates');
assertSameValue('Dec 13 – Dec 19, 2026', $weekMid['period_label'], 'Same-year week label');

// 4d. Week view (Sunday stays on same week, year-crossing label)
$weekSun = PublicScheduleHelper::computePeriodMeta('week', '2026-12-27', '2026-12-15');
assertSameValue('2026-12-27', $weekSun['start_week'], 'Sunday stays on own week');
assertSameValue('2027-01-02', $weekSun['end_week'], 'Year-crossing week end');
assertSameValue('Dec 27, 2026 – Jan 2, 2027', $weekSun['period_label'], 'Year-crossing week label');

// 4e. Month view (explicit March 31 rollover safety check)
$monthMar = PublicScheduleHelper::computePeriodMeta('month', '2026-03-31', '2026-12-15');
assertSameValue('2026-02-01', $monthMar['prev_date'], 'March 31 prev_date resolves cleanly to Feb 1');
assertSameValue('2026-04-01', $monthMar['next_date'], 'March 31 next_date resolves cleanly to Apr 1');
assertSameValue(31, $monthMar['days_in_month'], 'March has 31 days');
assertSameValue('March 2026', $monthMar['period_label'], 'Month period label');
assertSameValue('2026-03-01 05:00:00', $monthMar['range_start_utc'], 'March start UTC (EST)');
assertSameValue('2026-04-01 04:00:00', $monthMar['range_end_utc'], 'April 1 end UTC (EDT after DST)');

// 5. resolveEventTagNames tests
$tagMap = [1 => 'WRHU', 2 => 'HAWC', 3 => 'SPEV'];
assertSameValue(
    ['HAWC', 'WRHU'],
    PublicScheduleHelper::resolveEventTagNames(['is_consolidated' => true, 'tag_names' => 'WRHU, HAWC, WRHU'], $tagMap),
    'Consolidated multi-tag deduplicates and sorts'
);
assertSameValue(
    ['SPEV'],
    PublicScheduleHelper::resolveEventTagNames(['is_modified' => true, 'tag_name' => 'SPEV', 'tag_names' => 'WRHU, SPEV'], $tagMap),
    'Modified single-tag prefers tag_name'
);
assertSameValue(
    ['HAWC', 'WRHU'],
    PublicScheduleHelper::resolveEventTagNames(['tag_names' => 'WRHU, HAWC'], $tagMap),
    'Comma-separated tag_names parsed'
);
assertSameValue(
    ['HAWC'],
    PublicScheduleHelper::resolveEventTagNames(['tag_id' => 2], $tagMap),
    'Single tag_id resolved via map'
);
assertSameValue(
    ['HAWC', 'SPEV'],
    PublicScheduleHelper::resolveEventTagNames(['tag_ids' => '3,2'], $tagMap),
    'Comma-separated tag_ids resolved via map'
);

// 6. buildPublicEvent tests (safety + statuses + carryover + preemption + duration)
$nowUtc = new DateTimeImmutable('2026-12-15 17:30:00', new DateTimeZone('UTC')); // 12:30 PM EST
$rawLiveEvent = [
    'id' => 42,
    'asset_id' => 999,
    'filename_original' => 'secret_graphic.png',
    'filename_disk' => 'abc123.png',
    'md5_hash' => 'deadbeef',
    'uploaded_by' => 7,
    'edit_url' => 'edit_event.php?id=42',
    'event_name' => 'Midday Live',
    'description' => "  Live studio session\r\nwith special guests.  ",
    'start_time' => '2026-12-15 17:00:00', // 12:00 PM EST
    'end_time' => '2026-12-15 18:30:00',   // 1:30 PM EST
    'priority' => 2,
    'tag_names' => 'WRHU',
    'preemptions' => [
        [
            'type' => 'end',
            'start_time' => '2026-12-15 18:30:00',
            'end_time' => '2026-12-15 19:00:00',
            'tag_name' => 'WRHU',
            'preempted_by' => ['NY Islanders'],
        ],
    ],
];
$pubLive = PublicScheduleHelper::buildPublicEvent($rawLiveEvent, '2026-12-15', $tagMap, $nowUtc);
foreach (['id', 'asset_id', 'filename_original', 'filename_disk', 'md5_hash', 'uploaded_by', 'edit_url'] as $forbiddenKey) {
    assertTrueValue(!array_key_exists($forbiddenKey, $pubLive), "Public event omits sensitive key: $forbiddenKey");
}
assertSameValue('live', $pubLive['status'], 'Live event status');
assertSameValue('1h 30m', $pubLive['duration_label'], 'Duration label 1h 30m');
assertSameValue('Medium', $pubLive['priority_label'], 'Priority label Medium');
assertSameValue('Preempted by NY Islanders (1:30p WRHU)', $pubLive['preemption_label'], 'Preemption summary includes preempting show name');
assertSameValue("Live studio session\nwith special guests.", $pubLive['description'], 'Public event normalizes description');
assertSameValue('Preempted by NY Islanders (1:30p WRHU) | Live studio session with special guests.', $pubLive['title_tooltip'], 'Tooltip includes collapsed description excerpt');

// Legacy unnamed preemption record fallback
$pubLegacyPreempt = PublicScheduleHelper::buildPublicEvent([
    'event_name' => 'Legacy Preempted',
    'start_time' => '2026-12-15 17:00:00',
    'end_time' => '2026-12-15 18:30:00',
    'priority' => 1,
    'tag_names' => 'WRHU',
    'preemptions' => [
        ['type' => 'end', 'start_time' => '2026-12-15 18:30:00', 'end_time' => '2026-12-15 19:00:00', 'tag_name' => 'WRHU'],
    ],
], '2026-12-15', $tagMap, $nowUtc);
assertSameValue('Preempted: 1:30p WRHU', $pubLegacyPreempt['preemption_label'], 'Legacy preemption summary fallback preserved');

// End-to-end ScheduleLogic::resolveSchedule -> PublicScheduleHelper::buildPublicEvent
$resolvedPipeline = ScheduleLogic::resolveSchedule([
    [
        'id' => 501,
        'tag_id' => 1,
        'tag_name' => 'WRHU',
        'event_name' => 'Regular Show',
        'start_time' => '2026-12-15 18:00:00',
        'end_time' => '2026-12-15 20:00:00',
        'priority' => 0,
    ],
    [
        'id' => 502,
        'tag_id' => 1,
        'tag_name' => 'WRHU',
        'event_name' => 'Hofstra Basketball',
        'start_time' => '2026-12-15 19:00:00',
        'end_time' => '2026-12-15 21:00:00',
        'priority' => 2,
    ],
], $tagMap);
$regularSeg = array_values(array_filter($resolvedPipeline, fn($e) => (int) $e['id'] === 501));
assertSameValue(1, count($regularSeg), 'End-to-end pipeline retains unpreempted portion of Regular Show');
$pubPipeline = PublicScheduleHelper::buildPublicEvent($regularSeg[0], '2026-12-15', $tagMap, $nowUtc);
assertSameValue('Preempted by Hofstra Basketball (2:00p WRHU)', $pubPipeline['preemption_label'], 'End-to-end public preemption_label shows preempting event name');
assertSameValue('Preempted by Hofstra Basketball (2:00p WRHU)', $pubPipeline['title_tooltip'], 'End-to-end public title_tooltip shows preempting event name');

$pubPast = PublicScheduleHelper::buildPublicEvent([
    'event_name' => 'Morning Show',
    'description' => "   \r\n\t  ",
    'start_time' => '2026-12-15 13:00:00',
    'end_time' => '2026-12-15 15:00:00',
    'priority' => 0,
], '2026-12-15', $tagMap, $nowUtc);
assertSameValue('past', $pubPast['status'], 'Past event status');
assertSameValue('2h', $pubPast['duration_label'], 'Duration label 2h');
assertSameValue('', $pubPast['description'], 'Whitespace-only description normalizes to empty string');

$pubFuture = PublicScheduleHelper::buildPublicEvent([
    'event_name' => 'Evening Show',
    'description' => str_repeat('word ', 40),
    'start_time' => '2026-12-15 23:00:00',
    'end_time' => '2026-12-15 23:45:00',
    'priority' => 3,
], '2026-12-15', $tagMap, $nowUtc);
assertSameValue('future', $pubFuture['status'], 'Future event status');
assertSameValue('45m', $pubFuture['duration_label'], 'Duration label 45m');
assertTrueValue(strpos($pubFuture['title_tooltip'], '…') !== false, 'Long description tooltip is truncated with ellipsis');

$pubGap = PublicScheduleHelper::buildPublicEvent([
    'type' => 'default_gap',
    'event_name' => 'Default - Unscheduled',
    'description' => 'Should not appear on gaps',
    'start_time' => '2026-12-15 05:00:00',
    'end_time' => '2026-12-15 05:00:30',
    'priority' => -1,
], '2026-12-15', $tagMap, $nowUtc);
assertSameValue('gap', $pubGap['status'], 'Gap event status');
assertSameValue('< 1m', $pubGap['duration_label'], 'Sub-minute duration label');
assertSameValue('', $pubGap['description'], 'Gap event ignores description');

// 6b. Description helper tests
assertSameValue('', PublicScheduleHelper::normalizeDescription(null), 'Null description normalizes to empty string');
assertSameValue("Line 1\nLine 2", PublicScheduleHelper::normalizeDescription("  Line 1\r\nLine 2  "), 'CRLF normalized and trimmed');
assertSameValue('Hello world', PublicScheduleHelper::buildTooltipExcerpt("Hello\n\t  world", 50), 'Tooltip excerpt collapses whitespace');
$longExcerpt = PublicScheduleHelper::buildTooltipExcerpt(str_repeat('a', 150), 20);
assertSameValue(str_repeat('a', 19) . '…', $longExcerpt, 'Tooltip excerpt truncates at max length');

// 7. groupEventsForView tests
// 7a. Day view fills gaps chronologically
$dayItems = PublicScheduleHelper::groupEventsForView(
    'day',
    [
        ['id' => 1, 'event_name' => 'Afternoon', 'start_time' => '2026-12-15 18:00:00', 'end_time' => '2026-12-15 19:00:00', 'priority' => 0, 'tag_id' => 1],
    ],
    $dayEst,
    $tagMap,
    $nowUtc
);
assertSameValue(3, count($dayItems), 'Day view fills leading and trailing gaps around 1 event');
assertSameValue(true, $dayItems[0]['is_gap'], 'First day item is gap');
assertSameValue('Afternoon', $dayItems[1]['event_name'], 'Middle day item is event');
assertSameValue(true, $dayItems[2]['is_gap'], 'Last day item is gap');

// 7b. Week view overnight carryover + midnight boundary exclusion
$weekMeta = PublicScheduleHelper::computePeriodMeta('week', '2026-12-15', '2026-12-15');
$overnight = [
    'id' => 2,
    'event_name' => 'Late Night Jazz',
    'start_time' => '2026-12-15 03:00:00', // Mon Dec 14 10:00 PM EST
    'end_time' => '2026-12-15 07:00:00',   // Tue Dec 15 02:00 AM EST
    'priority' => 0,
    'tag_id' => 1,
];
$endsMidnight = [
    'id' => 3,
    'event_name' => 'Midnight Sign-Off',
    'start_time' => '2026-12-15 03:00:00', // Mon Dec 14 10:00 PM EST
    'end_time' => '2026-12-15 05:00:00',   // Tue Dec 15 12:00 AM EST exact
    'priority' => 0,
    'tag_id' => 1,
];
$weekGrouped = PublicScheduleHelper::groupEventsForView('week', [$overnight, $endsMidnight], $weekMeta, $tagMap, $nowUtc);
assertSameValue(2, count($weekGrouped['2026-12-14']), 'Monday contains both shows');
assertSameValue(false, $weekGrouped['2026-12-14'][0]['show_carryover_suffix'], 'Monday start does not carry over suffix');
assertSameValue(1, count($weekGrouped['2026-12-15']), 'Tuesday contains only overnight carryover, not exact-midnight end');
assertSameValue(true, $weekGrouped['2026-12-15'][0]['show_carryover_suffix'], 'Tuesday marks overnight show with (cont\'d.)');
assertSameValue("Late Night Jazz (cont'd.)", $weekGrouped['2026-12-15'][0]['display_name'], 'Carryover display name');

// 7c. Month view buckets including carryover across day boundary
$monthDecMeta = PublicScheduleHelper::computePeriodMeta('month', '2026-12-15', '2026-12-15');
$monthGrouped = PublicScheduleHelper::groupEventsForView('month', [$overnight], $monthDecMeta, $tagMap, $nowUtc);
assertSameValue(1, count($monthGrouped[14]), 'Month day 14 includes overnight show');
assertSameValue(false, $monthGrouped[14][0]['show_carryover_suffix'], 'Month day 14 no suffix');
assertSameValue(1, count($monthGrouped[15]), 'Month day 15 includes overnight show');
assertSameValue(true, $monthGrouped[15][0]['show_carryover_suffix'], 'Month day 15 has carryover suffix');

// 8. Security & isolation assertions on root/admin/schedule.php
$scheduleSrc = file_get_contents(__DIR__ . '/admin/schedule.php');
assertTrueValue($scheduleSrc !== false, 'schedule.php exists and is readable');
if ($scheduleSrc !== false) {
    $forbiddenTokens = [
        'auth.php',
        'session_start',
        'navbar.php',
        'serve_asset.php',
        'edit_event.php',
        'create_event.php',
        'api_graph_data.php',
        'api_upload.php',
    ];
    foreach ($forbiddenTokens as $tok) {
        assertTrueValue(strpos($scheduleSrc, $tok) === false, "schedule.php must not reference '$tok'");
    }
    assertTrueValue(strpos($scheduleSrc, '405') !== false, 'schedule.php enforces 405 Method Not Allowed');
    assertTrueValue(strpos($scheduleSrc, 'Allow: GET, HEAD') !== false, 'schedule.php sends Allow: GET, HEAD');
    assertTrueValue(strpos($scheduleSrc, 'closedby="any"') !== false, 'schedule.php uses closedby="any" on <dialog>');
    assertTrueValue(strpos($scheduleSrc, 'publicDialogDescription') !== false, 'schedule.php includes dialog description element');
    assertTrueValue(strpos($scheduleSrc, 'public-day-event-description') !== false, 'schedule.php renders day view descriptions');
    $todayUrlMatched = preg_match('/\$todayUrl\s*=\s*PublicScheduleHelper::buildQueryUrl\((.*?)\);/s', $scheduleSrc, $todayUrlMatch) === 1;
    assertTrueValue($todayUrlMatched, 'schedule.php builds $todayUrl via PublicScheduleHelper::buildQueryUrl');
    if ($todayUrlMatched) {
        assertTrueValue(strpos($todayUrlMatch[1], "'date'") === false, '$todayUrl omits date parameter so schedule advances automatically after midnight');
        assertTrueValue(strpos($todayUrlMatch[1], "'view'") !== false, '$todayUrl preserves view parameter');
        assertTrueValue(strpos($todayUrlMatch[1], "'tag_id'") !== false, '$todayUrl preserves tag_id parameter');
    }
}

// 9. Default landing page routing assertions (nginx_default.conf + index.php fallback)
$nginxConf = file_get_contents(__DIR__ . '/../nginx_default.conf');
assertTrueValue($nginxConf !== false, 'nginx_default.conf exists and is readable');
if ($nginxConf !== false) {
    assertTrueValue(
        strpos($nginxConf, 'index schedule.php index.php phpinfo.php index.html;') !== false,
        'nginx_default.conf sets schedule.php as default directory index on public HTTPS server'
    );
    assertTrueValue(
        strpos($nginxConf, 'try_files $uri $uri/ /schedule.php?$query_string;') !== false,
        'nginx_default.conf routes fallback / requests to schedule.php'
    );
    assertTrueValue(
        strpos($nginxConf, 'index index.php index.html index.htm;') !== false,
        'nginx_default.conf leaves Tailscale /myadmin/ index directive untouched'
    );
}

$adminIndexSrc = file_get_contents(__DIR__ . '/admin/index.php');
assertTrueValue($adminIndexSrc !== false, 'admin/index.php exists and is readable');
if ($adminIndexSrc !== false) {
    $posRedirect = strpos($adminIndexSrc, "header('Location: schedule.php'");
    $posAuth = strpos($adminIndexSrc, "require_once 'auth.php';");
    assertTrueValue($posRedirect !== false, 'admin/index.php includes root / fallback redirect to schedule.php');
    assertTrueValue($posAuth !== false, 'admin/index.php still enforces auth.php');
    if ($posRedirect !== false && $posAuth !== false) {
        assertTrueValue($posRedirect < $posAuth, 'admin/index.php root / redirect runs before auth.php');
    }
}

echo "Summary: $passCount passed, $failCount failed\n";
if ($failCount > 0) {
    exit(1);
}
