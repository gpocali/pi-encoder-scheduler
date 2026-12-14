<?php

class ScheduleLogic
{
    public const PRIORITY_NONE = -1;
    public const PRIORITY_NORMAL = 0;
    public const PRIORITY_LOW = 1;
    public const PRIORITY_MEDIUM = 2;
    public const PRIORITY_HIGH = 3;

    /**
     * Returns display label and CSS badge class for an event priority level.
     *
     * @param int $priority
     * @return array{label: string, class: string}
     */
    public static function getPriorityMeta(int $priority): array
    {
        if ($priority >= self::PRIORITY_HIGH) {
            return ['label' => 'High', 'class' => 'p-3'];
        }
        if ($priority === self::PRIORITY_MEDIUM) {
            return ['label' => 'Medium', 'class' => 'p-2'];
        }
        if ($priority === self::PRIORITY_LOW) {
            return ['label' => 'Low', 'class' => 'p-1'];
        }
        if ($priority < 0) {
            return ['label' => 'None', 'class' => 'p-0'];
        }
        return ['label' => 'Normal', 'class' => 'p-0'];
    }

    /**
     * Compares two event segments chronologically with deterministic tie-breaking.
     *
     * @param array $a
     * @param array $b
     * @return int
     */
    public static function compareEventsChronologically(array $a, array $b): int
    {
        $aStartStr = (string) ($a['start_time'] ?? '');
        $bStartStr = (string) ($b['start_time'] ?? '');
        $aStartTs = $aStartStr !== '' ? strtotime($aStartStr . ' UTC') : false;
        $bStartTs = $bStartStr !== '' ? strtotime($bStartStr . ' UTC') : false;

        if ($aStartTs !== false && $bStartTs !== false) {
            if ($aStartTs !== $bStartTs) {
                return $aStartTs <=> $bStartTs;
            }
        } else {
            $cmp = strcmp($aStartStr, $bStartStr);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        $aEndStr = (string) ($a['end_time'] ?? '');
        $bEndStr = (string) ($b['end_time'] ?? '');
        $aEndTs = $aEndStr !== '' ? strtotime($aEndStr . ' UTC') : false;
        $bEndTs = $bEndStr !== '' ? strtotime($bEndStr . ' UTC') : false;

        if ($aEndTs !== false && $bEndTs !== false) {
            if ($aEndTs !== $bEndTs) {
                return $aEndTs <=> $bEndTs;
            }
        } else {
            $cmp = strcmp($aEndStr, $bEndStr);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        $prioCmp = (int) ($b['priority'] ?? 0) <=> (int) ($a['priority'] ?? 0);
        if ($prioCmp !== 0) {
            return $prioCmp;
        }

        return strcasecmp((string) ($a['event_name'] ?? ''), (string) ($b['event_name'] ?? ''));
    }

    /**
     * Resolves schedule conflicts by priority.
     *
     * @param array $events List of events. Each event must have:
     *                      'id', 'tag_id', 'start_time', 'end_time', 'priority'
     *                      (start_time and end_time as 'Y-m-d H:i:s' strings)
     * @param array $tagNamesById Optional map of tag_id => tag_name for populating tag names
     * @return array The resolved list of event segments.
     */
    public static function resolveSchedule(array $events, array $tagNamesById = [])
    {
        // Group by tag_id because priorities only compete within the same tag (channel)
        $eventsByTag = [];
        foreach ($events as $ev) {
            if (!empty($ev['tag_id'])) {
                $tId = (int) $ev['tag_id'];
                if (empty($ev['tag_name']) && isset($tagNamesById[$tId])) {
                    $ev['tag_name'] = $tagNamesById[$tId];
                }
                $eventsByTag[$tId][] = $ev;
            } elseif (!empty($ev['tag_ids'])) {
                $tagIdList = is_array($ev['tag_ids']) ? $ev['tag_ids'] : explode(',', (string) $ev['tag_ids']);
                foreach ($tagIdList as $tId) {
                    $tId = trim($tId);
                    if ($tId !== '') {
                        $tInt = (int) $tId;
                        $evCopy = $ev;
                        $evCopy['tag_id'] = $tInt;
                        if (isset($tagNamesById[$tInt])) {
                            $evCopy['tag_name'] = $tagNamesById[$tInt];
                        }
                        $eventsByTag[$tInt][] = $evCopy;
                    }
                }
            } else {
                $eventsByTag['no_tag'][] = $ev;
            }
        }

        $finalSegments = [];
        $allTagsByEventId = [];
        $preemptionsByEventId = [];

        foreach ($eventsByTag as $tagId => $tagEvents) {
            // Sort by Priority DESC, then Start Time ASC
            usort($tagEvents, function ($a, $b) {
                $pA = (int) ($a['priority'] ?? 0);
                $pB = (int) ($b['priority'] ?? 0);

                if ($pA != $pB) {
                    return $pB - $pA;
                }
                return strcmp($a['start_time'], $b['start_time']);
            });

            $placedSegments = []; // Array of ['start' => ts, 'end' => ts, 'priority' => int]

            foreach ($tagEvents as $ev) {
                // Use UTC timestamps for calculation to avoid timezone shifts
                $evStart = strtotime($ev['start_time'] . ' UTC');
                $evEnd = strtotime($ev['end_time'] . ' UTC');
                $evPrio = (int) ($ev['priority'] ?? 0);
                $evKey = isset($ev['id']) ? (string) $ev['id'] : null;

                $resolvedTagId = is_numeric($tagId) ? (int) $tagId : null;
                $resolvedTagName = null;
                if (!empty($ev['tag_name'])) {
                    $resolvedTagName = (string) $ev['tag_name'];
                } elseif ($resolvedTagId !== null && isset($tagNamesById[$resolvedTagId])) {
                    $resolvedTagName = (string) $tagNamesById[$resolvedTagId];
                }

                if ($evKey !== null && $tagId !== 'no_tag') {
                    if (!isset($allTagsByEventId[$evKey])) {
                        $allTagsByEventId[$evKey] = [];
                    }
                    if ($resolvedTagId !== null) {
                        $allTagsByEventId[$evKey][$resolvedTagId] = $resolvedTagName ?? ($allTagsByEventId[$evKey][$resolvedTagId] ?? '');
                    }
                }

                // Start with the full event as a single candidate segment
                $candidates = [['start' => $evStart, 'end' => $evEnd]];

                // Subtract all higher-priority placed segments from these candidates
                foreach ($placedSegments as $placed) {
                    if ($placed['priority'] <= $evPrio) {
                        continue;
                    }
                    $newCandidates = [];
                    foreach ($candidates as $cand) {
                        $subtracted = self::subtractInterval($cand, $placed);
                        foreach ($subtracted as $s) {
                            $newCandidates[] = $s;
                        }
                    }
                    $candidates = $newCandidates;
                }

                $gaps = self::computePreemptedIntervals($evStart, $evEnd, $candidates);
                $tagPreemptions = [];
                foreach ($gaps as $gap) {
                    if ($gap['start'] <= $evStart && $gap['end'] >= $evEnd) {
                        $gapType = 'full';
                    } elseif ($gap['end'] >= $evEnd) {
                        $gapType = 'end';
                    } elseif ($gap['start'] <= $evStart) {
                        $gapType = 'start';
                    } else {
                        $gapType = 'middle';
                    }

                    $record = [
                        'tag_id' => $resolvedTagId,
                        'tag_name' => $resolvedTagName,
                        'start_time' => gmdate('Y-m-d H:i:s', $gap['start']),
                        'end_time' => gmdate('Y-m-d H:i:s', $gap['end']),
                        'original_start_time' => $ev['start_time'],
                        'original_end_time' => $ev['end_time'],
                        'type' => $gapType,
                    ];
                    $tagPreemptions[] = $record;
                    if ($evKey !== null) {
                        $preemptionsByEventId[$evKey][] = $record;
                    }
                }

                // Add remaining candidates to final output and to placedSegments
                foreach ($candidates as $cand) {
                    // Create a copy of the event with modified times
                    $newEv = $ev;
                    // Format back to UTC string
                    $newEv['start_time'] = gmdate('Y-m-d H:i:s', $cand['start']);
                    $newEv['end_time'] = gmdate('Y-m-d H:i:s', $cand['end']);
                    $newEv['preemptions'] = $tagPreemptions;

                    // Mark as modified if it differs from original
                    if ($cand['start'] != $evStart || $cand['end'] != $evEnd) {
                        $newEv['is_modified'] = true;
                        if (!isset($newEv['original_start_time'])) {
                            $newEv['original_start_time'] = $ev['start_time'];
                        }
                        if (!isset($newEv['original_end_time'])) {
                            $newEv['original_end_time'] = $ev['end_time'];
                        }
                    }

                    $finalSegments[] = $newEv;
                    $placedSegments[] = [
                        'start' => $cand['start'],
                        'end' => $cand['end'],
                        'priority' => $evPrio
                    ];
                }
            }
        }

        // Attach cross-tag metadata so deduplicateSegments can consolidate multi-tag events
        foreach ($finalSegments as &$seg) {
            $segKey = isset($seg['id']) ? (string) $seg['id'] : null;
            if ($segKey !== null) {
                $seg['all_tag_preemptions'] = $preemptionsByEventId[$segKey] ?? [];
                $tagMap = $allTagsByEventId[$segKey] ?? [];
                $allTagIds = array_keys($tagMap);
                sort($allTagIds, SORT_NUMERIC);
                $allTagNames = array_values(array_unique(array_filter($tagMap, function ($name) {
                    return $name !== '';
                })));
                usort($allTagNames, 'strcasecmp');
                $seg['all_tag_ids'] = $allTagIds;
                $seg['all_tag_names'] = $allTagNames;
            }
        }
        unset($seg);

        // Sort final result chronologically
        usort($finalSegments, [self::class, 'compareEventsChronologically']);

        return $finalSegments;
    }

    /**
     * Computes preempted intervals within [$evStart, $evEnd] not covered by $candidates.
     */
    private static function computePreemptedIntervals(int $evStart, int $evEnd, array $candidates): array
    {
        if (empty($candidates)) {
            return [['start' => $evStart, 'end' => $evEnd]];
        }

        usort($candidates, function ($a, $b) {
            if ($a['start'] !== $b['start']) {
                return $a['start'] <=> $b['start'];
            }
            return $a['end'] <=> $b['end'];
        });

        $gaps = [];
        $cursor = $evStart;
        foreach ($candidates as $cand) {
            if ($cand['start'] > $cursor) {
                $gaps[] = ['start' => $cursor, 'end' => $cand['start']];
            }
            if ($cand['end'] > $cursor) {
                $cursor = $cand['end'];
            }
        }

        if ($cursor < $evEnd) {
            $gaps[] = ['start' => $cursor, 'end' => $evEnd];
        }

        return $gaps;
    }

    /**
     * Subtracts $sub from $source.
     * Returns an array of remaining intervals (0, 1, or 2).
     */
    private static function subtractInterval($source, $sub)
    {
        $sStart = $source['start'];
        $sEnd = $source['end'];
        $uStart = $sub['start'];
        $uEnd = $sub['end'];

        // No overlap
        if ($uEnd <= $sStart || $uStart >= $sEnd) {
            return [$source];
        }

        $result = [];

        // Left part
        if ($uStart > $sStart) {
            $result[] = ['start' => $sStart, 'end' => $uStart];
        }

        // Right part
        if ($uEnd < $sEnd) {
            $result[] = ['start' => $uEnd, 'end' => $sEnd];
        }

        return $result;
    }

    /**
     * Consolidates segments of the same event across multiple tags when viewing "All Tags".
     * Overlapping or contiguous segments are merged into a single entry carrying per-tag preemption info.
     */
    public static function deduplicateSegments(array $segments, array $tagNamesById = [])
    {
        $passthrough = [];
        $groups = [];

        foreach ($segments as $ev) {
            if (!isset($ev['id']) || $ev['id'] === '') {
                $passthrough[] = $ev;
                continue;
            }
            $groups[(string) $ev['id']][] = $ev;
        }

        $consolidated = $passthrough;

        foreach ($groups as $groupSegments) {
            usort($groupSegments, function ($a, $b) {
                $cmp = strcmp($a['start_time'], $b['start_time']);
                if ($cmp !== 0) {
                    return $cmp;
                }
                return strcmp($a['end_time'], $b['end_time']);
            });

            // Group into maximal contiguous/overlapping clusters
            $clusters = [];
            foreach ($groupSegments as $seg) {
                $segStart = strtotime($seg['start_time'] . ' UTC');
                $segEnd = strtotime($seg['end_time'] . ' UTC');

                if (empty($clusters)) {
                    $clusters[] = [
                        'start' => $segStart,
                        'end' => $segEnd,
                        'segments' => [$seg],
                    ];
                } else {
                    $lastIdx = count($clusters) - 1;
                    if ($segStart <= $clusters[$lastIdx]['end']) {
                        if ($segEnd > $clusters[$lastIdx]['end']) {
                            $clusters[$lastIdx]['end'] = $segEnd;
                        }
                        $clusters[$lastIdx]['segments'][] = $seg;
                    } else {
                        $clusters[] = [
                            'start' => $segStart,
                            'end' => $segEnd,
                            'segments' => [$seg],
                        ];
                    }
                }
            }

            // Capture original_start_time / original_end_time from any segment or preemption in the group
            $origStart = null;
            $origEnd = null;
            foreach ($groupSegments as $gs) {
                if (!empty($gs['original_start_time']) && $origStart === null) {
                    $origStart = $gs['original_start_time'];
                }
                if (!empty($gs['original_end_time']) && $origEnd === null) {
                    $origEnd = $gs['original_end_time'];
                }
                $preemptSource = $gs['all_tag_preemptions'] ?? ($gs['preemptions'] ?? []);
                foreach ($preemptSource as $p) {
                    if (!empty($p['original_start_time']) && $origStart === null) {
                        $origStart = $p['original_start_time'];
                    }
                    if (!empty($p['original_end_time']) && $origEnd === null) {
                        $origEnd = $p['original_end_time'];
                    }
                }
            }

            foreach ($clusters as $cluster) {
                $clusterSegs = $cluster['segments'];
                $merged = $clusterSegs[0];
                $merged['start_time'] = gmdate('Y-m-d H:i:s', $cluster['start']);
                $merged['end_time'] = gmdate('Y-m-d H:i:s', $cluster['end']);

                if ($origStart !== null && !isset($merged['original_start_time'])) {
                    $merged['original_start_time'] = $origStart;
                }
                if ($origEnd !== null && !isset($merged['original_end_time'])) {
                    $merged['original_end_time'] = $origEnd;
                }

                // Collect unique preemptions across all tags for this event
                $preemptionMap = [];
                $anyModified = false;
                $tagIdSet = [];
                $tagNameSet = [];

                foreach ($clusterSegs as $seg) {
                    if (!empty($seg['is_modified'])) {
                        $anyModified = true;
                    }
                    if (!empty($seg['tag_id'])) {
                        $tid = (int) $seg['tag_id'];
                        $tagIdSet[$tid] = true;
                        if (isset($tagNamesById[$tid])) {
                            $tagNameSet[(string) $tagNamesById[$tid]] = true;
                        }
                    }
                    if (!empty($seg['tag_name'])) {
                        $tagNameSet[(string) $seg['tag_name']] = true;
                    }
                    if (!empty($seg['tag_ids'])) {
                        $rawIds = is_array($seg['tag_ids']) ? $seg['tag_ids'] : explode(',', (string) $seg['tag_ids']);
                        foreach ($rawIds as $rawId) {
                            $rawId = trim((string) $rawId);
                            if ($rawId !== '' && is_numeric($rawId)) {
                                $tid = (int) $rawId;
                                $tagIdSet[$tid] = true;
                                if (isset($tagNamesById[$tid])) {
                                    $tagNameSet[(string) $tagNamesById[$tid]] = true;
                                }
                            }
                        }
                    }
                    if (!empty($seg['all_tag_ids'])) {
                        foreach ($seg['all_tag_ids'] as $tid) {
                            $tid = (int) $tid;
                            $tagIdSet[$tid] = true;
                            if (isset($tagNamesById[$tid])) {
                                $tagNameSet[(string) $tagNamesById[$tid]] = true;
                            }
                        }
                    }
                    if (!empty($seg['all_tag_names'])) {
                        foreach ($seg['all_tag_names'] as $tname) {
                            $tname = trim((string) $tname);
                            if ($tname !== '') {
                                $tagNameSet[$tname] = true;
                            }
                        }
                    }

                    $preemptList = $seg['all_tag_preemptions'] ?? ($seg['preemptions'] ?? []);
                    foreach ($preemptList as $p) {
                        $pTagId = isset($p['tag_id']) && $p['tag_id'] !== null ? (int) $p['tag_id'] : null;
                        $pTagName = isset($p['tag_name']) && $p['tag_name'] !== null && $p['tag_name'] !== '' ? (string) $p['tag_name'] : null;
                        if ($pTagName === null && $pTagId !== null && isset($tagNamesById[$pTagId])) {
                            $pTagName = (string) $tagNamesById[$pTagId];
                        }
                        $p['tag_id'] = $pTagId;
                        $p['tag_name'] = $pTagName;

                        if ($pTagId !== null) {
                            $tagIdSet[$pTagId] = true;
                        }
                        if ($pTagName !== null) {
                            $tagNameSet[$pTagName] = true;
                        }

                        $pKey = ($pTagId !== null ? $pTagId : ($pTagName ?? '')) . '|' . $p['start_time'] . '|' . $p['end_time'];
                        if (!isset($preemptionMap[$pKey])) {
                            $preemptionMap[$pKey] = $p;
                        }
                    }
                }

                $mergedPreemptions = array_values($preemptionMap);
                $sortedTagIds = array_keys($tagIdSet);
                sort($sortedTagIds, SORT_NUMERIC);
                $sortedTagNames = array_keys($tagNameSet);
                usort($sortedTagNames, 'strcasecmp');

                $merged['preemptions'] = $mergedPreemptions;
                $merged['is_modified'] = !empty($mergedPreemptions) || $anyModified;
                $merged['is_consolidated'] = true;

                if (!empty($sortedTagNames)) {
                    $merged['tag_names'] = implode(', ', $sortedTagNames);
                }
                if (!empty($sortedTagIds)) {
                    $merged['tag_ids'] = implode(',', $sortedTagIds);
                }
                if (count($sortedTagIds) > 1 || count($sortedTagNames) > 1) {
                    unset($merged['tag_id'], $merged['tag_name']);
                }

                unset($merged['all_tag_preemptions'], $merged['all_tag_ids'], $merged['all_tag_names']);
                $consolidated[] = $merged;
            }
        }

        usort($consolidated, [self::class, 'compareEventsChronologically']);

        return array_values($consolidated);
    }

    /**
     * Formats a compact local time string such as '6:15p' or '10:00a'.
     */
    private static function formatCompactTime(DateTimeInterface $dt): string
    {
        return $dt->format('g:i') . ($dt->format('a') === 'am' ? 'a' : 'p');
    }

    /**
     * Formats a concise human-readable preemption summary for an event.
     * Example: "Preempted: 6:15p WRHU"
     */
    public static function formatPreemptionSummary(array $ev, string $timezone = 'America/New_York'): string
    {
        if (empty($ev['preemptions'])) {
            return !empty($ev['is_modified']) ? 'Preempted' : '';
        }

        $groups = [];
        foreach ($ev['preemptions'] as $p) {
            $type = $p['type'] ?? 'middle';
            $startStr = $p['start_time'] ?? '';
            $endStr = $p['end_time'] ?? '';
            if ($startStr === '' || $endStr === '') {
                continue;
            }
            $groupKey = $type . '|' . $startStr . '|' . $endStr;
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'type' => $type,
                    'start_time' => $startStr,
                    'end_time' => $endStr,
                    'tags' => [],
                ];
            }
            $tagName = trim((string) ($p['tag_name'] ?? ''));
            if ($tagName !== '') {
                $groups[$groupKey]['tags'][$tagName] = true;
            }
        }

        if (empty($groups)) {
            return !empty($ev['is_modified']) ? 'Preempted' : '';
        }

        $groupList = array_values($groups);
        usort($groupList, function ($a, $b) {
            $cmp = strcmp($a['start_time'], $b['start_time']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp($a['end_time'], $b['end_time']);
        });

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);
        $parts = [];

        foreach ($groupList as $g) {
            $startLocal = (new DateTime($g['start_time'], $tzUtc))->setTimezone($tzLocal);
            $endLocal = (new DateTime($g['end_time'], $tzUtc))->setTimezone($tzLocal);

            if ($g['type'] === 'end') {
                $timeDesc = self::formatCompactTime($startLocal);
            } elseif ($g['type'] === 'full') {
                $timeDesc = 'All';
            } else {
                $timeDesc = self::formatCompactTime($startLocal) . '-' . self::formatCompactTime($endLocal);
            }

            $groupTags = array_keys($g['tags']);
            usort($groupTags, 'strcasecmp');
            if (!empty($groupTags)) {
                $parts[] = $timeDesc . ' ' . implode(', ', $groupTags);
            } else {
                $parts[] = $timeDesc;
            }
        }

        return 'Preempted: ' . implode(', ', $parts);
    }

    /**
     * Fills gaps in the schedule with "Default - Unscheduled" events.
     * 
     * @param array $events List of events for the day.
     * @param string $dateStr The date (Y-m-d) to fill gaps for.
     * @return array The list of events including default gaps.
     */
    public static function fillGaps(array $events, string $dateStr)
    {
        $tz = new DateTimeZone('America/New_York');
        $tzUtc = new DateTimeZone('UTC');
        $dayStart = new DateTime("$dateStr 00:00:00", $tz);
        $dayEndCalc = clone $dayStart;
        $dayEndCalc->modify('+1 day');

        $dayStartUtc = (clone $dayStart)->setTimezone($tzUtc);
        $dayEndUtc = (clone $dayEndCalc)->setTimezone($tzUtc);

        // Exclude events that do not strictly overlap [$dayStartUtc, $dayEndUtc)
        $events = array_values(array_filter($events, function ($ev) use ($dayStartUtc, $dayEndUtc, $tzUtc) {
            if (empty($ev['start_time']) || empty($ev['end_time'])) {
                return false;
            }
            $evStart = new DateTime($ev['start_time'], $tzUtc);
            $evEnd = new DateTime($ev['end_time'], $tzUtc);
            return $evEnd > $dayStartUtc && $evStart < $dayEndUtc;
        }));

        // Sort chronologically
        usort($events, [self::class, 'compareEventsChronologically']);

        $filled = [];
        $cursor = clone $dayStartUtc;

        foreach ($events as $ev) {
            // Let's assume input is UTC strings.
            $evStart = new DateTime($ev['start_time'], $tzUtc);
            $evEnd = new DateTime($ev['end_time'], $tzUtc);

            // Gap?
            if ($evStart > $cursor) {
                // Create Default Event
                $filled[] = [
                    'id' => 'default_' . $cursor->getTimestamp(),
                    'event_name' => 'Default - Unscheduled',
                    'start_time' => $cursor->format('Y-m-d H:i:s'), // UTC
                    'end_time' => $evStart->format('Y-m-d H:i:s'),   // UTC
                    'priority' => -1, // Lowest
                    'type' => 'default_gap',
                    'filename_original' => 'Auto DJ'
                ];
            }

            $filled[] = $ev;

            // Move cursor to max(cursor, evEnd)
            if ($evEnd > $cursor) {
                $cursor = $evEnd;
            }
        }

        // Final gap
        if ($cursor < $dayEndUtc) {
            $filled[] = [
                'id' => 'default_' . $cursor->getTimestamp(),
                'event_name' => 'Default - Unscheduled',
                'start_time' => $cursor->format('Y-m-d H:i:s'),
                'end_time' => $dayEndUtc->format('Y-m-d H:i:s'),
                'priority' => -1,
                'type' => 'default_gap',
                'filename_original' => 'Auto DJ'
            ];
        }

        usort($filled, [self::class, 'compareEventsChronologically']);

        return $filled;
    }
}
