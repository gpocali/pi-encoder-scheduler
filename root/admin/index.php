<?php
$request_method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$request_path = isset($_SERVER['REQUEST_URI'])
    ? parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH)
    : null;
if (PHP_SAPI !== 'cli' && ($request_method === 'GET' || $request_method === 'HEAD') && $request_path === '/') {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: schedule.php' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

require_once 'auth.php';
require_once '../db_connect.php';
require_once 'ScheduleLogic.php';
require_once 'includes/EventRepository.php';
require_once 'includes/ShowHelper.php';
require_once 'includes/FuzzyMatcher.php';
date_default_timezone_set('America/New_York');

// Helper to get current URL with modified params
function urlWithParams(array $overrides = [], array $removeKeys = [])
{
    $params = $_GET;
    foreach ($removeKeys as $rk) {
        unset($params[$rk]);
    }
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    return '?' . http_build_query($params);
}

function urlWithParam($key, $val)
{
    return urlWithParams([$key => $val]);
}

function buildListViewItems($repo, $pdo, $live_status, $tag_names_by_id, $filter_tag, $hide_past)
{
    $series = $repo->getRecurringSeries($filter_tag, !$hide_past);
    $oneOffs = $repo->getFutureEvents($filter_tag);
    if (!$hide_past) {
        $oneOffs = array_merge($oneOffs, $repo->getPastOneOffEvents($filter_tag));
    }

    $items = [];
    $today_local = date('Y-m-d');
    $current_year = date('Y');
    $now_utc = new DateTime('now', new DateTimeZone('UTC'));
    $tz_utc = new DateTimeZone('UTC');
    $tz_ny = new DateTimeZone('America/New_York');
    $days_map = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    foreach ($series as $s) {
        $is_ended = !empty($s['end_date']) && ($s['end_date'] < $today_local || $s['end_date'] < $s['start_date']);
        $status = $is_ended ? 'Ended' : 'Recurring';

        $recur_info = ucfirst($s['recurrence_type']);
        if ($s['recurrence_type'] == 'weekly' && isset($s['recurrence_days']) && $s['recurrence_days'] !== '') {
            $days = explode(',', $s['recurrence_days']);
            $day_names = array_filter(array_map(function ($d) use ($days_map) {
                return $days_map[trim($d)] ?? '';
            }, $days));
            if (!empty($day_names)) {
                $recur_info .= ' (' . implode(', ', $day_names) . ')';
            }
        }

        $time_obj = new DateTime($s['start_time']);
        $end_time_obj = clone $time_obj;
        $end_time_obj->modify("+{$s['duration']} seconds");

        $start_sub_lines = ['Starts: ' . $s['start_date']];
        if (!empty($s['end_date'])) {
            $start_sub_lines[] = 'Ends: ' . $s['end_date'];
        }

        $live_tags = [];
        foreach ($live_status as $l_status) {
            if ($l_status['type'] == 'event' && isset($l_status['data']['recurring_event_id']) && $l_status['data']['recurring_event_id'] == $s['id']) {
                $live_tags[] = $l_status['tag_name'];
            }
        }

        $prio = (int) ($s['priority'] ?? 0);
        $prio_meta = ScheduleLogic::getPriorityMeta($prio);
        $prio_label = $prio_meta['label'];
        $prio_class = $prio_meta['class'];

        $tag_names = (string) ($s['tag_names'] ?? '');
        $tags_csv = implode(',', array_filter(array_map('trim', explode(',', $tag_names)), function ($v) {
            return $v !== '';
        }));

        $start_main = $time_obj->format('g:i A');
        $end_main = $end_time_obj->format('g:i A');

        $items[] = [
            'id' => (string) $s['id'],
            'entry_key' => 'recur_' . $s['id'],
            'edit_id' => 'recur_' . $s['id'] . '_0',
            'show_key' => ShowHelper::normalizeShowName((string) ($s['event_name'] ?? '')),
            'type' => 'series',
            'is_series' => true,
            'is_exception' => false,
            'is_past' => false,
            'is_ended' => $is_ended,
            'is_modified' => false,
            'preemption_label' => '',
            'status' => $status,
            'live_tags' => $live_tags,
            'priority' => $prio,
            'prio_label' => $prio_label,
            'prio_class' => $prio_class,
            'event_name' => (string) ($s['event_name'] ?? ''),
            'tag_names' => $tag_names,
            'tags_csv' => $tags_csv,
            'start_main' => $start_main,
            'start_sub_lines' => $start_sub_lines,
            'end_main' => $end_main,
            'end_sub_lines' => [$recur_info],
            'recurrence_summary' => $recur_info,
            'start_display_plain' => $start_main,
            'end_display_plain' => $end_main,
            'start_ts' => null,
            'end_ts' => null,
            'sort_time' => $s['start_date'] . ' ' . $s['start_time'],
            'asset_id' => (int) ($s['asset_id'] ?? 0),
            'filename_original' => (string) ($s['filename_original'] ?? 'N/A'),
        ];
    }

    foreach ($oneOffs as $e) {
        $start = new DateTime($e['start_time'], $tz_utc);
        $end = new DateTime($e['end_time'], $tz_utc);
        $is_past = ($end < $now_utc);
        $is_exception = !empty($e['is_exception']);

        $status = 'Future';
        if ($is_past) {
            $status = 'Past';
        } elseif ($start <= $now_utc && $end > $now_utc) {
            $status = 'Live';
        } elseif ($is_exception) {
            $status = 'Exception';
        }

        $start_local = (clone $start)->setTimezone($tz_ny);
        $start_fmt = ($start_local->format('Y') != $current_year) ? 'M j, Y, g:i A' : 'M j, g:i A';
        $start_display = $start_local->format($start_fmt);

        $end_local = (clone $end)->setTimezone($tz_ny);
        $end_fmt = ($end_local->format('Y') != $current_year) ? 'M j, Y, g:i A' : 'M j, g:i A';
        $end_display = $end_local->format($end_fmt);

        $prio = (int) ($e['priority'] ?? 0);
        $prio_meta = ScheduleLogic::getPriorityMeta($prio);
        $prio_label = $prio_meta['label'];
        $prio_class = $prio_meta['class'];

        if (isset($e['tag_names']) && $e['tag_names'] !== '') {
            $tag_names = (string) $e['tag_names'];
            $tags_csv = implode(',', array_filter(array_map('trim', explode(',', $tag_names)), function ($v) {
                return $v !== '';
            }));
        } else {
            $ev_tags_array = getEventTagNames($e, $pdo, $tag_names_by_id);
            $tag_names = implode(', ', $ev_tags_array);
            $tags_csv = implode(',', $ev_tags_array);
        }

        $preemption_label = ScheduleLogic::formatPreemptionSummary($e);

        $live_tags = [];
        if ($status === 'Live') {
            foreach ($live_status as $l_status) {
                if (
                    $l_status['type'] == 'event' &&
                    empty($l_status['data']['is_generated']) &&
                    (int) ($l_status['data']['id'] ?? 0) === (int) $e['id']
                ) {
                    $live_tags[] = $l_status['tag_name'];
                }
            }
        }

        $items[] = [
            'id' => (string) $e['id'],
            'entry_key' => 'event_' . $e['id'],
            'edit_id' => (string) $e['id'],
            'show_key' => ShowHelper::normalizeShowName((string) ($e['event_name'] ?? '')),
            'type' => 'event',
            'is_series' => false,
            'is_exception' => $is_exception,
            'is_past' => $is_past,
            'is_ended' => false,
            'is_modified' => !empty($e['is_modified']) || $preemption_label !== '',
            'preemption_label' => $preemption_label,
            'status' => $status,
            'live_tags' => $live_tags,
            'priority' => $prio,
            'prio_label' => $prio_label,
            'prio_class' => $prio_class,
            'event_name' => (string) ($e['event_name'] ?? ''),
            'tag_names' => $tag_names,
            'tags_csv' => $tags_csv,
            'start_main' => $start_display,
            'start_sub_lines' => [],
            'end_main' => $end_display,
            'end_sub_lines' => [],
            'recurrence_summary' => $is_exception ? 'Exception' : 'One-off',
            'start_display_plain' => $start_display,
            'end_display_plain' => $end_display,
            'start_ts' => $start->getTimestamp(),
            'end_ts' => $end->getTimestamp(),
            'sort_time' => $start_local->format('Y-m-d H:i:s'),
            'asset_id' => (int) ($e['asset_id'] ?? 0),
            'filename_original' => (string) ($e['filename_original'] ?? 'N/A'),
        ];
    }

    return $items;
}

$user_id = $_SESSION['user_id'];
$is_admin = is_admin();
$allowed_tag_ids = [];

if ($is_admin || has_role('user')) {
    $stmt = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name");
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_column($tags, 'id');
} else {
    $stmt = $pdo->prepare("SELECT t.id, t.tag_name FROM tags t JOIN user_tags ut ON t.id = ut.tag_id WHERE ut.user_id = ? ORDER BY t.tag_name");
    $stmt->execute([$user_id]);
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_column($tags, 'id');
}

$all_tags_stmt = $pdo->query("SELECT id, tag_name FROM tags");
$tag_names_by_id = $all_tags_stmt->fetchAll(PDO::FETCH_KEY_PAIR);

function getEventTagNames($ev, $pdo, $tag_names_by_id)
{
    static $tags_cache = [];
    $ev_id = $ev['id'] ?? null;

    if (!$ev_id) {
        if (!empty($ev['tag_id']) && isset($tag_names_by_id[$ev['tag_id']])) {
            return [$tag_names_by_id[$ev['tag_id']]];
        }
        return [];
    }

    if (!empty($ev['is_consolidated'])) {
        if (!empty($ev['tag_names'])) {
            return array_values(array_filter(array_map('trim', explode(',', (string) $ev['tag_names'])), function ($v) {
                return $v !== '';
            }));
        }
    } elseif (!empty($ev['is_modified']) && !empty($ev['tag_id']) && isset($tag_names_by_id[$ev['tag_id']])) {
        return [$tag_names_by_id[$ev['tag_id']]];
    }

    if (isset($tags_cache[$ev_id])) {
        return $tags_cache[$ev_id];
    }

    // Check if it's a recurring instance: recur_{series_id}_{timestamp}
    if (is_string($ev_id) && strpos($ev_id, 'recur_') === 0) {
        $parts = explode('_', $ev_id);
        $recur_id = (int) $parts[1];
        $stmt = $pdo->prepare("SELECT t.tag_name FROM recurring_event_tags ret JOIN tags t ON ret.tag_id = t.id WHERE ret.recurring_event_id = ? ORDER BY t.tag_name");
        $stmt->execute([$recur_id]);
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($names) && !empty($ev['tag_id']) && isset($tag_names_by_id[$ev['tag_id']])) {
            $names = [$tag_names_by_id[$ev['tag_id']]];
        }
        $tags_cache[$ev_id] = $names;
        return $names;
    }

    // Standard one-off event (or exception)
    $stmt = $pdo->prepare("SELECT t.tag_name FROM event_tags et JOIN tags t ON et.tag_id = t.id WHERE et.event_id = ? ORDER BY t.tag_name");
    $stmt->execute([(int) $ev_id]);
    $names = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($names) && !empty($ev['tag_id']) && isset($tag_names_by_id[$ev['tag_id']])) {
        $names = [$tag_names_by_id[$ev['tag_id']]];
    }

    if (empty($names) && !empty($ev['tag_names'])) {
        $names = array_map('trim', explode(',', $ev['tag_names']));
    }

    $tags_cache[$ev_id] = $names;
    return $names;
}

// Handle Actions (End Now, Delete)
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['action']) && $_POST['action'] == 'end_now') {
        $event_id = (int) $_POST['event_id'];
        // Verify permission (Check ALL tags)
        $stmt = $pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ?");
        $stmt->execute([$event_id]);
        $evt_tags = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $has_perm = false;
        foreach ($evt_tags as $tid) {
            if (in_array($tid, $allowed_tag_ids)) {
                $has_perm = true;
                break;
            }
        }

        if ($has_perm) {
            $now_utc = (new DateTime())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $pdo->prepare("UPDATE events SET end_time = ? WHERE id = ?")->execute([$now_utc, $event_id]);
            header("Location: " . $_SERVER['REQUEST_URI']);
            exit;
        }
    }

    if (isset($_POST['action']) && $_POST['action'] == 'extend_event') {
        $event_id = (int) $_POST['event_id'];
        // Verify permission (Check ALL tags)
        $stmt = $pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ?");
        $stmt->execute([$event_id]);
        $evt_tags = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $has_perm = false;
        foreach ($evt_tags as $tid) {
            if (in_array($tid, $allowed_tag_ids)) {
                $has_perm = true;
                break;
            }
        }

        if ($has_perm) {
            // Need current end time
            $stmt_end = $pdo->prepare("SELECT end_time FROM events WHERE id = ?");
            $stmt_end->execute([$event_id]);
            $current_end = $stmt_end->fetchColumn();

            if ($current_end) {
                $new_end = date('Y-m-d H:i:s', strtotime($current_end . ' +15 minutes'));
                $pdo->prepare("UPDATE events SET end_time = ? WHERE id = ?")->execute([$new_end, $event_id]);
                header("Location: " . $_SERVER['REQUEST_URI']);
                exit;
            }
        }
    }
    if (isset($_POST['action']) && $_POST['action'] == 'delete_event') {
        $event_id = (int) $_POST['event_id'];
        $stmt = $pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ?");
        $stmt->execute([$event_id]);
        $evt_tags = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $has_perm = false;
        foreach ($evt_tags as $tid) {
            if (in_array($tid, $allowed_tag_ids)) {
                $has_perm = true;
                break;
            }
        }

        if ($has_perm) {
            $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$event_id]);
            header("Location: " . $_SERVER['REQUEST_URI']);
            exit;
        }
    }
}

// --- LIVE MONITOR DATA ---
$live_status = [];
$repo = new EventRepository($pdo);
$dashboard_now_utc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$dashboard_now_utc_str = $dashboard_now_utc->format('Y-m-d H:i:s');
$dashboard_now_iso_utc = $dashboard_now_utc->format('Y-m-d\TH:i:s\Z');
$next_events_by_tag = $repo->getNextEventsByTag($allowed_tag_ids, $dashboard_now_utc_str);

foreach ($tags as $tag) {
    $live_event = $repo->getCurrentEvent($tag['tag_name']);
    $next_event = $next_events_by_tag[(int) $tag['id']] ?? null;

    if ($live_event) {
        $live_status[$tag['id']] = [
            'type' => 'event',
            'data' => $live_event,
            'tag_name' => $tag['tag_name'],
            'next_event' => $next_event
        ];
    } else {
        // Fallback to default
        $sql_def = "SELECT a.id, a.filename_disk, a.filename_original, a.mime_type 
                    FROM default_assets da 
                    JOIN assets a ON da.asset_id = a.id 
                    WHERE da.tag_id = ?";
        $stmt_def = $pdo->prepare($sql_def);
        $stmt_def->execute([$tag['id']]);
        $def_asset = $stmt_def->fetch(PDO::FETCH_ASSOC);

        $live_status[$tag['id']] = [
            'type' => 'default',
            'data' => $def_asset,
            'tag_name' => $tag['tag_name'],
            'next_event' => $next_event
        ];
    }
}

// --- FILTERS & VIEWS ---
$view = $_GET['view'] ?? 'list';
$filter_tag = isset($_GET['tag_id']) && $_GET['tag_id'] !== '' ? (int) $_GET['tag_id'] : null;
$filter_date = $_GET['date'] ?? date('Y-m-d');
$filter_type = $_GET['type'] ?? 'all';
$hide_past = !isset($_GET['hide_past']) || $_GET['hide_past'] !== '0';
$allowed_per_page = [10, 20, 50, 100, 250];
$per_page = isset($_GET['per_page']) ? (int) $_GET['per_page'] : 20;
if (!in_array($per_page, $allowed_per_page, true)) {
    $per_page = 20;
}
$search_query = trim((string) ($_GET['q'] ?? ''));
$valid_sort_cols = ['status', 'priority', 'name', 'start_time'];
$has_explicit_sort = isset($_GET['sort']) && in_array($_GET['sort'], $valid_sort_cols, true);
$sort_col = $has_explicit_sort ? $_GET['sort'] : 'start_time';
$sort_order = (isset($_GET['order']) && $_GET['order'] === 'desc') ? 'desc' : 'asc';
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// $repo is already initialized
$events = [];
$all_list_items = [];
$total_pages = 1;
$total_items = 0;
$total_entries = 0;
$showing_start = 0;
$showing_end = 0;

if ($view == 'list') {
    // Consolidated List View
    $all_list_items = buildListViewItems($repo, $pdo, $live_status, $tag_names_by_id, $filter_tag, $hide_past);

    if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'items' => $all_list_items,
            'hide_past' => $hide_past,
            'tag_id' => $filter_tag
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $grouped_shows = ShowHelper::groupListItemsIntoShows(
        $all_list_items,
        $filter_type,
        $search_query,
        $sort_col,
        $sort_order,
        $has_explicit_sort
    );
    foreach ($grouped_shows as $gs) {
        $total_entries += (int) ($gs['entry_count'] ?? 0);
    }

    // Pagination (PHP side, paginated by Show)
    $total_items = count($grouped_shows);
    $total_pages = max(1, (int) ceil($total_items / $per_page));
    $page = max(1, min($page, $total_pages));
    $offset = ($page - 1) * $per_page;
    $events = array_slice($grouped_shows, $offset, $per_page);
    $showing_start = $total_items > 0 ? $offset + 1 : 0;
    $showing_end = min($offset + $per_page, $total_items);

} elseif ($view == 'month') {
    // ... (rest of month view logic remains same, just need to close the if block correctly later)
    $start_month = date('Y-m-01', strtotime($filter_date));
    $end_month = date('Y-m-t', strtotime($filter_date));

    $start_utc = (new DateTime($start_month . ' 00:00:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_utc = (new DateTime($end_month . ' 00:00:00'))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    $resolved = $repo->getEvents($start_utc, $end_utc, $filter_tag);

    // Group by day
    $month_start_ts = strtotime($start_month);
    $year = date('Y', $month_start_ts);
    $month = date('m', $month_start_ts);
    $days_in_month = date('t', $month_start_ts);

    foreach ($resolved as $ev) {
        $ev_start = (new DateTime($ev['start_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));
        $ev_end = (new DateTime($ev['end_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));

        for ($d = 1; $d <= $days_in_month; $d++) {
            $day_start = new DateTime("$year-$month-$d 00:00:00", new DateTimeZone('America/New_York'));
            $day_end = clone $day_start;
            $day_end->modify('+1 day');

            if ($ev_start < $day_end && $ev_end > $day_start) {
                $events[$d][] = $ev;
            }
        }
    }

} elseif ($view == 'week') {
    // ... (rest of week view logic)
    $dt = new DateTime($filter_date);
    if ($dt->format('w') != 0) {
        $dt->modify('last sunday');
    }
    $start_week = $dt->format('Y-m-d');
    $dt->modify('+6 days');
    $end_week = $dt->format('Y-m-d');

    $start_utc = (new DateTime($start_week . ' 00:00:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_utc = (new DateTime($end_week . ' 00:00:00'))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    $resolved = $repo->getEvents($start_utc, $end_utc, $filter_tag);

    // Group by Date
    $week_dates = [];
    $dt = new DateTime($start_week);
    for ($i = 0; $i < 7; $i++) {
        $week_dates[] = $dt->format('Y-m-d');
        $dt->modify('+1 day');
    }

    foreach ($resolved as $ev) {
        $ev_start = (new DateTime($ev['start_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));
        $ev_end = (new DateTime($ev['end_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));

        foreach ($week_dates as $date_str) {
            $day_start = new DateTime("$date_str 00:00:00", new DateTimeZone('America/New_York'));
            $day_end = clone $day_start;
            $day_end->modify('+1 day');

            if ($ev_start < $day_end && $ev_end > $day_start) {
                $events[$date_str][] = $ev;
            }
        }
    }

} elseif ($view == 'day') {
    $start_utc = (new DateTime($filter_date . ' 00:00:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_utc = (new DateTime($filter_date . ' 00:00:00'))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    $events = $repo->getEvents($start_utc, $end_utc, $filter_tag);
    $events = ScheduleLogic::fillGaps($events, $filter_date);
}

$schedule_conflicts = $repo->getEqualPriorityConflicts($allowed_tag_ids);
$has_live_conflict = false;
foreach ($schedule_conflicts as $sc) {
    if (!empty($sc['is_live'])) {
        $has_live_conflict = true;
        break;
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Dashboard - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        function isDashboardBusy() {
            var statsModal = document.getElementById('eventStatsModal');
            var uploadModal = document.getElementById('globalUploadModal');
            var previewModal = document.getElementById('previewModal');
            if ((statsModal && statsModal.style.display === 'block')
                || (uploadModal && uploadModal.style.display === 'block')
                || (previewModal && previewModal.style.display === 'block')) {
                return true;
            }
            var filterForm = document.getElementById('list-filter-form');
            var activeEl = document.activeElement;
            return !!(filterForm && activeEl && filterForm.contains(activeEl) && /^(INPUT|SELECT|TEXTAREA)$/.test(activeEl.tagName));
        }

        // Auto-refresh every 60 seconds to update Live Monitor (paused when viewing modals or editing search/filters)
        setTimeout(function autoReload() {
            if (isDashboardBusy()) {
                setTimeout(autoReload, 30000);
                return;
            }
            window.location.reload();
        }, 60000);

        // Scroll Preservation & Non-List Filter Controls
        document.addEventListener("DOMContentLoaded", function () {
            var scrollPos = sessionStorage.getItem('scrollPos');
            if (scrollPos) {
                window.scrollTo(0, scrollPos);
                sessionStorage.removeItem('scrollPos');
            }

            // Bind saveScroll to all forms
            var forms = document.querySelectorAll('form');
            forms.forEach(function (f) {
                f.addEventListener('submit', function () {
                    sessionStorage.setItem('scrollPos', window.scrollY);
                });
            });

            // Calendar views (Day/Week/Month) submit server-side on tag/date changes; List view uses list_view_scripts.php
            if (!document.getElementById('list-events-data')) {
                var filterForm = document.getElementById('list-filter-form');
                if (filterForm) {
                    ['filter-tag', 'filter-date'].forEach(function (id) {
                        var el = document.getElementById(id);
                        if (el) {
                            el.addEventListener('change', function () {
                                sessionStorage.setItem('scrollPos', window.scrollY);
                                filterForm.submit();
                            });
                        }
                    });
                }
            }
        });
    </script>
</head>

<body>

    <?php include 'navbar.php'; ?>

    <div class="container">

        <?php if (!empty($schedule_conflicts)):
            $conflict_count = count($schedule_conflicts);
            $conflict_query_str = http_build_query($_GET);
            ?>
            <div class="schedule-conflict-alert<?php echo $has_live_conflict ? ' is-live-conflict' : ''; ?>"
                role="alert" aria-labelledby="conflict-alert-title">
                <div class="conflict-alert-header">
                    <i class="bi bi-exclamation-triangle-fill conflict-alert-icon" aria-hidden="true"></i>
                    <div class="conflict-alert-heading-wrap">
                        <div class="conflict-alert-title-row">
                            <strong id="conflict-alert-title">
                                Schedule Conflict Detected: <?php echo $conflict_count; ?> overlapping show
                                <?php echo $conflict_count === 1 ? 'pair shares' : 'pairs share'; ?> the same tag and priority
                            </strong>
                            <?php if ($has_live_conflict): ?>
                                <span class="badge badge-live">LIVE CONFLICT</span>
                            <?php endif; ?>
                        </div>
                        <p class="conflict-alert-subtext">
                            Overlapping shows with the same tag and priority do not automatically preempt each other. Adjust priority, tags, or schedule times to resolve.
                        </p>
                    </div>
                </div>

                <details class="conflict-alert-details"<?php echo $conflict_count <= 3 ? ' open' : ''; ?>>
                    <summary>
                        <span>View conflict details (<?php echo $conflict_count; ?>)</span>
                    </summary>
                    <ul class="conflict-alert-list" role="list">
                        <?php foreach ($schedule_conflicts as $conflict): ?>
                            <li class="conflict-alert-item">
                                <div class="conflict-item-meta">
                                    <?php if (!empty($conflict['is_live'])): ?>
                                        <span class="badge badge-live">LIVE NOW</span>
                                    <?php endif; ?>
                                    <?php foreach ($conflict['tag_names'] as $cTag): ?>
                                        <span class="tag-badge"><?php echo htmlspecialchars($cTag); ?></span>
                                    <?php endforeach; ?>
                                    <span class="priority-badge <?php echo htmlspecialchars($conflict['prio_class']); ?>">
                                        <?php echo htmlspecialchars($conflict['prio_label']); ?>
                                    </span>
                                    <span class="conflict-overlap-window">
                                        Overlap: <?php echo htmlspecialchars(ScheduleLogic::formatConflictTimeWindow($conflict['overlap_start'], $conflict['overlap_end'])); ?>
                                    </span>
                                    <?php if (!empty($conflict['is_recurring_pair'])): ?>
                                        <span class="conflict-recur-pill">Recurring overlap</span>
                                    <?php endif; ?>
                                </div>
                                <div class="conflict-item-shows">
                                    <?php foreach ([$conflict['event_a'], $conflict['event_b']] as $cEvIdx => $cEv):
                                        $cEditHref = 'edit_event.php?show=' . rawurlencode($cEv['event_name'])
                                            . '&edit_entry=' . rawurlencode($cEv['entry_key'])
                                            . ($conflict_query_str !== '' ? '&' . $conflict_query_str : '');
                                        $cTimeLabel = ScheduleLogic::formatConflictTimeWindow($cEv['start_time'], $cEv['end_time']);
                                        ?>
                                        <?php if ($cEvIdx > 0): ?>
                                            <span class="conflict-vs" aria-hidden="true">vs</span>
                                        <?php endif; ?>
                                        <div class="conflict-show-chip">
                                            <div class="conflict-show-info">
                                                <span class="conflict-show-name"><?php echo htmlspecialchars($cEv['event_name']); ?></span>
                                                <span class="conflict-show-time">
                                                    <?php echo htmlspecialchars($cEv['recurrence_summary']); ?> &middot; <?php echo htmlspecialchars($cTimeLabel); ?>
                                                </span>
                                            </div>
                                            <a href="<?php echo htmlspecialchars($cEditHref); ?>"
                                                class="btn btn-sm btn-secondary conflict-edit-link"
                                                aria-label="<?php echo htmlspecialchars('Edit ' . $cEv['event_name'], ENT_QUOTES); ?>">Edit</a>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </div>
        <?php endif; ?>

        <!-- Live Monitor -->
        <h2 style="margin-top:0;">Live Monitor</h2>
        <div class="live-monitor" data-server-now="<?php echo htmlspecialchars($dashboard_now_iso_utc, ENT_QUOTES); ?>">
            <?php foreach ($live_status as $tag_id => $status): ?>
                <div class="monitor-card">
                    <?php
                    $asset = $status['data'];
                    $is_live = $status['type'] == 'event';
                    $thumb_url = '';
                    if ($asset) {
                        $asset_pk = $is_live ? $asset['asset_id'] : $asset['id'];
                        $file_url = 'serve_asset.php?id=' . $asset_pk;
                        $is_img = strpos($asset['mime_type'], 'image') !== false;
                        $is_vid = strpos($asset['mime_type'], 'video') !== false;
                    }
                    ?>
                    <div class="monitor-thumb"
                        onclick="showPreview('<?php echo $file_url; ?>', '<?php echo $asset['mime_type']; ?>')"
                        style="display:grid; place-items:center; overflow:hidden; cursor:pointer;">
                        <?php if ($asset): ?>
                            <?php if (strpos($asset['mime_type'], 'image') !== false): ?>
                                <img src="<?php echo $file_url; ?>" style="width:100%; height:100%; object-fit:cover;">
                            <?php elseif (strpos($asset['mime_type'], 'video') !== false): ?>
                                <video src="<?php echo $file_url; ?>" style="width:100%; height:100%; object-fit:cover;" muted loop
                                    autoplay></video>
                            <?php else: ?>
                                <span style="color:#555;">No Preview</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:#555;">No Signal</span>
                        <?php endif; ?>
                    </div>

                    <div class="monitor-info">
                        <div class="monitor-tag"><?php echo htmlspecialchars($status['tag_name']); ?></div>
                        <div class="monitor-title">
                            <?php echo $asset ? htmlspecialchars($is_live ? $asset['event_name'] : $asset['filename_original']) : 'Nothing Scheduled'; ?>
                        </div>
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                            <span class="badge <?php echo $is_live ? 'badge-live' : 'badge-default'; ?>">
                                <?php echo $is_live ? 'LIVE' : 'DEFAULT'; ?>
                            </span>
                            <?php if ($is_live): ?>
                                <div style="display:flex; gap:5px;">
                                    <?php if ($asset['recurrence_type'] == 'none'): ?>
                                        <form method="POST" style="margin:0;">
                                            <input type="hidden" name="action" value="extend_event">
                                            <input type="hidden" name="event_id" value="<?php echo $asset['id']; ?>">
                                            <button type="submit" title="Add 15 Minutes to the end of this event"
                                                style="background:var(--secondary-color); color:#fff; border:none; border-radius:4px; padding:4px 8px; cursor:pointer; font-size:0.8em;">+15m</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" style="margin:0;">
                                        <input type="hidden" name="action" value="end_now">
                                        <input type="hidden" name="event_id" value="<?php echo $asset['id']; ?>">
                                        <button type="submit" title="End this event now and return to normal programming"
                                            onclick="return confirm('Are you sure you want to end this live event early?');"
                                            style="background:var(--error-color); color:#fff; border:none; border-radius:4px; padding:4px 8px; cursor:pointer; font-size:0.8em;">End
                                            Now</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php $next_event = $status['next_event'] ?? null; ?>
                        <div class="monitor-next-event">
                            <?php if ($next_event !== null):
                                $is_event_end = (($next_event['change_type'] ?? 'event_start') === 'event_end');
                                $zero_text = $is_event_end ? 'Ending now' : 'Starting now';
                                $header_label = (string) ($next_event['header_label'] ?? ($is_event_end ? 'Event Ends' : 'Next Event'));
                                $display_label = (string) ($next_event['display_label'] ?? ($is_event_end ? 'Returns to Default' : $next_event['event_name']));
                                $display_title = $is_event_end
                                    ? ('Current event (' . $next_event['event_name'] . ') ends and returns to default')
                                    : (string) $next_event['event_name'];
                                $target_iso = (string) ($next_event['target_iso_utc'] ?? $next_event['start_iso_utc']);
                                $target_local_label = (string) ($next_event['target_local_label'] ?? $next_event['start_local_label']);
                                $rem_sec = (int) $next_event['remaining_seconds'];
                                $cd_classes = 'monitor-countdown';
                                if ($rem_sec <= 0) {
                                    $cd_classes .= ' is-starting';
                                } elseif ($rem_sec <= 300) {
                                    $cd_classes .= ' is-soon';
                                }
                                $cd_aria = $is_event_end
                                    ? ('Time until current event ends on ' . $status['tag_name'] . ' and returns to default')
                                    : ('Time until next event on ' . $status['tag_name'] . ': ' . $next_event['event_name']);
                                ?>
                                <div class="monitor-next-header">
                                    <span class="monitor-next-label"><i class="bi bi-clock" aria-hidden="true"></i> <?php echo htmlspecialchars($header_label); ?></span>
                                    <time class="<?php echo $cd_classes; ?>"
                                        data-countdown-target="<?php echo htmlspecialchars($target_iso, ENT_QUOTES); ?>"
                                        data-zero-text="<?php echo htmlspecialchars($zero_text, ENT_QUOTES); ?>"
                                        data-tag-name="<?php echo htmlspecialchars($status['tag_name'], ENT_QUOTES); ?>"
                                        datetime="<?php echo htmlspecialchars($next_event['initial_iso_duration'], ENT_QUOTES); ?>"
                                        aria-label="<?php echo htmlspecialchars($cd_aria, ENT_QUOTES); ?>"><?php echo htmlspecialchars($next_event['initial_countdown_text']); ?></time>
                                </div>
                                <div class="monitor-next-details">
                                    <span class="monitor-next-name<?php echo $is_event_end ? ' is-return-default' : ''; ?>"
                                        title="<?php echo htmlspecialchars($display_title, ENT_QUOTES); ?>"><?php echo htmlspecialchars($display_label); ?></span>
                                    <span class="monitor-next-time"><?php echo htmlspecialchars($target_local_label); ?></span>
                                </div>
                            <?php else: ?>
                                <div class="monitor-next-header">
                                    <span class="monitor-next-label"><i class="bi bi-clock" aria-hidden="true"></i> Next Change</span>
                                    <span class="monitor-countdown is-empty">--:--:--</span>
                                </div>
                                <div class="monitor-next-details">
                                    <span class="monitor-next-empty">No upcoming events scheduled</span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Scheduler Controls -->
        <div class="controls">
            <search aria-label="Filter events">
                <form id="list-filter-form" class="filters" method="GET" action="index.php">
                    <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">
                    <?php if ($view == 'list' && $has_explicit_sort): ?>
                        <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort_col); ?>">
                        <input type="hidden" name="order" value="<?php echo htmlspecialchars($sort_order); ?>">
                    <?php endif; ?>

                    <div class="filter-field">
                        <label for="filter-tag">Tag</label>
                        <select id="filter-tag" name="tag_id">
                            <option value="">All Tags</option>
                            <?php foreach ($tags as $t): ?>
                                <option value="<?php echo $t['id']; ?>" <?php if ($filter_tag == $t['id'])
                                       echo 'selected'; ?>>
                                    <?php echo htmlspecialchars($t['tag_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($view == 'list'): ?>
                        <div class="filter-field">
                            <label for="filter-type">Type</label>
                            <select id="filter-type" name="type">
                                <option value="all" <?php if ($filter_type == 'all')
                                    echo 'selected'; ?>>All Types</option>
                                <option value="recurring" <?php if ($filter_type == 'recurring')
                                    echo 'selected'; ?>>Recurring Only
                                </option>
                                <option value="one_off" <?php if ($filter_type == 'one_off')
                                    echo 'selected'; ?>>One-off Only</option>
                            </select>
                        </div>

                        <div class="filter-field">
                            <label for="filter-per-page">Per page</label>
                            <select id="filter-per-page" name="per_page">
                                <?php foreach ($allowed_per_page as $pp): ?>
                                    <option value="<?php echo $pp; ?>" <?php if ($per_page === $pp)
                                           echo 'selected'; ?>>
                                        <?php echo $pp; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-field filter-checkbox-field">
                            <input type="hidden" name="hide_past" id="filter-hide-past-hidden" value="0">
                            <label class="filter-checkbox-label" for="filter-hide-past">
                                <input type="checkbox" id="filter-hide-past" name="hide_past" value="1" <?php if ($hide_past)
                                    echo 'checked'; ?>>
                                <span>Hide past events</span>
                            </label>
                        </div>

                        <div class="filter-field filter-search-field">
                            <label for="filter-search">Search</label>
                            <div class="filter-search-group">
                                <div class="search-input-wrap">
                                    <input type="search" id="filter-search" name="q"
                                        value="<?php echo htmlspecialchars($search_query); ?>"
                                        placeholder="Fuzzy search name, tag, or asset..."
                                        autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false"
                                        enterkeyhint="search">
                                    <button type="button" id="filter-search-clear" class="search-clear-btn"
                                        aria-label="Clear search" title="Clear search"
                                        <?php if ($search_query === '') echo 'hidden'; ?>>&times;</button>
                                </div>
                                <noscript>
                                    <button type="submit" class="btn btn-sm">Search</button>
                                </noscript>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($view != 'list'): ?>
                        <div class="filter-field">
                            <label for="filter-date">Date</label>
                            <input type="date" id="filter-date" name="date" value="<?php echo htmlspecialchars($filter_date); ?>">
                        </div>
                    <?php endif; ?>
                </form>
            </search>

            <div style="display:flex; gap:8px;">
                <?php if (has_role('admin')): ?>
                    <a href="import_export.php" class="btn btn-secondary" title="Import or Export Events">
                        <i class="bi bi-arrow-down-up"></i> Import / Export
                    </a>
                <?php endif; ?>
                <a id="new-event-btn" href="<?php echo htmlspecialchars('create_event.php?' . http_build_query($_GET)); ?>" class="btn btn-secondary">+ New Event</a>
            </div>
        </div>

        <!-- View Tabs -->
        <div class="view-tabs">
            <a href="<?php echo urlWithParam('view', 'list'); ?>" class="view-tab <?php if ($view == 'list')
                    echo 'active'; ?>">List</a>
            <a href="<?php echo urlWithParam('view', 'day'); ?>" class="view-tab <?php if ($view == 'day')
                    echo 'active'; ?>">Day</a>
            <a href="<?php echo urlWithParam('view', 'week'); ?>" class="view-tab <?php if ($view == 'week')
                    echo 'active'; ?>">Week</a>
            <a href="<?php echo urlWithParam('view', 'month'); ?>" class="view-tab <?php if ($view == 'month')
                    echo 'active'; ?>">Month</a>
        </div>

        <!-- Views Content -->
        <?php if ($view == 'list'): ?>
            <div class="list-meta-bar">
                <span id="list-meta-text">
                    <?php if ($total_items > 0): ?>
                        Showing <?php echo $showing_start; ?>–<?php echo $showing_end; ?> of <?php echo $total_items; ?>
                        <?php echo $hide_past ? 'active ' : ''; ?><?php echo $total_items === 1 ? 'show' : 'shows'; ?>
                        (<?php echo $total_entries; ?> <?php echo $total_entries === 1 ? 'entry' : 'entries'; ?>)
                    <?php else: ?>
                        0 <?php echo $hide_past ? 'active ' : ''; ?>shows
                    <?php endif; ?>
                    <?php if ($search_query !== ''): ?>
                        matching &ldquo;<?php echo htmlspecialchars($search_query); ?>&rdquo;
                    <?php endif; ?>
                </span>
                <span id="list-meta-relevance" class="list-meta-badge" <?php if ($search_query === '' || $has_explicit_sort) echo 'hidden'; ?>>Sorted by best match</span>
            </div>
            <table id="list-view-table"
                data-sort-col="<?php echo htmlspecialchars($sort_col); ?>"
                data-sort-order="<?php echo htmlspecialchars($sort_order); ?>"
                data-has-explicit-sort="<?php echo $has_explicit_sort ? '1' : '0'; ?>"
                data-page="<?php echo $page; ?>">
                <thead>
                    <tr>
                        <th scope="col"><a data-sort-col="status" href="<?php echo htmlspecialchars(urlWithParams(['sort' => 'status', 'order' => ($sort_col == 'status' && $sort_order == 'asc' ? 'desc' : 'asc')], ['page'])); ?>"
                                style="color:inherit; text-decoration:none;">Status
                                <?php if ($sort_col == 'status')
                                    echo $sort_order == 'asc' ? '▲' : '▼'; ?></a></th>
                        <th scope="col"><a data-sort-col="priority" href="<?php echo htmlspecialchars(urlWithParams(['sort' => 'priority', 'order' => ($sort_col == 'priority' && $sort_order == 'asc' ? 'desc' : 'asc')], ['page'])); ?>"
                                style="color:inherit; text-decoration:none;">Priority
                                <?php if ($sort_col == 'priority')
                                    echo $sort_order == 'asc' ? '▲' : '▼'; ?></a></th>
                        <th scope="col"><a data-sort-col="name" href="<?php echo htmlspecialchars(urlWithParams(['sort' => 'name', 'order' => ($sort_col == 'name' && $sort_order == 'asc' ? 'desc' : 'asc')], ['page'])); ?>"
                                style="color:inherit; text-decoration:none;">Show / Schedule
                                <?php if ($sort_col == 'name')
                                    echo $sort_order == 'asc' ? '▲' : '▼'; ?></a></th>
                        <th scope="col">Tag</th>
                        <th scope="col"><a data-sort-col="start_time" href="<?php echo htmlspecialchars(urlWithParams(['sort' => 'start_time', 'order' => ($sort_col == 'start_time' && $sort_order == 'asc' ? 'desc' : 'asc')], ['page'])); ?>"
                                style="color:inherit; text-decoration:none;">Start Time
                                <?php if ($sort_col == 'start_time')
                                    echo $sort_order == 'asc' ? '▲' : '▼'; ?></a></th>
                        <th scope="col">End Time</th>
                        <th scope="col">Asset</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody id="list-table-body">
                    <?php if (empty($events)): ?>
                        <tr class="empty-state-row">
                            <td colspan="8">
                                No <?php echo $hide_past ? 'active ' : ''; ?>shows found<?php echo $search_query !== '' ? ' matching &ldquo;' . htmlspecialchars($search_query) . '&rdquo;' : ''; ?>.
                                <?php if ($hide_past): ?>
                                    <a href="<?php echo htmlspecialchars(urlWithParams(['hide_past' => '0'], ['page'])); ?>"
                                        data-action="show-past"
                                        style="color:var(--accent-color); margin-left:6px;">Show past events</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <?php
                    $status_colors = [
                        'Recurring' => 'var(--accent-color)',
                        'Live' => 'var(--error-color)',
                        'Exception' => 'orange',
                        'Past' => '#555',
                        'Ended' => '#555',
                        'Future' => '#aaa',
                    ];
                    $current_query_str = http_build_query($_GET);
                    foreach ($events as $show_idx => $show):
                        $show_edit_link = "edit_event.php?show=" . rawurlencode($show['show_name']) . ($current_query_str !== '' ? "&" . $current_query_str : "");
                        if ((int) $show['entry_count'] === 1):
                            $ev = $show['entries'][0];
                            $status = $ev['status'];
                            $status_color = $status_colors[$status] ?? '#aaa';
                            $is_read_only_view = ($status == 'Past' || $status == 'Ended');
                            $btn_text = $is_read_only_view ? 'View' : 'Edit';
                            $btn_class = $is_read_only_view ? '' : 'btn-secondary';
                            ?>
                            <tr class="show-single-row">
                                <td>
                                    <?php if (!empty($ev['live_tags'])): ?>
                                        <?php foreach ($ev['live_tags'] as $ltag): ?>
                                            <div class="badge badge-live" style="margin-bottom:2px;">Live:
                                                <?php echo htmlspecialchars($ltag); ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <span
                                        style="color:<?php echo $status_color; ?>; font-weight:bold;"><?php echo htmlspecialchars($status); ?></span>
                                    <?php if (!$ev['is_series'] && $ev['is_exception'] && $ev['is_past']): ?>
                                        <br><small style="color:orange;">(Exception)</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="priority-badge <?php echo htmlspecialchars($ev['prio_class']); ?>"><?php echo htmlspecialchars($ev['prio_label']); ?></span>
                                </td>
                                <td>
                                    <?php if ($status == 'Past' && $ev['start_ts'] !== null && $ev['end_ts'] !== null): ?>
                                        <span class="event-name-stats-clickable" title="Click to view listener statistics" style="cursor:pointer; text-decoration:underline; font-weight:600; color:var(--accent-color);"
                                            data-event-id="<?php echo htmlspecialchars($ev['id']); ?>"
                                            data-event-name="<?php echo htmlspecialchars($ev['event_name'], ENT_QUOTES); ?>"
                                            data-start-ts="<?php echo (int) $ev['start_ts']; ?>"
                                            data-end-ts="<?php echo (int) $ev['end_ts']; ?>"
                                            data-start-display="<?php echo htmlspecialchars($ev['start_display_plain']); ?>"
                                            data-end-display="<?php echo htmlspecialchars($ev['end_display_plain']); ?>"
                                            data-tags="<?php echo htmlspecialchars($ev['tags_csv'], ENT_QUOTES); ?>"
                                            data-tag-names="<?php echo htmlspecialchars($ev['tag_names'], ENT_QUOTES); ?>">
                                            <?php echo htmlspecialchars($ev['event_name']); ?> <i class="bi bi-graph-up" style="font-size:0.8em;"></i>
                                        </span>
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($ev['event_name']); ?>
                                    <?php endif; ?>
                                    <?php if (!empty($ev['preemption_label'])): ?>
                                        <br><small class="preempted-label"><?php echo htmlspecialchars($ev['preemption_label']); ?></small>
                                    <?php elseif (!empty($ev['is_modified'])): ?>
                                        <br><small class="preempted-label">Preempted</small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($ev['tag_names']); ?></td>
                                <td>
                                    <?php echo htmlspecialchars($ev['start_main']); ?>
                                    <?php foreach ($ev['start_sub_lines'] as $sub): ?>
                                        <br><small><?php echo htmlspecialchars($sub); ?></small>
                                    <?php endforeach; ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($ev['end_main']); ?>
                                    <?php foreach ($ev['end_sub_lines'] as $sub): ?>
                                        <br><small><?php echo htmlspecialchars($sub); ?></small>
                                    <?php endforeach; ?>
                                </td>
                                <td><?php echo htmlspecialchars($ev['filename_original']); ?></td>
                                <td>
                                    <a href="<?php echo htmlspecialchars($show_edit_link); ?>" class="btn btn-sm <?php echo $btn_class; ?>"
                                        aria-label="<?php echo htmlspecialchars($btn_text . ' ' . $ev['event_name'], ENT_QUOTES); ?>"
                                        style="<?php echo $is_read_only_view ? 'background:#555; color:#aaa;' : ''; ?>"><?php echo $btn_text; ?></a>
                                </td>
                            </tr>
                        <?php else:
                            $show_status = $show['status'];
                            $show_status_color = $status_colors[$show_status] ?? '#aaa';
                            $show_ro = !empty($show['is_read_only']);
                            $show_btn_text = $show_ro ? 'View' : 'Edit';
                            $show_btn_class = $show_ro ? '' : 'btn-secondary';

                            $child_ids = [];
                            for ($ci = 0; $ci < count($show['entries']); $ci++) {
                                $child_ids[] = 'show-entries-' . $show_idx . '-' . $ci;
                            }
                            $controls_attr = implode(' ', $child_ids);

                            $count_parts = [];
                            if ($show['active_count'] > 0) {
                                $count_parts[] = $show['active_count'] . ' active';
                            }
                            if ($show['past_count'] > 0) {
                                $count_parts[] = $show['past_count'] . ' past';
                            }
                            $type_parts = [];
                            if ($show['recurring_count'] > 0) {
                                $type_parts[] = $show['recurring_count'] . ' recurring';
                            }
                            if ($show['one_off_count'] > 0) {
                                $type_parts[] = $show['one_off_count'] . ' one-off';
                            }
                            ?>
                            <tr class="show-group-row" data-show-key="<?php echo htmlspecialchars($show['show_key'], ENT_QUOTES); ?>">
                                <td>
                                    <?php if (!empty($show['live_tags'])): ?>
                                        <?php foreach ($show['live_tags'] as $ltag): ?>
                                            <div class="badge badge-live" style="margin-bottom:2px;">Live:
                                                <?php echo htmlspecialchars($ltag); ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <span style="color:<?php echo $show_status_color; ?>; font-weight:bold;"><?php echo htmlspecialchars($show_status); ?></span>
                                    <div class="show-count-pill"><?php echo (int) $show['entry_count']; ?> schedules</div>
                                </td>
                                <td>
                                    <span class="priority-badge <?php echo htmlspecialchars($show['prio_class']); ?>"><?php echo htmlspecialchars($show['prio_label']); ?></span>
                                    <?php if (!empty($show['has_mixed_priorities'])): ?>
                                        <div class="show-varies-note">Varies</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button type="button" class="show-expand-btn"
                                        aria-expanded="false"
                                        aria-controls="<?php echo htmlspecialchars($controls_attr); ?>"
                                        aria-label="<?php echo htmlspecialchars('Toggle schedules for ' . $show['show_name'], ENT_QUOTES); ?>"
                                        data-show-key="<?php echo htmlspecialchars($show['show_key'], ENT_QUOTES); ?>">
                                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                                        <strong><?php echo htmlspecialchars($show['show_name']); ?></strong>
                                    </button>
                                </td>
                                <td><?php echo htmlspecialchars($show['tag_names']); ?></td>
                                <td><small><?php echo htmlspecialchars(implode(', ', $count_parts)); ?></small></td>
                                <td><small><?php echo htmlspecialchars(implode(', ', $type_parts)); ?></small></td>
                                <td>
                                    <?php echo htmlspecialchars($show['filename_original']); ?>
                                    <?php if (!empty($show['has_mixed_assets'])): ?>
                                        <div class="show-mixed-badge">Mixed graphics</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?php echo htmlspecialchars($show_edit_link); ?>" class="btn btn-sm <?php echo $show_btn_class; ?>"
                                        aria-label="<?php echo htmlspecialchars($show_btn_text . ' ' . $show['show_name'], ENT_QUOTES); ?>"
                                        style="<?php echo $show_ro ? 'background:#555; color:#aaa;' : ''; ?>"><?php echo $show_btn_text; ?></a>
                                </td>
                            </tr>
                            <?php foreach ($show['entries'] as $ci => $entry):
                                $entry_status = $entry['status'];
                                $entry_status_color = $status_colors[$entry_status] ?? '#aaa';
                                $entry_ro = ($entry_status == 'Past' || $entry_status == 'Ended');
                                $entry_btn_text = $entry_ro ? 'View' : 'Edit Time';
                                $entry_btn_class = $entry_ro ? '' : 'btn-secondary';
                                $entry_edit_link = "edit_event.php?show=" . rawurlencode($show['show_name']) . "&edit_entry=" . rawurlencode($entry['entry_key']) . ($current_query_str !== '' ? "&" . $current_query_str : "");
                                ?>
                                <tr class="show-child-row"
                                    data-parent-show="<?php echo htmlspecialchars($show['show_key'], ENT_QUOTES); ?>"
                                    id="show-entries-<?php echo $show_idx . '-' . $ci; ?>"
                                    hidden>
                                    <td>
                                        <span class="show-child-connector" aria-hidden="true">&#8627;</span>
                                        <?php if (!empty($entry['live_tags'])): ?>
                                            <?php foreach ($entry['live_tags'] as $ltag): ?>
                                                <div class="badge badge-live" style="margin-bottom:2px;">Live:
                                                    <?php echo htmlspecialchars($ltag); ?>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                        <span style="color:<?php echo $entry_status_color; ?>; font-weight:bold;"><?php echo htmlspecialchars($entry_status); ?></span>
                                        <?php if (!$entry['is_series'] && $entry['is_exception'] && $entry['is_past']): ?>
                                            <br><small style="color:orange;">(Exception)</small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="priority-badge <?php echo htmlspecialchars($entry['prio_class']); ?>"><?php echo htmlspecialchars($entry['prio_label']); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($entry_status == 'Past' && $entry['start_ts'] !== null && $entry['end_ts'] !== null): ?>
                                            <span class="event-name-stats-clickable" title="Click to view listener statistics" style="cursor:pointer; text-decoration:underline; font-weight:600; color:var(--accent-color);"
                                                data-event-id="<?php echo htmlspecialchars($entry['id']); ?>"
                                                data-event-name="<?php echo htmlspecialchars($entry['event_name'], ENT_QUOTES); ?>"
                                                data-start-ts="<?php echo (int) $entry['start_ts']; ?>"
                                                data-end-ts="<?php echo (int) $entry['end_ts']; ?>"
                                                data-start-display="<?php echo htmlspecialchars($entry['start_display_plain']); ?>"
                                                data-end-display="<?php echo htmlspecialchars($entry['end_display_plain']); ?>"
                                                data-tags="<?php echo htmlspecialchars($entry['tags_csv'], ENT_QUOTES); ?>"
                                                data-tag-names="<?php echo htmlspecialchars($entry['tag_names'], ENT_QUOTES); ?>">
                                                <?php echo htmlspecialchars($entry['recurrence_summary']); ?> <i class="bi bi-graph-up" style="font-size:0.8em;"></i>
                                            </span>
                                        <?php else: ?>
                                            <?php echo htmlspecialchars($entry['recurrence_summary']); ?>
                                        <?php endif; ?>
                                        <?php if (!empty($entry['preemption_label'])): ?>
                                            <br><small class="preempted-label"><?php echo htmlspecialchars($entry['preemption_label']); ?></small>
                                        <?php elseif (!empty($entry['is_modified'])): ?>
                                            <br><small class="preempted-label">Preempted</small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($entry['tag_names']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($entry['start_main']); ?>
                                        <?php foreach ($entry['start_sub_lines'] as $sub): ?>
                                            <br><small><?php echo htmlspecialchars($sub); ?></small>
                                        <?php endforeach; ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($entry['end_main']); ?>
                                        <?php foreach ($entry['end_sub_lines'] as $sub): ?>
                                            <br><small><?php echo htmlspecialchars($sub); ?></small>
                                        <?php endforeach; ?>
                                    </td>
                                    <td>
                                        <?php if ((int) ($entry['asset_id'] ?? 0) === (int) ($show['asset_id'] ?? 0)): ?>
                                            <span class="show-same-asset">Same as show</span>
                                        <?php else: ?>
                                            <span class="show-mixed-badge"><?php echo htmlspecialchars($entry['filename_original']); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="<?php echo htmlspecialchars($entry_edit_link); ?>" class="btn btn-sm <?php echo $entry_btn_class; ?>"
                                            aria-label="<?php echo htmlspecialchars($entry_btn_text . ' for ' . $show['show_name'], ENT_QUOTES); ?>"
                                            style="<?php echo $entry_ro ? 'background:#555; color:#aaa;' : ''; ?>"><?php echo $entry_btn_text; ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <!-- Pagination -->
            <nav id="list-pagination" class="pagination" aria-label="Events pagination" <?php if ($total_pages <= 1) echo 'hidden'; ?>>
                <?php if ($total_pages > 1): ?>
                    <?php if ($page > 1): ?>
                        <a href="<?php echo htmlspecialchars(urlWithParam('page', $page - 1)); ?>" data-page="<?php echo $page - 1; ?>" class="page-link">&laquo; Prev</a>
                    <?php else: ?>
                        <span class="page-link disabled" aria-disabled="true">&laquo; Prev</span>
                    <?php endif; ?>

                    <?php
                    $range = 5;
                    $show_first = ($page > $range + 1);
                    $show_last = ($page < $total_pages - $range);

                    if ($show_first) {
                        echo '<a href="' . htmlspecialchars(urlWithParam('page', 1)) . '" data-page="1" class="page-link">1</a>';
                        echo '<span class="page-link" style="border:none; background:none;">...</span>';
                    }

                    for ($i = max(1, $page - $range); $i <= min($total_pages, $page + $range); $i++) {
                        $active = ($page == $i) ? 'active' : '';
                        $aria_current = ($page == $i) ? ' aria-current="page"' : '';
                        echo '<a href="' . htmlspecialchars(urlWithParam('page', $i)) . '" data-page="' . $i . '" class="page-link ' . $active . '"' . $aria_current . '>' . $i . '</a>';
                    }

                    if ($show_last) {
                        echo '<span class="page-link" style="border:none; background:none;">...</span>';
                        echo '<a href="' . htmlspecialchars(urlWithParam('page', $total_pages)) . '" data-page="' . $total_pages . '" class="page-link">' . $total_pages . '</a>';
                    }
                    ?>

                    <?php if ($page < $total_pages): ?>
                        <a href="<?php echo htmlspecialchars(urlWithParam('page', $page + 1)); ?>" data-page="<?php echo $page + 1; ?>" class="page-link">Next &raquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled" aria-disabled="true">Next &raquo;</span>
                    <?php endif; ?>
                <?php endif; ?>
            </nav>

            <script id="list-events-data" type="application/json"><?php echo str_replace('</', '<\/', json_encode($all_list_items, JSON_UNESCAPED_UNICODE)); ?></script>
            <?php include 'includes/list_view_scripts.php'; ?>

        <?php elseif ($view == 'month'): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' -1 month'))); ?>"
                    class="btn btn-sm btn-secondary">&laquo; Previous Month</a>
                <h3 style="margin:0;"><?php echo date('F Y', strtotime($start_month)); ?></h3>
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' +1 month'))); ?>"
                    class="btn btn-sm btn-secondary">Next Month &raquo;</a>
            </div>
            <div class="calendar-grid">
                <div class="cal-header">Sun</div>
                <div class="cal-header">Mon</div>
                <div class="cal-header">Tue</div>
                <div class="cal-header">Wed</div>
                <div class="cal-header">Thu</div>
                <div class="cal-header">Fri</div>
                <div class="cal-header">Sat</div>
                <?php
                $first_day = date('w', strtotime($start_month));
                $days_in_month = date('t', strtotime($start_month));

                // Empty slots
                for ($i = 0; $i < $first_day; $i++)
                    echo '<div class="cal-day" style="background:#1a1a1a;"></div>';

                $tz_utc = new DateTimeZone('UTC');
                $tz_ny = new DateTimeZone('America/New_York');
                $now_utc = new DateTime('now', $tz_utc);

                for ($d = 1; $d <= $days_in_month; $d++) {
                    $day_date_str = sprintf('%04d-%02d-%02d', (int) $year, (int) $month, $d);
                    $is_today = ($d == date('j') && $month == date('m') && $year == date('Y'));
                    echo '<div class="cal-day' . ($is_today ? ' current-day' : '') . '">';
                    echo '<div class="cal-date">' . $d . '</div>';
                    if (isset($events[$d])) {
                        foreach ($events[$d] as $ev) {
                            $start_utc = new DateTime($ev['start_time'], $tz_utc);
                            $end_utc = new DateTime($ev['end_time'], $tz_utc);

                            $status_class = 'status-future';
                            if ($end_utc < $now_utc) {
                                $status_class = 'status-past';
                            } elseif ($start_utc <= $now_utc && $end_utc > $now_utc) {
                                $status_class = 'status-live';
                            }

                            $start_local = (clone $start_utc)->setTimezone($tz_ny);
                            $end_local = (clone $end_utc)->setTimezone($tz_ny);
                            $time = $start_local->format('H:i');

                            $is_gap = isset($ev['type']) && $ev['type'] == 'default_gap';
                            if ($is_gap) {
                                // Month view date construction
                                $link_url = "create_event.php?start_date=" . $day_date_str . "&start_time=" . $time;
                                $status_class = ''; // No status for gaps
                            } else {
                                $link_url = "edit_event.php?id=" . $ev['id'];
                            }

                            $raw_event_name = (string) ($ev['event_name'] ?? '');
                            $is_carryover = !$is_gap && ScheduleLogic::isCarryoverEventForDate($ev, $day_date_str);
                            $display_event_name = $is_carryover
                                ? ScheduleLogic::formatEventNameForDate($ev, $day_date_str)
                                : $raw_event_name;
                            $show_carryover_suffix = $is_carryover && ($display_event_name !== $raw_event_name);

                            $preemption_label = !$is_gap ? ScheduleLogic::formatPreemptionSummary($ev) : '';
                            $title_parts = [];
                            if ($is_carryover) {
                                $title_parts[] = $display_event_name . ' (' . $start_local->format('D, M j, g:i A') . ' – ' . $end_local->format('D, M j, g:i A') . ')';
                            }
                            if ($preemption_label !== '') {
                                $title_parts[] = $preemption_label;
                            }
                            $event_title_attr = !empty($title_parts)
                                ? ' title="' . htmlspecialchars(implode(' | ', $title_parts), ENT_QUOTES) . '"'
                                : '';

                            if ($status_class === 'status-past' && !$is_gap) {
                                $start_display_str = $start_local->format('D, M j, Y g:i A');
                                $end_display_str = ($start_local->format('Y-m-d') !== $end_local->format('Y-m-d'))
                                    ? $end_local->format('D, M j, Y g:i A')
                                    : $end_local->format('g:i A');
                                $ev_tags_array = getEventTagNames($ev, $pdo, $tag_names_by_id);
                                $ev_tag_names = implode(', ', $ev_tags_array);
                                $ev_tags_data = implode(',', $ev_tags_array);

                                echo '<div class="cal-event priority-' . $ev['priority'] . ' ' . $status_class . '"' . $event_title_attr . '>';
                                echo '<div style="display:flex; justify-content:space-between; align-items:center; gap:4px;">';
                                echo '<span class="event-name-stats-clickable month-stats-trigger" title="Click to view listener statistics" ' .
                                    'data-event-id="' . htmlspecialchars($ev['id']) . '" ' .
                                    'data-event-name="' . htmlspecialchars($raw_event_name, ENT_QUOTES) . '" ' .
                                    'data-start-ts="' . $start_utc->getTimestamp() . '" ' .
                                    'data-end-ts="' . $end_utc->getTimestamp() . '" ' .
                                    'data-start-display="' . htmlspecialchars($start_display_str) . '" ' .
                                    'data-end-display="' . htmlspecialchars($end_display_str) . '" ' .
                                    'data-tags="' . htmlspecialchars($ev_tags_data, ENT_QUOTES) . '" ' .
                                    'data-tag-names="' . htmlspecialchars($ev_tag_names, ENT_QUOTES) . '">';
                                echo '<span class="month-event-name">' . $time . ' <span style="text-decoration:underline;">' . htmlspecialchars($raw_event_name) . '</span></span>';
                                if ($show_carryover_suffix) {
                                    echo '<span class="carryover-suffix">(cont\'d.)</span>';
                                }
                                echo '<i class="bi bi-graph-up" style="font-size:0.75em; flex-shrink:0;"></i>';
                                echo '</span>';
                                echo '<a href="' . $link_url . '" title="View event details" style="color:#777; flex-shrink:0; text-decoration:none;"><i class="bi bi-info-circle"></i></a>';
                                echo '</div>';
                                if ($preemption_label !== '') {
                                    echo '<span class="preempted-label month-preempted-label">' . htmlspecialchars($preemption_label) . '</span>';
                                }
                                echo '</div>';
                            } else {
                                echo '<a href="' . $link_url . '" class="cal-event priority-' . $ev['priority'] . ' ' . $status_class . '"' . $event_title_attr . '>';
                                if ($show_carryover_suffix) {
                                    echo '<span class="month-event-title is-carryover"><span class="month-event-name">' . $time . ' ' . htmlspecialchars($raw_event_name) . '</span><span class="carryover-suffix">(cont\'d.)</span></span>';
                                } else {
                                    echo '<span class="month-event-title">' . $time . ' ' . htmlspecialchars($raw_event_name) . '</span>';
                                }
                                if ($preemption_label !== '') {
                                    echo '<span class="preempted-label month-preempted-label">' . htmlspecialchars($preemption_label) . '</span>';
                                }
                                echo '</a>';
                            }
                        }
                    }
                    echo '</div>';
                }
                ?>
            </div>

        <?php elseif ($view == 'week'): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' -1 week'))); ?>"
                    class="btn btn-sm btn-secondary">&laquo; Previous Week</a>
                <h3 style="margin:0;">
                    <?php
                    echo date('M j', strtotime($start_week)) . ' - ' . date('M j, Y', strtotime($end_week));
                    ?>
                </h3>
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' +1 week'))); ?>"
                    class="btn btn-sm btn-secondary">Next Week &raquo;</a>
            </div>
            <div class="week-grid">
                <?php
                $tz_utc = new DateTimeZone('UTC');
                $tz_ny = new DateTimeZone('America/New_York');
                $now_utc = new DateTime('now', $tz_utc);
                $dt = new DateTime($start_week);
                for ($i = 0; $i < 7; $i++) {
                    $date_str = $dt->format('Y-m-d');
                    echo '<div class="week-col">';
                    echo '<div style="text-align:center; font-weight:bold; margin-bottom:10px;">' . $dt->format('D M j') . '</div>';

                    if (isset($events[$date_str])) {
                        foreach ($events[$date_str] as $ev) {
                            $start_utc = new DateTime($ev['start_time'], $tz_utc);
                            $end_utc = new DateTime($ev['end_time'], $tz_utc);

                            $status_class = 'status-future';
                            if ($end_utc < $now_utc) {
                                $status_class = 'status-past';
                            } elseif ($start_utc <= $now_utc && $end_utc > $now_utc) {
                                $status_class = 'status-live';
                            }

                            $start_local = (clone $start_utc)->setTimezone($tz_ny);
                            $end_local = (clone $end_utc)->setTimezone($tz_ny);
                            $start = $start_local->format('H:i');
                            $end = $end_local->format('H:i');

                            $is_gap = isset($ev['type']) && $ev['type'] == 'default_gap';
                            if ($is_gap) {
                                $link_url = "create_event.php?start_date=" . $date_str . "&start_time=" . $start;
                                $status_class = '';
                            } else {
                                $link_url = "edit_event.php?id=" . $ev['id'];
                            }

                            $raw_event_name = (string) ($ev['event_name'] ?? '');
                            $is_carryover = !$is_gap && ScheduleLogic::isCarryoverEventForDate($ev, $date_str);
                            $display_event_name = $is_carryover
                                ? ScheduleLogic::formatEventNameForDate($ev, $date_str)
                                : $raw_event_name;
                            $show_carryover_suffix = $is_carryover && ($display_event_name !== $raw_event_name);

                            $preemption_label = !$is_gap ? ScheduleLogic::formatPreemptionSummary($ev) : '';
                            $preempt_title_attr = $preemption_label !== '' ? ' title="' . htmlspecialchars($preemption_label, ENT_QUOTES) . '"' : '';
                            $title_parts = [];
                            if ($is_carryover) {
                                $title_parts[] = $display_event_name . ' (' . $start_local->format('D, M j, g:i A') . ' – ' . $end_local->format('D, M j, g:i A') . ')';
                            }
                            if ($preemption_label !== '') {
                                $title_parts[] = $preemption_label;
                            }
                            $event_title_attr = !empty($title_parts)
                                ? ' title="' . htmlspecialchars(implode(' | ', $title_parts), ENT_QUOTES) . '"'
                                : '';

                            if ($status_class === 'status-past' && !$is_gap) {
                                $start_display_str = $start_local->format('D, M j, Y g:i A');
                                $end_display_str = ($start_local->format('Y-m-d') !== $end_local->format('Y-m-d'))
                                    ? $end_local->format('D, M j, Y g:i A')
                                    : $end_local->format('g:i A');
                                $ev_tags_array = getEventTagNames($ev, $pdo, $tag_names_by_id);
                                $ev_tag_names = implode(', ', $ev_tags_array);
                                $ev_tags_data = implode(',', $ev_tags_array);

                                echo '<div class="cal-event priority-' . $ev['priority'] . ' ' . $status_class . '"' . $event_title_attr . ' style="padding:5px; margin-bottom:5px;">';
                                echo '<div style="display:flex; justify-content:space-between; align-items:center;">';
                                echo '<b>' . $start . '-' . $end . '</b>';
                                echo '<a href="' . $link_url . '" title="View event details" style="color:#777; text-decoration:none;"><i class="bi bi-info-circle"></i></a>';
                                echo '</div>';
                                if ($preemption_label !== '') {
                                    echo '<span class="preempted-label week-preempted-label"' . $preempt_title_attr . '>' . htmlspecialchars($preemption_label) . '</span>';
                                }
                                echo '<div class="event-name-stats-clickable" title="Click to view listener statistics" style="cursor:pointer; text-decoration:underline; margin-top:3px; word-break:break-word; font-weight:500;" ' .
                                    'data-event-id="' . htmlspecialchars($ev['id']) . '" ' .
                                    'data-event-name="' . htmlspecialchars($raw_event_name, ENT_QUOTES) . '" ' .
                                    'data-start-ts="' . $start_utc->getTimestamp() . '" ' .
                                    'data-end-ts="' . $end_utc->getTimestamp() . '" ' .
                                    'data-start-display="' . htmlspecialchars($start_display_str) . '" ' .
                                    'data-end-display="' . htmlspecialchars($end_display_str) . '" ' .
                                    'data-tags="' . htmlspecialchars($ev_tags_data, ENT_QUOTES) . '" ' .
                                    'data-tag-names="' . htmlspecialchars($ev_tag_names, ENT_QUOTES) . '">';
                                echo htmlspecialchars($raw_event_name);
                                if ($show_carryover_suffix) {
                                    echo ' <span class="carryover-suffix">(cont\'d.)</span>';
                                }
                                echo ' <i class="bi bi-graph-up" style="font-size:0.8em;"></i>';
                                echo '</div>';
                                echo '</div>';
                            } else {
                                echo '<a href="' . $link_url . '" class="cal-event priority-' . $ev['priority'] . ' ' . $status_class . '"' . $event_title_attr . ' style="padding:5px; margin-bottom:5px;">';
                                echo '<b>' . $start . '-' . $end . '</b>';
                                if ($preemption_label !== '') {
                                    echo '<span class="preempted-label week-preempted-label">' . htmlspecialchars($preemption_label) . '</span>';
                                } else {
                                    echo '<br>';
                                }
                                echo htmlspecialchars($raw_event_name);
                                if ($show_carryover_suffix) {
                                    echo ' <span class="carryover-suffix">(cont\'d.)</span>';
                                }
                                echo '</a>';
                            }
                        }
                    }

                    echo '</div>';
                    $dt->modify('+1 day');
                }
                ?>
            </div>

        <?php elseif ($view == 'day'): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' -1 day'))); ?>"
                    class="btn btn-sm btn-secondary">&laquo; Previous Day</a>
                <h3 style="margin:0;"><?php echo date('l, F j, Y', strtotime($filter_date)); ?></h3>
                <a href="<?php echo urlWithParam('date', date('Y-m-d', strtotime($filter_date . ' +1 day'))); ?>"
                    class="btn btn-sm btn-secondary">Next Day &raquo;</a>
            </div>
            <div style="background:var(--card-bg); padding:2em; border-radius:8px;">
                <?php if (empty($events)): ?>
                    <p style="color:#777;">No events scheduled for this day.</p>
                <?php else: ?>
                    <?php
                    $day_tz = new DateTimeZone('America/New_York');
                    $day_start_local = new DateTime($filter_date . ' 00:00:00', $day_tz);
                    $next_day_local = (clone $day_start_local)->modify('+1 day');
                    $tz_utc = new DateTimeZone('UTC');
                    $now_utc = new DateTime('now', $tz_utc);
                    foreach ($events as $ev):
                        $start_utc = new DateTime($ev['start_time'], $tz_utc);
                        $end_utc = new DateTime($ev['end_time'], $tz_utc);

                        $status_class = 'status-future';
                        $status_label = '';
                        if ($end_utc < $now_utc) {
                            $status_class = 'status-past';
                            $status_label = '<span class="badge" style="background:#555; margin-left:10px; font-size:0.7em;">PAST</span>';
                        } elseif ($start_utc <= $now_utc && $end_utc > $now_utc) {
                            $status_class = 'status-live';
                            $status_label = '<span class="badge badge-live" style="margin-left:10px; font-size:0.7em;">LIVE</span>';
                        }

                        $start_local = (clone $start_utc)->setTimezone($day_tz);
                        $end_local = (clone $end_utc)->setTimezone($day_tz);
                        $start = ($start_local < $day_start_local) ? $start_local->format('M j, g:i A') : $start_local->format('g:i A');
                        $end = ($end_local > $next_day_local) ? $end_local->format('M j, g:i A') : $end_local->format('g:i A');

                        $is_gap = isset($ev['type']) && $ev['type'] == 'default_gap';
                        if ($is_gap) {
                            $status_class = '';
                            $status_label = '';
                        }
                        $raw_event_name = (string) ($ev['event_name'] ?? '');
                        $is_carryover = !$is_gap && ScheduleLogic::isCarryoverEventForDate($ev, $filter_date);
                        $display_event_name = $is_carryover
                            ? ScheduleLogic::formatEventNameForDate($ev, $filter_date)
                            : $raw_event_name;
                        $show_carryover_suffix = $is_carryover && ($display_event_name !== $raw_event_name);
                        $preemption_label = !$is_gap ? ScheduleLogic::formatPreemptionSummary($ev) : '';
                        ?>
                        <div class="day-event priority-<?php echo $ev['priority']; ?> <?php echo $status_class; ?>">
                            <div>
                                <div style="font-weight:bold; font-size:1.1em;">
                                    <?php echo $start . ' - ' . $end; ?>
                                    <?php echo $status_label; ?>
                                    <?php if ((int) $ev['priority'] >= ScheduleLogic::PRIORITY_HIGH): ?>
                                        <span class="badge badge-live" style="margin-left:10px; font-size:0.7em;">HIGH PRIORITY</span>
                                    <?php endif; ?>
                                    <?php if ($preemption_label !== ''): ?>
                                        <small class="preempted-label" style="font-size:0.75em; margin-left:8px;"><?php echo htmlspecialchars($preemption_label); ?></small>
                                    <?php endif; ?>
                                </div>
                                <?php
                                $ev_tags_array = getEventTagNames($ev, $pdo, $tag_names_by_id);
                                $ev_tag_names = implode(', ', $ev_tags_array);
                                $ev_tags_data = implode(',', $ev_tags_array);
                                $start_display_str = $start_local->format('D, M j, Y g:i A');
                                $end_display_str = ($start_local->format('Y-m-d') !== $end_local->format('Y-m-d'))
                                    ? $end_local->format('D, M j, Y g:i A')
                                    : $end_local->format('g:i A');
                                ?>
                                <div style="color:var(--accent-color); margin: 3px 0;">
                                    <?php if ($status_class == 'status-past' && !$is_gap): ?>
                                        <span class="event-name-stats-clickable" title="Click to view listener statistics" style="cursor:pointer; text-decoration:underline; font-weight:600; font-size:1.05em;"
                                            data-event-id="<?php echo htmlspecialchars($ev['id']); ?>"
                                            data-event-name="<?php echo htmlspecialchars($raw_event_name, ENT_QUOTES); ?>"
                                            data-start-ts="<?php echo $start_utc->getTimestamp(); ?>"
                                            data-end-ts="<?php echo $end_utc->getTimestamp(); ?>"
                                            data-start-display="<?php echo htmlspecialchars($start_display_str); ?>"
                                            data-end-display="<?php echo htmlspecialchars($end_display_str); ?>"
                                            data-tags="<?php echo htmlspecialchars($ev_tags_data, ENT_QUOTES); ?>"
                                            data-tag-names="<?php echo htmlspecialchars($ev_tag_names, ENT_QUOTES); ?>">
                                            <?php echo htmlspecialchars($raw_event_name); ?><?php if ($show_carryover_suffix): ?> <span class="carryover-suffix">(cont'd.)</span><?php endif; ?> <i class="bi bi-graph-up" style="font-size:0.85em;"></i>
                                        </span>
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($raw_event_name); ?><?php if ($show_carryover_suffix): ?> <span class="carryover-suffix">(cont'd.)</span><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size:0.9em; color:#888;">
                                    Tags: <?php echo htmlspecialchars($ev_tag_names); ?>
                                    | Asset: <?php echo htmlspecialchars($ev['filename_original'] ?? ''); ?>
                                </div>
                            </div>
                            <?php if (isset($ev['type']) && $ev['type'] == 'default_gap'): ?>
                                <?php
                                $add_url = "create_event.php?start_date=" . date('Y-m-d', strtotime($filter_date)) . "&start_time=" . (new DateTime($ev['start_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'))->format('H:i');
                                ?>
                                <a href="<?php echo $add_url; ?>" class="btn btn-sm"
                                    style="background-color: #28a745; color: #fff; border: none;">Add Event</a>
                            <?php else: ?>
                                <?php
                                $btn_text = 'Edit';
                                $btn_class = 'btn-secondary';
                                if ($status_class == 'status-past') {
                                    $btn_text = 'View';
                                    $btn_class = '';
                                }
                                ?>
                                <a href="edit_event.php?id=<?php echo $ev['id']; ?>" class="btn btn-sm <?php echo $btn_class; ?>"
                                    style="<?php echo $status_class == 'status-past' ? 'background:#555; color:#aaa;' : ''; ?>"><?php echo $btn_text; ?></a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>

    <footer>
        &copy;<?php echo date("Y") > 2025 ? "2025-" . date("Y") : "2025"; ?> WRHU Radio Hofstra University. Written by
        Gregory Pocali for WRHU with assistance from Google Gemini 3.
    </footer>

    <!-- Large Preview Modal -->
    <div id="previewModal" class="modal" onclick="this.style.display='none'">
        <div class="modal-content preview-modal-content">
            <span class="close">&times;</span>
            <div id="previewContainer"></div>
        </div>
    </div>

    <!-- Event Listener Statistics Modal -->
    <div id="eventStatsModal" class="modal">
        <div class="modal-content event-stats-modal-content">
            <span class="close" id="eventStatsCloseBtn" onclick="closeEventStatsModal()">&times;</span>
            
            <div style="margin-bottom: 15px;">
                <div style="display:flex; align-items:center; gap:10px; margin-bottom:5px; flex-wrap:wrap;">
                    <h3 id="eventStatsTitle" style="margin:0; font-size:1.35rem; color:#fff;">Event Statistics</h3>
                    <span class="badge" style="background:#555; font-size:0.75rem; vertical-align:middle;">PAST EVENT</span>
                </div>
                <div id="eventStatsTime" style="color:#aaa; font-size:0.95rem;"></div>
                <div id="eventStatsTags" style="color:#888; font-size:0.85rem; margin-top:3px;"></div>
            </div>

            <!-- Stream Selector Bar -->
            <div style="margin-bottom: 15px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; border-bottom:1px solid #333; padding-bottom:12px;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <label style="font-size:0.8rem; color:#888; margin:0; font-weight:600; text-transform:uppercase;">Stream Channel:</label>
                    <div id="eventStatsStreamPills" class="stream-pill-group" style="display:flex; gap:6px; flex-wrap:wrap;">
                        <!-- Dynamically populated stream buttons -->
                    </div>
                </div>
                <div id="eventStatsDurationBadge" style="font-size:0.85rem; color:#4db8ff; font-weight:600;"></div>
            </div>

            <!-- Summary Metrics Bar -->
            <div class="metrics-row" style="background:#222; border-radius:6px; padding:12px 15px; display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:10px; border:1px solid #333; margin-bottom:15px; text-align:center;">
                <div>
                    <div style="font-size:0.75rem; color:#888; text-transform:uppercase;">Peak Listeners</div>
                    <div id="eventStatsPeak" style="font-size:1.6rem; font-weight:bold; color:#ff5555;">--</div>
                </div>
                <div>
                    <div style="font-size:0.75rem; color:#888; text-transform:uppercase;">Average Listeners</div>
                    <div id="eventStatsAvg" style="font-size:1.6rem; font-weight:bold; color:#4db8ff;">--</div>
                </div>
                <div>
                    <div style="font-size:0.75rem; color:#888; text-transform:uppercase;">Minimum Listeners</div>
                    <div id="eventStatsMin" style="font-size:1.6rem; font-weight:bold; color:#aaa;">--</div>
                </div>
                <div>
                    <div style="font-size:0.75rem; color:#888; text-transform:uppercase;">Data Points</div>
                    <div id="eventStatsPoints" style="font-size:1.6rem; font-weight:bold; color:#e0e0e0;">--</div>
                </div>
            </div>

            <!-- Chart Container -->
            <div style="position:relative; height:320px; background:#181818; border:1px solid #333; border-radius:6px; padding:10px;">
                <div id="eventStatsLoading" style="display:none; position:absolute; top:0; left:0; right:0; bottom:0; background:rgba(24,24,24,0.88); z-index:10; align-items:center; justify-content:center; flex-direction:column; gap:10px; border-radius:6px;">
                    <div class="stats-spinner"></div>
                    <span style="color:#aaa; font-size:0.9rem;">Fetching listener statistics from database...</span>
                </div>
                <div id="eventStatsEmpty" style="display:none; position:absolute; top:0; left:0; right:0; bottom:0; align-items:center; justify-content:center; color:#777; font-size:0.95rem; text-align:center; padding:20px; flex-direction:column;">
                    <i class="bi bi-info-circle" style="font-size:2rem; display:block; margin-bottom:8px; opacity:0.5;"></i>
                    <span>No listener statistics found in the database for this event time period.</span>
                </div>
                <canvas id="eventStatsChart" style="width:100%; height:100%;"></canvas>
            </div>
            <div style="margin-top:10px; font-size:0.75rem; color:#666; text-align:right;">
                Source: Station RRD Metrics Database &bull; Window bounded strictly to event duration
            </div>
        </div>
    </div>

    <style>
        .event-stats-modal-content {
            background-color: #1e1e1e;
            max-width: 850px;
            width: 90%;
            margin: 5% auto;
            border: 1px solid #333;
            border-radius: 8px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.7);
            padding: 24px;
        }
        .stream-pill {
            background: #2a2a2a;
            border: 1px solid #444;
            color: #bbb;
            padding: 4px 12px;
            border-radius: 14px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
        }
        .stream-pill:hover {
            background: #383838;
            color: #fff;
        }
        .stream-pill.active {
            background: #4db8ff;
            color: #000;
            border-color: #4db8ff;
        }
        .stats-spinner {
            width: 30px;
            height: 30px;
            border: 3px solid #333;
            border-top-color: #4db8ff;
            border-radius: 50%;
            animation: stats-spin 1s linear infinite;
        }
        @keyframes stats-spin {
            to { transform: rotate(360deg); }
        }
        .event-name-stats-clickable:hover {
            opacity: 0.85;
        }
    </style>

    <script>
        // Modal & Preview Handlers
        window.onclick = function (event) {
            if (event.target == document.getElementById('previewModal')) {
                document.getElementById('previewModal').style.display = 'none';
            }
            if (event.target == document.getElementById('eventStatsModal')) {
                closeEventStatsModal();
            }
        };

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                const previewModal = document.getElementById('previewModal');
                if (previewModal) previewModal.style.display = 'none';
                closeEventStatsModal();
            }
        });

        // Preview Logic
        function showPreview(url, type) {
            const container = document.getElementById('previewContainer');
            container.innerHTML = '';
            if (type.includes('image')) {
                container.innerHTML = '<img src="' + url + '" class="preview-media">';
            } else if (type.includes('video')) {
                container.innerHTML = '<video src="' + url + '" controls autoplay class="preview-media"></video>';
            }
            document.getElementById('previewModal').style.display = 'block';
        }

        // Listener Statistics Logic for Past Events
        let currentStatsEvent = null;
        let currentStatsStream = null;
        let eventStatsChartInstance = null;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str).replace(/[&<>"']/g, function (m) {
                return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
            });
        }
        function escapeJs(str) {
            if (!str) return '';
            return String(str).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
        }

        document.addEventListener('click', function (e) {
            const el = e.target.closest('.event-name-stats-clickable');
            if (el) {
                e.preventDefault();
                e.stopPropagation();
                openEventStats({
                    id: el.dataset.eventId,
                    name: el.dataset.eventName,
                    startTs: parseInt(el.dataset.startTs, 10),
                    endTs: parseInt(el.dataset.endTs, 10),
                    startDisplay: el.dataset.startDisplay,
                    endDisplay: el.dataset.endDisplay,
                    tags: el.dataset.tags || '',
                    tagNames: el.dataset.tagNames || ''
                });
            }
        });

        function openEventStats(eventData) {
            currentStatsEvent = eventData;

            // Extract tags specifically assigned to this event
            let rawTags = eventData.tags || eventData.tagNames || '';
            let eventTags = rawTags ? rawTags.split(',').map(s => s.trim()).filter(Boolean) : [];
            // Remove duplicates
            eventTags = [...new Set(eventTags)];
            currentStatsEvent.eventTags = eventTags;

            document.getElementById('eventStatsTitle').innerText = eventData.name;
            document.getElementById('eventStatsTime').innerText = eventData.startDisplay + ' – ' + eventData.endDisplay;
            document.getElementById('eventStatsTags').innerText = eventTags.length > 0 ? ('Tag(s): ' + eventTags.join(', ')) : '';

            const durSec = Math.max(0, eventData.endTs - eventData.startTs);
            const durHrs = Math.floor(durSec / 3600);
            const durMins = Math.floor((durSec % 3600) / 60);
            let durText = '';
            if (durHrs > 0) durText += durHrs + 'h ';
            if (durMins > 0 || durHrs === 0) durText += durMins + 'm';
            document.getElementById('eventStatsDurationBadge').innerText = 'Duration: ' + durText.trim();

            // If multiple tags are assigned, default to 'Total' (Total Listeners), otherwise the single tag
            let initialStream = '';
            if (eventTags.length > 1) {
                initialStream = 'Total';
            } else if (eventTags.length === 1) {
                initialStream = eventTags[0];
            }
            currentStatsStream = initialStream;

            document.getElementById('eventStatsModal').style.display = 'block';
            loadEventStats(currentStatsStream);
        }

        function closeEventStatsModal() {
            const modal = document.getElementById('eventStatsModal');
            if (modal) modal.style.display = 'none';
            if (eventStatsChartInstance) {
                eventStatsChartInstance.destroy();
                eventStatsChartInstance = null;
            }
            currentStatsEvent = null;
            currentStatsStream = null;
        }

        async function loadEventStats(stream) {
            if (!currentStatsEvent) return;
            currentStatsStream = stream;

            const loadingEl = document.getElementById('eventStatsLoading');
            const emptyEl = document.getElementById('eventStatsEmpty');
            const chartCanvas = document.getElementById('eventStatsChart');
            const pillsContainer = document.getElementById('eventStatsStreamPills');

            loadingEl.style.display = 'flex';
            emptyEl.style.display = 'none';

            document.getElementById('eventStatsPeak').innerText = '--';
            document.getElementById('eventStatsAvg').innerText = '--';
            document.getElementById('eventStatsMin').innerText = '--';
            document.getElementById('eventStatsPoints').innerText = '--';

            // Show ONLY the tags that were selected for this event
            const eventTags = currentStatsEvent.eventTags || [];
            if (eventTags.length === 0) {
                pillsContainer.innerHTML = '<span style="color:#888; font-size:0.85rem; font-style:italic;">No stream tags assigned</span>';
                loadingEl.style.display = 'none';
                emptyEl.innerHTML = '<i class="bi bi-info-circle" style="font-size:2rem; display:block; margin-bottom:8px; opacity:0.5;"></i>No stream tags are associated with this event.';
                emptyEl.style.display = 'flex';
                if (eventStatsChartInstance) {
                    eventStatsChartInstance.destroy();
                    eventStatsChartInstance = null;
                }
                return;
            }

            const isMultiTag = eventTags.length > 1;

            // Ensure currentStatsStream is valid
            if (isMultiTag) {
                if (!currentStatsStream || (!eventTags.includes(currentStatsStream) && currentStatsStream !== 'Total')) {
                    currentStatsStream = 'Total';
                }
            } else {
                if (!currentStatsStream || !eventTags.includes(currentStatsStream)) {
                    currentStatsStream = eventTags[0];
                }
            }

            // Render stream pills strictly for the selected tags of the event
            let pillsHtml = '';
            if (!isMultiTag) {
                // If only 1 tag was selected for this event, display it as an active badge
                pillsHtml = `<button type="button" class="stream-pill active" style="cursor:default;">${escapeHtml(eventTags[0])}</button>`;
            } else {
                // Multiple tags were selected: render 'Total Listeners' button PLUS each selected tag
                const totalActiveClass = (currentStatsStream === 'Total') ? ' active' : '';
                pillsHtml += `<button type="button" class="stream-pill${totalActiveClass}" onclick="loadEventStats('Total')">Total Listeners</button>`;
                eventTags.forEach(t => {
                    const activeClass = (t === currentStatsStream) ? ' active' : '';
                    pillsHtml += `<button type="button" class="stream-pill${activeClass}" onclick="loadEventStats('${escapeJs(t)}')">${escapeHtml(t)}</button>`;
                });
            }
            pillsContainer.innerHTML = pillsHtml;

            try {
                let url = '';
                if (currentStatsStream === 'Total') {
                    const tagsParam = eventTags.join(',');
                    url = `api_graph_data.php?s=Total&tags=${encodeURIComponent(tagsParam)}&n=Global&start=${currentStatsEvent.startTs}&end=${currentStatsEvent.endTs}&nocache=${Date.now()}`;
                } else {
                    url = `api_graph_data.php?s=${encodeURIComponent(currentStatsStream)}&n=Global&start=${currentStatsEvent.startTs}&end=${currentStatsEvent.endTs}&nocache=${Date.now()}`;
                }

                const response = await fetch(url);
                if (!response.ok) throw new Error('Network response was not ok');
                const data = await response.json();

                if (data.error && (!data.datasets || data.datasets.length === 0)) {
                    throw new Error(data.error);
                }

                // Strictly bound data points between startTs and endTs
                const startMs = currentStatsEvent.startTs * 1000;
                const endMs = currentStatsEvent.endTs * 1000;

                const filteredLabels = [];
                const filteredDatasets = (data.datasets || []).map(ds => ({
                    label: ds.label,
                    data: []
                }));

                if (data.labels && data.labels.length > 0) {
                    data.labels.forEach((t, idx) => {
                        if (t >= startMs && t <= endMs) {
                            filteredLabels.push(t);
                            filteredDatasets.forEach((fds, dIdx) => {
                                const val = (data.datasets[dIdx] && data.datasets[dIdx].data) ? data.datasets[dIdx].data[idx] : null;
                                fds.data.push(val);
                            });
                        }
                    });
                }

                const totalPoints = filteredLabels.length;
                const isTotal = (currentStatsStream === 'Total');

                // Extract valid series points
                let avgValues = [];
                let peakValues = [];

                if (isTotal) {
                    const totalPeakDs = filteredDatasets.find(ds => ds.label === 'Total Peak');
                    peakValues = totalPeakDs ? totalPeakDs.data.filter(v => typeof v === 'number' && !isNaN(v)) : [];

                    const totalAvgDs = filteredDatasets.find(ds => ds.label === 'Total Average');
                    if (totalAvgDs) {
                        avgValues = totalAvgDs.data.filter(v => typeof v === 'number' && !isNaN(v));
                    } else {
                        // Sum tag averages at each timestamp
                        const tagDs = filteredDatasets.filter(ds => ds.label !== 'Total Peak' && ds.label !== 'Total Average');
                        for (let i = 0; i < totalPoints; i++) {
                            let sum = 0;
                            let hasVal = false;
                            tagDs.forEach(ds => {
                                if (typeof ds.data[i] === 'number') {
                                    sum += ds.data[i];
                                    hasVal = true;
                                }
                            });
                            if (hasVal) avgValues.push(sum);
                        }
                    }
                } else {
                    const peakDs = filteredDatasets.find(ds => ds.label === 'Peak');
                    peakValues = peakDs ? peakDs.data.filter(v => typeof v === 'number' && !isNaN(v)) : [];

                    const avgDs = filteredDatasets.find(ds => ds.label === 'Average') || filteredDatasets[0];
                    avgValues = avgDs ? avgDs.data.filter(v => typeof v === 'number' && !isNaN(v)) : [];
                }

                if (avgValues.length === 0 && peakValues.length === 0 && (data.max_listeners === null || data.max_listeners === undefined)) {
                    emptyEl.style.display = 'flex';
                    if (eventStatsChartInstance) {
                        eventStatsChartInstance.destroy();
                        eventStatsChartInstance = null;
                    }
                    loadingEl.style.display = 'none';
                    return;
                }

                // Peak listeners: true MAX value with ZERO averaging
                // Priority:
                // 1) data.max_listeners from RRDTool VDEF MAXIMUM calculation
                // 2) Math.max of raw Peak / Total Peak dataset points (MAX consolidation)
                // 3) Math.max of raw Average points (fallback)
                let peak = null;
                if (data.max_listeners !== null && data.max_listeners !== undefined && !isNaN(data.max_listeners)) {
                    peak = Number(data.max_listeners);
                } else if (peakValues.length > 0) {
                    peak = Math.max(...peakValues);
                } else if (avgValues.length > 0) {
                    peak = Math.max(...avgValues);
                }

                let min = avgValues.length > 0 ? Math.min(...avgValues) : 0;
                let avg = avgValues.length > 0 ? (avgValues.reduce((a, b) => a + b, 0) / avgValues.length) : 0;

                document.getElementById('eventStatsPeak').innerText = (peak !== null) ? Math.ceil(peak).toLocaleString() : '--';
                document.getElementById('eventStatsAvg').innerText = (avgValues.length > 0) ? (Math.round(avg * 10) / 10).toLocaleString() : '--';
                document.getElementById('eventStatsMin').innerText = (avgValues.length > 0) ? Math.floor(min).toLocaleString() : '--';
                document.getElementById('eventStatsPoints').innerText = totalPoints.toLocaleString();

                // Prepare Chart.js
                if (eventStatsChartInstance) {
                    eventStatsChartInstance.destroy();
                    eventStatsChartInstance = null;
                }

                let datasetsToDraw = filteredDatasets;
                if (isTotal) {
                    // For stacked aggregate visual, exclude the calculation totals from drawing so individual channels stack cleanly
                    datasetsToDraw = filteredDatasets.filter(ds => ds.label !== 'Total Peak' && ds.label !== 'Total Average');
                }

                const colors = ['#4db8ff', '#2ecc71', '#ff9800', '#e91e63', '#9c27b0'];
                const chartDatasets = datasetsToDraw.map((ds, index) => {
                    const isPeak = (ds.label === 'Peak');
                    const color = isTotal ? colors[index % colors.length] : (isPeak ? '#ff5555' : '#4db8ff');
                    return {
                        label: isTotal ? ds.label : (isPeak ? 'Peak (Max)' : 'Average'),
                        data: ds.data,
                        borderColor: color,
                        backgroundColor: isTotal ? (color + '33') : (isPeak ? 'rgba(255, 85, 85, 0.08)' : 'rgba(77, 184, 255, 0.2)'),
                        fill: isTotal || !isPeak,
                        borderWidth: 2,
                        pointRadius: totalPoints <= 25 ? 3 : 0,
                        pointHoverRadius: 5,
                        tension: 0.2
                    };
                });

                const ctx = chartCanvas.getContext('2d');
                eventStatsChartInstance = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: filteredLabels.map(t => {
                            const d = new Date(t);
                            return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                        }),
                        datasets: chartDatasets
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        scales: {
                            x: {
                                grid: { color: 'rgba(255,255,255,0.05)' },
                                ticks: { color: '#888', maxTicksLimit: 8 }
                            },
                            y: {
                                beginAtZero: true,
                                grid: { color: 'rgba(255,255,255,0.07)' },
                                ticks: { color: '#888', precision: 0 },
                                stacked: isTotal
                            }
                        },
                        plugins: {
                            legend: {
                                display: true,
                                labels: { color: '#ccc', boxWidth: 12 }
                            },
                            tooltip: {
                                mode: 'index',
                                intersect: false
                            }
                        },
                        interaction: {
                            mode: 'nearest',
                            axis: 'x',
                            intersect: false
                        }
                    }
                });

            } catch (err) {
                console.error('Error loading event stats:', err);
                emptyEl.innerHTML = `<i class="bi bi-info-circle" style="font-size:2rem; display:block; margin-bottom:8px; opacity:0.5;"></i>No listener statistics found in the database for this event time period.<br><small style="color:#666;">(${err.message || 'No data recorded'})</small>`;
                emptyEl.style.display = 'flex';
                if (eventStatsChartInstance) {
                    eventStatsChartInstance.destroy();
                    eventStatsChartInstance = null;
                }
            } finally {
                loadingEl.style.display = 'none';
            }
        }

        // Live Monitor Per-Tag Next-Event Countdown (Temporal + Intl.DurationFormat with fallback)
        (async function initMonitorCountdowns() {
            const clientAnchorMs = Date.now();
            const monitorEl = document.querySelector('.live-monitor[data-server-now]');
            const countdownEls = Array.from(document.querySelectorAll('.monitor-countdown[data-countdown-target]'));
            if (!monitorEl || countdownEls.length === 0) {
                return;
            }

            const stationTz = 'America/New_York';
            const serverNowIso = monitorEl.dataset.serverNow || '';

            if (typeof globalThis.Temporal === 'undefined') {
                try {
                    const mod = await import('https://esm.sh/temporal-polyfill');
                    if (mod && mod.Temporal) {
                        globalThis.Temporal = mod.Temporal;
                    }
                } catch (err) {
                    // Offline or restricted environments fall back cleanly below.
                }
            }

            const hasTemporal = typeof globalThis.Temporal !== 'undefined';
            let clockOffsetMs = 0;
            if (serverNowIso) {
                if (hasTemporal) {
                    try {
                        clockOffsetMs = Temporal.Instant.from(serverNowIso).epochMilliseconds - clientAnchorMs;
                    } catch (e) {
                        clockOffsetMs = 0;
                    }
                } else {
                    const parsedMs = Date.parse(serverNowIso);
                    if (Number.isFinite(parsedMs)) {
                        clockOffsetMs = parsedMs - clientAnchorMs;
                    }
                }
            }

            const durationFormatOpts = {
                style: 'digital',
                days: 'narrow',
                hours: '2-digit',
                hoursDisplay: 'always',
                minutes: '2-digit',
                seconds: '2-digit'
            };
            const durationFormatter = (typeof Intl !== 'undefined' && typeof Intl.DurationFormat === 'function')
                ? new Intl.DurationFormat('en-US', durationFormatOpts)
                : null;

            function pad2(n) {
                return String(Math.max(0, n)).padStart(2, '0');
            }

            function formatPlainParts(days, hours, minutes, seconds) {
                if (durationFormatter) {
                    return durationFormatter.format({ days, hours, minutes, seconds });
                }
                const hhmmss = `${pad2(hours)}:${pad2(minutes)}:${pad2(seconds)}`;
                return days > 0 ? `${days}d, ${hhmmss}` : hhmmss;
            }

            function buildIsoDuration(days, hours, minutes, seconds) {
                let iso = 'P';
                if (days > 0) {
                    iso += `${days}D`;
                }
                if (hours > 0 || minutes > 0 || seconds > 0) {
                    iso += 'T';
                    if (hours > 0) iso += `${hours}H`;
                    if (minutes > 0) iso += `${minutes}M`;
                    if (seconds > 0) iso += `${seconds}S`;
                }
                return iso === 'P' ? 'PT0S' : iso;
            }

            const targets = countdownEls.map(el => {
                const targetIso = el.dataset.countdownTarget || '';
                const zeroText = el.dataset.zeroText || 'Starting now';
                let targetZdt = null;
                if (hasTemporal && targetIso) {
                    try {
                        targetZdt = Temporal.Instant.from(targetIso).toZonedDateTimeISO(stationTz);
                    } catch (e) {
                        targetZdt = null;
                    }
                }
                const targetEpochMs = Date.parse(targetIso);
                return { el, targetZdt, targetEpochMs, zeroText };
            }).filter(item => item.targetZdt !== null || Number.isFinite(item.targetEpochMs));

            if (targets.length === 0) {
                return;
            }

            const fiveMinDuration = hasTemporal ? Temporal.Duration.from({ minutes: 5 }) : null;
            let reloadScheduled = false;

            function scheduleCountdownReload() {
                if (reloadScheduled) {
                    return;
                }
                reloadScheduled = true;
                setTimeout(function attemptReload() {
                    if (typeof isDashboardBusy === 'function' && isDashboardBusy()) {
                        setTimeout(attemptReload, 5000);
                        return;
                    }
                    window.location.reload();
                }, 1500);
            }

            function updateCountdowns() {
                const syncedNowMs = Date.now() + clockOffsetMs;
                const nowZdt = hasTemporal
                    ? Temporal.Instant.fromEpochMilliseconds(Math.trunc(syncedNowMs)).toZonedDateTimeISO(stationTz)
                    : null;

                for (const entry of targets) {
                    const { el } = entry;
                    if (nowZdt && entry.targetZdt) {
                        if (Temporal.ZonedDateTime.compare(nowZdt, entry.targetZdt) >= 0) {
                            el.textContent = entry.zeroText;
                            el.dateTime = 'PT0S';
                            el.classList.remove('is-soon');
                            el.classList.add('is-starting');
                            scheduleCountdownReload();
                            continue;
                        }

                        const remaining = nowZdt.until(entry.targetZdt, {
                            largestUnit: 'day',
                            smallestUnit: 'second',
                            roundingMode: 'ceil'
                        });

                        if (remaining.sign <= 0) {
                            el.textContent = entry.zeroText;
                            el.dateTime = 'PT0S';
                            el.classList.remove('is-soon');
                            el.classList.add('is-starting');
                            scheduleCountdownReload();
                            continue;
                        }

                        el.textContent = durationFormatter
                            ? durationFormatter.format(remaining)
                            : formatPlainParts(remaining.days, remaining.hours, remaining.minutes, remaining.seconds);
                        el.dateTime = remaining.toString();

                        const isSoon = Temporal.Duration.compare(remaining, fiveMinDuration, { relativeTo: nowZdt }) <= 0;
                        el.classList.remove('is-starting');
                        el.classList.toggle('is-soon', isSoon);
                    } else if (Number.isFinite(entry.targetEpochMs)) {
                        const remSeconds = Math.ceil((entry.targetEpochMs - syncedNowMs) / 1000);
                        if (remSeconds <= 0) {
                            el.textContent = entry.zeroText;
                            el.dateTime = 'PT0S';
                            el.classList.remove('is-soon');
                            el.classList.add('is-starting');
                            scheduleCountdownReload();
                            continue;
                        }

                        const days = Math.floor(remSeconds / 86400);
                        const rem = remSeconds % 86400;
                        const hours = Math.floor(rem / 3600);
                        const minutes = Math.floor((rem % 3600) / 60);
                        const seconds = rem % 60;

                        el.textContent = formatPlainParts(days, hours, minutes, seconds);
                        el.dateTime = buildIsoDuration(days, hours, minutes, seconds);
                        el.classList.remove('is-starting');
                        el.classList.toggle('is-soon', remSeconds <= 300);
                    }
                }
            }

            updateCountdowns();
            setInterval(updateCountdowns, 1000);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) {
                    updateCountdowns();
                }
            });
        })();
    </script>
</body>

</html>