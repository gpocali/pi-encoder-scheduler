<?php
require_once 'auth.php';
require_once '../db_connect.php';
date_default_timezone_set('America/New_York');

/**
 * Checks whether a recurring series has at least one scheduled occurrence
 * within an inclusive local date range [rangeStart, rangeEnd] (Y-m-d).
 */
function recurringSeriesHasOccurrenceInRange(array $seriesRow, string $rangeStart, string $rangeEnd): bool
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
        $tzLocal = new DateTimeZone('America/New_York');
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
 * Computes how a recurring series should be deleted or ended while preserving past history.
 */
function computeRecurringDeletePlan(array $seriesRow, string $eventStartUtc, string $todayLocal): array
{
    $tzUtc = new DateTimeZone('UTC');
    $tzLocal = new DateTimeZone('America/New_York');

    $targetStartDate = (new DateTime($eventStartUtc, $tzUtc))->setTimezone($tzLocal)->format('Y-m-d');
    if ($targetStartDate < $todayLocal) {
        $targetStartDate = $todayLocal;
    }

    $yesterdayLocal = (new DateTime($todayLocal, $tzLocal))->modify('-1 day')->format('Y-m-d');
    $newEndDate = (new DateTime($targetStartDate, $tzLocal))->modify('-1 day')->format('Y-m-d');

    if (!empty($seriesRow['end_date']) && $newEndDate > $seriesRow['end_date']) {
        $newEndDate = (string) $seriesRow['end_date'];
    }

    if ($newEndDate >= $todayLocal && !recurringSeriesHasOccurrenceInRange($seriesRow, $todayLocal, $newEndDate)) {
        $newEndDate = $yesterdayLocal;
    }

    $afterNewEndDate = (new DateTime($newEndDate, $tzLocal))->modify('+1 day')->format('Y-m-d');
    $cutoffDate = min($targetStartDate, $afterNewEndDate);
    $cutoffUtc = (new DateTime($cutoffDate . ' 00:00:00', $tzLocal))->setTimezone($tzUtc)->format('Y-m-d H:i:s');

    $hasHistory = recurringSeriesHasOccurrenceInRange($seriesRow, (string) ($seriesRow['start_date'] ?? ''), $newEndDate);

    return [
        'target_start_date' => $targetStartDate,
        'new_end_date'      => $newEndDate,
        'cutoff_utc'        => $cutoffUtc,
        'hard_delete'       => !$hasHistory,
    ];
}

if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit;
}

$event_id_param = $_GET['id'];
$event = null;
$is_generated = false;

if (strpos($event_id_param, 'recur_') === 0) {
    // Generated Instance: recur_{id}_{timestamp}
    $parts = explode('_', $event_id_param);
    $recur_id = (int) $parts[1];
    $ts = isset($parts[2]) ? (int) $parts[2] : 0;

    $stmt = $pdo->prepare("SELECT * FROM recurring_events WHERE id = ?");
    $stmt->execute([$recur_id]);
    $recur_row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($recur_row) {
        $is_generated = true;
        // Construct fake event
        if ($ts == 0) {
            // Series Edit Mode: Use original series start
            // recur_row start_time/date are Local
            $local_dt = new DateTime($recur_row['start_date'] . ' ' . $recur_row['start_time'], new DateTimeZone('America/New_York'));
            $start_dt = clone $local_dt;
            $start_dt->setTimezone(new DateTimeZone('UTC'));
        } else {
            $start_dt = new DateTime('@' . $ts); // UTC timestamp
            $start_dt->setTimezone(new DateTimeZone('UTC'));
        }

        $end_dt = clone $start_dt;
        $end_dt->modify("+{$recur_row['duration']} seconds");

        $event = [
            'id' => $event_id_param, // Keep the string ID
            'event_name' => $recur_row['event_name'],
            'start_time' => $start_dt->format('Y-m-d H:i:s'),
            'end_time' => $end_dt->format('Y-m-d H:i:s'),
            'asset_id' => $recur_row['asset_id'],
            'priority' => $recur_row['priority'],
            'recurring_event_id' => $recur_id,
            'parent_event_id' => null, // It's a series itself
            'tag_id' => null // Will fetch tags below
        ];

        // Fetch Tags for Recurring
        $stmt_tags = $pdo->prepare("SELECT tag_id FROM recurring_event_tags WHERE recurring_event_id = ?");
        $stmt_tags->execute([$recur_id]);
        $current_tag_ids = $stmt_tags->fetchAll(PDO::FETCH_COLUMN);
    }
} else {
    // Standard Event
    $event_id = (int) $event_id_param;
    $stmt = $pdo->prepare("SELECT * FROM events WHERE id = ?");
    $stmt->execute([$event_id]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($event) {
        // Fetch Current Tags
        $stmt_tags = $pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ?");
        $stmt_tags->execute([$event_id]);
        $current_tag_ids = $stmt_tags->fetchAll(PDO::FETCH_COLUMN);

        // Fallback for legacy
        if (empty($current_tag_ids) && $event['tag_id']) {
            $current_tag_ids[] = $event['tag_id'];
        }
    }
}

if (!$event) {
    die("Event not found.");
}

// Initialize Recurrence Variables
$recurrence = 'none';
$recur_days = [];
$recur_until = '';
$recur_forever = false;
$series_row = null;

if ($is_generated && isset($recur_row)) {
    // Already fetched in $recur_row at top
    $series_row = $recur_row;
} elseif (!empty($event['recurring_event_id'])) {
    // Fetch Series Data
    $stmt_ser = $pdo->prepare("SELECT * FROM recurring_events WHERE id = ?");
    $stmt_ser->execute([$event['recurring_event_id']]);
    $series_row = $stmt_ser->fetch(PDO::FETCH_ASSOC);
}

if ($series_row) {
    $recurrence = $series_row['recurrence_type'];
    $recur_days = ($series_row['recurrence_days'] !== null && $series_row['recurrence_days'] !== '')
        ? explode(',', $series_row['recurrence_days'])
        : [];
    $recur_until = $series_row['end_date'];
    $recur_forever = is_null($series_row['end_date']);
}

// Check Permission
$has_permission = false;
$user_id = $_SESSION['user_id'];
$allowed_tag_ids = [];

if (is_admin() || has_role('user')) {
    $stmt = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name");
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_column($tags, 'id');
    $has_permission = true;
} else {
    $stmt = $pdo->prepare("SELECT t.id, t.tag_name FROM tags t JOIN user_tags ut ON t.id = ut.tag_id WHERE ut.user_id = ? ORDER BY t.tag_name");
    $stmt->execute([$user_id]);
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_column($tags, 'id');

    foreach ($current_tag_ids as $tid) {
        if (in_array($tid, $allowed_tag_ids)) {
            $has_permission = true;
            break;
        }
    }
}

if (!$has_permission) {
    die("You do not have permission to edit events for these tags.");
}

// Prepare Back Params and Form Action Query
$is_edit = true;
$back_params = $_GET;
unset($back_params['id'], $back_params['updated']);
$back_query = http_build_query($back_params);

$form_action_params = $_GET;
unset($form_action_params['updated']);
$form_action_query = http_build_query($form_action_params);

// Check if Series
$is_series = false;
$parent_id = null;
if ($is_generated || !empty($event['recurring_event_id'])) {
    $is_series = true;
} else {
    // Check legacy parent/child (should be rare now if we migrate, but keep for safety)
    if (!empty($event['parent_event_id'])) {
        $is_series = true;
        $parent_id = $event['parent_event_id'];
    } else {
        // Check if I am a parent (legacy)
        $stmt_children = $pdo->prepare("SELECT COUNT(*) FROM events WHERE parent_event_id = ?");
        $stmt_children->execute([isset($event['id']) && is_numeric($event['id']) ? $event['id'] : 0]);
        if ($stmt_children->fetchColumn() > 0) {
            $is_series = true;
            $parent_id = $event['id'];
        }
    }
}

// Compute Read-Only Status before POST handling so ended events/series are protected server-side
$end_check = new DateTime($event['end_time'], new DateTimeZone('UTC'));
$now_check = new DateTime('now', new DateTimeZone('UTC'));

if ($series_row) {
    // Recurring Event: Read-only only if the series has ended
    if (is_null($series_row['end_date']) || $series_row['end_date'] === '') {
        $is_read_only = false;
    } elseif ($series_row['end_date'] < $series_row['start_date']) {
        $is_read_only = true;
    } else {
        // Series ends at the end of the end_date day in local time
        $series_end = new DateTime($series_row['end_date'] . ' 23:59:59', new DateTimeZone('America/New_York'));
        $series_end->setTimezone(new DateTimeZone('UTC'));
        $is_read_only = ($series_end < $now_check);
    }
} elseif ($is_series && !empty($parent_id)) {
    // Legacy parent_event_id series: read-only if no future occurrences remain
    $stmt_rem = $pdo->prepare("SELECT MAX(end_time) FROM events WHERE id = ? OR parent_event_id = ?");
    $stmt_rem->execute([$parent_id, $parent_id]);
    $max_end = $stmt_rem->fetchColumn();
    $is_read_only = $max_end ? (new DateTime($max_end, new DateTimeZone('UTC')) < $now_check) : true;
} else {
    // One-Off Event: Read-only if the specific event has passed
    $is_read_only = ($end_check < $now_check);
}

$errors = [];
$success_message = (isset($_GET['updated']) && $_GET['updated'] === '1') ? "Event updated successfully." : '';

// Handle Update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'update_event') {
    if ($is_read_only) {
        $errors[] = "This event has already ended and cannot be modified.";
    }

    $event_name = trim($_POST['event_name'] ?? '');
    $start_date = $_POST['start_date'] ?? '';
    $start_time_val = $_POST['start_time'] ?? '';
    $end_time_val = $_POST['end_time'] ?? '';
    $priority = (int) ($_POST['priority'] ?? 0);
    if (!in_array($priority, [0, 1, 2, 3], true)) {
        $priority = 0;
    }
    $asset_id = (int) ($_POST['existing_asset_id'] ?? 0);
    $update_scope = $_POST['update_scope'] ?? 'future'; // Default to future (safe split) logic

    if ($is_series) {
        // ENFORCE SAFETY:
        // 1. Always use 'future' (Split Series) logic to preserve history.
        $update_scope = 'future';

        // 2. Prevent backdating into the past. 
        // If Start Date is in the past, move it to Today.
        // This ensures the "Old" series ends yesterday, and the "New" series starts Today.
        $today = date('Y-m-d');
        if ($start_date !== '' && $start_date < $today) {
            $start_date = $today;
            // We don't warn the user, just do it (as requested).
        }
    }
    $selected_tag_ids = $_POST['tag_ids'] ?? [];

    // Recurrence Params
    $recurrence = $_POST['recurrence'] ?? 'none';
    $recur_until = $_POST['recur_until'] ?? '';
    $recur_forever = isset($_POST['recur_forever']);
    $raw_recur_days = isset($_POST['recur_days']) && is_array($_POST['recur_days']) ? $_POST['recur_days'] : [];
    $valid_days = ['0', '1', '2', '3', '4', '5', '6'];
    $recur_days = array_values(array_unique(array_filter(array_map('strval', $raw_recur_days), function ($d) use ($valid_days) {
        return in_array($d, $valid_days, true);
    })));
    sort($recur_days, SORT_NUMERIC);
    $recur_days_str = ($recurrence === 'weekly') ? implode(',', $recur_days) : '';

    error_log("Edit Event POST: " . print_r($_POST, true));
    error_log("Recurrence: $recurrence, Days: $recur_days_str, Scope: $update_scope");

    if ($recur_forever || empty($recur_until)) {
        $recur_until = null;
    }

    if (empty($event_name))
        $errors[] = "Event name is required.";
    if (empty($start_date) || empty($start_time_val) || empty($end_time_val))
        $errors[] = "Start date, start time, and end time are required.";
    if (empty($selected_tag_ids))
        $errors[] = "At least one tag is required.";
    foreach ($selected_tag_ids as $tid) {
        if (!in_array($tid, $allowed_tag_ids)) {
            $errors[] = "Invalid tag selected: $tid";
            break;
        }
    }
    if ($recurrence === 'weekly' && empty($recur_days)) {
        $errors[] = "Please select at least one day of the week for weekly recurrence.";
    }
    if ($recurrence !== 'none' && $recur_until !== null && $start_date !== '' && $recur_until < $start_date) {
        $errors[] = "Repeat Until date cannot be before Start Date.";
    }

    if (!empty($start_date) && !empty($start_time_val) && !empty($end_time_val)) {
        $start_dt = new DateTime("$start_date $start_time_val");
        $end_dt = new DateTime("$start_date $end_time_val");
        if ($end_dt <= $start_dt) {
            $end_dt->modify('+1 day');
        }
    }

    if ($asset_id <= 0) {
        $errors[] = "Please select an asset.";
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $start_utc = (clone $start_dt)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $end_utc = (clone $end_dt)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $duration = $end_dt->getTimestamp() - $start_dt->getTimestamp();
            $redirect_event_id = $event_id_param;

            if ($is_series) {
                // RECURRING EVENT UPDATE
                $recur_id = $event['recurring_event_id'] ?? null;

                if ($update_scope == 'only_this') {
                    // Create Exception
                    $original_start = $event['start_time']; // This is the time of the instance we clicked

                    $sql_ex = "INSERT INTO events (event_name, start_time, end_time, asset_id, priority, recurring_event_id, original_start_time, is_exception) VALUES (?, ?, ?, ?, ?, ?, ?, 1)";
                    $stmt_ex = $pdo->prepare($sql_ex);
                    $stmt_ex->execute([$event_name, $start_utc, $end_utc, $asset_id, $priority, $recur_id, $original_start]);
                    $new_event_id = $pdo->lastInsertId();

                    // Tags
                    $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                    foreach ($selected_tag_ids as $tid) {
                        $stmt_et->execute([$new_event_id, $tid]);
                    }
                    $redirect_event_id = (string) $new_event_id;

                } elseif ($update_scope == 'future') {
                    // Split Series
                    // 1. End current series at yesterday (or just before this event)
                    $today = date('Y-m-d');
                    $yesterday = (new DateTime($today))->modify('-1 day')->format('Y-m-d');
                    $split_date = new DateTime($start_date);
                    $split_date->modify('-1 day');
                    $new_end_date = $split_date->format('Y-m-d');

                    if (!empty($recur_id) && $series_row) {
                        if ($new_end_date < $series_row['start_date'] && $new_end_date > $yesterday) {
                            $new_end_date = $yesterday;
                        }
                        if (!is_null($series_row['end_date']) && $series_row['end_date'] !== '' && $new_end_date > $series_row['end_date']) {
                            $new_end_date = $series_row['end_date'];
                        }

                        $stmt_upd = $pdo->prepare("UPDATE recurring_events SET end_date = ? WHERE id = ?");
                        $stmt_upd->execute([$new_end_date, $recur_id]);
                    } elseif (!empty($parent_id)) {
                        // Legacy parent_event_id series: remove future occurrences from split date onward
                        $cutoff_utc = (new DateTime($start_date . ' 00:00:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        $stmt_del_legacy = $pdo->prepare("DELETE FROM events WHERE (id = ? OR parent_event_id = ?) AND start_time >= ?");
                        $stmt_del_legacy->execute([$parent_id, $parent_id, $cutoff_utc]);
                    }

                    if ($recurrence == 'none') {
                        // Create One-off
                        // Legacy tag_id required
                        $primary_tag = $selected_tag_ids[0];
                        $sql_one = "INSERT INTO events (event_name, start_time, end_time, asset_id, priority, tag_id) VALUES (?, ?, ?, ?, ?, ?)";
                        $stmt_one = $pdo->prepare($sql_one);
                        $stmt_one->execute([$event_name, $start_utc, $end_utc, $asset_id, $priority, $primary_tag]);
                        $new_id = $pdo->lastInsertId();

                        // Tags
                        $stmt_tags = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_tags->execute([$new_id, $tid]);
                        }
                        $redirect_event_id = (string) $new_id;
                    } else {
                        // 2. Create NEW recurring series starting on $start_date
                        $sql_new = "INSERT INTO recurring_events (event_name, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority, parent_event_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                        $stmt_new = $pdo->prepare($sql_new);
                        $stmt_new->execute([
                            $event_name,
                            $start_time_val,
                            $duration,
                            $start_date,
                            $recur_until, // New end date
                            $recurrence, // New type
                            $recur_days_str, // New days
                            $asset_id,
                            $priority,
                            !empty($recur_id) ? $recur_id : null // Link to old series
                        ]);
                        $new_recur_id = $pdo->lastInsertId();

                        // Tags
                        $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_ret->execute([$new_recur_id, $tid]);
                        }
                        $redirect_event_id = 'recur_' . $new_recur_id . '_0';
                    }
                } elseif ($update_scope == 'all') {
                    if ($recurrence == 'none') {
                        // Create One-off
                        // Legacy tag_id required
                        $primary_tag = $selected_tag_ids[0];
                        $sql_one = "INSERT INTO events (event_name, start_time, end_time, asset_id, priority, tag_id) VALUES (?, ?, ?, ?, ?, ?)";
                        $stmt_one = $pdo->prepare($sql_one);
                        $stmt_one->execute([$event_name, $start_utc, $end_utc, $asset_id, $priority, $primary_tag]);
                        $new_id = $pdo->lastInsertId();

                        $stmt_tags = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_tags->execute([$new_id, $tid]);
                        }
                        $redirect_event_id = (string) $new_id;
                    } else {
                        // Update Entire Series
                        $sql_upd = "UPDATE recurring_events SET 
                                    event_name = ?, 
                                    start_time = ?, 
                                    duration = ?, 
                                    start_date = ?,
                                    end_date = ?, 
                                    recurrence_type = ?, 
                                    recurrence_days = ?, 
                                    asset_id = ?, 
                                    priority = ? 
                                    WHERE id = ?";
                        $stmt_upd = $pdo->prepare($sql_upd);
                        $stmt_upd->execute([
                            $event_name,
                            $start_time_val,
                            $duration,
                            $start_date,
                            $recur_until,
                            $recurrence,
                            $recur_days_str,
                            $asset_id,
                            $priority,
                            $recur_id
                        ]);

                        // Update Tags
                        $pdo->prepare("DELETE FROM recurring_event_tags WHERE recurring_event_id = ?")->execute([$recur_id]);
                        $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_ret->execute([$recur_id, $tid]);
                        }
                        $redirect_event_id = 'recur_' . $recur_id . '_0';
                    }
                }

            } else {
                if ($recurrence !== 'none') {
                    // Convert one-off event into a recurring series
                    $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$event_id]);

                    $sql_new = "INSERT INTO recurring_events (event_name, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt_new = $pdo->prepare($sql_new);
                    $stmt_new->execute([
                        $event_name,
                        $start_time_val,
                        $duration,
                        $start_date,
                        $recur_until,
                        $recurrence,
                        $recur_days_str,
                        $asset_id,
                        $priority
                    ]);
                    $new_recur_id = $pdo->lastInsertId();

                    $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                    foreach ($selected_tag_ids as $tid) {
                        $stmt_ret->execute([$new_recur_id, $tid]);
                    }
                    $redirect_event_id = 'recur_' . $new_recur_id . '_0';
                } else {
                    // ONE-OFF EVENT UPDATE (Standard)
                    // Legacy tag_id required
                    $primary_tag = $selected_tag_ids[0];
                    $sql_upd = "UPDATE events SET 
                                event_name = ?, 
                                asset_id = ?, 
                                priority = ?,
                                start_time = ?,
                                end_time = ?,
                                tag_id = ?
                                WHERE id = ?";
                    $stmt_upd = $pdo->prepare($sql_upd);
                    $stmt_upd->execute([$event_name, $asset_id, $priority, $start_utc, $end_utc, $primary_tag, $event_id]);

                    // Update Tags
                    $pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$event_id]);
                    $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                    foreach ($selected_tag_ids as $tag_id) {
                        $stmt_et->execute([$event_id, $tag_id]);
                    }
                    $redirect_event_id = (string) $event_id;
                }
            }

            $pdo->commit();

            // Redirect (PRG) to the updated/new event so repeated saves or refreshes cannot duplicate the old split
            $redirect_params = $back_params;
            $redirect_params['id'] = $redirect_event_id;
            $redirect_params['updated'] = '1';
            header("Location: edit_event.php?" . http_build_query($redirect_params));
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = "Database Error: " . $e->getMessage();
        }
    }
}

// Handle Delete
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'delete_event') {
    if ($is_read_only) {
        $errors[] = "This event has already ended and cannot be deleted.";
    } else {
        try {
            $pdo->beginTransaction();

            if ($is_generated && $series_row) {
                $recur_id = (int) $series_row['id'];
                $plan = computeRecurringDeletePlan($series_row, $event['start_time'], date('Y-m-d'));

                // Remove future exception rows for this series before ending or deleting it.
                $stmt_del_ex = $pdo->prepare("DELETE FROM events WHERE recurring_event_id = ? AND is_exception = 1 AND (start_time >= ? OR original_start_time >= ?)");
                $stmt_del_ex->execute([$recur_id, $plan['cutoff_utc'], $plan['cutoff_utc']]);

                if ($plan['hard_delete']) {
                    $pdo->prepare("DELETE FROM recurring_events WHERE id = ?")->execute([$recur_id]);
                } else {
                    $stmt_upd = $pdo->prepare("UPDATE recurring_events SET end_date = ? WHERE id = ?");
                    $stmt_upd->execute([$plan['new_end_date'], $recur_id]);
                }
            } elseif (!$is_generated && !empty($event['is_exception'])) {
                $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$event_id]);
            } elseif ($is_series && !empty($parent_id)) {
                $tz_utc = new DateTimeZone('UTC');
                $tz_local = new DateTimeZone('America/New_York');
                $today_local = date('Y-m-d');
                $target_start_date = (new DateTime($event['start_time'], $tz_utc))->setTimezone($tz_local)->format('Y-m-d');
                if ($target_start_date < $today_local) {
                    $target_start_date = $today_local;
                }
                $cutoff_utc = (new DateTime($target_start_date . ' 00:00:00', $tz_local))->setTimezone($tz_utc)->format('Y-m-d H:i:s');

                $stmt_del_legacy = $pdo->prepare("DELETE FROM events WHERE (id = ? OR parent_event_id = ?) AND start_time >= ?");
                $stmt_del_legacy->execute([$parent_id, $parent_id, $cutoff_utc]);
            } else {
                // One-off delete
                $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$event_id]);
            }

            $pdo->commit();
            $redirect_url = $back_query !== '' ? ('index.php?' . $back_query) : 'index.php';
            header("Location: " . $redirect_url);
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = "Delete Error: " . $e->getMessage();
        }
    }
}

// Prepare Display Data (preserve submitted values when re-rendering after update validation errors)
if ($_SERVER["REQUEST_METHOD"] !== "POST" || empty($errors) || (isset($_POST['action']) && $_POST['action'] !== 'update_event')) {
    $start_dt_local = (new DateTime($event['start_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));
    $end_dt_local = (new DateTime($event['end_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'));

    $event_name = $event['event_name'];
    $start_date = $start_dt_local->format('Y-m-d');
    $start_time_val = $start_dt_local->format('H:i');
    $end_time_val = $end_dt_local->format('H:i');
    $selected_tag_ids = $current_tag_ids;
    $priority = $event['priority'];
    $asset_id = $event['asset_id'];
}

// Fetch assets with tags
$sql_assets = "
    SELECT a.id, a.filename_original, a.display_name, a.filename_disk, a.mime_type,
           GROUP_CONCAT(at.tag_id) as tag_ids
    FROM assets a
    LEFT JOIN asset_tags at ON a.id = at.asset_id
    GROUP BY a.id
    ORDER BY a.created_at DESC";
$all_assets = $pdo->query($sql_assets)->fetchAll(PDO::FETCH_ASSOC);

// Pre-select asset name
$selected_asset_name = "No Asset Selected";
if ($asset_id > 0) {
    foreach ($all_assets as $a) {
        if ($a['id'] == $asset_id) {
            $selected_asset_name = $a['display_name'] ?? $a['filename_original'];
            break;
        }
    }
}

// Build accurate delete confirmation prompt
$delete_confirm_msg = 'Delete this event?';
if ($is_generated && $series_row && !$is_read_only) {
    $today_local = date('Y-m-d');
    $delete_plan = computeRecurringDeletePlan($series_row, $event['start_time'], $today_local);
    if ($delete_plan['hard_delete']) {
        $delete_confirm_msg = 'Delete this recurring event series?';
    } elseif ($delete_plan['new_end_date'] >= $today_local) {
        $delete_confirm_msg = 'Delete this and all future occurrences starting ' . $delete_plan['target_start_date'] . '? Earlier occurrences will be preserved.';
    } else {
        $delete_confirm_msg = 'Delete this recurring event from today onward? Past occurrences will be preserved.';
    }
} elseif ($is_series && !$is_generated && !empty($parent_id)) {
    $delete_confirm_msg = 'Delete this and all future occurrences of this recurring series?';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $is_edit ? 'Edit Event' : 'Create Event'; ?> - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
    <?php include 'includes/event_form_scripts.php'; ?>
</head>

<body>

    <?php include 'navbar.php'; ?>

    <div class="container">
        <div style="margin-bottom: 20px;">
            <a href="index.php?<?php echo htmlspecialchars($back_query); ?>"
                style="color:var(--accent-color); text-decoration:none;">
                <i class="fas fa-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        <div style="display:flex; align-items:center; gap:15px; margin-bottom: 20px;">
            <h1 style="margin:0;">
                <?php echo $is_edit ? ($is_read_only ? 'View Event' : 'Edit Event') : 'Create Event'; ?>
            </h1>
            <?php if ($is_edit && !$is_read_only): ?>
                <form action="edit_event.php?<?php echo htmlspecialchars($form_action_query); ?>" method="POST"
                    onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($delete_confirm_msg), ENT_QUOTES, 'UTF-8'); ?>);" style="margin:0;">
                    <input type="hidden" name="action" value="delete_event">
                    <button type="submit" class="btn-delete" style="padding: 5px 10px; font-size: 0.8em; width:auto;">Delete
                        Event</button>
                </form>
            <?php elseif ($is_edit && $is_read_only): ?>
                <span class="badge" style="background:#555; color:#ccc;">Read Only (Past Event)</span>
            <?php endif; ?>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="message error">
                <ul><?php foreach ($errors as $e)
                    echo "<li>$e</li>"; ?></ul>
            </div>
        <?php endif; ?>
        <?php if ($success_message): ?>
            <div class="message success"><?php echo $success_message; ?></div>
        <?php endif; ?>

        <?php include 'includes/event_form.php'; ?>
    </div>

</body>

</html>