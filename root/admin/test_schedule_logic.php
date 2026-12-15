<?php
require_once 'ScheduleLogic.php';

$passCount = 0;
$failCount = 0;

function runTest($name, $events, $expectedCount, ?array $expectedSegments = null)
{
    global $passCount, $failCount;
    echo "Running Test: $name\n";
    $resolved = ScheduleLogic::resolveSchedule($events);

    echo "Input Events: " . count($events) . "\n";
    echo "Resolved Segments: " . count($resolved) . "\n";

    foreach ($resolved as $r) {
        echo "  [{$r['priority']}] {$r['start_time']} - {$r['end_time']} ({$r['event_name']})\n";
    }

    $ok = (count($resolved) === $expectedCount);
    if ($ok && $expectedSegments !== null) {
        foreach ($expectedSegments as $idx => $exp) {
            $actual = $resolved[$idx] ?? null;
            if (
                !$actual ||
                (int) $actual['priority'] !== $exp['priority'] ||
                $actual['start_time'] !== $exp['start_time'] ||
                $actual['end_time'] !== $exp['end_time']
            ) {
                $ok = false;
                echo "  Mismatch at segment $idx\n";
                break;
            }
        }
    }

    if ($ok) {
        $passCount++;
        echo "PASS\n";
    } else {
        $failCount++;
        echo "FAIL (Expected $expectedCount)\n";
    }
    echo "------------------------------------------------\n";
}

// Scenario 1: Simple Overlap (High Prio starts after Low Prio)
$events1 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 13:00:00'],
];
// Expected: Low (10-11), High (11-13) -> 2 segments

// Scenario 2: Enveloped (High Prio completely covers Low Prio)
$events2 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 11:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 09:00:00', 'end_time' => '2025-01-01 12:00:00'],
];
// Expected: High (09-12) -> 1 segment (Low is gone)

// Scenario 3: Middle Preemption (High Prio splits Low Prio)
$events3 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 14:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 12:00:00'],
];
// Expected: Low (10-11), High (11-12), Low (12-14) -> 3 segments

// Scenario 4: Multi-level Priority
$events4 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 14:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Med', 'priority' => 5, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 13:00:00'],
    ['id' => 3, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 11:30:00', 'end_time' => '2025-01-01 12:30:00'],
];
// Expected: 
// Low (10-11)
// Med (11-11:30)
// High (11:30-12:30)
// Med (12:30-13)
// Low (13-14)
// Total 5 segments

runTest('Simple Overlap', $events1, 2);
runTest('Enveloped', $events2, 1);
runTest('Middle Preemption', $events3, 3);
runTest('Multi-level Priority', $events4, 5);

// Scenario 5: Beginning Preemption (High Prio starts before Low and ends during it)
$events5 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 09:00:00', 'end_time' => '2025-01-01 11:00:00'],
];
// Expected: High (09-11), Low (11-12) -> 2 segments (Low's start time becomes 11:00)
runTest('Beginning Preemption', $events5, 2);

// Scenario 6: Beginning Preemption at Same Start Time (High Prio starts at same time, ends earlier)
$events6 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High', 'priority' => 10, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 11:00:00'],
];
// Expected: High (10-11), Low (11-12) -> 2 segments (Low's start time becomes 11:00)
runTest('Beginning Preemption (Same Start)', $events6, 2);

// Scenario 7: Same Priority (No preemption between equal priority events)
$events7 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Show A', 'priority' => 0, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Show B', 'priority' => 0, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 13:00:00'],
];
// Expected: Show A (10-12), Show B (11-13) -> 2 segments (neither preempts the other)
runTest('Equal Priority Non-Preemption', $events7, 2);

// Scenario 8: Multi-tag support via tag_ids
$events8 = [
    ['id' => 1, 'tag_ids' => '1,2', 'event_name' => 'Low Multi-tag', 'priority' => 1, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'High Tag 1', 'priority' => 10, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 13:00:00'],
];
// On tag 1: Low (10-11), High (11-13) -> 2 segments
// On tag 2: Low (10-12) -> 1 segment
// Total resolved across tags: 3 segments
runTest('Multi-tag Resolution', $events8, 3);

// Scenario 9: Low Preempts Normal, Yields to Medium
$events9 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Normal', 'priority' => ScheduleLogic::PRIORITY_NORMAL, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 14:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => ScheduleLogic::PRIORITY_LOW, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 13:00:00'],
    ['id' => 3, 'tag_id' => 1, 'event_name' => 'Medium', 'priority' => ScheduleLogic::PRIORITY_MEDIUM, 'start_time' => '2025-01-01 11:30:00', 'end_time' => '2025-01-01 12:30:00'],
];
runTest('Low Preempts Normal, Yields to Medium', $events9, 5, [
    ['priority' => 0, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 11:00:00'],
    ['priority' => 1, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 11:30:00'],
    ['priority' => 2, 'start_time' => '2025-01-01 11:30:00', 'end_time' => '2025-01-01 12:30:00'],
    ['priority' => 1, 'start_time' => '2025-01-01 12:30:00', 'end_time' => '2025-01-01 13:00:00'],
    ['priority' => 0, 'start_time' => '2025-01-01 13:00:00', 'end_time' => '2025-01-01 14:00:00'],
]);

// Scenario 10: Full 4-Tier Preemption (0 < 1 < 2 < 3)
$events10 = [
    ['id' => 1, 'tag_id' => 1, 'event_name' => 'Normal', 'priority' => ScheduleLogic::PRIORITY_NORMAL, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 16:00:00'],
    ['id' => 2, 'tag_id' => 1, 'event_name' => 'Low', 'priority' => ScheduleLogic::PRIORITY_LOW, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 15:00:00'],
    ['id' => 3, 'tag_id' => 1, 'event_name' => 'Medium', 'priority' => ScheduleLogic::PRIORITY_MEDIUM, 'start_time' => '2025-01-01 12:00:00', 'end_time' => '2025-01-01 14:00:00'],
    ['id' => 4, 'tag_id' => 1, 'event_name' => 'High', 'priority' => ScheduleLogic::PRIORITY_HIGH, 'start_time' => '2025-01-01 12:30:00', 'end_time' => '2025-01-01 13:30:00'],
];
runTest('Full 4-Tier Preemption (0 < 1 < 2 < 3)', $events10, 7, [
    ['priority' => 0, 'start_time' => '2025-01-01 10:00:00', 'end_time' => '2025-01-01 11:00:00'],
    ['priority' => 1, 'start_time' => '2025-01-01 11:00:00', 'end_time' => '2025-01-01 12:00:00'],
    ['priority' => 2, 'start_time' => '2025-01-01 12:00:00', 'end_time' => '2025-01-01 12:30:00'],
    ['priority' => 3, 'start_time' => '2025-01-01 12:30:00', 'end_time' => '2025-01-01 13:30:00'],
    ['priority' => 2, 'start_time' => '2025-01-01 13:30:00', 'end_time' => '2025-01-01 14:00:00'],
    ['priority' => 1, 'start_time' => '2025-01-01 14:00:00', 'end_time' => '2025-01-01 15:00:00'],
    ['priority' => 0, 'start_time' => '2025-01-01 15:00:00', 'end_time' => '2025-01-01 16:00:00'],
]);

// Priority Metadata Checks
echo "Running Test: ScheduleLogic::getPriorityMeta()\n";
$expectedMeta = [
    -1 => ['label' => 'None', 'class' => 'p-0'],
    0 => ['label' => 'Normal', 'class' => 'p-0'],
    1 => ['label' => 'Low', 'class' => 'p-1'],
    2 => ['label' => 'Medium', 'class' => 'p-2'],
    3 => ['label' => 'High', 'class' => 'p-3'],
];
$metaOk = true;
foreach ($expectedMeta as $prioVal => $exp) {
    $actual = ScheduleLogic::getPriorityMeta($prioVal);
    if ($actual !== $exp) {
        $metaOk = false;
        echo "  FAIL for priority $prioVal: got " . json_encode($actual) . ", expected " . json_encode($exp) . "\n";
    }
}
if ($metaOk) {
    $passCount++;
    echo "PASS\n";
} else {
    $failCount++;
}
echo "------------------------------------------------\n";

function runConsolidationTest($name, array $events, array $tagNamesById, callable $assertFn)
{
    global $passCount, $failCount;
    echo "Running Test: $name\n";
    $resolved = ScheduleLogic::resolveSchedule($events, $tagNamesById);
    $consolidated = ScheduleLogic::deduplicateSegments($resolved, $tagNamesById);

    foreach ($consolidated as $c) {
        $summary = ScheduleLogic::formatPreemptionSummary($c, 'America/New_York');
        $tags = $c['tag_names'] ?? ($c['tag_name'] ?? '');
        echo "  [id={$c['id']}] {$c['start_time']} - {$c['end_time']} ({$c['event_name']}) tags=[$tags] summary=[$summary]\n";
    }

    $err = $assertFn($consolidated);
    if ($err === null) {
        $passCount++;
        echo "PASS\n";
    } else {
        $failCount++;
        echo "FAIL: $err\n";
    }
    echo "------------------------------------------------\n";
}

$testTagMap = [1 => 'WRHU', 2 => 'HAWC', 3 => 'SPEV'];

// Consolidation 1: Multi-tag tail preemption on one tag (Nets 5:00p-7:30p EST on HAWC+WRHU, Islanders 6:15p-9:45p EST on WRHU+SPEV)
runConsolidationTest(
    'Consolidate: Multi-tag tail preemption on one tag (Nets + Islanders)',
    [
        ['id' => 101, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Long Island Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 101, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Long Island Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 202, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'NY Islanders', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:45:00'],
        ['id' => 202, 'tag_id' => 3, 'tag_name' => 'SPEV', 'event_name' => 'NY Islanders', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:45:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 101));
        $isles = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 202));
        if (count($nets) !== 1) return 'Expected 1 consolidated Nets event, got ' . count($nets);
        if (count($isles) !== 1) return 'Expected 1 consolidated Islanders event, got ' . count($isles);
        $n = $nets[0];
        if ($n['start_time'] !== '2025-01-15 22:00:00' || $n['end_time'] !== '2025-01-16 00:30:00') {
            return 'Unexpected Nets span: ' . $n['start_time'] . ' - ' . $n['end_time'];
        }
        if (($n['tag_names'] ?? '') !== 'HAWC, WRHU') return 'Unexpected tag_names: ' . ($n['tag_names'] ?? '');
        if (empty($n['is_modified'])) return 'Expected Nets is_modified=true';
        $summary = ScheduleLogic::formatPreemptionSummary($n, 'America/New_York');
        if ($summary !== 'Preempted by NY Islanders (6:15p WRHU)') return 'Unexpected summary: ' . $summary;
        if (ScheduleLogic::formatPreemptionSummary($isles[0], 'America/New_York') !== '') return 'Islanders should not be preempted';
        return null;
    }
);

// Consolidation 2: Multi-tag head preemption on one tag (5:00p-5:30p EST on WRHU)
runConsolidationTest(
    'Consolidate: Multi-tag head preemption on one tag',
    [
        ['id' => 102, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 102, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 203, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High Show', 'priority' => 3, 'start_time' => '2025-01-15 21:30:00', 'end_time' => '2025-01-15 22:30:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 102));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        if ($nets[0]['start_time'] !== '2025-01-15 22:00:00' || $nets[0]['end_time'] !== '2025-01-16 00:30:00') return 'Unexpected span';
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by High Show (5:00p-5:30p WRHU)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 3: Multi-tag middle preemption on one tag (6:00p-6:30p EST on WRHU)
runConsolidationTest(
    'Consolidate: Multi-tag middle preemption on one tag',
    [
        ['id' => 103, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 103, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 204, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High Show', 'priority' => 3, 'start_time' => '2025-01-15 23:00:00', 'end_time' => '2025-01-15 23:30:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 103));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by High Show (6:00p-6:30p WRHU)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 4: Multi-tag full preemption on one tag, unpreempted on another
runConsolidationTest(
    'Consolidate: Full preemption on one tag, unpreempted on another',
    [
        ['id' => 104, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 104, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 205, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High Show', 'priority' => 3, 'start_time' => '2025-01-15 21:00:00', 'end_time' => '2025-01-16 01:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 104));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        if (($nets[0]['tag_names'] ?? '') !== 'HAWC, WRHU') return 'Unexpected tag_names: ' . ($nets[0]['tag_names'] ?? '');
        if (empty($nets[0]['is_modified'])) return 'Expected is_modified=true';
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by High Show (All WRHU)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 5: Different tail preemptions on two tags (WRHU at 6:15p, HAWC at 7:00p)
runConsolidationTest(
    'Consolidate: Different tail preemptions on two tags',
    [
        ['id' => 105, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 105, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 206, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High WRHU', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:00:00'],
        ['id' => 207, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'High HAWC', 'priority' => 3, 'start_time' => '2025-01-16 00:00:00', 'end_time' => '2025-01-16 02:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 105));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        if ($nets[0]['start_time'] !== '2025-01-15 22:00:00' || $nets[0]['end_time'] !== '2025-01-16 00:00:00') return 'Unexpected span';
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by High WRHU (6:15p WRHU), High HAWC (7:00p HAWC)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 6: Identical tail preemption on both tags (6:15p)
runConsolidationTest(
    'Consolidate: Identical tail preemption on both tags',
    [
        ['id' => 106, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 106, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 208, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High Both', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:00:00'],
        ['id' => 208, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'High Both', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 106));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        if ($nets[0]['start_time'] !== '2025-01-15 22:00:00' || $nets[0]['end_time'] !== '2025-01-15 23:15:00') return 'Unexpected span';
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by High Both (6:15p HAWC, WRHU)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 7: Unpreempted multi-tag event
runConsolidationTest(
    'Consolidate: Unpreempted multi-tag event',
    [
        ['id' => 107, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 107, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        if (count($consolidated) !== 1) return 'Expected 1 event';
        if (!empty($consolidated[0]['is_modified'])) return 'Expected is_modified falsy';
        if (ScheduleLogic::formatPreemptionSummary($consolidated[0], 'America/New_York') !== '') return 'Expected empty summary';
        return null;
    }
);

// Consolidation 8: Single-tag middle preemption remains 2 chronological segments
runConsolidationTest(
    'Consolidate: Single-tag middle preemption stays 2 segments',
    [
        ['id' => 108, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Show', 'priority' => 1, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 19:00:00'],
        ['id' => 209, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High', 'priority' => 3, 'start_time' => '2025-01-15 16:00:00', 'end_time' => '2025-01-15 17:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $shows = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 108));
        if (count($shows) !== 2) return 'Expected 2 segments, got ' . count($shows);
        if ($shows[0]['start_time'] !== '2025-01-15 15:00:00' || $shows[0]['end_time'] !== '2025-01-15 16:00:00') return 'Unexpected first segment';
        if ($shows[1]['start_time'] !== '2025-01-15 17:00:00' || $shows[1]['end_time'] !== '2025-01-15 19:00:00') return 'Unexpected second segment';
        foreach ($shows as $s) {
            $summary = ScheduleLogic::formatPreemptionSummary($s, 'America/New_York');
            if ($summary !== 'Preempted by High (11:00a-12:00p WRHU)') return 'Unexpected summary: ' . $summary;
        }
        return null;
    }
);

// Consolidation 9: Recurring multi-tag instance using tag_ids + $tagNamesById map
runConsolidationTest(
    'Consolidate: Recurring multi-tag instance via tag_ids',
    [
        ['id' => 'recur_55_1736978400', 'tag_ids' => '1,2', 'event_name' => 'Daily Show', 'priority' => 1, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 210, 'tag_id' => 1, 'event_name' => 'High Special', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 01:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $rec = array_values(array_filter($consolidated, fn($e) => $e['id'] === 'recur_55_1736978400'));
        if (count($rec) !== 1) return 'Expected 1 consolidated recurring instance, got ' . count($rec);
        if (($rec[0]['tag_names'] ?? '') !== 'HAWC, WRHU') return 'Unexpected tag_names: ' . ($rec[0]['tag_names'] ?? '');
        $summary = ScheduleLogic::formatPreemptionSummary($rec[0], 'America/New_York');
        if ($summary !== 'Preempted by High Special (6:15p WRHU)') return 'Unexpected summary: ' . $summary;
        return null;
    }
);

// Consolidation 10: Back-to-back higher-priority shows preempting one contiguous middle gap
runConsolidationTest(
    'Consolidate: Back-to-back higher-priority shows in one contiguous gap',
    [
        ['id' => 109, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Base Show', 'priority' => 0, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 19:00:00'],
        ['id' => 211, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High A', 'priority' => 3, 'start_time' => '2025-01-15 16:00:00', 'end_time' => '2025-01-15 17:00:00'],
        ['id' => 212, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'High B', 'priority' => 3, 'start_time' => '2025-01-15 17:00:00', 'end_time' => '2025-01-15 18:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $base = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 109));
        if (count($base) !== 2) return 'Expected 2 base segments, got ' . count($base);
        foreach ($base as $seg) {
            $summary = ScheduleLogic::formatPreemptionSummary($seg, 'America/New_York');
            if ($summary !== 'Preempted by High A & High B (11:00a-1:00p WRHU)') {
                return 'Unexpected summary: ' . $summary;
            }
        }
        return null;
    }
);

// Consolidation 11: Same higher-priority show preempting two tags at different times coalesces under one show name
runConsolidationTest(
    'Consolidate: Same show preempting two tags at different times coalesces',
    [
        ['id' => 110, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 110, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Nets', 'priority' => 2, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 00:30:00'],
        ['id' => 213, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'NY Islanders', 'priority' => 3, 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 02:00:00'],
        ['id' => 213, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'NY Islanders', 'priority' => 3, 'start_time' => '2025-01-16 00:00:00', 'end_time' => '2025-01-16 02:00:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $nets = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 110));
        if (count($nets) !== 1) return 'Expected 1 Nets event, got ' . count($nets);
        $summary = ScheduleLogic::formatPreemptionSummary($nets[0], 'America/New_York');
        if ($summary !== 'Preempted by NY Islanders (6:15p WRHU, 7:00p HAWC)') {
            return 'Unexpected summary: ' . $summary;
        }
        return null;
    }
);

// Consolidation 12: Enveloped middle-priority show does not appear in lowest-priority event's preempted_by
runConsolidationTest(
    'Consolidate: Enveloped middle-priority show excluded from preempted_by',
    [
        ['id' => 111, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Low Show', 'priority' => 0, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 19:00:00'],
        ['id' => 112, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Enveloped Mid', 'priority' => 2, 'start_time' => '2025-01-15 16:00:00', 'end_time' => '2025-01-15 17:00:00'],
        ['id' => 214, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Covering High', 'priority' => 3, 'start_time' => '2025-01-15 15:30:00', 'end_time' => '2025-01-15 17:30:00'],
    ],
    $testTagMap,
    function (array $consolidated): ?string {
        $low = array_values(array_filter($consolidated, fn($e) => (int) $e['id'] === 111));
        if (count($low) !== 2) return 'Expected 2 Low Show segments, got ' . count($low);
        $summary = ScheduleLogic::formatPreemptionSummary($low[0], 'America/New_York');
        if ($summary !== 'Preempted by Covering High (10:30a-12:30p WRHU)') {
            return 'Unexpected summary: ' . $summary;
        }
        return null;
    }
);

// Backwards compatibility: synthetic preemption record without preempted_by
echo "Running Test: Legacy preemption record without preempted_by\n";
$legacySummary = ScheduleLogic::formatPreemptionSummary([
    'is_modified' => true,
    'preemptions' => [
        ['type' => 'end', 'start_time' => '2025-01-15 23:15:00', 'end_time' => '2025-01-16 00:30:00', 'tag_name' => 'WRHU'],
    ],
], 'America/New_York');
if ($legacySummary === 'Preempted: 6:15p WRHU') {
    $passCount++;
    echo "PASS\n";
} else {
    $failCount++;
    echo "FAIL: Expected 'Preempted: 6:15p WRHU', got '$legacySummary'\n";
}
echo "------------------------------------------------\n";

function runFillGapsTest(string $name, array $events, string $dateStr, callable $assertFn)
{
    global $passCount, $failCount;
    echo "Running Test: $name\n";
    $filled = ScheduleLogic::fillGaps($events, $dateStr);

    foreach ($filled as $item) {
        $type = $item['type'] ?? 'event';
        $prio = $item['priority'] ?? 0;
        echo "  [{$type} prio={$prio}] {$item['start_time']} - {$item['end_time']} ({$item['event_name']})\n";
    }

    $err = $assertFn($filled);
    if ($err === null) {
        $passCount++;
        echo "PASS\n";
    } else {
        $failCount++;
        echo "FAIL: $err\n";
    }
    echo "------------------------------------------------\n";
}

// FillGaps 1: Unsorted events input -> strictly sorted chronologically with default gaps
runFillGapsTest(
    'FillGaps: Unsorted input sorted chronologically with gaps',
    [
        ['id' => 2, 'event_name' => 'Afternoon Show', 'priority' => 0, 'start_time' => '2025-01-15 19:00:00', 'end_time' => '2025-01-15 21:00:00'],
        ['id' => 1, 'event_name' => 'Morning Show', 'priority' => 0, 'start_time' => '2025-01-15 13:00:00', 'end_time' => '2025-01-15 15:00:00'],
    ],
    '2025-01-15',
    function (array $filled): ?string {
        $expected = [
            ['default_gap', '2025-01-15 05:00:00', '2025-01-15 13:00:00', 'Default - Unscheduled'],
            ['event',       '2025-01-15 13:00:00', '2025-01-15 15:00:00', 'Morning Show'],
            ['default_gap', '2025-01-15 15:00:00', '2025-01-15 19:00:00', 'Default - Unscheduled'],
            ['event',       '2025-01-15 19:00:00', '2025-01-15 21:00:00', 'Afternoon Show'],
            ['default_gap', '2025-01-15 21:00:00', '2025-01-16 05:00:00', 'Default - Unscheduled'],
        ];
        if (count($filled) !== count($expected)) {
            return 'Expected ' . count($expected) . ' items, got ' . count($filled);
        }
        foreach ($expected as $idx => $exp) {
            $actualType = $filled[$idx]['type'] ?? 'event';
            if (
                $actualType !== $exp[0] ||
                $filled[$idx]['start_time'] !== $exp[1] ||
                $filled[$idx]['end_time'] !== $exp[2] ||
                $filled[$idx]['event_name'] !== $exp[3]
            ) {
                return "Mismatch at index $idx";
            }
        }
        return null;
    }
);

// FillGaps 2: Equal-start_time tie-breaking -> end_time ASC, priority DESC, event_name ASC
runFillGapsTest(
    'FillGaps: Equal start_time tie-breaking',
    [
        ['id' => 1, 'event_name' => 'Longer Show', 'priority' => 3, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 18:00:00'],
        ['id' => 2, 'event_name' => 'Zulu Low', 'priority' => 1, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 17:00:00'],
        ['id' => 3, 'event_name' => 'Bravo Normal', 'priority' => 0, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 17:00:00'],
        ['id' => 4, 'event_name' => 'Alpha Normal', 'priority' => 0, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 17:00:00'],
    ],
    '2025-01-15',
    function (array $filled): ?string {
        $eventNames = array_values(array_map(
            fn($e) => $e['event_name'],
            array_filter($filled, fn($e) => ($e['type'] ?? 'event') !== 'default_gap')
        ));
        $expectedOrder = ['Zulu Low', 'Alpha Normal', 'Bravo Normal', 'Longer Show'];
        if ($eventNames !== $expectedOrder) {
            return 'Unexpected order: ' . implode(' -> ', $eventNames);
        }
        return null;
    }
);

// FillGaps 3: Boundary exclusion (prev-day ending at 00:00 local, next-day starting at 00:00 local)
runFillGapsTest(
    'FillGaps: Boundary exclusion at local midnight',
    [
        ['id' => 1, 'event_name' => 'Prev Day Ends Midnight', 'priority' => 0, 'start_time' => '2025-01-15 03:00:00', 'end_time' => '2025-01-15 05:00:00'],
        ['id' => 2, 'event_name' => 'Day Show', 'priority' => 0, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 16:00:00'],
        ['id' => 3, 'event_name' => 'Next Day Starts Midnight', 'priority' => 0, 'start_time' => '2025-01-16 05:00:00', 'end_time' => '2025-01-16 07:00:00'],
    ],
    '2025-01-15',
    function (array $filled): ?string {
        $names = array_map(fn($e) => $e['event_name'], $filled);
        if (in_array('Prev Day Ends Midnight', $names, true)) {
            return 'Previous day midnight-ending event should be excluded';
        }
        if (in_array('Next Day Starts Midnight', $names, true)) {
            return 'Next day midnight-starting event should be excluded';
        }
        if (count($filled) !== 3 || $filled[0]['start_time'] !== '2025-01-15 05:00:00' || $filled[1]['event_name'] !== 'Day Show' || $filled[2]['end_time'] !== '2025-01-16 05:00:00') {
            return 'Unexpected filled schedule around day boundaries';
        }
        return null;
    }
);

// FillGaps 4: Overnight event starting previous day and ending past local 00:00:00
runFillGapsTest(
    'FillGaps: Overnight event retained first with gap starting at its end',
    [
        ['id' => 1, 'event_name' => 'Overnight Show', 'priority' => 0, 'start_time' => '2025-01-15 04:00:00', 'end_time' => '2025-01-15 06:00:00'],
        ['id' => 2, 'event_name' => 'Morning Show', 'priority' => 0, 'start_time' => '2025-01-15 13:00:00', 'end_time' => '2025-01-15 14:00:00'],
    ],
    '2025-01-15',
    function (array $filled): ?string {
        if (count($filled) !== 4) {
            return 'Expected 4 items, got ' . count($filled);
        }
        if ($filled[0]['event_name'] !== 'Overnight Show') {
            return 'Expected Overnight Show first';
        }
        if (($filled[1]['type'] ?? '') !== 'default_gap' || $filled[1]['start_time'] !== '2025-01-15 06:00:00' || $filled[1]['end_time'] !== '2025-01-15 13:00:00') {
            return 'First gap should start at Overnight Show end_time (06:00 UTC)';
        }
        if ($filled[2]['event_name'] !== 'Morning Show') {
            return 'Expected Morning Show third';
        }
        return null;
    }
);

// FillGaps 5: Full pipeline (resolveSchedule -> deduplicateSegments -> fillGaps) monotonic UTC start_time
echo "Running Test: Full pipeline chronological ordering (resolveSchedule -> deduplicateSegments -> fillGaps)\n";
$pipelineInput = [
    ['id' => 301, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Evening Show', 'priority' => 1, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 01:00:00'],
    ['id' => 301, 'tag_id' => 2, 'tag_name' => 'HAWC', 'event_name' => 'Evening Show', 'priority' => 1, 'start_time' => '2025-01-15 22:00:00', 'end_time' => '2025-01-16 01:00:00'],
    ['id' => 302, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Preempting Special', 'priority' => 3, 'start_time' => '2025-01-15 23:00:00', 'end_time' => '2025-01-16 00:00:00'],
    ['id' => 303, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Midday Split', 'priority' => 0, 'start_time' => '2025-01-15 14:00:00', 'end_time' => '2025-01-15 18:00:00'],
    ['id' => 304, 'tag_id' => 1, 'tag_name' => 'WRHU', 'event_name' => 'Midday High', 'priority' => 3, 'start_time' => '2025-01-15 15:00:00', 'end_time' => '2025-01-15 16:00:00'],
];
$pipelineResolved = ScheduleLogic::resolveSchedule($pipelineInput, $testTagMap);
$pipelineDeduped = ScheduleLogic::deduplicateSegments($pipelineResolved, $testTagMap);
$pipelineDay = ScheduleLogic::fillGaps($pipelineDeduped, '2025-01-15');
$pipelineOk = !empty($pipelineDay);
$prevTs = null;
foreach ($pipelineDay as $item) {
    $ts = strtotime($item['start_time'] . ' UTC');
    echo "  {$item['start_time']} - {$item['end_time']} ({$item['event_name']})\n";
    if ($prevTs !== null && $ts < $prevTs) {
        $pipelineOk = false;
        echo "  OUT OF ORDER: {$item['start_time']} < previous\n";
    }
    $prevTs = $ts;
}
if ($pipelineOk) {
    $passCount++;
    echo "PASS\n";
} else {
    $failCount++;
    echo "FAIL: Pipeline output not monotonically non-decreasing\n";
}
echo "------------------------------------------------\n";

function runCarryoverTest(string $name, callable $assertFn)
{
    global $passCount, $failCount;
    echo "Running Test: $name\n";
    $err = $assertFn();
    if ($err === null) {
        $passCount++;
        echo "PASS\n";
    } else {
        $failCount++;
        echo "FAIL: $err\n";
    }
    echo "------------------------------------------------\n";
}

// Carryover 1: Same-day event (EST, UTC-5)
runCarryoverTest('Carryover: Same-day event is not carryover', function (): ?string {
    $ev = [
        'event_name' => 'Afternoon Show',
        'start_time' => '2025-01-13 18:00:00', // 1:00 PM EST Mon
        'end_time' => '2025-01-13 20:00:00',   // 3:00 PM EST Mon
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-13')) {
        return 'Same-day event should not be carryover on 2025-01-13';
    }
    $formatted = ScheduleLogic::formatEventNameForDate($ev, '2025-01-13');
    if ($formatted !== 'Afternoon Show') {
        return "Expected 'Afternoon Show', got '$formatted'";
    }
    return null;
});

// Carryover 2: Overnight event (Monday evening -> Tuesday morning)
runCarryoverTest('Carryover: Overnight Monday evening to Tuesday morning', function (): ?string {
    $ev = [
        'event_name' => 'Late Night Jazz',
        'start_time' => '2025-01-14 03:00:00', // Mon Jan 13 10:00 PM EST
        'end_time' => '2025-01-14 07:00:00',   // Tue Jan 14 02:00 AM EST
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-13')) {
        return 'Should not be carryover on start day (2025-01-13)';
    }
    if (!ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-14')) {
        return 'Should be carryover on continuation day (2025-01-14)';
    }
    if (ScheduleLogic::formatEventNameForDate($ev, '2025-01-13') !== 'Late Night Jazz') {
        return 'Start day name should remain unchanged';
    }
    $tueName = ScheduleLogic::formatEventNameForDate($ev, '2025-01-14');
    if ($tueName !== "Late Night Jazz (cont'd.)") {
        return "Expected \"Late Night Jazz (cont'd.)\", got '$tueName'";
    }
    return null;
});

// Carryover 3: Event ending exactly at local midnight
runCarryoverTest('Carryover: Event ending exactly at local midnight', function (): ?string {
    $ev = [
        'event_name' => 'Midnight Sign-Off',
        'start_time' => '2025-01-14 03:00:00', // Mon Jan 13 10:00 PM EST
        'end_time' => '2025-01-14 05:00:00',   // Tue Jan 14 00:00 AM EST
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-13')) {
        return 'Should not be carryover on 2025-01-13';
    }
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-14')) {
        return 'Event ending exactly at midnight should not be carryover on 2025-01-14';
    }
    return null;
});

// Carryover 4: Event starting exactly at local midnight
runCarryoverTest('Carryover: Event starting exactly at local midnight', function (): ?string {
    $ev = [
        'event_name' => 'Midnight Start',
        'start_time' => '2025-01-14 05:00:00', // Tue Jan 14 00:00 AM EST
        'end_time' => '2025-01-14 07:00:00',   // Tue Jan 14 02:00 AM EST
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-14')) {
        return 'Event starting at midnight should not be carryover on 2025-01-14';
    }
    return null;
});

// Carryover 5: Multi-day (3-day) event
runCarryoverTest('Carryover: Multi-day 3-day event', function (): ?string {
    $ev = [
        'event_name' => 'Radiothon',
        'start_time' => '2025-01-13 23:00:00', // Mon Jan 13 6:00 PM EST
        'end_time' => '2025-01-15 17:00:00',   // Wed Jan 15 12:00 PM EST
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-13')) {
        return 'Day 1 should not be carryover';
    }
    if (!ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-14')) {
        return 'Day 2 should be carryover';
    }
    if (!ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-15')) {
        return 'Day 3 should be carryover';
    }
    if (ScheduleLogic::formatEventNameForDate($ev, '2025-01-15') !== "Radiothon (cont'd.)") {
        return 'Day 3 name should include (cont\'d.)';
    }
    return null;
});

// Carryover 6: default_gap entries are never carryover
runCarryoverTest('Carryover: default_gap never marked carryover', function (): ?string {
    $ev = [
        'type' => 'default_gap',
        'event_name' => 'Default - Unscheduled',
        'start_time' => '2025-01-14 03:00:00',
        'end_time' => '2025-01-14 07:00:00',
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-01-14')) {
        return 'default_gap should never be carryover';
    }
    if (ScheduleLogic::formatEventNameForDate($ev, '2025-01-14') !== 'Default - Unscheduled') {
        return 'default_gap name should remain unchanged';
    }
    return null;
});

// Carryover 7: Existing (cont'd.) suffix is not doubled
runCarryoverTest("Carryover: Existing (cont'd.) suffix is not doubled", function (): ?string {
    $ev = [
        'event_name' => "Special Show (cont'd.)",
        'start_time' => '2025-01-14 03:00:00',
        'end_time' => '2025-01-14 07:00:00',
    ];
    $formatted = ScheduleLogic::formatEventNameForDate($ev, '2025-01-14');
    if ($formatted !== "Special Show (cont'd.)") {
        return "Expected single suffix, got '$formatted'";
    }
    return null;
});

// Carryover 8: DST spring-forward boundary (2025-03-08 EST -> 2025-03-09 EDT)
runCarryoverTest('Carryover: DST spring-forward boundary (2025-03-08 -> 2025-03-09)', function (): ?string {
    // 2025-03-09 04:00:00 UTC = Sat Mar 8 11:00 PM EST
    // 2025-03-09 07:00:00 UTC = Sun Mar 9 03:00 AM EDT (after 2am spring-forward)
    $ev = [
        'event_name' => 'DST Overnight',
        'start_time' => '2025-03-09 04:00:00',
        'end_time' => '2025-03-09 07:00:00',
    ];
    if (ScheduleLogic::isCarryoverEventForDate($ev, '2025-03-08')) {
        return 'Should not be carryover on 2025-03-08';
    }
    if (!ScheduleLogic::isCarryoverEventForDate($ev, '2025-03-09')) {
        return 'Should be carryover on 2025-03-09';
    }
    // Event ending at exact local midnight (2025-03-09 05:00:00 UTC = Sun Mar 9 00:00 EST)
    $exactMidnight = [
        'event_name' => 'Exact Midnight',
        'start_time' => '2025-03-09 04:00:00',
        'end_time' => '2025-03-09 05:00:00',
    ];
    if (ScheduleLogic::isCarryoverEventForDate($exactMidnight, '2025-03-09')) {
        return 'Exact midnight ending on DST day should not be carryover';
    }
    return null;
});

echo "Summary: $passCount passed, $failCount failed\n";
if ($failCount > 0) {
    exit(1);
}

