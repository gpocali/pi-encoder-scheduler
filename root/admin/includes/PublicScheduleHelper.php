<?php
require_once __DIR__ . '/../ScheduleLogic.php';

class PublicScheduleHelper
{
    public const LOCAL_TIMEZONE = 'America/New_York';
    private const VALID_VIEWS = ['day', 'week', 'month'];
    private const MIN_YEAR = 2000;
    private const MAX_YEAR = 2100;

    /**
     * Normalize the requested schedule view to one of 'day', 'week', or 'month'.
     */
    public static function normalizeView(?string $rawView): string
    {
        $normalized = strtolower(trim((string) $rawView));
        return in_array($normalized, self::VALID_VIEWS, true) ? $normalized : 'day';
    }

    /**
     * Validate and normalize a local YYYY-MM-DD date string within 2000..2100.
     */
    public static function normalizeDate(?string $rawDate, ?string $todayLocal = null): string
    {
        $tz = new DateTimeZone(self::LOCAL_TIMEZONE);
        $fallback = ($todayLocal !== null && $todayLocal !== '')
            ? $todayLocal
            : (new DateTimeImmutable('now', $tz))->format('Y-m-d');

        $trimmed = trim((string) $rawDate);
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            return $fallback;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $trimmed) {
            return $fallback;
        }

        $year = (int) $dt->format('Y');
        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            return $fallback;
        }

        return $trimmed;
    }

    /**
     * Validate and normalize a tag_id query parameter against known valid tag IDs.
     */
    public static function normalizeTagId($rawTagId, array $validTagIds): ?int
    {
        if ($rawTagId === null || $rawTagId === '' || is_array($rawTagId)) {
            return null;
        }
        $str = trim((string) $rawTagId);
        if ($str === '' || preg_match('/^\d+$/', $str) !== 1) {
            return null;
        }
        $id = (int) $str;
        if ($id <= 0) {
            return null;
        }
        $validSet = array_map('intval', $validTagIds);
        return in_array($id, $validSet, true) ? $id : null;
    }

    /**
     * Build a query URL omitting null and empty-string parameters.
     */
    public static function buildQueryUrl(string $basePath, array $params): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $filtered[$key] = $value;
        }
        if (empty($filtered)) {
            return $basePath;
        }
        return $basePath . '?' . http_build_query($filtered);
    }

    /**
     * Compute UTC query bounds, navigation dates, and display labels for the selected period.
     */
    public static function computePeriodMeta(string $view, string $filterDate, ?string $todayLocal = null): array
    {
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');

        $view = self::normalizeView($view);
        $todayDate = ($todayLocal !== null && $todayLocal !== '')
            ? $todayLocal
            : (new DateTimeImmutable('now', $tzLocal))->format('Y-m-d');
        $filterDate = self::normalizeDate($filterDate, $todayDate);
        $anchor = new DateTimeImmutable($filterDate . ' 00:00:00', $tzLocal);

        if ($view === 'week') {
            $weekday = (int) $anchor->format('w');
            $startWeek = $weekday === 0 ? $anchor : $anchor->modify('-' . $weekday . ' days');
            $endWeek = $startWeek->modify('+6 days');
            $rangeEndLocal = $endWeek->modify('+1 day');

            $weekDates = [];
            $cursor = $startWeek;
            for ($i = 0; $i < 7; $i++) {
                $weekDates[] = $cursor->format('Y-m-d');
                $cursor = $cursor->modify('+1 day');
            }

            if ($startWeek->format('Y') !== $endWeek->format('Y')) {
                $periodLabel = $startWeek->format('M j, Y') . ' – ' . $endWeek->format('M j, Y');
            } else {
                $periodLabel = $startWeek->format('M j') . ' – ' . $endWeek->format('M j, Y');
            }

            return [
                'view' => 'week',
                'date' => $filterDate,
                'today_date' => $todayDate,
                'range_start_utc' => $startWeek->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'range_end_utc' => $rangeEndLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'prev_date' => $startWeek->modify('-7 days')->format('Y-m-d'),
                'next_date' => $startWeek->modify('+7 days')->format('Y-m-d'),
                'period_label' => $periodLabel,
                'start_week' => $startWeek->format('Y-m-d'),
                'end_week' => $endWeek->format('Y-m-d'),
                'week_dates' => $weekDates,
            ];
        }

        if ($view === 'month') {
            $startMonthStr = substr($filterDate, 0, 7) . '-01';
            $startMonth = new DateTimeImmutable($startMonthStr . ' 00:00:00', $tzLocal);
            $daysInMonth = (int) $startMonth->format('t');
            $rangeEndLocal = $startMonth->modify('+1 month');

            return [
                'view' => 'month',
                'date' => $filterDate,
                'today_date' => $todayDate,
                'range_start_utc' => $startMonth->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'range_end_utc' => $rangeEndLocal->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'prev_date' => $startMonth->modify('-1 month')->format('Y-m-d'),
                'next_date' => $startMonth->modify('+1 month')->format('Y-m-d'),
                'period_label' => $startMonth->format('F Y'),
                'start_month' => $startMonthStr,
                'year' => (int) $startMonth->format('Y'),
                'month' => (int) $startMonth->format('m'),
                'first_weekday' => (int) $startMonth->format('w'),
                'days_in_month' => $daysInMonth,
            ];
        }

        $nextDay = $anchor->modify('+1 day');
        return [
            'view' => 'day',
            'date' => $filterDate,
            'today_date' => $todayDate,
            'range_start_utc' => $anchor->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
            'range_end_utc' => $nextDay->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
            'prev_date' => $anchor->modify('-1 day')->format('Y-m-d'),
            'next_date' => $nextDay->format('Y-m-d'),
            'period_label' => $anchor->format('l, F j, Y'),
        ];
    }

    /**
     * Extract sorted, unique channel tag names from an event row without querying the database.
     */
    public static function resolveEventTagNames(array $ev, array $tagNamesById): array
    {
        $names = [];

        if (!empty($ev['is_consolidated']) && !empty($ev['tag_names'])) {
            $names = explode(',', (string) $ev['tag_names']);
        } elseif (!empty($ev['is_modified']) && !empty($ev['tag_name'])) {
            $names = [(string) $ev['tag_name']];
        } elseif (!empty($ev['tag_names'])) {
            $names = explode(',', (string) $ev['tag_names']);
        } elseif (!empty($ev['tag_name'])) {
            $names = [(string) $ev['tag_name']];
        } elseif (!empty($ev['tag_id']) && isset($tagNamesById[(int) $ev['tag_id']])) {
            $names = [(string) $tagNamesById[(int) $ev['tag_id']]];
        } elseif (!empty($ev['tag_ids'])) {
            $rawIds = is_array($ev['tag_ids']) ? $ev['tag_ids'] : explode(',', (string) $ev['tag_ids']);
            foreach ($rawIds as $rawId) {
                $tid = (int) trim((string) $rawId);
                if ($tid > 0 && isset($tagNamesById[$tid])) {
                    $names[] = (string) $tagNamesById[$tid];
                }
            }
        }

        $unique = [];
        foreach ($names as $name) {
            $trimmed = trim((string) $name);
            if ($trimmed !== '') {
                $unique[$trimmed] = true;
            }
        }

        $result = array_keys($unique);
        usort($result, 'strcasecmp');
        return $result;
    }

    /**
     * Normalize an optional description for public display (returns '' when empty/null).
     *
     * @param mixed $raw
     */
    public static function normalizeDescription($raw): string
    {
        if ($raw === null) {
            return '';
        }
        $str = str_replace(["\r\n", "\r"], "\n", (string) $raw);
        return trim($str);
    }

    /**
     * Collapse whitespace and truncate a description into a single-line tooltip excerpt.
     */
    public static function buildTooltipExcerpt(string $description, int $maxLength = 140): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($description));
        if ($collapsed === null) {
            $collapsed = preg_replace('/\s+/', ' ', trim($description)) ?? trim($description);
        }
        if ($collapsed === '' || $maxLength <= 0) {
            return '';
        }

        $len = function_exists('mb_strlen')
            ? mb_strlen($collapsed, 'UTF-8')
            : strlen($collapsed);
        if ($len <= $maxLength) {
            return $collapsed;
        }

        $sliceLen = max(1, $maxLength - 1);
        $prefix = function_exists('mb_substr')
            ? mb_substr($collapsed, 0, $sliceLen, 'UTF-8')
            : substr($collapsed, 0, $sliceLen);
        return rtrim($prefix) . '…';
    }

    /**
     * Format a compact 12-hour time such as '9:00a' or '12:30p'.
     */
    public static function formatCompactTime(DateTimeInterface $dt): string
    {
        return $dt->format('g:i') . ($dt->format('a') === 'am' ? 'a' : 'p');
    }

    /**
     * Format a duration in seconds as a concise label such as '2h', '1h 30m', '45m', or '< 1m'.
     */
    public static function formatDurationLabel(int $seconds): string
    {
        if ($seconds < 60) {
            return '< 1m';
        }
        $totalMinutes = (int) floor($seconds / 60);
        $hours = (int) floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;

        if ($hours > 0 && $minutes > 0) {
            return $hours . 'h ' . $minutes . 'm';
        }
        if ($hours > 0) {
            return $hours . 'h';
        }
        return $minutes . 'm';
    }

    /**
     * Build a strictly public-safe representation of an event segment for a given local date bucket.
     */
    public static function buildPublicEvent(
        array $ev,
        string $dateStr,
        array $tagNamesById,
        ?DateTimeImmutable $nowUtc = null
    ): array {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $nowUtc = $nowUtc ?? new DateTimeImmutable('now', $tzUtc);

        $startUtc = new DateTimeImmutable((string) $ev['start_time'], $tzUtc);
        $endUtc = new DateTimeImmutable((string) $ev['end_time'], $tzUtc);
        $startLocal = $startUtc->setTimezone($tzLocal);
        $endLocal = $endUtc->setTimezone($tzLocal);

        $dayStartLocal = new DateTimeImmutable($dateStr . ' 00:00:00', $tzLocal);
        $nextDayLocal = $dayStartLocal->modify('+1 day');

        $isGap = ($ev['type'] ?? '') === 'default_gap';
        if ($isGap) {
            $status = 'gap';
        } elseif ($endUtc < $nowUtc) {
            $status = 'past';
        } elseif ($startUtc <= $nowUtc && $endUtc > $nowUtc) {
            $status = 'live';
        } else {
            $status = 'future';
        }

        $eventName = (string) ($ev['event_name'] ?? '');
        $isCarryover = !$isGap && ScheduleLogic::isCarryoverEventForDate($ev, $dateStr, self::LOCAL_TIMEZONE);
        $displayName = $isGap
            ? $eventName
            : ($isCarryover ? ScheduleLogic::formatEventNameForDate($ev, $dateStr, self::LOCAL_TIMEZONE) : $eventName);
        $showCarryoverSuffix = $isCarryover && ($displayName !== $eventName);

        $priority = (int) ($ev['priority'] ?? 0);
        $prioMeta = ScheduleLogic::getPriorityMeta($priority);

        $dayStartLabel = ($startLocal < $dayStartLocal)
            ? $startLocal->format('M j, g:i A')
            : $startLocal->format('g:i A');
        $dayEndLabel = ($endLocal > $nextDayLocal)
            ? $endLocal->format('M j, g:i A')
            : $endLocal->format('g:i A');

        if ($startLocal->format('Y-m-d') === $endLocal->format('Y-m-d')) {
            $fullTimeRange = $startLocal->format('D, M j, Y, g:i A') . ' – ' . $endLocal->format('g:i A') . ' ET';
        } else {
            $fullTimeRange = $startLocal->format('D, M j, Y, g:i A') . ' – ' . $endLocal->format('D, M j, Y, g:i A') . ' ET';
        }

        $description = $isGap ? '' : self::normalizeDescription($ev['description'] ?? null);
        $preemptionLabel = !$isGap ? ScheduleLogic::formatPreemptionSummary($ev, self::LOCAL_TIMEZONE) : '';
        $titleParts = [];
        if ($isCarryover) {
            $titleParts[] = $displayName . ' (' . $startLocal->format('D, M j, g:i A') . ' – ' . $endLocal->format('D, M j, g:i A') . ')';
        }
        if ($preemptionLabel !== '') {
            $titleParts[] = $preemptionLabel;
        }
        if ($description !== '') {
            $excerpt = self::buildTooltipExcerpt($description);
            if ($excerpt !== '') {
                $titleParts[] = $excerpt;
            }
        }

        $durationSeconds = max(0, $endUtc->getTimestamp() - $startUtc->getTimestamp());

        return [
            'event_name' => $eventName,
            'display_name' => $displayName,
            'description' => $description,
            'is_carryover' => $isCarryover,
            'show_carryover_suffix' => $showCarryoverSuffix,
            'is_gap' => $isGap,
            'is_recurring' => !$isGap && (!empty($ev['is_generated']) || !empty($ev['recurring_event_id'])),
            'status' => $status,
            'priority' => $priority,
            'priority_label' => $prioMeta['label'],
            'priority_class' => $prioMeta['class'],
            'tag_names' => $isGap ? [] : self::resolveEventTagNames($ev, $tagNamesById),
            'date_str' => $dateStr,
            'start_compact' => self::formatCompactTime($startLocal),
            'end_compact' => self::formatCompactTime($endLocal),
            'day_start_label' => $dayStartLabel,
            'day_end_label' => $dayEndLabel,
            'full_time_range' => $fullTimeRange,
            'duration_label' => self::formatDurationLabel($durationSeconds),
            'preemption_label' => $preemptionLabel,
            'title_tooltip' => implode(' | ', $titleParts),
        ];
    }

    /**
     * Group resolved events into view-specific public-safe buckets for day, week, or month rendering.
     */
    public static function groupEventsForView(
        string $view,
        array $resolvedEvents,
        array $periodMeta,
        array $tagNamesById,
        ?DateTimeImmutable $nowUtc = null
    ): array {
        $view = self::normalizeView($view);
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);

        if ($view === 'day') {
            $dateStr = (string) ($periodMeta['date'] ?? date('Y-m-d'));
            $filled = ScheduleLogic::fillGaps($resolvedEvents, $dateStr);
            $items = [];
            foreach ($filled as $ev) {
                $items[] = self::buildPublicEvent($ev, $dateStr, $tagNamesById, $nowUtc);
            }
            return $items;
        }

        if ($view === 'week') {
            $weekDates = $periodMeta['week_dates'] ?? [];
            $grouped = [];
            foreach ($weekDates as $dateStr) {
                $grouped[$dateStr] = [];
            }

            foreach ($resolvedEvents as $ev) {
                $evStartLocal = (new DateTimeImmutable((string) $ev['start_time'], $tzUtc))->setTimezone($tzLocal);
                $evEndLocal = (new DateTimeImmutable((string) $ev['end_time'], $tzUtc))->setTimezone($tzLocal);

                foreach ($weekDates as $dateStr) {
                    $dayStart = new DateTimeImmutable($dateStr . ' 00:00:00', $tzLocal);
                    $dayEnd = $dayStart->modify('+1 day');
                    if ($evStartLocal < $dayEnd && $evEndLocal > $dayStart) {
                        $grouped[$dateStr][] = self::buildPublicEvent($ev, $dateStr, $tagNamesById, $nowUtc);
                    }
                }
            }
            return $grouped;
        }

        // Month view
        $year = (int) ($periodMeta['year'] ?? date('Y'));
        $month = (int) ($periodMeta['month'] ?? date('m'));
        $daysInMonth = (int) ($periodMeta['days_in_month'] ?? 30);

        $grouped = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $grouped[$d] = [];
        }

        foreach ($resolvedEvents as $ev) {
            $evStartLocal = (new DateTimeImmutable((string) $ev['start_time'], $tzUtc))->setTimezone($tzLocal);
            $evEndLocal = (new DateTimeImmutable((string) $ev['end_time'], $tzUtc))->setTimezone($tzLocal);

            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dayDateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
                $dayStart = new DateTimeImmutable($dayDateStr . ' 00:00:00', $tzLocal);
                $dayEnd = $dayStart->modify('+1 day');
                if ($evStartLocal < $dayEnd && $evEndLocal > $dayStart) {
                    $grouped[$d][] = self::buildPublicEvent($ev, $dayDateStr, $tagNamesById, $nowUtc);
                }
            }
        }

        return $grouped;
    }

    /**
     * Build a strictly public-safe "On Air Now" summary across all channels.
     */
    public static function buildLiveSummary(EventRepository $repo, array $tags, ?DateTimeImmutable $nowUtc = null): array
    {
        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone(self::LOCAL_TIMEZONE);
        $summary = [];

        foreach ($tags as $tag) {
            $tagName = (string) ($tag['tag_name'] ?? '');
            $liveEvent = $repo->getCurrentEvent($tagName);

            if ($liveEvent) {
                $startLocal = (new DateTimeImmutable((string) $liveEvent['start_time'], $tzUtc))->setTimezone($tzLocal);
                $endLocal = (new DateTimeImmutable((string) $liveEvent['end_time'], $tzUtc))->setTimezone($tzLocal);
                $timeRange = $startLocal->format('g:i A') . ' – ' . $endLocal->format('g:i A');

                $summary[] = [
                    'tag_id' => (int) $tag['id'],
                    'tag_name' => $tagName,
                    'is_live' => true,
                    'event_name' => (string) ($liveEvent['event_name'] ?? 'Live Event'),
                    'description' => self::normalizeDescription($liveEvent['description'] ?? null),
                    'time_range' => $timeRange,
                ];
            } else {
                $summary[] = [
                    'tag_id' => (int) $tag['id'],
                    'tag_name' => $tagName,
                    'is_live' => false,
                    'event_name' => 'Regular Programming',
                    'description' => '',
                    'time_range' => '',
                ];
            }
        }

        return $summary;
    }
}
