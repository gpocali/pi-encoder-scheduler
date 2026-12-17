<?php
require_once __DIR__ . '/../../db_connect.php';
require_once __DIR__ . '/../ScheduleLogic.php';

class EventRepository
{
    private $pdo;
    private $tagNamesById = null;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    private function getTagNamesById(): array
    {
        if ($this->tagNamesById === null) {
            $stmt = $this->pdo->query("SELECT id, tag_name FROM tags");
            $this->tagNamesById = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];
        }
        return $this->tagNamesById;
    }

    /**
     * Batch-populates aggregated tag_names on resolved one-off segments.
     */
    private function enrichOneOffTagNames(array $oneOffSegments, ?int $filterTagId): array
    {
        $eventIds = [];
        foreach ($oneOffSegments as $ev) {
            if (isset($ev['id']) && is_numeric($ev['id'])) {
                $eventIds[(int) $ev['id']] = true;
            }
        }

        $tagMap = [];
        if (!empty($eventIds)) {
            $idList = array_keys($eventIds);
            $placeholders = implode(',', array_fill(0, count($idList), '?'));
            $stmtTags = $this->pdo->prepare("
                SELECT et.event_id, GROUP_CONCAT(DISTINCT t.tag_name ORDER BY t.tag_name SEPARATOR ', ') as tag_names
                FROM event_tags et
                JOIN tags t ON et.tag_id = t.id
                WHERE et.event_id IN ($placeholders)
                GROUP BY et.event_id
            ");
            $stmtTags->execute($idList);
            $tagMap = $stmtTags->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        foreach ($oneOffSegments as &$ev) {
            if ($filterTagId !== null && !empty($ev['is_modified']) && !empty($ev['tag_name'])) {
                $ev['tag_names'] = $ev['tag_name'];
            } else {
                $evId = isset($ev['id']) ? (int) $ev['id'] : 0;
                $ev['tag_names'] = $tagMap[$evId] ?? ($ev['tag_names'] ?? ($ev['tag_name'] ?? ''));
            }
            if ($filterTagId !== null) {
                unset($ev['all_tag_preemptions'], $ev['all_tag_ids'], $ev['all_tag_names']);
            }
        }
        unset($ev);

        return $oneOffSegments;
    }

    /**
     * Get all events (one-offs + expanded recurring) for a date range.
     * Used for Calendar/Day/Week views.
     */
    public function getEvents($startDate, $endDate, $tagId = null)
    {
        // 1. Fetch One-Off Events (Expanded by Tag for correct preemption)
        $oneOffs = $this->fetchOneOffEvents($startDate, $endDate, $tagId, false);

        // 2. Fetch Recurring Series that overlap with the range (Expanded by Tag)
        // Use groupByEvent=true to include tag_names and tag_ids
        $series = $this->fetchRecurringSeries($startDate, $endDate, $tagId, true);

        // 3. Expand Series into Instances
        $instances = [];
        foreach ($series as $s) {
            $instances = array_merge($instances, $this->expandRecurrence($s, $startDate, $endDate));
        }

        // 4. Filter out instances that have exceptions
        // We need to fetch exceptions for the range to know what to suppress
        // Exceptions are just one-off events with is_exception=1 and recurring_event_id set
        // Actually, fetchOneOffEvents already includes them.
        // We just need to check if any one-off event "claims" to replace a recurring instance.

        $finalEvents = [];

        // Index exceptions by recurring_event_id + original_start_time
        $exceptions = [];
        foreach ($oneOffs as $ev) {
            if ($ev['is_exception'] && $ev['recurring_event_id'] && $ev['original_start_time']) {
                $key = $ev['recurring_event_id'] . '_' . $ev['original_start_time'];
                $exceptions[$key] = true;
            }
        }

        // Add instances if not excepted
        foreach ($instances as $inst) {
            $key = $inst['recurring_event_id'] . '_' . $inst['start_time']; // start_time here is the calculated start
            if (!isset($exceptions[$key])) {
                $finalEvents[] = $inst;
            }
        }

        // Add all one-offs (including exceptions)
        foreach ($oneOffs as $ev) {
            $finalEvents[] = $ev;
        }

        // Resolve preemption conflicts dynamically
        $tagNamesById = $this->getTagNamesById();
        $resolved = ScheduleLogic::resolveSchedule($finalEvents, $tagNamesById);
        if ($tagId === null) {
            $resolved = ScheduleLogic::deduplicateSegments($resolved, $tagNamesById);
        } else {
            foreach ($resolved as &$ev) {
                unset($ev['all_tag_preemptions'], $ev['all_tag_ids'], $ev['all_tag_names']);
            }
            unset($ev);
        }

        // Sort chronologically
        usort($resolved, [ScheduleLogic::class, 'compareEventsChronologically']);

        return $resolved;
    }

    /**
     * Get raw recurring series for List View.
     */
    public function getRecurringSeries($tagId = null, $includeEnded = false)
    {
        $sql = "
            SELECT re.*, a.filename_original, GROUP_CONCAT(DISTINCT t.tag_name ORDER BY t.tag_name SEPARATOR ', ') as tag_names, GROUP_CONCAT(DISTINCT t.id) as tag_ids
            FROM recurring_events re
            LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            LEFT JOIN tags t ON ret.tag_id = t.id
            LEFT JOIN assets a ON re.asset_id = a.id
        ";

        $where = [];
        $params = [];

        if (!$includeEnded) {
            $todayLocal = (new DateTime('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
            $where[] = "(re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))";
            $params[] = $todayLocal;
        }

        if ($tagId) {
            $where[] = "EXISTS (SELECT 1 FROM recurring_event_tags retf WHERE retf.recurring_event_id = re.id AND retf.tag_id = ?)";
            $params[] = $tagId;
        }

        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where) . " ";
        }

        $sql .= " GROUP BY re.id ORDER BY re.start_date DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get future one-off events for List View, with preemption resolved.
     */
    public function getFutureEvents($tagId = null)
    {
        $now = gmdate('Y-m-d H:i:s');
        $rawOneOffs = $this->fetchOneOffEvents($now, '2037-12-31', $tagId, false);

        if (empty($rawOneOffs)) {
            return [];
        }

        $targetIds = [];
        $minStart = $rawOneOffs[0]['start_time'];
        $maxEnd = $rawOneOffs[0]['end_time'];
        foreach ($rawOneOffs as $ev) {
            if (isset($ev['id'])) {
                $targetIds[(int) $ev['id']] = true;
            }
            if ($ev['start_time'] < $minStart) $minStart = $ev['start_time'];
            if ($ev['end_time'] > $maxEnd) $maxEnd = $ev['end_time'];
        }

        // If any future/live event started before $now, fetch overlapping context one-offs
        // so recently-ended higher-priority events that preempted its start are accounted for.
        $contextOneOffs = ($minStart < $now)
            ? $this->fetchOneOffEvents($minStart, $maxEnd, $tagId, false)
            : $rawOneOffs;

        // Limit the window for expanding recurring series to 1 year from now for performance
        $maxWindow = gmdate('Y-m-d H:i:s', strtotime('+1 year'));
        $windowEnd = ($maxEnd > $maxWindow) ? $maxWindow : $maxEnd;

        $series = $this->fetchRecurringSeries($minStart, $windowEnd, $tagId, true);
        $instances = [];
        foreach ($series as $s) {
            $instances = array_merge($instances, $this->expandRecurrence($s, $minStart, $windowEnd));
        }

        // Index exceptions
        $exceptions = [];
        foreach ($contextOneOffs as $ev) {
            if ($ev['is_exception'] && $ev['recurring_event_id'] && $ev['original_start_time']) {
                $key = $ev['recurring_event_id'] . '_' . $ev['original_start_time'];
                $exceptions[$key] = true;
            }
        }

        $allToResolve = [];
        foreach ($instances as $inst) {
            $key = $inst['recurring_event_id'] . '_' . $inst['start_time'];
            if (!isset($exceptions[$key])) {
                $allToResolve[] = $inst;
            }
        }
        foreach ($contextOneOffs as $ev) {
            $allToResolve[] = $ev;
        }

        $tagNamesById = $this->getTagNamesById();
        $resolved = ScheduleLogic::resolveSchedule($allToResolve, $tagNamesById);

        // Only return target future/live one-off events (not generated recurring instances)
        $oneOffSegments = array_filter($resolved, function ($ev) use ($targetIds) {
            return empty($ev['is_generated']) && isset($ev['id']) && isset($targetIds[(int) $ev['id']]);
        });

        if ($tagId === null) {
            $oneOffSegments = ScheduleLogic::deduplicateSegments(array_values($oneOffSegments), $tagNamesById);
        }

        $oneOffSegments = $this->enrichOneOffTagNames(array_values($oneOffSegments), $tagId !== null ? (int) $tagId : null);

        usort($oneOffSegments, function ($a, $b) {
            return strcmp($a['start_time'], $b['start_time']);
        });

        return $oneOffSegments;
    }

    /**
     * Get past one-off events (and past exceptions) for List View, with preemption resolved.
     */
    public function getPastOneOffEvents($tagId = null)
    {
        $now = gmdate('Y-m-d H:i:s');
        $sql = "
            SELECT e.*, 'none' as recurrence_type, a.filename_original, et.tag_id, t.tag_name
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            LEFT JOIN tags t ON et.tag_id = t.id
            LEFT JOIN assets a ON e.asset_id = a.id
            WHERE e.end_time < ?
        ";
        $params = [$now];

        if ($tagId) {
            $sql .= " AND et.tag_id = ? ";
            $params[] = $tagId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rawPast = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rawPast)) {
            return [];
        }

        $pastIds = [];
        $minStart = $rawPast[0]['start_time'];
        $maxEnd = $rawPast[0]['end_time'];
        $minPriority = (int) ($rawPast[0]['priority'] ?? 0);
        foreach ($rawPast as $ev) {
            if (isset($ev['id'])) {
                $pastIds[(int) $ev['id']] = true;
            }
            if ($ev['start_time'] < $minStart) $minStart = $ev['start_time'];
            if ($ev['end_time'] > $maxEnd) $maxEnd = $ev['end_time'];
            $p = (int) ($ev['priority'] ?? 0);
            if ($p < $minPriority) $minPriority = $p;
        }

        // Fetch overlapping context one-offs (including live/future events that overlap past events)
        $contextOneOffs = $this->fetchOneOffEvents($minStart, $maxEnd, $tagId, false);

        // Limit recurring expansion to 1 year back for performance; only series strictly higher than $minPriority can preempt
        $minWindow = gmdate('Y-m-d H:i:s', strtotime('-1 year'));
        $windowStart = ($minStart < $minWindow) ? $minWindow : $minStart;

        $series = $this->fetchRecurringSeries($windowStart, $maxEnd, $tagId, true);
        $instances = [];
        foreach ($series as $s) {
            if ((int) ($s['priority'] ?? 0) <= $minPriority) {
                continue;
            }
            $instances = array_merge($instances, $this->expandRecurrence($s, $windowStart, $maxEnd));
        }

        // Index exceptions
        $exceptions = [];
        foreach ($contextOneOffs as $ev) {
            if ($ev['is_exception'] && $ev['recurring_event_id'] && $ev['original_start_time']) {
                $key = $ev['recurring_event_id'] . '_' . $ev['original_start_time'];
                $exceptions[$key] = true;
            }
        }

        $allToResolve = [];
        foreach ($instances as $inst) {
            $key = $inst['recurring_event_id'] . '_' . $inst['start_time'];
            if (!isset($exceptions[$key])) {
                $allToResolve[] = $inst;
            }
        }
        foreach ($contextOneOffs as $ev) {
            $allToResolve[] = $ev;
        }

        $tagNamesById = $this->getTagNamesById();
        $resolved = ScheduleLogic::resolveSchedule($allToResolve, $tagNamesById);

        $pastSegments = array_filter($resolved, function ($ev) use ($pastIds) {
            return empty($ev['is_generated']) && isset($ev['id']) && isset($pastIds[(int) $ev['id']]);
        });

        if ($tagId === null) {
            $pastSegments = ScheduleLogic::deduplicateSegments(array_values($pastSegments), $tagNamesById);
        }

        $pastSegments = $this->enrichOneOffTagNames(array_values($pastSegments), $tagId !== null ? (int) $tagId : null);

        usort($pastSegments, function ($a, $b) {
            return strcmp($b['start_time'], $a['start_time']);
        });

        return $pastSegments;
    }

    /**
     * Get the current active event for a tag (for get_graphic.php).
     * Considers priorities.
     */
    public function getCurrentEvent($tagName)
    {
        $nowUtc = gmdate('Y-m-d H:i:s');

        // 1. Get One-Offs active NOW
        $sql = "
            SELECT e.*, 'none' as recurrence_type, a.filename_disk, a.mime_type, a.md5_hash, a.filename_original
            FROM events e
            JOIN event_tags et ON e.id = et.event_id
            JOIN tags t ON et.tag_id = t.id
            JOIN assets a ON e.asset_id = a.id
            WHERE t.tag_name = ? 
              AND e.start_time <= ? AND e.end_time > ?
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$tagName, $nowUtc, $nowUtc]);
        $activeOneOffs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Get Recurring Series active NOW
        // We need series that started before now, ended after now (or null), and match the time/day
        // This is complex to do in SQL alone for recurrence logic, so we fetch candidates and filter in PHP.
        // Optimization: Fetch series where start_date <= Today AND (end_date >= Today OR NULL)

        $tzLocal = new DateTimeZone('America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $nowLocal = new DateTime('now', $tzLocal);
        $todayLocal = $nowLocal->format('Y-m-d');
        $yesterdayLocal = (clone $nowLocal)->modify('-1 day')->format('Y-m-d');

        $sqlRecur = "
            SELECT re.*, a.filename_disk, a.mime_type, a.md5_hash, a.filename_original
            FROM recurring_events re
            JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            JOIN tags t ON ret.tag_id = t.id
            JOIN assets a ON re.asset_id = a.id
            WHERE t.tag_name = ?
              AND re.start_date <= ?
              AND (re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))
        ";
        $stmtRecur = $this->pdo->prepare($sqlRecur);
        $stmtRecur->execute([$tagName, $todayLocal, $yesterdayLocal]);
        $seriesCandidates = $stmtRecur->fetchAll(PDO::FETCH_ASSOC);

        $activeInstances = [];
        // Expand for a small window around NOW to handle midnight-crossing shows in local time.
        foreach ($seriesCandidates as $s) {
            $windowStart = (new DateTime('now', $tzUtc))->modify('-1 day')->format('Y-m-d H:i:s');
            $windowEnd = (new DateTime('now', $tzUtc))->modify('+1 day')->format('Y-m-d H:i:s');

            $insts = $this->expandRecurrence($s, $windowStart, $windowEnd);

            foreach ($insts as $inst) {
                if ($inst['start_time'] <= $nowUtc && $inst['end_time'] > $nowUtc) {
                    $activeInstances[] = $inst;
                }
            }
        }

        // 3. Merge and Sort by Priority
        $all = array_merge($activeOneOffs, $activeInstances);

        // Filter out exceptions from instances, including rescheduled exceptions outside the current time slot.
        $exceptionKeys = [];
        foreach ($activeOneOffs as $ev) {
            if (!empty($ev['is_exception']) && !empty($ev['recurring_event_id']) && !empty($ev['original_start_time'])) {
                $exceptionKeys[$ev['recurring_event_id'] . '_' . $ev['original_start_time']] = true;
            }
        }

        if (!empty($activeInstances)) {
            $pairClauses = [];
            $pairParams = [];
            $seenPairs = [];
            foreach ($activeInstances as $inst) {
                $recId = (int) $inst['recurring_event_id'];
                $origStart = $inst['start_time'];
                $pairKey = $recId . '_' . $origStart;
                if (!isset($seenPairs[$pairKey])) {
                    $seenPairs[$pairKey] = true;
                    $pairClauses[] = '(recurring_event_id = ? AND original_start_time = ?)';
                    $pairParams[] = $recId;
                    $pairParams[] = $origStart;
                }
            }

            if (!empty($pairClauses)) {
                $sqlExc = "
                    SELECT recurring_event_id, original_start_time
                    FROM events
                    WHERE is_exception = 1
                      AND (" . implode(' OR ', $pairClauses) . ")
                ";
                $stmtExc = $this->pdo->prepare($sqlExc);
                $stmtExc->execute($pairParams);
                while ($row = $stmtExc->fetch(PDO::FETCH_ASSOC)) {
                    $exceptionKeys[$row['recurring_event_id'] . '_' . $row['original_start_time']] = true;
                }
            }
        }

        $final = [];
        foreach ($all as $ev) {
            // If it's a generated instance (has recurring_event_id but no 'id' in the sense of events table, 
            // actually our expandRecurrence gives it a fake ID or null? Let's check expandRecurrence)
            // expandRecurrence returns array with 'recurring_event_id'.
            // One-offs have 'id'.

            if (isset($ev['is_generated']) && $ev['is_generated']) {
                $key = $ev['recurring_event_id'] . '_' . $ev['start_time'];
                if (isset($exceptionKeys[$key])) {
                    continue; // Skip this instance, it's excepted
                }
            }
            $final[] = $ev;
        }

        // Sort: Priority DESC, StartTime ASC
        usort($final, function ($a, $b) {
            $pA = (int) ($a['priority'] ?? 0);
            $pB = (int) ($b['priority'] ?? 0);
            if ($pA != $pB)
                return $pB - $pA;
            return strcmp($a['start_time'], $b['start_time']);
        });

        return $final[0] ?? null;
    }

    /**
     * Detect active/upcoming overlapping shows sharing at least one tag and the same priority.
     *
     * @param int[]|null $allowedTagIds Optional list of tag IDs the user may view; null checks all tags.
     * @param string|null $nowUtc Optional UTC timestamp ('Y-m-d H:i:s') override.
     * @return array
     */
    public function getEqualPriorityConflicts(?array $allowedTagIds = null, ?string $nowUtc = null): array
    {
        $tagFilterIds = null;
        if ($allowedTagIds !== null) {
            $cleanIds = [];
            foreach ($allowedTagIds as $tid) {
                $intTid = (int) $tid;
                if ($intTid > 0) {
                    $cleanIds[$intTid] = $intTid;
                }
            }
            $tagFilterIds = array_values($cleanIds);
            if (empty($tagFilterIds)) {
                return [];
            }
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone('America/New_York');
        $nowUtc = ($nowUtc !== null && $nowUtc !== '') ? $nowUtc : gmdate('Y-m-d H:i:s');
        $yesterdayLocal = (new DateTime($nowUtc, $tzUtc))
            ->setTimezone($tzLocal)
            ->modify('-1 day')
            ->format('Y-m-d');

        $sqlOneOff = "
            SELECT e.id, e.event_name, e.start_time, e.end_time, e.priority,
                   e.is_exception, e.recurring_event_id, e.original_start_time,
                   COALESCE(et.tag_id, e.tag_id) AS tag_id, t.tag_name
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            JOIN tags t ON t.id = COALESCE(et.tag_id, e.tag_id)
            WHERE e.end_time > ?
        ";
        $oneOffParams = [$nowUtc];
        if ($tagFilterIds !== null) {
            $placeholders = implode(',', array_fill(0, count($tagFilterIds), '?'));
            $sqlOneOff .= " AND COALESCE(et.tag_id, e.tag_id) IN ($placeholders)";
            $oneOffParams = array_merge($oneOffParams, $tagFilterIds);
        }
        $stmtOneOff = $this->pdo->prepare($sqlOneOff);
        $stmtOneOff->execute($oneOffParams);
        $oneOffRows = $stmtOneOff->fetchAll(PDO::FETCH_ASSOC);

        $sqlRecur = "
            SELECT re.id, re.event_name, re.start_time, re.duration, re.start_date, re.end_date,
                   re.recurrence_type, re.recurrence_days, re.priority,
                   ret.tag_id, t.tag_name
            FROM recurring_events re
            JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            JOIN tags t ON ret.tag_id = t.id
            WHERE (re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))
        ";
        $recurParams = [$yesterdayLocal];
        if ($tagFilterIds !== null) {
            $placeholders = implode(',', array_fill(0, count($tagFilterIds), '?'));
            $sqlRecur .= " AND ret.tag_id IN ($placeholders)";
            $recurParams = array_merge($recurParams, $tagFilterIds);
        }
        $stmtRecur = $this->pdo->prepare($sqlRecur);
        $stmtRecur->execute($recurParams);
        $recurringRows = $stmtRecur->fetchAll(PDO::FETCH_ASSOC);

        $exceptions = [];
        $seriesIds = [];
        foreach ($recurringRows as $r) {
            $sid = (int) ($r['id'] ?? 0);
            if ($sid > 0) {
                $seriesIds[$sid] = $sid;
            }
        }

        if (!empty($seriesIds)) {
            $idList = array_values($seriesIds);
            $placeholders = implode(',', array_fill(0, count($idList), '?'));
            $sqlExc = "
                SELECT recurring_event_id, original_start_time
                FROM events
                WHERE is_exception = 1
                  AND recurring_event_id IN ($placeholders)
                  AND original_start_time IS NOT NULL
            ";
            $stmtExc = $this->pdo->prepare($sqlExc);
            $stmtExc->execute($idList);
            while ($row = $stmtExc->fetch(PDO::FETCH_ASSOC)) {
                $exceptions[$row['recurring_event_id'] . '_' . $row['original_start_time']] = true;
            }
        }

        return ScheduleLogic::detectScheduleConflicts(
            $oneOffRows,
            $recurringRows,
            $exceptions,
            $this->getTagNamesById(),
            $nowUtc
        );
    }

    /**
     * Resolve the next scheduled change (next event start or current live event end)
     * for each requested tag ID, accounting for priority preemption, recurring series, and exceptions.
     *
     * @param int[] $tagIds
     * @param string|null $nowUtc Optional UTC timestamp ('Y-m-d H:i:s').
     * @return array<int, ?array> Map of tag_id => next schedule change metadata or null.
     */
    public function getNextEventsByTag(array $tagIds, ?string $nowUtc = null): array
    {
        $cleanIds = [];
        foreach ($tagIds as $tid) {
            $intTid = (int) $tid;
            if ($intTid > 0) {
                $cleanIds[$intTid] = $intTid;
            }
        }
        $cleanIds = array_values($cleanIds);
        if (empty($cleanIds)) {
            return [];
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone('America/New_York');
        $nowUtc = ($nowUtc !== null && $nowUtc !== '') ? $nowUtc : gmdate('Y-m-d H:i:s');
        $yesterdayLocal = (new DateTimeImmutable($nowUtc, $tzUtc))
            ->setTimezone($tzLocal)
            ->modify('-1 day')
            ->format('Y-m-d');

        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));

        $sqlOneOff = "
            SELECT e.id, e.event_name, e.start_time, e.end_time, e.priority,
                   e.is_exception, e.recurring_event_id, e.original_start_time,
                   COALESCE(et.tag_id, e.tag_id) AS tag_id, t.tag_name
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            JOIN tags t ON t.id = COALESCE(et.tag_id, e.tag_id)
            WHERE e.end_time > ?
              AND COALESCE(et.tag_id, e.tag_id) IN ($placeholders)
        ";
        $stmtOneOff = $this->pdo->prepare($sqlOneOff);
        $stmtOneOff->execute(array_merge([$nowUtc], $cleanIds));
        $oneOffRows = $stmtOneOff->fetchAll(PDO::FETCH_ASSOC);

        $sqlRecur = "
            SELECT re.id, re.event_name, re.start_time, re.duration, re.start_date, re.end_date,
                   re.recurrence_type, re.recurrence_days, re.priority,
                   ret.tag_id, t.tag_name
            FROM recurring_events re
            JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            JOIN tags t ON ret.tag_id = t.id
            WHERE (re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))
              AND ret.tag_id IN ($placeholders)
        ";
        $stmtRecur = $this->pdo->prepare($sqlRecur);
        $stmtRecur->execute(array_merge([$yesterdayLocal], $cleanIds));
        $recurringRows = $stmtRecur->fetchAll(PDO::FETCH_ASSOC);

        $exceptions = [];
        $seriesIds = [];
        foreach ($recurringRows as $r) {
            $sid = (int) ($r['id'] ?? 0);
            if ($sid > 0) {
                $seriesIds[$sid] = $sid;
            }
        }

        if (!empty($seriesIds)) {
            $idList = array_values($seriesIds);
            $excPlaceholders = implode(',', array_fill(0, count($idList), '?'));
            $sqlExc = "
                SELECT recurring_event_id, original_start_time
                FROM events
                WHERE is_exception = 1
                  AND recurring_event_id IN ($excPlaceholders)
                  AND original_start_time IS NOT NULL
            ";
            $stmtExc = $this->pdo->prepare($sqlExc);
            $stmtExc->execute($idList);
            while ($row = $stmtExc->fetch(PDO::FETCH_ASSOC)) {
                $exceptions[$row['recurring_event_id'] . '_' . $row['original_start_time']] = true;
            }
        }

        return ScheduleLogic::findNextEventsByTag(
            $cleanIds,
            $oneOffRows,
            $recurringRows,
            $exceptions,
            $this->getTagNamesById(),
            $nowUtc
        );
    }

    // --- Private Helpers ---

    private function fetchOneOffEvents($start, $end, $tagId, $groupByEvent = true)
    {
        if ($groupByEvent) {
            $sql = "
                SELECT e.*, 'none' as recurrence_type, a.filename_original, GROUP_CONCAT(t.tag_name SEPARATOR ', ') as tag_names, GROUP_CONCAT(t.id) as tag_ids
                FROM events e
                LEFT JOIN event_tags et ON e.id = et.event_id
                LEFT JOIN tags t ON et.tag_id = t.id
                LEFT JOIN assets a ON e.asset_id = a.id
                WHERE e.end_time > ? AND e.start_time < ?
            ";
        } else {
            $sql = "
                SELECT e.*, 'none' as recurrence_type, a.filename_original, et.tag_id, t.tag_name
                FROM events e
                LEFT JOIN event_tags et ON e.id = et.event_id
                LEFT JOIN tags t ON et.tag_id = t.id
                LEFT JOIN assets a ON e.asset_id = a.id
                WHERE e.end_time > ? AND e.start_time < ?
            ";
        }

        $params = [$start, $end];

        if ($tagId) {
            $sql .= " AND et.tag_id = ? ";
            $params[] = $tagId;
        }

        if ($groupByEvent) {
            $sql .= " GROUP BY e.id";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fetchRecurringSeries($start, $end, $tagId, $groupByEvent = true)
    {
        if ($groupByEvent) {
            $sql = "
                SELECT re.*, a.filename_original, GROUP_CONCAT(t.tag_name SEPARATOR ', ') as tag_names, GROUP_CONCAT(t.id) as tag_ids
                FROM recurring_events re
                LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
                LEFT JOIN tags t ON ret.tag_id = t.id
                LEFT JOIN assets a ON re.asset_id = a.id
                WHERE re.start_date <= ? 
                  AND (re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))
            ";
        } else {
            $sql = "
                SELECT re.*, a.filename_original, ret.tag_id, t.tag_name
                FROM recurring_events re
                LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
                LEFT JOIN tags t ON ret.tag_id = t.id
                LEFT JOIN assets a ON re.asset_id = a.id
                WHERE re.start_date <= ? 
                  AND (re.end_date IS NULL OR (re.end_date >= ? AND re.end_date >= re.start_date))
            ";
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone('America/New_York');
        $startLocalDate = (new DateTime($start, $tzUtc))->setTimezone($tzLocal)->modify('-1 day')->format('Y-m-d');
        $endLocalDate = (new DateTime($end, $tzUtc))->setTimezone($tzLocal)->format('Y-m-d');
        $params = [$endLocalDate, $startLocalDate];

        if ($tagId) {
            $sql .= " AND ret.tag_id = ? ";
            $params[] = $tagId;
        }

        if ($groupByEvent) {
            $sql .= " GROUP BY re.id";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function expandRecurrence($series, $rangeStart, $rangeEnd)
    {
        $instances = [];
        $tzLocal = new DateTimeZone('America/New_York');
        $tzUtc = new DateTimeZone('UTC');

        $sDate = new DateTime($series['start_date'], $tzLocal); // Series start date (local)
        $eDate = $series['end_date'] ? new DateTime($series['end_date'], $tzLocal) : null;

        // Range bounds
        $rStart = new DateTime($rangeStart, $tzUtc);
        $rEnd = new DateTime($rangeEnd, $tzUtc);

        // We iterate in LOCAL time because recurrence rules (daily/weekly) are local
        // But we need to convert output to UTC

        // Determine start point for iteration: max(series_start, range_start_local)
        // Actually, simpler to iterate from series start (or optimized start) until range end or series end.

        $sDate->setTime(0, 0, 0);
        $iterStart = clone $sDate;
        $rStartLocal = clone $rStart;
        $rStartLocal->setTimezone($tzLocal);
        $rStartLocal->modify('-1 day'); // Safety buffer for overnight shows
        $rStartLocal->setTime(0, 0, 0);
        if ($rStartLocal > $iterStart) {
            $iterStart = $rStartLocal;
        }

        $iterEnd = clone $rEnd;
        $iterEnd->setTimezone($tzLocal);
        if ($eDate && $eDate < $iterEnd) {
            $iterEnd = $eDate;
        }

        // Parse start time (HH:MM:SS)
        $timeParts = explode(':', $series['start_time']);
        $h = $timeParts[0];
        $m = $timeParts[1];
        $s = $timeParts[2] ?? 0;

        $current = clone $iterStart;
        $current->setTime(0, 0, 0); // Normalize to midnight

        // Weekly days
        $days = [];
        if ($series['recurrence_type'] == 'weekly' && $series['recurrence_days'] !== '') {
            $days = explode(',', $series['recurrence_days']);
        }

        while ($current <= $iterEnd) {
            // Check if matches rule
            $match = false;
            if ($series['recurrence_type'] == 'daily') {
                $match = true;
            } elseif ($series['recurrence_type'] == 'weekly') {
                if (in_array($current->format('w'), $days)) {
                    $match = true;
                }
            }

            if ($match) {
                // Construct Start Time
                $startDt = clone $current;
                $startDt->setTime((int) $h, (int) $m, (int) $s);

                // Construct End Time
                $endDt = clone $startDt;
                $endDt->modify("+{$series['duration']} seconds");

                // Convert to UTC
                $startUtc = clone $startDt;
                $startUtc->setTimezone($tzUtc);
                $endUtc = clone $endDt;
                $endUtc->setTimezone($tzUtc);

                // Check overlap with range
                if ($startUtc < $rEnd && $endUtc > $rStart) {
                    $inst = $series; // Copy properties
                    $inst['id'] = 'recur_' . $series['id'] . '_' . $startUtc->getTimestamp(); // Fake ID
                    $inst['start_time'] = $startUtc->format('Y-m-d H:i:s');
                    $inst['end_time'] = $endUtc->format('Y-m-d H:i:s');
                    $inst['recurring_event_id'] = $series['id'];
                    $inst['is_generated'] = true;
                    $inst['is_exception'] = 0;

                    $instances[] = $inst;
                }
            }

            $current->modify('+1 day');
        }

        return $instances;
    }
}
?>