<?php
require_once __DIR__ . '/ShowHelper.php';

/**
 * Helper for normalizing, condensing, and summarizing events linked to an asset.
 */
class AssetUsageHelper
{
    public const CARD_MAX_LINES = 3;
    public const TOOLTIP_MAX_EVENTS = 5;

    /**
     * Normalize recurring and single event rows into a unified, deterministically sorted list.
     *
     * @param array<int, array<string, mixed>> $recurRows
     * @param array<int, array<string, mixed>> $singleRows
     * @return array<int, array{type: string, id: int, event_name: string, label: string, schedule_summary: string, edit_url: string}>
     */
    public static function normalizeEvents(array $recurRows, array $singleRows): array
    {
        usort($recurRows, static function (array $a, array $b): int {
            $nameCmp = strcasecmp(trim((string) ($a['event_name'] ?? '')), trim((string) ($b['event_name'] ?? '')));
            if ($nameCmp !== 0) {
                return $nameCmp;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        usort($singleRows, static function (array $a, array $b): int {
            $timeCmp = strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? ''));
            if ($timeCmp !== 0) {
                return $timeCmp;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        $normalized = [];

        foreach ($recurRows as $row) {
            $normalized[] = self::normalizeRow($row, true);
        }

        foreach ($singleRows as $row) {
            $normalized[] = self::normalizeRow($row, false);
        }

        return $normalized;
    }

    /**
     * Condense a normalized event list to fit at most $maxLines rows on an asset card.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array{visible: array<int, array<string, mixed>>, hidden_count: int, total_count: int}
     */
    public static function condenseForCard(array $events, int $maxLines = self::CARD_MAX_LINES): array
    {
        $events = array_values($events);
        $totalCount = count($events);
        $maxLines = max(1, $maxLines);

        if ($totalCount <= $maxLines) {
            return [
                'visible' => $events,
                'hidden_count' => 0,
                'total_count' => $totalCount,
            ];
        }

        $showCount = max(1, $maxLines - 1);

        return [
            'visible' => array_slice($events, 0, $showCount),
            'hidden_count' => $totalCount - $showCount,
            'total_count' => $totalCount,
        ];
    }

    /**
     * Build a flat search string covering all linked events (including hidden ones).
     *
     * @param array<int, array<string, mixed>> $events
     */
    public static function buildSearchText(array $events): string
    {
        if (empty($events)) {
            return '';
        }

        $labels = array_map(static function (array $event): string {
            return (string) ($event['label'] ?? '');
        }, $events);

        return implode(', ', array_filter($labels, static fn(string $label): bool => $label !== ''));
    }

    /**
     * Build a bounded protection tooltip explaining why a protected asset cannot be deleted.
     *
     * @param array<int, array<string, mixed>> $events
     */
    public static function buildProtectionTooltip(?string $defaultForTags, array $events, int $maxEvents = self::TOOLTIP_MAX_EVENTS): string
    {
        $defaultForTags = trim((string) ($defaultForTags ?? ''));
        $events = array_values($events);
        $maxEvents = max(1, $maxEvents);

        if ($defaultForTags === '' && empty($events)) {
            return '';
        }

        $reasons = [];
        if ($defaultForTags !== '') {
            $reasons[] = 'Default Asset (' . $defaultForTags . ')';
        }

        if (!empty($events)) {
            $totalEvents = count($events);
            $shownLabels = array_map(
                static fn(array $event): string => (string) ($event['label'] ?? ''),
                array_slice($events, 0, $maxEvents)
            );
            $assignedText = 'Assigned to ' . implode(', ', $shownLabels);
            if ($totalEvents > $maxEvents) {
                $assignedText .= ' (+' . ($totalEvents - $maxEvents) . ' more)';
            }
            $reasons[] = $assignedText;
        }

        return 'Cannot delete: ' . implode('; ', $reasons);
    }

    /**
     * Normalize a single recurring or one-off database row.
     *
     * @param array<string, mixed> $row
     * @return array{type: string, id: int, event_name: string, label: string, schedule_summary: string, edit_url: string}
     */
    private static function normalizeRow(array $row, bool $isRecurring): array
    {
        $id = (int) ($row['id'] ?? 0);
        $eventName = trim((string) ($row['event_name'] ?? ''));
        $type = $isRecurring ? 'recurring' : 'single';
        $label = $eventName . ($isRecurring ? ' (Recurring)' : ' (Single)');

        $scheduleSummary = $isRecurring
            ? self::formatRecurringScheduleSummary($row)
            : self::formatSingleScheduleSummary($row);

        $editUrl = '';
        if ($id > 0 && $eventName !== '') {
            $entryPrefix = $isRecurring ? 'recur_' : 'event_';
            $editUrl = 'edit_event.php?show=' . rawurlencode($eventName) . '&edit_entry=' . $entryPrefix . $id;
        } elseif ($id > 0) {
            $editUrl = 'edit_event.php?id=' . ($isRecurring ? 'recur_' : '') . $id;
        }

        return [
            'type' => $type,
            'id' => $id,
            'event_name' => $eventName,
            'label' => $label,
            'schedule_summary' => $scheduleSummary,
            'edit_url' => $editUrl,
        ];
    }

    /**
     * Format a human-readable schedule summary for a recurring series.
     *
     * @param array<string, mixed> $row
     */
    private static function formatRecurringScheduleSummary(array $row): string
    {
        $parts = [];
        $recurSummary = trim(ShowHelper::formatRecurrenceSummary($row));
        if ($recurSummary !== '') {
            $parts[] = $recurSummary;
        }

        $tzLocal = new DateTimeZone(ShowHelper::LOCAL_TIMEZONE);
        $startTimeRaw = trim((string) ($row['start_time'] ?? ''));
        if ($startTimeRaw !== '') {
            try {
                $timeDt = new DateTime($startTimeRaw, $tzLocal);
                $parts[] = $timeDt->format('g:i A');
            } catch (Exception $e) {
                // Ignore malformed time string
            }
        }

        $endDateRaw = trim((string) ($row['end_date'] ?? ''));
        if ($endDateRaw !== '') {
            try {
                $endDt = new DateTime($endDateRaw, $tzLocal);
                $parts[] = 'until ' . $endDt->format('M j, Y');
            } catch (Exception $e) {
                // Ignore malformed date string
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Format a local-timezone schedule summary for a one-off event stored in UTC.
     *
     * @param array<string, mixed> $row
     */
    private static function formatSingleScheduleSummary(array $row): string
    {
        $startRaw = trim((string) ($row['start_time'] ?? ''));
        if ($startRaw === '') {
            return '';
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone(ShowHelper::LOCAL_TIMEZONE);

        try {
            $startLocal = (new DateTime($startRaw, $tzUtc))->setTimezone($tzLocal);
        } catch (Exception $e) {
            return '';
        }

        $endRaw = trim((string) ($row['end_time'] ?? ''));
        if ($endRaw !== '') {
            try {
                $endLocal = (new DateTime($endRaw, $tzUtc))->setTimezone($tzLocal);
                if ($startLocal->format('Y-m-d') === $endLocal->format('Y-m-d')) {
                    return $startLocal->format('M j, Y · g:i A') . ' – ' . $endLocal->format('g:i A');
                }
                return $startLocal->format('M j, Y g:i A') . ' – ' . $endLocal->format('M j, Y g:i A');
            } catch (Exception $e) {
                // Fall back to start_time only
            }
        }

        return $startLocal->format('M j, Y · g:i A');
    }
}
