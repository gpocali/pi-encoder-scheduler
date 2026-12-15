<?php
require_once __DIR__ . '/FuzzyMatcher.php';
require_once __DIR__ . '/../ScheduleLogic.php';

class ShowHelper
{
    public const LOCAL_TIMEZONE = 'America/New_York';
    public const MAX_DESCRIPTION_LENGTH = 2000;

    /**
     * Normalize an optional event/show description for storage (empty/whitespace becomes null).
     *
     * @param mixed $raw
     */
    public static function normalizeDescription($raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $str = str_replace(["\r\n", "\r"], "\n", (string) $raw);
        $trimmed = trim($str);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Measure UTF-8 character length of a description string.
     */
    public static function descriptionLength(string $text): int
    {
        return function_exists('mb_strlen')
            ? mb_strlen($text, 'UTF-8')
            : strlen($text);
    }

    /**
     * Normalize a show/event name for case-insensitive, whitespace-trimmed correlation.
     */
    public static function normalizeShowName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return '';
        }
        return function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
    }

    /**
     * Determine whether a recurring_events row has ended as of $todayLocal (Y-m-d).
     */
    public static function isRecurringSeriesEnded(array $seriesRow, string $todayLocal): bool
    {
        $endDate = (string) ($seriesRow['end_date'] ?? '');
        $startDate = (string) ($seriesRow['start_date'] ?? '');
        if ($endDate === '') {
            return false;
        }
        return ($endDate < $todayLocal || ($startDate !== '' && $endDate < $startDate));
    }

    /**
     * Check whether a recurring series has at least one scheduled occurrence
     * within an inclusive local date range [$rangeStart, $rangeEnd] (Y-m-d).
     */
    public static function recurringSeriesHasOccurrenceInRange(array $seriesRow, string $rangeStart, string $rangeEnd): bool
    {
        $effectiveStart = max($rangeStart, (string) ($seriesRow['start_date'] ?? ''));
        $effectiveEnd = $rangeEnd;
        if (!empty($seriesRow['end_date']) && $seriesRow['end_date'] < $effectiveEnd) {
            $effectiveEnd = (string) $seriesRow['end_date'];
        }

        if ($effectiveStart === '' || $effectiveStart > $effectiveEnd) {
            return false;
        }

        $recurrenceType = $seriesRow['recurrence_type'] ?? '';
        if ($recurrenceType === 'daily') {
            return true;
        }

        if ($recurrenceType === 'weekly') {
            $rawDays = $seriesRow['recurrence_days'] ?? null;
            if ($rawDays === '' || $rawDays === null) {
                return false;
            }

            $days = array_map('trim', explode(',', (string) $rawDays));
            $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
            $cursor = new DateTime($effectiveStart, $tzLocal);
            $endDt = new DateTime($effectiveEnd, $tzLocal);

            for ($i = 0; $i < 7 && $cursor <= $endDt; $i++) {
                if (in_array($cursor->format('w'), $days, true)) {
                    return true;
                }
                $cursor->modify('+1 day');
            }
            return false;
        }

        return false;
    }

    /**
     * Compute how a recurring series should be deleted or ended while preserving past history.
     *
     * @return array{target_start_date: string, new_end_date: string, cutoff_utc: string, hard_delete: bool}
     */
    public static function computeRecurringDeletePlan(array $seriesRow, string $eventStartUtc, string $todayLocal): array
    {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);

        $targetStartDate = (new DateTime($eventStartUtc, $tzUtc))->setTimezone($tzLocal)->format('Y-m-d');
        if ($targetStartDate < $todayLocal) {
            $targetStartDate = $todayLocal;
        }

        $yesterdayLocal = (new DateTime($todayLocal, $tzLocal))->modify('-1 day')->format('Y-m-d');
        $newEndDate = (new DateTime($targetStartDate, $tzLocal))->modify('-1 day')->format('Y-m-d');

        if (!empty($seriesRow['end_date']) && $newEndDate > $seriesRow['end_date']) {
            $newEndDate = (string) $seriesRow['end_date'];
        }

        if ($newEndDate >= $todayLocal && !self::recurringSeriesHasOccurrenceInRange($seriesRow, $todayLocal, $newEndDate)) {
            $newEndDate = $yesterdayLocal;
        }

        $afterNewEndDate = (new DateTime($newEndDate, $tzLocal))->modify('+1 day')->format('Y-m-d');
        $cutoffDate = min($targetStartDate, $afterNewEndDate);
        $cutoffUtc = (new DateTime($cutoffDate . ' 00:00:00', $tzLocal))->setTimezone($tzUtc)->format('Y-m-d H:i:s');

        $hasHistory = self::recurringSeriesHasOccurrenceInRange($seriesRow, (string) ($seriesRow['start_date'] ?? ''), $newEndDate);

        return [
            'target_start_date' => $targetStartDate,
            'new_end_date'      => $newEndDate,
            'cutoff_utc'        => $cutoffUtc,
            'hard_delete'       => !$hasHistory,
        ];
    }

    /**
     * Compute whether updating a recurring series can be done in place or must split to preserve prior history.
     *
     * @return array{mode: string, effective_start_date?: string, old_end_date?: string, new_start_date?: string, exception_cutoff_utc?: string}
     */
    public static function computeRecurringUpdatePlan(array $seriesRow, string $requestedStartDate, string $todayLocal): array
    {
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');

        $effectiveStart = ($requestedStartDate !== '' && $requestedStartDate >= $todayLocal)
            ? $requestedStartDate
            : $todayLocal;

        $dayBefore = (new DateTime($effectiveStart, $tzLocal))->modify('-1 day')->format('Y-m-d');
        $seriesStart = (string) ($seriesRow['start_date'] ?? '');
        $hasPriorHistory = ($seriesStart !== '' && $seriesStart <= $dayBefore)
            ? self::recurringSeriesHasOccurrenceInRange($seriesRow, $seriesStart, $dayBefore)
            : false;

        if (!$hasPriorHistory) {
            return [
                'mode' => 'in_place',
                'effective_start_date' => $requestedStartDate !== '' ? $requestedStartDate : $seriesStart,
            ];
        }

        $oldEndDate = $dayBefore;
        if (!empty($seriesRow['end_date']) && $seriesRow['end_date'] < $oldEndDate) {
            $oldEndDate = (string) $seriesRow['end_date'];
        }

        $exceptionCutoffUtc = (new DateTime($effectiveStart . ' 00:00:00', $tzLocal))
            ->setTimezone($tzUtc)
            ->format('Y-m-d H:i:s');

        return [
            'mode' => 'split',
            'old_end_date' => $oldEndDate,
            'new_start_date' => $effectiveStart,
            'exception_cutoff_utc' => $exceptionCutoffUtc,
        ];
    }

    /**
     * Format a human-readable recurrence summary (e.g. "Daily", "Weekly (Mon, Tue)").
     */
    public static function formatRecurrenceSummary(array $seriesRow): string
    {
        $type = (string) ($seriesRow['recurrence_type'] ?? '');
        $label = ucfirst($type !== '' ? $type : 'Recurring');
        if ($type === 'weekly' && isset($seriesRow['recurrence_days']) && $seriesRow['recurrence_days'] !== '') {
            $daysMap = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            $days = explode(',', (string) $seriesRow['recurrence_days']);
            $dayNames = [];
            foreach ($days as $d) {
                $idx = trim($d);
                if (isset($daysMap[$idx])) {
                    $dayNames[] = $daysMap[$idx];
                }
            }
            if (!empty($dayNames)) {
                $label .= ' (' . implode(', ', $dayNames) . ')';
            }
        }
        return $label;
    }

    /**
     * Group flat list view items into name-correlated Show records, filter, fuzzy-search, and sort.
     */
    public static function groupListItemsIntoShows(
        array $items,
        string $filterType = 'all',
        string $searchQuery = '',
        string $sortCol = 'start_time',
        string $sortOrder = 'asc',
        bool $hasExplicitSort = false
    ): array {
        $groups = [];

        foreach ($items as $item) {
            $isSeries = !empty($item['is_series']);
            if ($filterType === 'recurring' && !$isSeries) {
                continue;
            }
            if ($filterType === 'one_off' && $isSeries) {
                continue;
            }

            $eventName = (string) ($item['event_name'] ?? '');
            $showKey = (string) ($item['show_key'] ?? self::normalizeShowName($eventName));
            if ($showKey === '') {
                $showKey = '__unnamed_' . (string) ($item['id'] ?? count($groups));
            }

            if (!isset($groups[$showKey])) {
                $groups[$showKey] = [];
            }
            $groups[$showKey][] = $item;
        }

        $shows = [];
        foreach ($groups as $showKey => $entries) {
            usort($entries, [self::class, 'compareShowEntries']);

            $activeEntries = [];
            $pastCount = 0;
            $recurringCount = 0;
            $oneOffCount = 0;
            $liveTagsMap = [];
            $tagSet = [];
            $assetIdSet = [];
            $assetNameSet = [];
            $prioSet = [];
            $maxPriority = null;
            $hasLive = false;
            $hasActiveRecurring = false;
            $hasFutureOneOff = false;
            $hasActiveException = false;
            $hasEndedRecurring = false;
            $hasPastOneOff = false;

            foreach ($entries as $entry) {
                $isSeries = !empty($entry['is_series']);
                $isPast = !empty($entry['is_past']);
                $isEnded = !empty($entry['is_ended']);
                $isInactive = $isPast || $isEnded;

                if ($isSeries) {
                    $recurringCount++;
                } else {
                    $oneOffCount++;
                }

                if ($isInactive) {
                    $pastCount++;
                } else {
                    $activeEntries[] = $entry;
                }

                $st = (string) ($entry['status'] ?? 'Future');
                if ($st === 'Live' || !empty($entry['live_tags'])) {
                    $hasLive = true;
                } elseif ($st === 'Recurring') {
                    $hasActiveRecurring = true;
                } elseif ($st === 'Future') {
                    $hasFutureOneOff = true;
                } elseif ($st === 'Exception') {
                    $hasActiveException = true;
                } elseif ($st === 'Ended') {
                    $hasEndedRecurring = true;
                } elseif ($st === 'Past') {
                    $hasPastOneOff = true;
                }

                if (!empty($entry['live_tags']) && is_array($entry['live_tags'])) {
                    foreach ($entry['live_tags'] as $lt) {
                        $lt = trim((string) $lt);
                        if ($lt !== '') {
                            $liveTagsMap[$lt] = true;
                        }
                    }
                }

                $entryTagNames = (string) ($entry['tag_names'] ?? '');
                if ($entryTagNames !== '') {
                    foreach (explode(',', $entryTagNames) as $tn) {
                        $tn = trim($tn);
                        if ($tn !== '') {
                            $tagSet[$tn] = true;
                        }
                    }
                }

                $aid = (int) ($entry['asset_id'] ?? 0);
                if ($aid > 0) {
                    $assetIdSet[$aid] = true;
                }
                $fname = trim((string) ($entry['filename_original'] ?? ''));
                if ($fname !== '' && $fname !== 'N/A') {
                    $assetNameSet[$fname] = true;
                }

                $prio = (int) ($entry['priority'] ?? 0);
                $prioSet[$prio] = true;
                if ($maxPriority === null || $prio > $maxPriority) {
                    $maxPriority = $prio;
                }
            }

            $primaryEntry = !empty($activeEntries) ? $activeEntries[0] : $entries[0];
            $showName = (string) ($primaryEntry['event_name'] ?? '');

            $showStatus = 'Past';
            if ($hasLive) {
                $showStatus = 'Live';
            } elseif ($hasActiveRecurring) {
                $showStatus = 'Recurring';
            } elseif ($hasFutureOneOff) {
                $showStatus = 'Future';
            } elseif ($hasActiveException) {
                $showStatus = 'Exception';
            } elseif ($hasEndedRecurring) {
                $showStatus = 'Ended';
            } elseif ($hasPastOneOff) {
                $showStatus = 'Past';
            }

            $liveTags = array_keys($liveTagsMap);
            usort($liveTags, 'strcasecmp');

            $tagNamesList = array_keys($tagSet);
            usort($tagNamesList, 'strcasecmp');
            $tagNames = implode(', ', $tagNamesList);
            $tagsCsv = implode(',', $tagNamesList);

            $prioVal = $maxPriority ?? 0;
            $prioMeta = ScheduleLogic::getPriorityMeta($prioVal);

            // Earliest sort_time among active entries if any, otherwise first entry
            $sortPool = !empty($activeEntries) ? $activeEntries : $entries;
            $sortTime = (string) ($sortPool[0]['sort_time'] ?? '');
            foreach ($sortPool as $sp) {
                $stVal = (string) ($sp['sort_time'] ?? '');
                if ($stVal !== '' && ($sortTime === '' || strcmp($stVal, $sortTime) < 0)) {
                    $sortTime = $stVal;
                }
            }

            $allAssetNames = implode(' ', array_keys($assetNameSet));

            $shows[] = [
                'show_key' => $showKey,
                'show_name' => $showName,
                'entries' => $entries,
                'entry_count' => count($entries),
                'active_count' => count($activeEntries),
                'past_count' => $pastCount,
                'recurring_count' => $recurringCount,
                'one_off_count' => $oneOffCount,
                'live_tags' => $liveTags,
                'status' => $showStatus,
                'priority' => $prioVal,
                'prio_label' => $prioMeta['label'],
                'prio_class' => $prioMeta['class'],
                'has_mixed_priorities' => count($prioSet) > 1,
                'tag_names' => $tagNames,
                'tags_csv' => $tagsCsv,
                'asset_id' => (int) ($primaryEntry['asset_id'] ?? 0),
                'filename_original' => (string) ($primaryEntry['filename_original'] ?? 'N/A'),
                'all_asset_names' => $allAssetNames,
                'has_mixed_assets' => count($assetIdSet) > 1,
                'is_read_only' => count($activeEntries) === 0,
                'sort_time' => $sortTime,
                'search_score' => 0.0,
            ];
        }

        if ($searchQuery !== '') {
            $filtered = [];
            foreach ($shows as $show) {
                $score = FuzzyMatcher::scoreEvent($searchQuery, [
                    'event_name' => $show['show_name'],
                    'tag_names' => $show['tag_names'],
                    'filename_original' => $show['all_asset_names'],
                ]);
                if ($score > 0.0) {
                    $show['search_score'] = $score;
                    $filtered[] = $show;
                }
            }
            $shows = $filtered;
        }

        $useRelevanceSort = ($searchQuery !== '' && !$hasExplicitSort);
        usort($shows, function ($a, $b) use ($sortCol, $sortOrder, $useRelevanceSort, $searchQuery) {
            if ($useRelevanceSort) {
                $scoreDiff = ($b['search_score'] ?? 0.0) <=> ($a['search_score'] ?? 0.0);
                if ($scoreDiff !== 0) {
                    return $scoreDiff;
                }
                return strcmp($a['sort_time'], $b['sort_time']);
            }

            switch ($sortCol) {
                case 'status':
                    $valA = $a['status'] ?? 'Future';
                    $valB = $b['status'] ?? 'Future';
                    break;
                case 'priority':
                    $valA = (int) ($a['priority'] ?? 0);
                    $valB = (int) ($b['priority'] ?? 0);
                    break;
                case 'name':
                    $valA = strtolower($a['show_name']);
                    $valB = strtolower($b['show_name']);
                    break;
                case 'start_time':
                default:
                    $valA = $a['sort_time'];
                    $valB = $b['sort_time'];
                    break;
            }

            if ($valA == $valB) {
                if ($searchQuery !== '') {
                    return ($b['search_score'] ?? 0.0) <=> ($a['search_score'] ?? 0.0);
                }
                return strcasecmp($a['show_name'], $b['show_name']);
            }

            if ($sortCol === 'priority') {
                return ($sortOrder === 'asc') ? ($valA - $valB) : ($valB - $valA);
            }

            return ($sortOrder === 'asc') ? strcmp((string) $valA, (string) $valB) : strcmp((string) $valB, (string) $valA);
        });

        return $shows;
    }

    /**
     * Sort entries within a show: Live -> active Recurring -> active Future/Exception -> Ended -> Past.
     */
    private static function compareShowEntries(array $a, array $b): int
    {
        $rank = static function (array $e): int {
            $st = (string) ($e['status'] ?? 'Future');
            if ($st === 'Live' || !empty($e['live_tags'])) {
                return 0;
            }
            if (!empty($e['is_series']) && empty($e['is_ended'])) {
                return 1;
            }
            if (empty($e['is_series']) && empty($e['is_past'])) {
                return 2;
            }
            if (!empty($e['is_ended'])) {
                return 3;
            }
            return 4;
        };

        $rA = $rank($a);
        $rB = $rank($b);
        if ($rA !== $rB) {
            return $rA <=> $rB;
        }

        $stA = (string) ($a['sort_time'] ?? '');
        $stB = (string) ($b['sort_time'] ?? '');
        if ($rA >= 3) {
            return strcmp($stB, $stA);
        }
        return strcmp($stA, $stB);
    }

    /**
     * Fetch all recurring and one-off entries matching a Show name (case-insensitive, trimmed).
     */
    public static function getShowEntries(
        PDO $pdo,
        string $showName,
        array $allowedTagIds,
        bool $isUnrestrictedRole,
        ?string $todayLocal = null,
        ?string $nowUtc = null
    ): array {
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');

        $todayLocal = $todayLocal ?? (new DateTime('now', $tzLocal))->format('Y-m-d');
        $nowUtc = $nowUtc ?? (new DateTime('now', $tzUtc))->format('Y-m-d H:i:s');
        $nowUtcDt = new DateTime($nowUtc, $tzUtc);

        $allowedSet = [];
        foreach ($allowedTagIds as $tid) {
            $allowedSet[(int) $tid] = true;
        }

        $tagNamesById = $pdo->query("SELECT id, tag_name FROM tags")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        $sqlRecur = "
            SELECT re.*,
                   a.filename_original, a.display_name as asset_display_name, a.mime_type,
                   GROUP_CONCAT(DISTINCT t.id ORDER BY t.tag_name SEPARATOR ',') as tag_ids,
                   GROUP_CONCAT(DISTINCT t.tag_name ORDER BY t.tag_name SEPARATOR ', ') as tag_names
            FROM recurring_events re
            LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            LEFT JOIN tags t ON ret.tag_id = t.id
            LEFT JOIN assets a ON re.asset_id = a.id
            WHERE LOWER(TRIM(re.event_name)) = LOWER(TRIM(?))
            GROUP BY re.id
            ORDER BY re.start_date DESC, re.start_time ASC
        ";
        $stmtRecur = $pdo->prepare($sqlRecur);
        $stmtRecur->execute([$showName]);
        $recurRows = $stmtRecur->fetchAll(PDO::FETCH_ASSOC);

        $sqlEvents = "
            SELECT e.*,
                   a.filename_original, a.display_name as asset_display_name, a.mime_type,
                   GROUP_CONCAT(DISTINCT t.id ORDER BY t.tag_name SEPARATOR ',') as tag_ids,
                   GROUP_CONCAT(DISTINCT t.tag_name ORDER BY t.tag_name SEPARATOR ', ') as tag_names
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            LEFT JOIN tags t ON et.tag_id = t.id
            LEFT JOIN assets a ON e.asset_id = a.id
            WHERE LOWER(TRIM(e.event_name)) = LOWER(TRIM(?))
            GROUP BY e.id
            ORDER BY e.start_time ASC
        ";
        $stmtEvents = $pdo->prepare($sqlEvents);
        $stmtEvents->execute([$showName]);
        $eventRows = $stmtEvents->fetchAll(PDO::FETCH_ASSOC);

        $entries = [];
        $hasRestrictedEntries = false;
        $hasAnyPermittedEntry = $isUnrestrictedRole;

        foreach ($recurRows as $row) {
            $id = (int) $row['id'];
            $entryTagIds = [];
            if (!empty($row['tag_ids'])) {
                foreach (explode(',', (string) $row['tag_ids']) as $tidStr) {
                    $tidInt = (int) trim($tidStr);
                    if ($tidInt > 0) {
                        $entryTagIds[] = $tidInt;
                    }
                }
            }

            $canEdit = $isUnrestrictedRole;
            if (!$canEdit) {
                foreach ($entryTagIds as $tid) {
                    if (isset($allowedSet[$tid])) {
                        $canEdit = true;
                        $hasAnyPermittedEntry = true;
                        break;
                    }
                }
            }
            if (!$canEdit) {
                $hasRestrictedEntries = true;
            }

            $isEnded = self::isRecurringSeriesEnded($row, $todayLocal);
            $isReadOnly = $isEnded;
            $status = $isEnded ? 'Ended' : 'Recurring';

            $timeObj = new DateTime($row['start_date'] . ' ' . $row['start_time'], $tzLocal);
            $endTimeObj = (clone $timeObj)->modify('+' . (int) $row['duration'] . ' seconds');

            $seriesStartUtc = (clone $timeObj)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
            $deleteMsg = 'Delete this recurring schedule?';
            if (!$isReadOnly) {
                $delPlan = self::computeRecurringDeletePlan($row, $seriesStartUtc, $todayLocal);
                if ($delPlan['hard_delete']) {
                    $deleteMsg = 'Delete this recurring schedule?';
                } elseif ($delPlan['new_end_date'] >= $todayLocal) {
                    $deleteMsg = 'Delete this schedule starting ' . $delPlan['target_start_date'] . '? Earlier occurrences will be preserved.';
                } else {
                    $deleteMsg = 'End this recurring schedule from today onward? Past occurrences will be preserved.';
                }
            }

            $recurDays = ($row['recurrence_days'] !== null && $row['recurrence_days'] !== '')
                ? array_values(array_filter(array_map('trim', explode(',', (string) $row['recurrence_days'])), fn($d) => $d !== ''))
                : [];

            $prio = (int) ($row['priority'] ?? 0);
            $prioMeta = ScheduleLogic::getPriorityMeta($prio);

            $entries[] = [
                'entry_key' => 'recur_' . $id,
                'raw_id' => $id,
                'edit_id' => 'recur_' . $id . '_0',
                'event_name' => (string) $row['event_name'],
                'description' => self::normalizeDescription($row['description'] ?? null) ?? '',
                'is_series' => true,
                'is_exception' => false,
                'is_past' => false,
                'is_ended' => $isEnded,
                'is_read_only' => $isReadOnly,
                'can_edit' => $canEdit,
                'status' => $status,
                'schedule_label' => self::formatRecurrenceSummary($row),
                'time_display' => $timeObj->format('g:i A') . ' – ' . $endTimeObj->format('g:i A'),
                'date_range_display' => 'Starts ' . $row['start_date'] . (!empty($row['end_date']) ? (' · Ends ' . $row['end_date']) : ' · Ongoing'),
                'start_date' => (string) $row['start_date'],
                'start_time_local' => $timeObj->format('H:i'),
                'end_time_local' => $endTimeObj->format('H:i'),
                'end_date' => $row['end_date'] ? (string) $row['end_date'] : '',
                'recur_forever' => empty($row['end_date']),
                'recurrence_type' => (string) $row['recurrence_type'],
                'recurrence_days' => $recurDays,
                'tag_ids' => $entryTagIds,
                'tag_names' => (string) ($row['tag_names'] ?? ''),
                'tags_csv' => str_replace(', ', ',', (string) ($row['tag_names'] ?? '')),
                'priority' => $prio,
                'prio_label' => $prioMeta['label'],
                'prio_class' => $prioMeta['class'],
                'asset_id' => (int) ($row['asset_id'] ?? 0),
                'asset_display_name' => (string) ($row['asset_display_name'] ?: ($row['filename_original'] ?? 'N/A')),
                'filename_original' => (string) ($row['filename_original'] ?? 'N/A'),
                'mime_type' => (string) ($row['mime_type'] ?? ''),
                'start_ts' => null,
                'end_ts' => null,
                'start_display_plain' => $timeObj->format('g:i A'),
                'end_display_plain' => $endTimeObj->format('g:i A'),
                'sort_time' => $row['start_date'] . ' ' . $row['start_time'],
                'delete_confirm_msg' => $deleteMsg,
            ];
        }

        foreach ($eventRows as $row) {
            $id = (int) $row['id'];
            $entryTagIds = [];
            if (!empty($row['tag_ids'])) {
                foreach (explode(',', (string) $row['tag_ids']) as $tidStr) {
                    $tidInt = (int) trim($tidStr);
                    if ($tidInt > 0) {
                        $entryTagIds[] = $tidInt;
                    }
                }
            } elseif (!empty($row['tag_id'])) {
                $entryTagIds[] = (int) $row['tag_id'];
            }

            $tagNamesStr = (string) ($row['tag_names'] ?? '');
            if ($tagNamesStr === '' && !empty($entryTagIds)) {
                $fallbackNames = [];
                foreach ($entryTagIds as $tid) {
                    if (isset($tagNamesById[$tid])) {
                        $fallbackNames[] = $tagNamesById[$tid];
                    }
                }
                usort($fallbackNames, 'strcasecmp');
                $tagNamesStr = implode(', ', $fallbackNames);
            }

            $canEdit = $isUnrestrictedRole;
            if (!$canEdit) {
                foreach ($entryTagIds as $tid) {
                    if (isset($allowedSet[$tid])) {
                        $canEdit = true;
                        $hasAnyPermittedEntry = true;
                        break;
                    }
                }
            }
            if (!$canEdit) {
                $hasRestrictedEntries = true;
            }

            $startUtcDt = new DateTime($row['start_time'], $tzUtc);
            $endUtcDt = new DateTime($row['end_time'], $tzUtc);
            $isPast = ($endUtcDt < $nowUtcDt);
            $isLive = ($startUtcDt <= $nowUtcDt && $endUtcDt > $nowUtcDt);
            $isException = !empty($row['is_exception']);
            $isReadOnly = $isPast;

            $status = 'Future';
            if ($isPast) {
                $status = 'Past';
            } elseif ($isLive) {
                $status = 'Live';
            } elseif ($isException) {
                $status = 'Exception';
            }

            $startLocalDt = (clone $startUtcDt)->setTimezone($tzLocal);
            $endLocalDt = (clone $endUtcDt)->setTimezone($tzLocal);
            $sameDay = ($startLocalDt->format('Y-m-d') === $endLocalDt->format('Y-m-d'));
            $timeDisplay = $startLocalDt->format('M j, Y g:i A') . ' – ' . ($sameDay ? $endLocalDt->format('g:i A') : $endLocalDt->format('M j, Y g:i A'));

            $prio = (int) ($row['priority'] ?? 0);
            $prioMeta = ScheduleLogic::getPriorityMeta($prio);

            $entries[] = [
                'entry_key' => 'event_' . $id,
                'raw_id' => $id,
                'edit_id' => (string) $id,
                'event_name' => (string) $row['event_name'],
                'description' => self::normalizeDescription($row['description'] ?? null) ?? '',
                'is_series' => false,
                'is_exception' => $isException,
                'is_past' => $isPast,
                'is_ended' => false,
                'is_read_only' => $isReadOnly,
                'can_edit' => $canEdit,
                'status' => $status,
                'schedule_label' => $isException ? 'Exception' : 'One-off',
                'time_display' => $timeDisplay,
                'date_range_display' => $startLocalDt->format('D, M j, Y'),
                'start_date' => $startLocalDt->format('Y-m-d'),
                'start_time_local' => $startLocalDt->format('H:i'),
                'end_time_local' => $endLocalDt->format('H:i'),
                'end_date' => '',
                'recur_forever' => false,
                'recurrence_type' => 'none',
                'recurrence_days' => [],
                'tag_ids' => $entryTagIds,
                'tag_names' => $tagNamesStr,
                'tags_csv' => str_replace(', ', ',', $tagNamesStr),
                'priority' => $prio,
                'prio_label' => $prioMeta['label'],
                'prio_class' => $prioMeta['class'],
                'asset_id' => (int) ($row['asset_id'] ?? 0),
                'asset_display_name' => (string) ($row['asset_display_name'] ?: ($row['filename_original'] ?? 'N/A')),
                'filename_original' => (string) ($row['filename_original'] ?? 'N/A'),
                'mime_type' => (string) ($row['mime_type'] ?? ''),
                'start_ts' => $startUtcDt->getTimestamp(),
                'end_ts' => $endUtcDt->getTimestamp(),
                'start_display_plain' => $startLocalDt->format('M j, g:i A'),
                'end_display_plain' => $endLocalDt->format('M j, g:i A'),
                'sort_time' => $startLocalDt->format('Y-m-d H:i:s'),
                'delete_confirm_msg' => $isException ? 'Delete this exception occurrence?' : 'Delete this scheduled event?',
            ];
        }

        usort($entries, [self::class, 'compareShowEntries']);

        $activeCount = 0;
        $pastCount = 0;
        $editableActiveCount = 0;
        $activeAssetIds = [];
        $allAssetIds = [];
        $activeDescriptions = [];
        $allDescriptions = [];
        $primaryEntry = null;

        foreach ($entries as $entry) {
            if ($entry['asset_id'] > 0) {
                $allAssetIds[$entry['asset_id']] = true;
            }
            $allDescriptions[(string) $entry['description']] = true;
            if ($entry['is_read_only']) {
                $pastCount++;
            } else {
                $activeCount++;
                if ($entry['can_edit']) {
                    $editableActiveCount++;
                }
                if ($entry['asset_id'] > 0) {
                    $activeAssetIds[$entry['asset_id']] = true;
                }
                $activeDescriptions[(string) $entry['description']] = true;
                if ($primaryEntry === null) {
                    $primaryEntry = $entry;
                }
            }
        }

        if ($primaryEntry === null && !empty($entries)) {
            $primaryEntry = $entries[0];
        }

        $distinctAssetCount = !empty($activeAssetIds) ? count($activeAssetIds) : count($allAssetIds);
        $distinctDescCount = !empty($activeDescriptions) ? count($activeDescriptions) : count($allDescriptions);

        return [
            'show_name' => $primaryEntry ? $primaryEntry['event_name'] : trim($showName),
            'show_key' => self::normalizeShowName($primaryEntry ? $primaryEntry['event_name'] : $showName),
            'entries' => $entries,
            'active_count' => $activeCount,
            'past_count' => $pastCount,
            'total_count' => count($entries),
            'primary_asset_id' => $primaryEntry ? (int) $primaryEntry['asset_id'] : 0,
            'primary_asset_name' => $primaryEntry ? $primaryEntry['asset_display_name'] : 'No Asset Selected',
            'primary_asset_mime' => $primaryEntry ? $primaryEntry['mime_type'] : '',
            'primary_description' => $primaryEntry ? (string) $primaryEntry['description'] : '',
            'has_mixed_assets' => $distinctAssetCount > 1,
            'has_mixed_descriptions' => $distinctDescCount > 1,
            'has_restricted_entries' => $hasRestrictedEntries,
            'has_permission' => !empty($entries) && $hasAnyPermittedEntry,
            'can_edit_show' => $editableActiveCount > 0,
            'can_delete_show' => $editableActiveCount > 0,
        ];
    }

    /**
     * List existing shows for autocomplete/correlation in create_event.php.
     */
    public static function listExistingShowsSummary(PDO $pdo, array $allowedTagIds, bool $isUnrestrictedRole): array
    {
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');
        $todayLocal = (new DateTime('now', $tzLocal))->format('Y-m-d');
        $nowUtc = (new DateTime('now', $tzUtc))->format('Y-m-d H:i:s');

        $allowedSet = [];
        foreach ($allowedTagIds as $tid) {
            $allowedSet[(int) $tid] = true;
        }

        $showsByKey = [];

        $consumeRow = static function (array $row, bool $isActive, array $rowTagIds) use (&$showsByKey, $isUnrestrictedRole, $allowedSet): void {
            if (!$isUnrestrictedRole) {
                $permitted = false;
                foreach ($rowTagIds as $tid) {
                    if (isset($allowedSet[(int) $tid])) {
                        $permitted = true;
                        break;
                    }
                }
                if (!$permitted) {
                    return;
                }
            }

            $name = trim((string) ($row['event_name'] ?? ''));
            $key = self::normalizeShowName($name);
            if ($key === '') {
                return;
            }

            if (!isset($showsByKey[$key])) {
                $showsByKey[$key] = [
                    'show_key' => $key,
                    'show_name' => $name,
                    'description' => self::normalizeDescription($row['description'] ?? null) ?? '',
                    'asset_id' => (int) ($row['asset_id'] ?? 0),
                    'asset_name' => (string) ($row['asset_display_name'] ?: ($row['filename_original'] ?? 'N/A')),
                    'mime_type' => (string) ($row['mime_type'] ?? ''),
                    'active_count' => 0,
                    'total_count' => 0,
                    '_has_active_primary' => false,
                ];
            }

            $showsByKey[$key]['total_count']++;
            if ($isActive) {
                $showsByKey[$key]['active_count']++;
                if (!$showsByKey[$key]['_has_active_primary']) {
                    $showsByKey[$key]['show_name'] = $name;
                    $showsByKey[$key]['description'] = self::normalizeDescription($row['description'] ?? null) ?? '';
                    $showsByKey[$key]['asset_id'] = (int) ($row['asset_id'] ?? 0);
                    $showsByKey[$key]['asset_name'] = (string) ($row['asset_display_name'] ?: ($row['filename_original'] ?? 'N/A'));
                    $showsByKey[$key]['mime_type'] = (string) ($row['mime_type'] ?? '');
                    $showsByKey[$key]['_has_active_primary'] = true;
                }
            }
        };

        $sqlRecur = "
            SELECT re.id, re.event_name, re.description, re.start_date, re.end_date, re.asset_id,
                   a.filename_original, a.display_name as asset_display_name, a.mime_type,
                   GROUP_CONCAT(DISTINCT ret.tag_id) as tag_ids
            FROM recurring_events re
            LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            LEFT JOIN assets a ON re.asset_id = a.id
            GROUP BY re.id
            ORDER BY re.start_date DESC
        ";
        $stmtRecur = $pdo->query($sqlRecur);
        if ($stmtRecur) {
            foreach ($stmtRecur->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $tagIds = !empty($r['tag_ids']) ? array_map('intval', explode(',', (string) $r['tag_ids'])) : [];
                $isActive = !self::isRecurringSeriesEnded($r, $todayLocal);
                $consumeRow($r, $isActive, $tagIds);
            }
        }

        $sqlEvents = "
            SELECT e.id, e.event_name, e.description, e.end_time, e.asset_id, e.tag_id,
                   a.filename_original, a.display_name as asset_display_name, a.mime_type,
                   GROUP_CONCAT(DISTINCT et.tag_id) as tag_ids
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            LEFT JOIN assets a ON e.asset_id = a.id
            GROUP BY e.id
            ORDER BY e.start_time DESC
        ";
        $stmtEvents = $pdo->query($sqlEvents);
        if ($stmtEvents) {
            foreach ($stmtEvents->fetchAll(PDO::FETCH_ASSOC) as $e) {
                $tagIds = !empty($e['tag_ids']) ? array_map('intval', explode(',', (string) $e['tag_ids'])) : [];
                if (empty($tagIds) && !empty($e['tag_id'])) {
                    $tagIds[] = (int) $e['tag_id'];
                }
                $isActive = ((string) $e['end_time'] >= $nowUtc);
                $consumeRow($e, $isActive, $tagIds);
            }
        }

        $result = [];
        foreach ($showsByKey as $show) {
            unset($show['_has_active_primary']);
            $result[] = $show;
        }

        usort($result, static function ($a, $b): int {
            return strcasecmp($a['show_name'], $b['show_name']);
        });

        return $result;
    }

    /**
     * Synchronize Show Name, Show Graphic, and optionally Description across all active, editable entries matching $currentShowName.
     * Past one-offs and ended recurring series are preserved untouched.
     * Must be called inside an active PDO transaction.
     *
     * @return array{updated_one_offs: int, updated_series_in_place: int, split_series: int, skipped: int}
     */
    public static function syncShowDetails(
        PDO $pdo,
        string $currentShowName,
        string $newShowName,
        int $newAssetId,
        array $allowedTagIds,
        bool $isUnrestrictedRole,
        ?string $todayLocal = null,
        ?string $nowUtc = null,
        ?string $newDescription = null,
        bool $syncDescription = false
    ): array {
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');
        $todayLocal = $todayLocal ?? (new DateTime('now', $tzLocal))->format('Y-m-d');
        $nowUtc = $nowUtc ?? (new DateTime('now', $tzUtc))->format('Y-m-d H:i:s');
        $normalizedNewDesc = self::normalizeDescription($newDescription);

        $allowedSet = [];
        foreach ($allowedTagIds as $tid) {
            $allowedSet[(int) $tid] = true;
        }

        $stats = [
            'updated_one_offs' => 0,
            'updated_series_in_place' => 0,
            'split_series' => 0,
            'skipped' => 0,
        ];

        // 1. Active recurring series
        $stmtRecur = $pdo->prepare("
            SELECT re.*, GROUP_CONCAT(DISTINCT ret.tag_id) as tag_ids
            FROM recurring_events re
            LEFT JOIN recurring_event_tags ret ON re.id = ret.recurring_event_id
            WHERE LOWER(TRIM(re.event_name)) = LOWER(TRIM(?))
            GROUP BY re.id
        ");
        $stmtRecur->execute([$currentShowName]);
        $recurRows = $stmtRecur->fetchAll(PDO::FETCH_ASSOC);

        foreach ($recurRows as $series) {
            if (self::isRecurringSeriesEnded($series, $todayLocal)) {
                continue;
            }

            $seriesTags = !empty($series['tag_ids']) ? array_values(array_filter(array_map('intval', explode(',', (string) $series['tag_ids'])))) : [];
            if (!$isUnrestrictedRole) {
                $permitted = false;
                foreach ($seriesTags as $tid) {
                    if (isset($allowedSet[$tid])) {
                        $permitted = true;
                        break;
                    }
                }
                if (!$permitted) {
                    $stats['skipped']++;
                    continue;
                }
            }

            $existingDesc = self::normalizeDescription($series['description'] ?? null);
            $descChanged = $syncDescription && ($existingDesc !== $normalizedNewDesc);

            if ((string) $series['event_name'] === $newShowName && (int) $series['asset_id'] === $newAssetId && !$descChanged) {
                $stats['skipped']++;
                continue;
            }

            $plan = self::computeRecurringUpdatePlan($series, (string) $series['start_date'], $todayLocal);
            $seriesId = (int) $series['id'];

            if ($plan['mode'] === 'in_place') {
                if ($syncDescription) {
                    $stmtUpd = $pdo->prepare("UPDATE recurring_events SET event_name = ?, description = ?, asset_id = ? WHERE id = ?");
                    $stmtUpd->execute([$newShowName, $normalizedNewDesc, $newAssetId, $seriesId]);
                } else {
                    $stmtUpd = $pdo->prepare("UPDATE recurring_events SET event_name = ?, asset_id = ? WHERE id = ?");
                    $stmtUpd->execute([$newShowName, $newAssetId, $seriesId]);
                }
                $stats['updated_series_in_place']++;
            } else {
                // End old series yesterday, create continuation starting today, copy tags, repoint future exceptions
                $pdo->prepare("UPDATE recurring_events SET end_date = ? WHERE id = ?")
                    ->execute([$plan['old_end_date'], $seriesId]);

                $continuationDesc = $syncDescription ? $normalizedNewDesc : $existingDesc;

                $stmtIns = $pdo->prepare("
                    INSERT INTO recurring_events
                    (event_name, description, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority, parent_event_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtIns->execute([
                    $newShowName,
                    $continuationDesc,
                    $series['start_time'],
                    (int) $series['duration'],
                    $plan['new_start_date'],
                    $series['end_date'],
                    $series['recurrence_type'],
                    $series['recurrence_days'],
                    $newAssetId,
                    (int) $series['priority'],
                    $seriesId,
                ]);
                $newRecurId = (int) $pdo->lastInsertId();

                if (!empty($seriesTags)) {
                    $stmtTagIns = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                    foreach ($seriesTags as $tid) {
                        $stmtTagIns->execute([$newRecurId, $tid]);
                    }
                }

                $pdo->prepare("
                    UPDATE events
                    SET recurring_event_id = ?
                    WHERE recurring_event_id = ? AND is_exception = 1 AND original_start_time >= ?
                ")->execute([$newRecurId, $seriesId, $plan['exception_cutoff_utc']]);

                $stats['split_series']++;
            }
        }

        // 2. Active / upcoming one-off events (including exceptions)
        $stmtEvents = $pdo->prepare("
            SELECT e.id, e.event_name, e.description, e.asset_id, e.tag_id, e.end_time,
                   GROUP_CONCAT(DISTINCT et.tag_id) as tag_ids
            FROM events e
            LEFT JOIN event_tags et ON e.id = et.event_id
            WHERE LOWER(TRIM(e.event_name)) = LOWER(TRIM(?))
              AND e.end_time >= ?
            GROUP BY e.id
        ");
        $stmtEvents->execute([$currentShowName, $nowUtc]);
        $eventRows = $stmtEvents->fetchAll(PDO::FETCH_ASSOC);

        foreach ($eventRows as $ev) {
            $evTags = !empty($ev['tag_ids']) ? array_values(array_filter(array_map('intval', explode(',', (string) $ev['tag_ids'])))) : [];
            if (empty($evTags) && !empty($ev['tag_id'])) {
                $evTags[] = (int) $ev['tag_id'];
            }

            if (!$isUnrestrictedRole) {
                $permitted = false;
                foreach ($evTags as $tid) {
                    if (isset($allowedSet[$tid])) {
                        $permitted = true;
                        break;
                    }
                }
                if (!$permitted) {
                    $stats['skipped']++;
                    continue;
                }
            }

            $existingDesc = self::normalizeDescription($ev['description'] ?? null);
            $descChanged = $syncDescription && ($existingDesc !== $normalizedNewDesc);

            if ((string) $ev['event_name'] === $newShowName && (int) $ev['asset_id'] === $newAssetId && !$descChanged) {
                $stats['skipped']++;
                continue;
            }

            if ($syncDescription) {
                $pdo->prepare("UPDATE events SET event_name = ?, description = ?, asset_id = ? WHERE id = ?")
                    ->execute([$newShowName, $normalizedNewDesc, $newAssetId, (int) $ev['id']]);
            } else {
                $pdo->prepare("UPDATE events SET event_name = ?, asset_id = ? WHERE id = ?")
                    ->execute([$newShowName, $newAssetId, (int) $ev['id']]);
            }
            $stats['updated_one_offs']++;
        }

        return $stats;
    }
}
