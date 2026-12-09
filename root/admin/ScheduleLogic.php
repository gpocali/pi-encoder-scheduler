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
     * Resolves schedule conflicts by priority.
     * 
     * @param array $events List of events. Each event must have:
     *                      'id', 'tag_id', 'start_time', 'end_time', 'priority'
     *                      (start_time and end_time as 'Y-m-d H:i:s' strings)
     * @return array The resolved list of event segments.
     */
    public static function resolveSchedule(array $events)
    {
        // Group by tag_id because priorities only compete within the same tag (channel)
        $eventsByTag = [];
        foreach ($events as $ev) {
            if (!empty($ev['tag_id'])) {
                $eventsByTag[$ev['tag_id']][] = $ev;
            } elseif (!empty($ev['tag_ids'])) {
                $tagIdList = is_array($ev['tag_ids']) ? $ev['tag_ids'] : explode(',', (string) $ev['tag_ids']);
                foreach ($tagIdList as $tId) {
                    $tId = trim($tId);
                    if ($tId !== '') {
                        $evCopy = $ev;
                        $evCopy['tag_id'] = (int) $tId;
                        $eventsByTag[(int) $tId][] = $evCopy;
                    }
                }
            } else {
                $eventsByTag['no_tag'][] = $ev;
            }
        }

        $finalSegments = [];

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

                // Add remaining candidates to final output and to placedSegments
                foreach ($candidates as $cand) {
                    // Create a copy of the event with modified times
                    $newEv = $ev;
                    // Format back to UTC string
                    $newEv['start_time'] = gmdate('Y-m-d H:i:s', $cand['start']);
                    $newEv['end_time'] = gmdate('Y-m-d H:i:s', $cand['end']);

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

        // Sort final result by start time
        usort($finalSegments, function ($a, $b) {
            return strcmp($a['start_time'], $b['start_time']);
        });

        return $finalSegments;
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
     * Deduplicates segments that are identical across multiple tags.
     * Used for display when viewing "All Tags".
     */
    public static function deduplicateSegments(array $segments)
    {
        $unique = [];
        foreach ($segments as $ev) {
            // Create a unique key based on ID and Time
            // For recurring instances, 'id' is already unique per instance (recur_ID_TIME)
            // For one-offs, 'id' is the DB ID.
            $key = $ev['id'] . '_' . $ev['start_time'] . '_' . $ev['end_time'];

            if (!isset($unique[$key])) {
                $unique[$key] = $ev;
            }
        }
        return array_values($unique);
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
        $dayStart = new DateTime("$dateStr 00:00:00", $tz);
        $dayEnd = new DateTime("$dateStr 23:59:59", $tz);
        // Actually, better to use 00:00:00 next day for calculation, then format.
        $dayEndCalc = clone $dayStart;
        $dayEndCalc->modify('+1 day');

        // Sort by start time
        usort($events, function ($a, $b) {
            return strcmp($a['start_time'], $b['start_time']);
        });

        $filled = [];
        $cursor = clone $dayStart;
        $cursor->setTimezone(new DateTimeZone('UTC')); // Work in UTC for comparison with events

        foreach ($events as $ev) {
            // Let's assume input is UTC strings.
            $evStart = new DateTime($ev['start_time'], new DateTimeZone('UTC'));
            $evEnd = new DateTime($ev['end_time'], new DateTimeZone('UTC'));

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
        // We need to compare cursor (UTC) with dayEnd (Local converted to UTC)
        $dayEndUtc = clone $dayEndCalc;
        $dayEndUtc->setTimezone(new DateTimeZone('UTC'));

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

        return $filled;
    }
}
