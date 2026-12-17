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

                    $overlappingPlaced = [];
                    foreach ($placedSegments as $placed) {
                        $placedName = trim((string) ($placed['event_name'] ?? ''));
                        if (
                            $placed['priority'] > $evPrio &&
                            $placed['start'] < $gap['end'] &&
                            $placed['end'] > $gap['start'] &&
                            $placedName !== ''
                        ) {
                            $overlappingPlaced[] = $placed;
                        }
                    }

                    usort($overlappingPlaced, function ($a, $b) {
                        if ($a['start'] !== $b['start']) {
                            return $a['start'] <=> $b['start'];
                        }
                        if ($a['priority'] !== $b['priority']) {
                            return $b['priority'] <=> $a['priority'];
                        }
                        return strcasecmp((string) $a['event_name'], (string) $b['event_name']);
                    });

                    $preemptedBy = self::normalizePreemptedByList(array_map(
                        fn($pSeg) => $pSeg['event_name'],
                        $overlappingPlaced
                    ));

                    $record = [
                        'tag_id' => $resolvedTagId,
                        'tag_name' => $resolvedTagName,
                        'start_time' => gmdate('Y-m-d H:i:s', $gap['start']),
                        'end_time' => gmdate('Y-m-d H:i:s', $gap['end']),
                        'original_start_time' => $ev['start_time'],
                        'original_end_time' => $ev['end_time'],
                        'type' => $gapType,
                        'preempted_by' => $preemptedBy,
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
                        'priority' => $evPrio,
                        'event_name' => trim((string) ($ev['event_name'] ?? '')),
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
                        $p['preempted_by'] = self::normalizePreemptedByList($p['preempted_by'] ?? []);

                        if ($pTagId !== null) {
                            $tagIdSet[$pTagId] = true;
                        }
                        if ($pTagName !== null) {
                            $tagNameSet[$pTagName] = true;
                        }

                        $pKey = ($pTagId !== null ? $pTagId : ($pTagName ?? '')) . '|' . $p['start_time'] . '|' . $p['end_time'];
                        if (!isset($preemptionMap[$pKey])) {
                            $preemptionMap[$pKey] = $p;
                        } else {
                            $preemptionMap[$pKey]['preempted_by'] = self::normalizePreemptedByList(
                                array_merge($preemptionMap[$pKey]['preempted_by'] ?? [], $p['preempted_by'])
                            );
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
     * Normalizes a list (or single string) of preempting event names, deduplicating
     * case-insensitively while preserving order and first-seen casing.
     *
     * @param array|string|null $rawNames
     * @return string[]
     */
    private static function normalizePreemptedByList($rawNames): array
    {
        if ($rawNames === null || $rawNames === '') {
            return [];
        }
        $items = is_array($rawNames) ? $rawNames : [$rawNames];
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            $name = trim((string) $item);
            if ($name === '') {
                continue;
            }
            $key = strtolower($name);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $name;
            }
        }
        return $result;
    }

    /**
     * Formats a concise human-readable preemption summary for an event.
     * Example: "Preempted by NY Islanders (6:15p WRHU)"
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
            $byNames = self::normalizePreemptedByList($p['preempted_by'] ?? []);
            $byLabel = implode(' & ', $byNames);
            $groupKey = $type . '|' . $startStr . '|' . $endStr . '|' . strtolower($byLabel);
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'type' => $type,
                    'start_time' => $startStr,
                    'end_time' => $endStr,
                    'by_label' => $byLabel,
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
            $cmpEnd = strcmp($a['end_time'], $b['end_time']);
            if ($cmpEnd !== 0) {
                return $cmpEnd;
            }
            return strcasecmp((string) $a['by_label'], (string) $b['by_label']);
        });

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);
        $byShowBuckets = [];
        $allSlots = [];
        $hasNamed = false;
        $hasUnnamed = false;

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
            $slotDesc = !empty($groupTags)
                ? ($timeDesc . ' ' . implode(', ', $groupTags))
                : $timeDesc;

            $allSlots[] = $slotDesc;
            $byLabel = (string) $g['by_label'];
            if ($byLabel !== '') {
                $hasNamed = true;
            } else {
                $hasUnnamed = true;
            }

            $bucketKey = strtolower($byLabel);
            if (!isset($byShowBuckets[$bucketKey])) {
                $byShowBuckets[$bucketKey] = [
                    'by_label' => $byLabel,
                    'slots' => [],
                ];
            }
            $byShowBuckets[$bucketKey]['slots'][] = $slotDesc;
        }

        if (!$hasNamed) {
            return 'Preempted: ' . implode(', ', $allSlots);
        }

        if (!$hasUnnamed) {
            $parts = [];
            foreach ($byShowBuckets as $bucket) {
                $parts[] = $bucket['by_label'] . ' (' . implode(', ', $bucket['slots']) . ')';
            }
            return 'Preempted by ' . implode(', ', $parts);
        }

        $parts = [];
        foreach ($byShowBuckets as $bucket) {
            if ($bucket['by_label'] !== '') {
                $parts[] = 'by ' . $bucket['by_label'] . ' (' . implode(', ', $bucket['slots']) . ')';
            } else {
                $parts[] = implode(', ', $bucket['slots']);
            }
        }
        return 'Preempted: ' . implode(', ', $parts);
    }

    /**
     * Returns true when an event started before the given local date (00:00:00)
     * and continues into that date.
     */
    public static function isCarryoverEventForDate(
        array $ev,
        string $dateStr,
        string $timezone = 'America/New_York'
    ): bool {
        if (($ev['type'] ?? '') === 'default_gap') {
            return false;
        }
        $startStr = (string) ($ev['start_time'] ?? '');
        $endStr = (string) ($ev['end_time'] ?? '');
        if ($startStr === '' || $endStr === '') {
            return false;
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);

        $startLocal = (new DateTime($startStr, $tzUtc))->setTimezone($tzLocal);
        $endLocal = (new DateTime($endStr, $tzUtc))->setTimezone($tzLocal);
        $dayStartLocal = new DateTime($dateStr . ' 00:00:00', $tzLocal);

        return $startLocal < $dayStartLocal && $endLocal > $dayStartLocal;
    }

    /**
     * Formats an event name for a specific local date, appending " (cont'd.)"
     * when the event carries over from an earlier day.
     */
    public static function formatEventNameForDate(
        array $ev,
        string $dateStr,
        string $timezone = 'America/New_York'
    ): string {
        $name = (string) ($ev['event_name'] ?? '');
        if ($name === '') {
            return '';
        }

        if (
            self::isCarryoverEventForDate($ev, $dateStr, $timezone) &&
            !preg_match('/\(cont\'d\.?\)\s*$/i', $name)
        ) {
            return $name . " (cont'd.)";
        }

        return $name;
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

    /**
     * Format a human-readable recurrence summary (e.g., "Daily", "Weekly (Mon, Wed)").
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
     * Expand a recurring series row into UTC occurrence segments within [$rangeStartUtc, $rangeEndUtc).
     */
    public static function expandRecurringSeries(
        array $series,
        string $rangeStartUtc,
        string $rangeEndUtc,
        string $timezone = 'America/New_York'
    ): array {
        $seriesId = (int) ($series['id'] ?? 0);
        $startDate = (string) ($series['start_date'] ?? '');
        $startTime = (string) ($series['start_time'] ?? '');
        $duration = (int) ($series['duration'] ?? 0);
        if ($seriesId <= 0 || $startDate === '' || $startTime === '' || $duration <= 0) {
            return [];
        }

        $tzLocal = new DateTimeZone($timezone);
        $tzUtc = new DateTimeZone('UTC');

        $sDate = new DateTime($startDate, $tzLocal);
        $sDate->setTime(0, 0, 0);
        $eDate = !empty($series['end_date']) ? new DateTime((string) $series['end_date'], $tzLocal) : null;
        if ($eDate !== null) {
            $eDate->setTime(0, 0, 0);
        }

        $rStart = new DateTime($rangeStartUtc, $tzUtc);
        $rEnd = new DateTime($rangeEndUtc, $tzUtc);

        $iterStart = clone $sDate;
        $rStartLocal = (clone $rStart)->setTimezone($tzLocal)->modify('-1 day');
        $rStartLocal->setTime(0, 0, 0);
        if ($rStartLocal > $iterStart) {
            $iterStart = $rStartLocal;
        }

        $iterEnd = (clone $rEnd)->setTimezone($tzLocal);
        $iterEnd->setTime(0, 0, 0);
        if ($eDate !== null && $eDate < $iterEnd) {
            $iterEnd = $eDate;
        }

        if ($iterStart > $iterEnd) {
            return [];
        }

        $timeParts = explode(':', $startTime);
        $h = (int) ($timeParts[0] ?? 0);
        $m = (int) ($timeParts[1] ?? 0);
        $s = (int) ($timeParts[2] ?? 0);

        $recurType = (string) ($series['recurrence_type'] ?? '');
        $days = [];
        if ($recurType === 'weekly' && isset($series['recurrence_days']) && $series['recurrence_days'] !== '') {
            $days = array_map('trim', explode(',', (string) $series['recurrence_days']));
        }

        $summary = self::formatRecurrenceSummary($series);
        $instances = [];
        $current = clone $iterStart;

        while ($current <= $iterEnd) {
            $match = false;
            if ($recurType === 'daily') {
                $match = true;
            } elseif ($recurType === 'weekly') {
                if (in_array($current->format('w'), $days, true)) {
                    $match = true;
                }
            }

            if ($match) {
                $startDt = clone $current;
                $startDt->setTime($h, $m, $s);
                $endDt = (clone $startDt)->modify("+{$duration} seconds");

                $startUtc = (clone $startDt)->setTimezone($tzUtc);
                $endUtc = (clone $endDt)->setTimezone($tzUtc);

                if ($startUtc < $rEnd && $endUtc > $rStart) {
                    $inst = $series;
                    $inst['id'] = 'recur_' . $seriesId . '_' . $startUtc->getTimestamp();
                    $inst['entry_key'] = 'recur_' . $seriesId;
                    $inst['recurring_event_id'] = $seriesId;
                    $inst['start_time'] = $startUtc->format('Y-m-d H:i:s');
                    $inst['end_time'] = $endUtc->format('Y-m-d H:i:s');
                    $inst['is_generated'] = true;
                    $inst['is_series'] = true;
                    $inst['is_exception'] = 0;
                    $inst['recurrence_summary'] = $summary;
                    $instances[] = $inst;
                }
            }

            $current->modify('+1 day');
        }

        return $instances;
    }

    /**
     * Find pairs of distinct events/shows sharing at least one tag and the same priority
     * with strictly overlapping time intervals.
     *
     * @param array $events List of event segments/instances with start_time, end_time, priority, and tag_id/tag_ids.
     * @param array $tagNamesById Optional map of tag_id => tag_name.
     * @param string|null $nowUtc Optional UTC cutoff ('Y-m-d H:i:s'); overlaps ending at or before $nowUtc are excluded.
     * @return array Consolidated and sorted list of conflict records.
     */
    public static function findSameTagPriorityOverlaps(
        array $events,
        array $tagNamesById = [],
        ?string $nowUtc = null
    ): array {
        $nowTs = ($nowUtc !== null && $nowUtc !== '') ? strtotime($nowUtc . ' UTC') : null;
        if ($nowTs === false) {
            $nowTs = null;
        }

        $buckets = [];
        $seenBucketEntries = [];

        foreach ($events as $ev) {
            if (($ev['type'] ?? '') === 'default_gap') {
                continue;
            }
            $startStr = (string) ($ev['start_time'] ?? '');
            $endStr = (string) ($ev['end_time'] ?? '');
            if ($startStr === '' || $endStr === '') {
                continue;
            }

            $startTs = strtotime($startStr . ' UTC');
            $endTs = strtotime($endStr . ' UTC');
            if ($startTs === false || $endTs === false || $startTs >= $endTs) {
                continue;
            }
            if ($nowTs !== null && $endTs <= $nowTs) {
                continue;
            }

            $tagIds = self::extractTagIds($ev);
            if (empty($tagIds)) {
                continue;
            }

            $entryKey = self::resolveCanonicalEntryKey($ev);
            if ($entryKey === '') {
                continue;
            }

            $isSeries = !empty($ev['is_series']) || strpos($entryKey, 'recur_') === 0;
            $isException = !$isSeries && !empty($ev['is_exception']);
            $recurSummary = (string) ($ev['recurrence_summary'] ?? '');
            if ($recurSummary === '') {
                if ($isSeries) {
                    $recurSummary = !empty($ev['recurrence_type'])
                        ? self::formatRecurrenceSummary($ev)
                        : 'Recurring';
                } else {
                    $recurSummary = $isException ? 'Exception' : 'One-off';
                }
            }

            $priority = (int) ($ev['priority'] ?? 0);
            $eventName = (string) ($ev['event_name'] ?? '');

            foreach ($tagIds as $tagId) {
                $dedupKey = $tagId . '|' . $priority . '|' . $entryKey . '|' . $startTs . '|' . $endTs;
                if (isset($seenBucketEntries[$dedupKey])) {
                    continue;
                }
                $seenBucketEntries[$dedupKey] = true;

                $tagName = '';
                if (!empty($ev['tag_name']) && !empty($ev['tag_id']) && (int) $ev['tag_id'] === $tagId) {
                    $tagName = (string) $ev['tag_name'];
                } elseif (isset($tagNamesById[$tagId])) {
                    $tagName = (string) $tagNamesById[$tagId];
                }

                $buckets[$tagId][$priority][] = [
                    'entry_key' => $entryKey,
                    'event_name' => $eventName,
                    'start_time' => gmdate('Y-m-d H:i:s', $startTs),
                    'end_time' => gmdate('Y-m-d H:i:s', $endTs),
                    'start_ts' => $startTs,
                    'end_ts' => $endTs,
                    'is_series' => $isSeries,
                    'recurrence_summary' => $recurSummary,
                    'tag_id' => $tagId,
                    'tag_name' => $tagName,
                ];
            }
        }

        $conflicts = [];

        foreach ($buckets as $tagId => $byPriority) {
            foreach ($byPriority as $priority => $items) {
                if (count($items) < 2) {
                    continue;
                }

                usort($items, function ($a, $b) {
                    if ($a['start_ts'] !== $b['start_ts']) {
                        return $a['start_ts'] <=> $b['start_ts'];
                    }
                    if ($a['end_ts'] !== $b['end_ts']) {
                        return $a['end_ts'] <=> $b['end_ts'];
                    }
                    return strcmp($a['entry_key'], $b['entry_key']);
                });

                $active = [];
                foreach ($items as $curr) {
                    $nextActive = [];
                    foreach ($active as $prev) {
                        if ($prev['end_ts'] <= $curr['start_ts']) {
                            continue;
                        }
                        $nextActive[] = $prev;

                        if ($prev['entry_key'] === $curr['entry_key']) {
                            continue;
                        }

                        $ovStart = max($prev['start_ts'], $curr['start_ts']);
                        $ovEnd = min($prev['end_ts'], $curr['end_ts']);
                        if ($ovStart >= $ovEnd) {
                            continue;
                        }
                        if ($nowTs !== null && $ovEnd <= $nowTs) {
                            continue;
                        }

                        $isLive = ($nowTs !== null && $ovStart <= $nowTs && $ovEnd > $nowTs);
                        if (strcmp($prev['entry_key'], $curr['entry_key']) < 0) {
                            $first = $prev;
                            $second = $curr;
                        } else {
                            $first = $curr;
                            $second = $prev;
                        }
                        $pairKey = $first['entry_key'] . '|' . $second['entry_key'] . '|' . $priority;

                        // Order displayed events by earliest start_time, then case-insensitive name
                        if (
                            $prev['start_ts'] < $curr['start_ts'] ||
                            ($prev['start_ts'] === $curr['start_ts'] && strcasecmp($prev['event_name'], $curr['event_name']) <= 0)
                        ) {
                            $dispA = $prev;
                            $dispB = $curr;
                        } else {
                            $dispA = $curr;
                            $dispB = $prev;
                        }

                        if (!isset($conflicts[$pairKey])) {
                            $prioMeta = self::getPriorityMeta((int) $priority);
                            $conflicts[$pairKey] = [
                                'pair_key' => $pairKey,
                                'priority' => (int) $priority,
                                'prio_label' => $prioMeta['label'],
                                'prio_class' => $prioMeta['class'],
                                'tags_map' => [],
                                'windows_map' => [],
                                'overlap_start_ts' => $ovStart,
                                'overlap_end_ts' => $ovEnd,
                                'overlap_start' => gmdate('Y-m-d H:i:s', $ovStart),
                                'overlap_end' => gmdate('Y-m-d H:i:s', $ovEnd),
                                'is_live' => $isLive,
                                'is_recurring_pair' => ($dispA['is_series'] && $dispB['is_series']),
                                'event_a' => self::formatConflictEventSummary($dispA),
                                'event_b' => self::formatConflictEventSummary($dispB),
                            ];
                        }

                        $tagLabel = $curr['tag_name'] !== '' ? $curr['tag_name'] : ($prev['tag_name'] !== '' ? $prev['tag_name'] : ('Tag #' . $tagId));
                        $conflicts[$pairKey]['tags_map'][(int) $tagId] = $tagLabel;
                        $conflicts[$pairKey]['windows_map'][$ovStart . '-' . $ovEnd] = true;

                        $replaceRep = false;
                        if ($isLive && !$conflicts[$pairKey]['is_live']) {
                            $replaceRep = true;
                        } elseif ($isLive === $conflicts[$pairKey]['is_live'] && $ovStart < $conflicts[$pairKey]['overlap_start_ts']) {
                            $replaceRep = true;
                        }

                        if ($replaceRep) {
                            $conflicts[$pairKey]['overlap_start_ts'] = $ovStart;
                            $conflicts[$pairKey]['overlap_end_ts'] = $ovEnd;
                            $conflicts[$pairKey]['overlap_start'] = gmdate('Y-m-d H:i:s', $ovStart);
                            $conflicts[$pairKey]['overlap_end'] = gmdate('Y-m-d H:i:s', $ovEnd);
                            $conflicts[$pairKey]['is_live'] = $isLive;
                            $conflicts[$pairKey]['event_a'] = self::formatConflictEventSummary($dispA);
                            $conflicts[$pairKey]['event_b'] = self::formatConflictEventSummary($dispB);
                        }
                    }

                    $nextActive[] = $curr;
                    $active = $nextActive;
                }
            }
        }

        $result = [];
        foreach ($conflicts as $c) {
            $tagIds = array_keys($c['tags_map']);
            sort($tagIds, SORT_NUMERIC);
            $tagNames = array_values(array_unique($c['tags_map']));
            usort($tagNames, 'strcasecmp');

            $result[] = [
                'pair_key' => $c['pair_key'],
                'priority' => $c['priority'],
                'prio_label' => $c['prio_label'],
                'prio_class' => $c['prio_class'],
                'tag_ids' => $tagIds,
                'tag_names' => $tagNames,
                'tags_display' => implode(', ', $tagNames),
                'overlap_start' => $c['overlap_start'],
                'overlap_end' => $c['overlap_end'],
                'overlap_start_ts' => $c['overlap_start_ts'],
                'overlap_end_ts' => $c['overlap_end_ts'],
                'is_live' => $c['is_live'],
                'occurrence_count' => count($c['windows_map']),
                'is_recurring_pair' => $c['is_recurring_pair'],
                'event_a' => $c['event_a'],
                'event_b' => $c['event_b'],
            ];
        }

        usort($result, function ($a, $b) {
            if ($a['is_live'] !== $b['is_live']) {
                return $a['is_live'] ? -1 : 1;
            }
            if ($a['overlap_start_ts'] !== $b['overlap_start_ts']) {
                return $a['overlap_start_ts'] <=> $b['overlap_start_ts'];
            }
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }
            $tagCmp = strcasecmp($a['tags_display'], $b['tags_display']);
            if ($tagCmp !== 0) {
                return $tagCmp;
            }
            $aCmp = strcasecmp($a['event_a']['event_name'], $b['event_a']['event_name']);
            if ($aCmp !== 0) {
                return $aCmp;
            }
            return strcasecmp($a['event_b']['event_name'], $b['event_b']['event_name']);
        });

        return $result;
    }

    /**
     * Detect active/upcoming same-tag, same-priority overlapping schedule conflicts across
     * one-off events and recurring series, respecting recurring exceptions.
     *
     * @param array $oneOffRows One-off event rows (per-tag or with tag_ids).
     * @param array $recurringSeriesRows Recurring series rows (per-tag or with tag_ids).
     * @param array $exceptions Map of "{$recurring_event_id}_{$original_start_time}" => true.
     * @param array $tagNamesById Optional map of tag_id => tag_name.
     * @param string|null $nowUtc Optional UTC timestamp ('Y-m-d H:i:s'); defaults to current UTC time.
     * @param string $timezone Local timezone for recurring expansion.
     * @return array Consolidated and sorted list of conflict records.
     */
    public static function detectScheduleConflicts(
        array $oneOffRows,
        array $recurringSeriesRows,
        array $exceptions = [],
        array $tagNamesById = [],
        ?string $nowUtc = null,
        string $timezone = 'America/New_York'
    ): array {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);

        $nowStr = ($nowUtc !== null && $nowUtc !== '') ? $nowUtc : gmdate('Y-m-d H:i:s');
        $nowDtUtc = new DateTime($nowStr, $tzUtc);
        $nowFormatted = $nowDtUtc->format('Y-m-d H:i:s');
        $yesterdayLocal = (clone $nowDtUtc)->setTimezone($tzLocal)->modify('-1 day')->format('Y-m-d');

        $candidateEvents = [];
        $seenCandidates = [];
        $addCandidate = static function (array $ev) use (&$candidateEvents, &$seenCandidates): void {
            $tagId = (int) ($ev['tag_id'] ?? 0);
            $entryKey = self::resolveCanonicalEntryKey($ev);
            $key = $entryKey . '|' . ($ev['start_time'] ?? '') . '|' . ($ev['end_time'] ?? '') . '|' . $tagId;
            if ($entryKey === '' || $tagId <= 0 || isset($seenCandidates[$key])) {
                return;
            }
            $seenCandidates[$key] = true;
            $candidateEvents[] = $ev;
        };

        $oneOffsByBucket = [];
        foreach ($oneOffRows as $row) {
            if (($row['end_time'] ?? '') <= $nowFormatted) {
                continue;
            }
            $tagIds = self::extractTagIds($row);
            if (empty($tagIds)) {
                continue;
            }
            $prio = (int) ($row['priority'] ?? 0);
            $evId = $row['id'] ?? null;
            if ($evId === null || $evId === '') {
                continue;
            }

            foreach ($tagIds as $tid) {
                $norm = $row;
                $norm['tag_id'] = $tid;
                if (empty($norm['tag_name']) && isset($tagNamesById[$tid])) {
                    $norm['tag_name'] = $tagNamesById[$tid];
                } elseif (count($tagIds) > 1 && isset($tagNamesById[$tid])) {
                    $norm['tag_name'] = $tagNamesById[$tid];
                }
                unset($norm['tag_ids']);
                $norm['entry_key'] = 'event_' . (string) $evId;
                $norm['is_series'] = false;

                $addCandidate($norm);
                $oneOffsByBucket[$tid][$prio][] = $norm;
            }
        }

        // Aggregate recurring series rows by series id
        $seriesById = [];
        foreach ($recurringSeriesRows as $sRow) {
            $sid = (int) ($sRow['id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $sStart = (string) ($sRow['start_date'] ?? '');
            $sEnd = !empty($sRow['end_date']) ? (string) $sRow['end_date'] : '';
            if ($sEnd !== '' && ($sEnd < $yesterdayLocal || ($sStart !== '' && $sEnd < $sStart))) {
                continue;
            }

            $tids = self::extractTagIds($sRow);
            if (empty($tids)) {
                continue;
            }

            if (!isset($seriesById[$sid])) {
                $seriesById[$sid] = $sRow;
                $seriesById[$sid]['_tag_map'] = [];
                $seriesById[$sid]['recurrence_summary'] = self::formatRecurrenceSummary($sRow);
            }
            foreach ($tids as $tid) {
                $tName = '';
                if (!empty($sRow['tag_name']) && !empty($sRow['tag_id']) && (int) $sRow['tag_id'] === $tid) {
                    $tName = (string) $sRow['tag_name'];
                } elseif (isset($tagNamesById[$tid])) {
                    $tName = (string) $tagNamesById[$tid];
                }
                $seriesById[$sid]['_tag_map'][$tid] = $tName;
            }
        }

        $seriesByBucket = [];
        foreach ($seriesById as $sid => $series) {
            $prio = (int) ($series['priority'] ?? 0);
            foreach ($series['_tag_map'] as $tid => $tName) {
                $seriesByBucket[$tid][$prio][$sid] = $series;
            }
        }

        // 1. Recurring vs One-off: expand only over overlapping one-off intervals
        foreach ($seriesByBucket as $tid => $prioMap) {
            foreach ($prioMap as $prio => $seriesMap) {
                $bucketOneOffs = $oneOffsByBucket[$tid][$prio] ?? [];
                if (empty($bucketOneOffs)) {
                    continue;
                }
                foreach ($seriesMap as $series) {
                    $sStartDate = (string) ($series['start_date'] ?? '');
                    $sEndDate = !empty($series['end_date']) ? (string) $series['end_date'] : '';
                    foreach ($bucketOneOffs as $ev) {
                        $evStartLocalDt = (new DateTime($ev['start_time'], $tzUtc))->setTimezone($tzLocal);
                        $evEndLocalDt = (new DateTime($ev['end_time'], $tzUtc))->setTimezone($tzLocal);
                        $evStartLocalMinus1 = (clone $evStartLocalDt)->modify('-1 day')->format('Y-m-d');
                        $evEndLocalDate = $evEndLocalDt->format('Y-m-d');

                        if ($sStartDate !== '' && $sStartDate > $evEndLocalDate) {
                            continue;
                        }
                        if ($sEndDate !== '' && $sEndDate < $evStartLocalMinus1) {
                            continue;
                        }

                        $insts = self::expandRecurringSeries($series, $ev['start_time'], $ev['end_time'], $timezone);
                        foreach ($insts as $inst) {
                            $excKey = $inst['recurring_event_id'] . '_' . $inst['start_time'];
                            if (isset($exceptions[$excKey])) {
                                continue;
                            }
                            $inst['tag_id'] = $tid;
                            $inst['tag_name'] = $series['_tag_map'][$tid] ?? ($tagNamesById[$tid] ?? '');
                            unset($inst['tag_ids'], $inst['_tag_map']);
                            $addCandidate($inst);
                        }
                    }
                }
            }
        }

        // 2. Recurring vs Recurring: expand over bounded horizon (14 days, extending to 56 days if masked by exceptions)
        foreach ($seriesByBucket as $tid => $prioMap) {
            foreach ($prioMap as $prio => $seriesMap) {
                if (count($seriesMap) < 2) {
                    continue;
                }
                $seriesList = array_values($seriesMap);
                $count = count($seriesList);
                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        $sA = $seriesList[$i];
                        $sB = $seriesList[$j];

                        $aStart = (string) $sA['start_date'];
                        $bStart = (string) $sB['start_date'];
                        $aEnd = !empty($sA['end_date']) ? (string) $sA['end_date'] : null;
                        $bEnd = !empty($sB['end_date']) ? (string) $sB['end_date'] : null;

                        $pairStart = max($aStart, $bStart);
                        $pairEnd = null;
                        if ($aEnd !== null && $bEnd !== null) {
                            $pairEnd = min($aEnd, $bEnd);
                        } elseif ($aEnd !== null) {
                            $pairEnd = $aEnd;
                        } elseif ($bEnd !== null) {
                            $pairEnd = $bEnd;
                        }

                        $pairStartMinus1 = (new DateTime($pairStart, $tzLocal))->modify('-1 day')->format('Y-m-d');
                        if ($pairEnd !== null && $pairEnd < $pairStartMinus1) {
                            continue;
                        }

                        $scanStartDate = max($yesterdayLocal, $pairStartMinus1);
                        $scanStartDt = new DateTime($scanStartDate . ' 00:00:00', $tzLocal);
                        $rangeStartUtc = (clone $scanStartDt)->setTimezone($tzUtc)->format('Y-m-d H:i:s');

                        $capEndDate = $pairEnd !== null
                            ? (new DateTime($pairEnd, $tzLocal))->modify('+2 days')->format('Y-m-d')
                            : null;

                        $scanWindow = static function (int $days) use ($scanStartDt, $capEndDate, $tzLocal, $tzUtc, $rangeStartUtc, $sA, $sB, $exceptions, $timezone): array {
                            $endLocalDt = (clone $scanStartDt)->modify('+' . $days . ' days');
                            if ($capEndDate !== null) {
                                $capDt = new DateTime($capEndDate . ' 00:00:00', $tzLocal);
                                if ($capDt < $endLocalDt) {
                                    $endLocalDt = $capDt;
                                }
                            }
                            $rangeEndUtc = $endLocalDt->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                            if ($rangeEndUtc <= $rangeStartUtc) {
                                return ['a' => [], 'b' => [], 'had_exception' => false, 'has_overlap' => false];
                            }

                            $hadException = false;
                            $filterExceptions = static function (array $insts) use ($exceptions, &$hadException): array {
                                $kept = [];
                                foreach ($insts as $inst) {
                                    $excKey = $inst['recurring_event_id'] . '_' . $inst['start_time'];
                                    if (isset($exceptions[$excKey])) {
                                        $hadException = true;
                                        continue;
                                    }
                                    $kept[] = $inst;
                                }
                                return $kept;
                            };

                            $instsA = $filterExceptions(self::expandRecurringSeries($sA, $rangeStartUtc, $rangeEndUtc, $timezone));
                            $instsB = $filterExceptions(self::expandRecurringSeries($sB, $rangeStartUtc, $rangeEndUtc, $timezone));

                            $hasOverlap = false;
                            if (!empty($instsA) && !empty($instsB)) {
                                foreach ($instsA as $ia) {
                                    foreach ($instsB as $ib) {
                                        if ($ia['start_time'] < $ib['end_time'] && $ib['start_time'] < $ia['end_time']) {
                                            $hasOverlap = true;
                                            break 2;
                                        }
                                    }
                                }
                            }

                            return ['a' => $instsA, 'b' => $instsB, 'had_exception' => $hadException, 'has_overlap' => $hasOverlap];
                        };

                        $scanResult = $scanWindow(15);
                        if (!$scanResult['has_overlap'] && $scanResult['had_exception']) {
                            $scanResult = $scanWindow(57);
                        }

                        if ($scanResult['has_overlap']) {
                            foreach ([$scanResult['a'], $scanResult['b']] as $instGroup) {
                                foreach ($instGroup as $inst) {
                                    $inst['tag_id'] = $tid;
                                    $inst['tag_name'] = $seriesById[(int) $inst['recurring_event_id']]['_tag_map'][$tid] ?? ($tagNamesById[$tid] ?? '');
                                    unset($inst['tag_ids'], $inst['_tag_map']);
                                    $addCandidate($inst);
                                }
                            }
                        }
                    }
                }
            }
        }

        return self::findSameTagPriorityOverlaps($candidateEvents, $tagNamesById, $nowFormatted);
    }

    /**
     * Format a UTC conflict time window in local time (e.g., "Mon, Dec 14, 2:00 PM – 3:00 PM").
     */
    public static function formatConflictTimeWindow(
        string $startUtc,
        string $endUtc,
        string $timezone = 'America/New_York',
        ?string $nowUtc = null
    ): string {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);

        $startLocal = (new DateTime($startUtc, $tzUtc))->setTimezone($tzLocal);
        $endLocal = (new DateTime($endUtc, $tzUtc))->setTimezone($tzLocal);
        $refYear = ($nowUtc !== null && $nowUtc !== '')
            ? (new DateTime($nowUtc, $tzUtc))->setTimezone($tzLocal)->format('Y')
            : (new DateTime('now', $tzLocal))->format('Y');

        $startFmt = ($startLocal->format('Y') !== $refYear) ? 'D, M j, Y, g:i A' : 'D, M j, g:i A';
        if ($startLocal->format('Y-m-d') === $endLocal->format('Y-m-d')) {
            return $startLocal->format($startFmt) . ' – ' . $endLocal->format('g:i A');
        }

        $endFmt = ($endLocal->format('Y') !== $refYear) ? 'D, M j, Y, g:i A' : 'D, M j, g:i A';
        return $startLocal->format($startFmt) . ' – ' . $endLocal->format($endFmt);
    }

    private static function extractTagIds(array $ev): array
    {
        $ids = [];
        if (!empty($ev['tag_id'])) {
            $tid = (int) $ev['tag_id'];
            if ($tid > 0) {
                $ids[$tid] = $tid;
            }
        }
        if (!empty($ev['tag_ids'])) {
            $rawList = is_array($ev['tag_ids']) ? $ev['tag_ids'] : explode(',', (string) $ev['tag_ids']);
            foreach ($rawList as $raw) {
                $raw = trim((string) $raw);
                if ($raw !== '' && is_numeric($raw)) {
                    $tid = (int) $raw;
                    if ($tid > 0) {
                        $ids[$tid] = $tid;
                    }
                }
            }
        }
        return array_values($ids);
    }

    private static function resolveCanonicalEntryKey(array $ev): string
    {
        if (!empty($ev['entry_key'])) {
            return (string) $ev['entry_key'];
        }
        if (!empty($ev['is_generated']) && !empty($ev['recurring_event_id'])) {
            return 'recur_' . (int) $ev['recurring_event_id'];
        }
        if (isset($ev['id'])) {
            $idStr = (string) $ev['id'];
            if (strpos($idStr, 'recur_') === 0) {
                $parts = explode('_', $idStr);
                return 'recur_' . (int) ($parts[1] ?? 0);
            }
            if ($idStr !== '') {
                return 'event_' . $idStr;
            }
        }
        return '';
    }

    private static function formatConflictEventSummary(array $item): array
    {
        return [
            'entry_key' => $item['entry_key'],
            'event_name' => $item['event_name'],
            'start_time' => $item['start_time'],
            'end_time' => $item['end_time'],
            'is_series' => $item['is_series'],
            'recurrence_summary' => $item['recurrence_summary'],
        ];
    }

    /**
     * Resolve the next upcoming scheduled event segment for each requested tag,
     * accounting for priority preemption, recurring series, and exceptions.
     *
     * @param int[] $tagIds
     * @param array $oneOffRows
     * @param array $recurringSeriesRows
     * @param array $exceptions Map of "{$recurring_event_id}_{$original_start_time}" => true.
     * @param array $tagNamesById Map of tag_id => tag_name.
     * @param string|null $nowUtc Optional UTC timestamp ('Y-m-d H:i:s'); defaults to current UTC time.
     * @param string $timezone Local timezone for recurring expansion and display formatting.
     * @return array<int, ?array> Map of tag_id => next event metadata or null.
     */
    public static function findNextEventsByTag(
        array $tagIds,
        array $oneOffRows,
        array $recurringSeriesRows,
        array $exceptions = [],
        array $tagNamesById = [],
        ?string $nowUtc = null,
        string $timezone = 'America/New_York'
    ): array {
        $results = [];
        $cleanTagIds = [];
        foreach ($tagIds as $rawTid) {
            $tid = (int) $rawTid;
            if ($tid > 0 && !isset($results[$tid])) {
                $results[$tid] = null;
                $cleanTagIds[] = $tid;
            }
        }
        if (empty($cleanTagIds)) {
            return [];
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);
        $nowStr = ($nowUtc !== null && $nowUtc !== '') ? $nowUtc : gmdate('Y-m-d H:i:s');
        $nowDtUtc = new DateTimeImmutable($nowStr, $tzUtc);
        $nowFormatted = $nowDtUtc->format('Y-m-d H:i:s');
        $nowTs = $nowDtUtc->getTimestamp();
        $nowLocal = $nowDtUtc->setTimezone($tzLocal);
        $yesterdayLocal = $nowLocal->modify('-1 day')->format('Y-m-d');
        $farHorizonLocalDate = $nowLocal->modify('+365 days')->format('Y-m-d');

        $allowedSet = array_flip($cleanTagIds);

        // Bucket active/upcoming one-offs per tag (keeping live rows for preemption context).
        $oneOffsByTag = [];
        $seenOneOffs = [];
        foreach ($oneOffRows as $row) {
            if (($row['type'] ?? '') === 'default_gap') {
                continue;
            }
            $startStr = (string) ($row['start_time'] ?? '');
            $endStr = (string) ($row['end_time'] ?? '');
            if ($startStr === '' || $endStr === '') {
                continue;
            }
            $startTs = strtotime($startStr . ' UTC');
            $endTs = strtotime($endStr . ' UTC');
            if ($startTs === false || $endTs === false || $startTs >= $endTs || $endStr <= $nowFormatted) {
                continue;
            }

            $entryKey = self::resolveCanonicalEntryKey($row);
            if ($entryKey === '') {
                continue;
            }

            foreach (self::extractTagIds($row) as $tid) {
                if (!isset($allowedSet[$tid])) {
                    continue;
                }
                $dedupKey = $tid . '|' . $entryKey . '|' . $startStr . '|' . $endStr;
                if (isset($seenOneOffs[$dedupKey])) {
                    continue;
                }
                $seenOneOffs[$dedupKey] = true;

                $norm = $row;
                $norm['tag_id'] = $tid;
                if (isset($tagNamesById[$tid])) {
                    $norm['tag_name'] = $tagNamesById[$tid];
                }
                unset($norm['tag_ids']);
                $oneOffsByTag[$tid][] = $norm;
            }
        }

        // Bucket non-ended recurring series per tag.
        $seriesByTag = [];
        $seenSeries = [];
        foreach ($recurringSeriesRows as $sRow) {
            $sid = (int) ($sRow['id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $sStart = (string) ($sRow['start_date'] ?? '');
            $sEnd = !empty($sRow['end_date']) ? (string) $sRow['end_date'] : '';
            if ($sEnd !== '' && ($sEnd < $yesterdayLocal || ($sStart !== '' && $sEnd < $sStart))) {
                continue;
            }

            foreach (self::extractTagIds($sRow) as $tid) {
                if (!isset($allowedSet[$tid]) || isset($seenSeries[$tid . '|' . $sid])) {
                    continue;
                }
                $seenSeries[$tid . '|' . $sid] = true;

                $normSeries = $sRow;
                $normSeries['tag_id'] = $tid;
                if (isset($tagNamesById[$tid])) {
                    $normSeries['tag_name'] = $tagNamesById[$tid];
                }
                unset($normSeries['tag_ids']);
                $seriesByTag[$tid][] = $normSeries;
            }
        }

        $resolveWindow = static function (
            int $tid,
            string $winStartUtc,
            string $winEndUtc,
            string $seriesExpandStartUtc,
            array $tagOneOffs,
            array $tagSeries
        ) use ($nowTs, $exceptions, $tagNamesById, $timezone): ?array {
            $candidates = [];
            foreach ($tagOneOffs as $ev) {
                if ($ev['start_time'] < $winEndUtc && $ev['end_time'] > $winStartUtc) {
                    $candidates[] = $ev;
                }
            }

            foreach ($tagSeries as $series) {
                $insts = self::expandRecurringSeries($series, $seriesExpandStartUtc, $winEndUtc, $timezone);
                foreach ($insts as $inst) {
                    $excKey = $inst['recurring_event_id'] . '_' . $inst['start_time'];
                    if (isset($exceptions[$excKey])) {
                        continue;
                    }
                    $inst['tag_id'] = $tid;
                    if (isset($tagNamesById[$tid])) {
                        $inst['tag_name'] = $tagNamesById[$tid];
                    }
                    unset($inst['tag_ids']);
                    $candidates[] = $inst;
                }
            }

            if (empty($candidates)) {
                return null;
            }

            $resolved = self::resolveSchedule($candidates, $tagNamesById);
            $winEndTs = strtotime($winEndUtc . ' UTC');

            $sortByLivePrecedence = static function (array $a, array $b): int {
                $pA = (int) ($a['priority'] ?? 0);
                $pB = (int) ($b['priority'] ?? 0);
                if ($pA !== $pB) {
                    return $pB <=> $pA;
                }
                return strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? ''));
            };

            // Step A: Check if a scheduled segment is currently active at $nowTs.
            $activeSegments = [];
            foreach ($resolved as $seg) {
                if (($seg['type'] ?? '') === 'default_gap') {
                    continue;
                }
                $segStartTs = strtotime((string) ($seg['start_time'] ?? '') . ' UTC');
                $segEndTs = strtotime((string) ($seg['end_time'] ?? '') . ' UTC');
                if ($segStartTs !== false && $segEndTs !== false && $segStartTs <= $nowTs && $segEndTs > $nowTs) {
                    $activeSegments[] = $seg;
                }
            }

            if (!empty($activeSegments)) {
                usort($activeSegments, $sortByLivePrecedence);
                $activeSeg = $activeSegments[0];
                $activeEndTs = strtotime((string) $activeSeg['end_time'] . ' UTC');

                // Wait for a larger window if the live segment ends at or beyond this window boundary.
                if ($activeEndTs === false || $activeEndTs >= $winEndTs) {
                    return null;
                }

                // Check whether another scheduled segment takes over immediately at $activeEndTs.
                $atEndSegments = [];
                foreach ($resolved as $seg) {
                    if (($seg['type'] ?? '') === 'default_gap') {
                        continue;
                    }
                    $segStartTs = strtotime((string) ($seg['start_time'] ?? '') . ' UTC');
                    $segEndTs = strtotime((string) ($seg['end_time'] ?? '') . ' UTC');
                    if ($segStartTs !== false && $segEndTs !== false && $segStartTs <= $activeEndTs && $segEndTs > $activeEndTs) {
                        $atEndSegments[] = $seg;
                    }
                }

                if (!empty($atEndSegments)) {
                    usort($atEndSegments, $sortByLivePrecedence);
                    return [
                        'change_type' => 'event_start',
                        'change_time' => gmdate('Y-m-d H:i:s', $activeEndTs),
                        'segment' => $atEndSegments[0],
                    ];
                }

                return [
                    'change_type' => 'event_end',
                    'change_time' => (string) $activeSeg['end_time'],
                    'segment' => $activeSeg,
                ];
            }

            // Step B: Tag is currently on Default — find the next scheduled event start.
            foreach ($resolved as $seg) {
                if (($seg['type'] ?? '') === 'default_gap') {
                    continue;
                }
                $segStartTs = strtotime((string) ($seg['start_time'] ?? '') . ' UTC');
                if ($segStartTs !== false && $segStartTs > $nowTs && $segStartTs < $winEndTs) {
                    return [
                        'change_type' => 'event_start',
                        'change_time' => (string) $seg['start_time'],
                        'segment' => $seg,
                    ];
                }
            }

            return null;
        };

        $windowDays = [14, 60, 366];

        foreach ($cleanTagIds as $tid) {
            $tagOneOffs = $oneOffsByTag[$tid] ?? [];
            $tagSeries = $seriesByTag[$tid] ?? [];
            if (empty($tagOneOffs) && empty($tagSeries)) {
                continue;
            }

            $match = null;
            foreach ($windowDays as $days) {
                $winEndUtc = $nowDtUtc->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
                $match = $resolveWindow($tid, $nowFormatted, $winEndUtc, $nowFormatted, $tagOneOffs, $tagSeries);
                if ($match !== null) {
                    break;
                }
            }

            // Fallback for events scheduled or ending more than 1 year in the future.
            if ($match === null) {
                $farStartUtc = null;
                foreach ($tagOneOffs as $ev) {
                    $candTime = ($ev['start_time'] > $nowFormatted)
                        ? $ev['start_time']
                        : (($ev['end_time'] > $nowFormatted) ? $ev['end_time'] : null);
                    if ($candTime !== null && ($farStartUtc === null || $candTime < $farStartUtc)) {
                        $farStartUtc = $candTime;
                    }
                }
                foreach ($tagSeries as $series) {
                    $sDate = (string) ($series['start_date'] ?? '');
                    if ($sDate !== '' && $sDate > $farHorizonLocalDate) {
                        $seriesStartUtc = (new DateTimeImmutable($sDate . ' 00:00:00', $tzLocal))
                            ->setTimezone($tzUtc)
                            ->format('Y-m-d H:i:s');
                        if ($seriesStartUtc > $nowFormatted && ($farStartUtc === null || $seriesStartUtc < $farStartUtc)) {
                            $farStartUtc = $seriesStartUtc;
                        }
                    }
                }

                if ($farStartUtc !== null) {
                    $farStartDt = new DateTimeImmutable($farStartUtc, $tzUtc);
                    $farWinStartCandidate = $farStartDt->modify('-1 second')->format('Y-m-d H:i:s');
                    $farWinStart = ($farWinStartCandidate > $nowFormatted) ? $farWinStartCandidate : $nowFormatted;
                    $farEndUtc = $farStartDt->modify('+14 days')->format('Y-m-d H:i:s');
                    $seriesExpandStartUtc = $farStartDt->modify('-1 day')->format('Y-m-d H:i:s');
                    $match = $resolveWindow($tid, $farWinStart, $farEndUtc, $seriesExpandStartUtc, $tagOneOffs, $tagSeries);
                }
            }

            if ($match === null) {
                continue;
            }

            $isEventEnd = ($match['change_type'] === 'event_end');
            $matchedSegment = $match['segment'];
            $changeTimeUtc = (string) $match['change_time'];
            $changeUtcDt = new DateTimeImmutable($changeTimeUtc, $tzUtc);
            $changeTs = $changeUtcDt->getTimestamp();
            $remainingSeconds = max(0, $changeTs - $nowTs);
            $changeLocalLabel = self::formatNextEventTimeLabel($changeTimeUtc, $timezone, $nowFormatted);
            $zeroLabel = $isEventEnd ? 'Ending now' : 'Starting now';
            $changeIsoUtc = $changeUtcDt->format('Y-m-d\TH:i:s\Z');

            $results[$tid] = [
                'tag_id' => $tid,
                'tag_name' => $tagNamesById[$tid] ?? (string) ($matchedSegment['tag_name'] ?? ''),
                'change_type' => $match['change_type'],
                'event_name' => (string) ($matchedSegment['event_name'] ?? ''),
                'header_label' => $isEventEnd ? 'Event Ends' : 'Next Event',
                'display_label' => $isEventEnd ? 'Returns to Default' : (string) ($matchedSegment['event_name'] ?? ''),
                'target_time' => $changeTimeUtc,
                'target_ts' => $changeTs,
                'target_iso_utc' => $changeIsoUtc,
                'start_time' => (string) $matchedSegment['start_time'],
                'end_time' => (string) $matchedSegment['end_time'],
                'start_ts' => $changeTs,
                'start_iso_utc' => $changeIsoUtc,
                'priority' => (int) ($matchedSegment['priority'] ?? 0),
                'is_generated' => !empty($matchedSegment['is_generated']),
                'is_modified' => !empty($matchedSegment['is_modified']),
                'remaining_seconds' => $remainingSeconds,
                'target_local_label' => $changeLocalLabel,
                'start_local_label' => $changeLocalLabel,
                'initial_countdown_text' => self::formatCountdownDuration($remainingSeconds, $zeroLabel),
                'initial_iso_duration' => self::formatIsoDuration($remainingSeconds),
            ];
        }

        return $results;
    }

    /**
     * Format a UTC event start timestamp as a concise local Eastern label.
     */
    public static function formatNextEventTimeLabel(
        string $startUtc,
        string $timezone = 'America/New_York',
        ?string $nowUtc = null
    ): string {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone($timezone);

        $startLocal = (new DateTimeImmutable($startUtc, $tzUtc))->setTimezone($tzLocal);
        $nowLocal = ($nowUtc !== null && $nowUtc !== '')
            ? (new DateTimeImmutable($nowUtc, $tzUtc))->setTimezone($tzLocal)
            : new DateTimeImmutable('now', $tzLocal);

        $todayStr = $nowLocal->format('Y-m-d');
        $tomorrowStr = $nowLocal->modify('+1 day')->format('Y-m-d');
        $startDateStr = $startLocal->format('Y-m-d');

        if ($startDateStr === $todayStr) {
            return 'Today, ' . $startLocal->format('g:i A');
        }
        if ($startDateStr === $tomorrowStr) {
            return 'Tomorrow, ' . $startLocal->format('g:i A');
        }
        if ($startLocal->format('Y') === $nowLocal->format('Y')) {
            return $startLocal->format('D, M j, g:i A');
        }
        return $startLocal->format('D, M j, Y, g:i A');
    }

    /**
     * Format remaining seconds as a compact digital countdown string (e.g. "01:23:45" or "2d, 03:04:05").
     */
    public static function formatCountdownDuration(int $seconds, string $zeroLabel = 'Starting now'): string
    {
        if ($seconds <= 0) {
            return $zeroLabel;
        }
        $days = intdiv($seconds, 86400);
        $rem = $seconds % 86400;
        $hours = intdiv($rem, 3600);
        $rem %= 3600;
        $minutes = intdiv($rem, 60);
        $secs = $rem % 60;

        if ($days > 0) {
            return sprintf('%dd, %02d:%02d:%02d', $days, $hours, $minutes, $secs);
        }
        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    /**
     * Format remaining seconds as a valid ISO 8601 duration string (e.g. "P2DT3H4M5S", "P2D", "PT45S").
     */
    public static function formatIsoDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'PT0S';
        }
        $days = intdiv($seconds, 86400);
        $rem = $seconds % 86400;
        $hours = intdiv($rem, 3600);
        $rem %= 3600;
        $minutes = intdiv($rem, 60);
        $secs = $rem % 60;

        $iso = 'P';
        if ($days > 0) {
            $iso .= $days . 'D';
        }
        if ($hours > 0 || $minutes > 0 || $secs > 0) {
            $iso .= 'T';
            if ($hours > 0) {
                $iso .= $hours . 'H';
            }
            if ($minutes > 0) {
                $iso .= $minutes . 'M';
            }
            if ($secs > 0) {
                $iso .= $secs . 'S';
            }
        }
        return $iso;
    }
}
