<?php
require_once 'auth.php';
require_once '../db_connect.php';
require_once 'ScheduleLogic.php';
require_once 'includes/ShowHelper.php';
date_default_timezone_set('America/New_York');

/**
 * End or delete a single editable recurring or one-off entry inside an active transaction.
 */
function deleteSingleShowEntry(PDO $pdo, array $entry, string $todayLocal): void
{
    if (!empty($entry['is_series'])) {
        $recurId = (int) $entry['raw_id'];
        $stmt = $pdo->prepare("SELECT * FROM recurring_events WHERE id = ?");
        $stmt->execute([$recurId]);
        $seriesRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$seriesRow) {
            return;
        }

        $tzLocal = new DateTimeZone(ShowHelper::LOCAL_TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');
        $seriesStartUtc = (new DateTime($seriesRow['start_date'] . ' ' . $seriesRow['start_time'], $tzLocal))
            ->setTimezone($tzUtc)
            ->format('Y-m-d H:i:s');

        $plan = ShowHelper::computeRecurringDeletePlan($seriesRow, $seriesStartUtc, $todayLocal);

        $stmtDelEx = $pdo->prepare("
            DELETE FROM events
            WHERE recurring_event_id = ?
              AND is_exception = 1
              AND (start_time >= ? OR original_start_time >= ?)
        ");
        $stmtDelEx->execute([$recurId, $plan['cutoff_utc'], $plan['cutoff_utc']]);

        if ($plan['hard_delete']) {
            $pdo->prepare("DELETE FROM recurring_events WHERE id = ?")->execute([$recurId]);
        } else {
            $pdo->prepare("UPDATE recurring_events SET end_date = ? WHERE id = ?")
                ->execute([$plan['new_end_date'], $recurId]);
        }
    } else {
        $eventId = (int) $entry['raw_id'];
        $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$eventId]);
    }
}

$user_id = $_SESSION['user_id'];
$is_unrestricted_role = is_admin() || has_role('user');
$allowed_tag_ids = [];

if ($is_unrestricted_role) {
    $stmt = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name");
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_map('intval', array_column($tags, 'id'));
} else {
    $stmt = $pdo->prepare("SELECT t.id, t.tag_name FROM tags t JOIN user_tags ut ON t.id = ut.tag_id WHERE ut.user_id = ? ORDER BY t.tag_name");
    $stmt->execute([$user_id]);
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allowed_tag_ids = array_map('intval', array_column($tags, 'id'));
}

// Resolve show name from ?show=... or legacy ?id=...
$requested_show_name = isset($_GET['show']) ? trim((string) $_GET['show']) : '';
$legacy_id_param = isset($_GET['id']) ? trim((string) $_GET['id']) : '';
$highlight_entry_key = isset($_GET['edit_entry']) ? trim((string) $_GET['edit_entry']) : '';

if ($requested_show_name === '' && $legacy_id_param === '') {
    header("Location: index.php");
    exit;
}

if ($requested_show_name === '' && $legacy_id_param !== '') {
    if (strpos($legacy_id_param, 'recur_') === 0) {
        $parts = explode('_', $legacy_id_param);
        $recur_id = (int) ($parts[1] ?? 0);
        if ($recur_id > 0) {
            $stmt = $pdo->prepare("SELECT event_name FROM recurring_events WHERE id = ?");
            $stmt->execute([$recur_id]);
            $found_name = $stmt->fetchColumn();
            if ($found_name !== false) {
                $requested_show_name = trim((string) $found_name);
                if ($highlight_entry_key === '') {
                    $highlight_entry_key = 'recur_' . $recur_id;
                }
            }
        }
    } else {
        $event_id = (int) $legacy_id_param;
        if ($event_id > 0) {
            $stmt = $pdo->prepare("SELECT event_name FROM events WHERE id = ?");
            $stmt->execute([$event_id]);
            $found_name = $stmt->fetchColumn();
            if ($found_name !== false) {
                $requested_show_name = trim((string) $found_name);
                if ($highlight_entry_key === '') {
                    $highlight_entry_key = 'event_' . $event_id;
                }
            }
        }
    }
}

if ($requested_show_name === '') {
    die("Show/event not found.");
}

$show_data = ShowHelper::getShowEntries($pdo, $requested_show_name, $allowed_tag_ids, $is_unrestricted_role);

if ($show_data['total_count'] === 0) {
    die("Show/event not found.");
}
if (!$show_data['has_permission']) {
    die("You do not have permission to edit this show.");
}

// Index entries by entry_key for quick lookup
$entries_by_key = [];
foreach ($show_data['entries'] as $entry) {
    $entries_by_key[$entry['entry_key']] = $entry;
}

// Preserve dashboard filter params
$back_params = $_GET;
unset($back_params['id'], $back_params['show'], $back_params['edit_entry'], $back_params['updated']);
$back_query = http_build_query($back_params);

$form_action_params = $back_params;
$form_action_params['show'] = $show_data['show_name'];
$form_action_query = http_build_query($form_action_params);

$errors = [];
$updated_code = (string) ($_GET['updated'] ?? '');
$success_message = '';
if ($updated_code === 'show') {
    $success_message = "Show details (name, description, and graphic) updated across active schedules.";
} elseif ($updated_code === 'entry') {
    $success_message = "Schedule time entry saved successfully.";
} elseif ($updated_code === 'deleted') {
    $success_message = "Schedule time entry deleted.";
} elseif ($updated_code === '1') {
    $success_message = "Show updated successfully.";
}

// Form state for Show Details card
$show_name_val = $show_data['show_name'];
$show_description_val = $show_data['primary_description'];
$show_asset_id = (int) $show_data['primary_asset_id'];

// Modal dialog state (used to re-open on validation failure)
$reopen_dialog = false;
$dialog_state = [
    'entry_key' => '',
    'start_date' => date('Y-m-d'),
    'start_time' => date('H:i', strtotime('+5 minutes')),
    'end_time' => date('H:i', strtotime('+65 minutes')),
    'recurrence' => 'none',
    'recur_until' => '',
    'recur_forever' => true,
    'recur_days' => [],
    'tag_ids' => [],
    'priority' => 0,
    'description' => $show_data['primary_description'],
];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $post_action = (string) ($_POST['action'] ?? '');

    if ($post_action === 'update_show') {
        $show_name_val = trim((string) ($_POST['event_name'] ?? ''));
        $show_description_db = ShowHelper::normalizeDescription($_POST['description'] ?? null);
        $show_description_val = $show_description_db ?? '';
        $show_asset_id = (int) ($_POST['existing_asset_id'] ?? 0);

        if (!$show_data['can_edit_show']) {
            $errors[] = "This show has no active schedules that you can modify.";
        }
        if ($show_name_val === '') {
            $errors[] = "Show name is required.";
        }
        if ($show_description_db !== null && ShowHelper::descriptionLength($show_description_db) > ShowHelper::MAX_DESCRIPTION_LENGTH) {
            $errors[] = "Description cannot exceed " . ShowHelper::MAX_DESCRIPTION_LENGTH . " characters.";
        }
        if ($show_asset_id <= 0) {
            $errors[] = "Please select a show graphic.";
        } else {
            $stmtAssetCheck = $pdo->prepare("SELECT id FROM assets WHERE id = ?");
            $stmtAssetCheck->execute([$show_asset_id]);
            if (!$stmtAssetCheck->fetchColumn()) {
                $errors[] = "Selected graphic asset does not exist.";
            }
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                ShowHelper::syncShowDetails(
                    $pdo,
                    $show_data['show_name'],
                    $show_name_val,
                    $show_asset_id,
                    $allowed_tag_ids,
                    $is_unrestricted_role,
                    null,
                    null,
                    $show_description_db,
                    true
                );
                $pdo->commit();

                $redirect_params = $back_params;
                $redirect_params['show'] = $show_name_val;
                $redirect_params['updated'] = 'show';
                header("Location: edit_event.php?" . http_build_query($redirect_params));
                exit;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = "Database Error: " . $e->getMessage();
            }
        }
    } elseif ($post_action === 'save_entry') {
        $entry_key = trim((string) ($_POST['entry_key'] ?? ''));
        $entry_description_db = ShowHelper::normalizeDescription($_POST['description'] ?? null);
        $start_date = trim((string) ($_POST['start_date'] ?? ''));
        $start_time_val = trim((string) ($_POST['start_time'] ?? ''));
        $end_time_val = trim((string) ($_POST['end_time'] ?? ''));
        $selected_tag_ids = isset($_POST['tag_ids']) && is_array($_POST['tag_ids'])
            ? array_values(array_unique(array_map('intval', $_POST['tag_ids'])))
            : [];
        $priority = (int) ($_POST['priority'] ?? 0);
        if (!in_array($priority, [0, 1, 2, 3], true)) {
            $priority = 0;
        }

        $recurrence = (string) ($_POST['recurrence'] ?? 'none');
        if (!in_array($recurrence, ['none', 'daily', 'weekly'], true)) {
            $recurrence = 'none';
        }
        $recur_until = trim((string) ($_POST['recur_until'] ?? ''));
        $recur_forever = isset($_POST['recur_forever']);
        $raw_recur_days = isset($_POST['recur_days']) && is_array($_POST['recur_days']) ? $_POST['recur_days'] : [];
        $valid_days = ['0', '1', '2', '3', '4', '5', '6'];
        $recur_days = array_values(array_unique(array_filter(array_map('strval', $raw_recur_days), function ($d) use ($valid_days) {
            return in_array($d, $valid_days, true);
        })));
        sort($recur_days, SORT_NUMERIC);
        $recur_days_str = ($recurrence === 'weekly') ? implode(',', $recur_days) : '';

        if ($recur_forever || $recur_until === '') {
            $recur_until_db = null;
        } else {
            $recur_until_db = $recur_until;
        }

        $dialog_state = [
            'entry_key' => $entry_key,
            'start_date' => $start_date,
            'start_time' => $start_time_val,
            'end_time' => $end_time_val,
            'recurrence' => $recurrence,
            'recur_until' => $recur_until,
            'recur_forever' => $recur_forever,
            'recur_days' => $recur_days,
            'tag_ids' => $selected_tag_ids,
            'priority' => $priority,
            'description' => $entry_description_db ?? '',
        ];
        $reopen_dialog = true;

        $target_entry = null;
        if ($entry_key !== '') {
            if (!isset($entries_by_key[$entry_key])) {
                $errors[] = "Schedule entry not found.";
            } else {
                $target_entry = $entries_by_key[$entry_key];
                if ($target_entry['is_read_only']) {
                    $errors[] = "This schedule entry has already ended and cannot be modified.";
                } elseif (!$target_entry['can_edit']) {
                    $errors[] = "You do not have permission to edit this schedule entry.";
                }
            }
        }

        if ($entry_description_db !== null && ShowHelper::descriptionLength($entry_description_db) > ShowHelper::MAX_DESCRIPTION_LENGTH) {
            $errors[] = "Description cannot exceed " . ShowHelper::MAX_DESCRIPTION_LENGTH . " characters.";
        }
        if ($start_date === '' || $start_time_val === '' || $end_time_val === '') {
            $errors[] = "Start date, start time, and end time are required.";
        }
        if (empty($selected_tag_ids)) {
            $errors[] = "At least one tag is required.";
        }
        foreach ($selected_tag_ids as $tid) {
            if (!in_array($tid, $allowed_tag_ids, true)) {
                $errors[] = "Invalid tag selected: $tid";
                break;
            }
        }
        if ($recurrence === 'weekly' && empty($recur_days)) {
            $errors[] = "Please select at least one day of the week for weekly recurrence.";
        }
        if ($recurrence !== 'none' && $recur_until_db !== null && $start_date !== '' && $recur_until_db < $start_date) {
            $errors[] = "Repeat Until date cannot be before Start Date.";
        }

        $today_local = date('Y-m-d');
        $start_dt = null;
        $end_dt = null;
        if ($start_date !== '' && $start_time_val !== '' && $end_time_val !== '') {
            try {
                $start_dt = new DateTime("$start_date $start_time_val");
                $end_dt = new DateTime("$start_date $end_time_val");
                if ($end_dt <= $start_dt) {
                    $end_dt->modify('+1 day');
                }
            } catch (Exception $e) {
                $errors[] = "Invalid date or time value.";
            }
        }

        if ($entry_key === '' && empty($errors) && $start_dt !== null) {
            if ($recurrence === 'none') {
                $min_start = (new DateTime())->modify('-1 minute');
                if ($start_dt < $min_start) {
                    $errors[] = "Start time for a new one-off event cannot be in the past.";
                }
            } else {
                if ($start_date < $today_local) {
                    $errors[] = "Start date for a new recurring schedule cannot be in the past.";
                }
            }
        }

        $entry_asset_id = ($target_entry !== null && (int) $target_entry['asset_id'] > 0)
            ? (int) $target_entry['asset_id']
            : (int) $show_data['primary_asset_id'];
        if ($entry_asset_id <= 0) {
            $errors[] = "Please assign a graphic to the show first.";
        }

        if (empty($errors) && $start_dt !== null && $end_dt !== null) {
            try {
                $pdo->beginTransaction();

                $tzUtc = new DateTimeZone('UTC');
                $start_utc = (clone $start_dt)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                $end_utc = (clone $end_dt)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                $duration = $end_dt->getTimestamp() - $start_dt->getTimestamp();
                $primary_tag = $selected_tag_ids[0];
                $show_title = $show_data['show_name'];

                if ($target_entry === null) {
                    // Add new schedule entry to this Show
                    if ($recurrence !== 'none') {
                        $stmt_new = $pdo->prepare("
                            INSERT INTO recurring_events
                            (event_name, description, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt_new->execute([
                            $show_title,
                            $entry_description_db,
                            $start_time_val,
                            $duration,
                            $start_date,
                            $recur_until_db,
                            $recurrence,
                            $recur_days_str,
                            $entry_asset_id,
                            $priority,
                        ]);
                        $new_recur_id = (int) $pdo->lastInsertId();

                        $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_ret->execute([$new_recur_id, $tid]);
                        }
                    } else {
                        $stmt_one = $pdo->prepare("
                            INSERT INTO events (event_name, description, start_time, end_time, asset_id, priority, tag_id)
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt_one->execute([$show_title, $entry_description_db, $start_utc, $end_utc, $entry_asset_id, $priority, $primary_tag]);
                        $new_event_id = (int) $pdo->lastInsertId();

                        $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_et->execute([$new_event_id, $tid]);
                        }
                    }
                } elseif (!empty($target_entry['is_series'])) {
                    // Updating an existing recurring series
                    $recur_id = (int) $target_entry['raw_id'];
                    $stmt_ser = $pdo->prepare("SELECT * FROM recurring_events WHERE id = ?");
                    $stmt_ser->execute([$recur_id]);
                    $series_row = $stmt_ser->fetch(PDO::FETCH_ASSOC);

                    if (!$series_row) {
                        throw new RuntimeException("Recurring schedule not found.");
                    }

                    if ($recurrence === 'none') {
                        // End/delete future occurrences of this recurring schedule and replace with one-off
                        deleteSingleShowEntry($pdo, $target_entry, $today_local);

                        $stmt_one = $pdo->prepare("
                            INSERT INTO events (event_name, description, start_time, end_time, asset_id, priority, tag_id)
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt_one->execute([$show_title, $entry_description_db, $start_utc, $end_utc, $entry_asset_id, $priority, $primary_tag]);
                        $new_event_id = (int) $pdo->lastInsertId();

                        $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_et->execute([$new_event_id, $tid]);
                        }
                    } else {
                        $effective_start_date = ($start_date < $today_local) ? $today_local : $start_date;
                        $plan = ShowHelper::computeRecurringUpdatePlan($series_row, $effective_start_date, $today_local);

                        if ($plan['mode'] === 'in_place') {
                            $stmt_upd = $pdo->prepare("
                                UPDATE recurring_events
                                SET event_name = ?, description = ?, start_time = ?, duration = ?, start_date = ?, end_date = ?,
                                    recurrence_type = ?, recurrence_days = ?, asset_id = ?, priority = ?
                                WHERE id = ?
                            ");
                            $stmt_upd->execute([
                                $show_title,
                                $entry_description_db,
                                $start_time_val,
                                $duration,
                                $plan['effective_start_date'],
                                $recur_until_db,
                                $recurrence,
                                $recur_days_str,
                                $entry_asset_id,
                                $priority,
                                $recur_id,
                            ]);

                            $pdo->prepare("DELETE FROM recurring_event_tags WHERE recurring_event_id = ?")->execute([$recur_id]);
                            $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                            foreach ($selected_tag_ids as $tid) {
                                $stmt_ret->execute([$recur_id, $tid]);
                            }
                        } else {
                            // Split series to preserve prior history
                            $pdo->prepare("UPDATE recurring_events SET end_date = ? WHERE id = ?")
                                ->execute([$plan['old_end_date'], $recur_id]);

                            $stmt_new = $pdo->prepare("
                                INSERT INTO recurring_events
                                (event_name, description, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority, parent_event_id)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt_new->execute([
                                $show_title,
                                $entry_description_db,
                                $start_time_val,
                                $duration,
                                $plan['new_start_date'],
                                $recur_until_db,
                                $recurrence,
                                $recur_days_str,
                                $entry_asset_id,
                                $priority,
                                $recur_id,
                            ]);
                            $new_recur_id = (int) $pdo->lastInsertId();

                            $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                            foreach ($selected_tag_ids as $tid) {
                                $stmt_ret->execute([$new_recur_id, $tid]);
                            }

                            $pdo->prepare("
                                UPDATE events
                                SET recurring_event_id = ?
                                WHERE recurring_event_id = ? AND is_exception = 1 AND original_start_time >= ?
                            ")->execute([$new_recur_id, $recur_id, $plan['exception_cutoff_utc']]);
                        }
                    }
                } else {
                    // Updating an existing one-off event
                    $event_id = (int) $target_entry['raw_id'];

                    if ($recurrence !== 'none') {
                        $effective_start_date = ($start_date < $today_local) ? $today_local : $start_date;
                        $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$event_id]);

                        $stmt_new = $pdo->prepare("
                            INSERT INTO recurring_events
                            (event_name, description, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt_new->execute([
                            $show_title,
                            $entry_description_db,
                            $start_time_val,
                            $duration,
                            $effective_start_date,
                            $recur_until_db,
                            $recurrence,
                            $recur_days_str,
                            $entry_asset_id,
                            $priority,
                        ]);
                        $new_recur_id = (int) $pdo->lastInsertId();

                        $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_ret->execute([$new_recur_id, $tid]);
                        }
                    } else {
                        $stmt_upd = $pdo->prepare("
                            UPDATE events
                            SET event_name = ?, description = ?, asset_id = ?, priority = ?, start_time = ?, end_time = ?, tag_id = ?
                            WHERE id = ?
                        ");
                        $stmt_upd->execute([$show_title, $entry_description_db, $entry_asset_id, $priority, $start_utc, $end_utc, $primary_tag, $event_id]);

                        $pdo->prepare("DELETE FROM event_tags WHERE event_id = ?")->execute([$event_id]);
                        $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                        foreach ($selected_tag_ids as $tid) {
                            $stmt_et->execute([$event_id, $tid]);
                        }
                    }
                }

                $pdo->commit();

                $redirect_params = $back_params;
                $redirect_params['show'] = $show_data['show_name'];
                $redirect_params['updated'] = 'entry';
                header("Location: edit_event.php?" . http_build_query($redirect_params));
                exit;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = "Database Error: " . $e->getMessage();
            }
        }
    } elseif ($post_action === 'delete_entry') {
        $entry_key = trim((string) ($_POST['entry_key'] ?? ''));
        $target_entry = $entries_by_key[$entry_key] ?? null;

        if (!$target_entry) {
            $errors[] = "Schedule entry not found.";
        } elseif ($target_entry['is_read_only']) {
            $errors[] = "This schedule entry has already ended and cannot be deleted.";
        } elseif (!$target_entry['can_edit']) {
            $errors[] = "You do not have permission to delete this schedule entry.";
        } else {
            try {
                $pdo->beginTransaction();
                deleteSingleShowEntry($pdo, $target_entry, date('Y-m-d'));
                $pdo->commit();

                $remaining = ShowHelper::getShowEntries($pdo, $show_data['show_name'], $allowed_tag_ids, $is_unrestricted_role);
                if ($remaining['total_count'] > 0 && $remaining['has_permission']) {
                    $redirect_params = $back_params;
                    $redirect_params['show'] = $remaining['show_name'];
                    $redirect_params['updated'] = 'deleted';
                    header("Location: edit_event.php?" . http_build_query($redirect_params));
                } else {
                    $redirect_url = $back_query !== '' ? ('index.php?' . $back_query) : 'index.php';
                    header("Location: " . $redirect_url);
                }
                exit;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = "Delete Error: " . $e->getMessage();
            }
        }
    } elseif ($post_action === 'delete_show') {
        if (!$show_data['can_delete_show']) {
            $errors[] = "No active editable schedules remain for this show.";
        } else {
            try {
                $pdo->beginTransaction();
                $today_local = date('Y-m-d');
                foreach ($show_data['entries'] as $entry) {
                    if (!$entry['is_read_only'] && $entry['can_edit']) {
                        deleteSingleShowEntry($pdo, $entry, $today_local);
                    }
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
}

// Fetch assets with tags for Asset Selection Modal
$sql_assets = "
    SELECT a.id, a.filename_original, a.display_name, a.filename_disk, a.mime_type,
           GROUP_CONCAT(at.tag_id) as tag_ids
    FROM assets a
    LEFT JOIN asset_tags at ON a.id = at.asset_id
    GROUP BY a.id
    ORDER BY a.created_at DESC";
$all_assets = $pdo->query($sql_assets)->fetchAll(PDO::FETCH_ASSOC);

$selected_asset_name = $show_data['primary_asset_name'];
$selected_asset_mime = $show_data['primary_asset_mime'];
foreach ($all_assets as $a) {
    if ((int) $a['id'] === $show_asset_id) {
        $selected_asset_name = $a['display_name'] ?: $a['filename_original'];
        $selected_asset_mime = (string) ($a['mime_type'] ?? '');
        break;
    }
}

// Determine default visibility of past/ended rows in the Schedule Times table
$hide_past_entries = !(isset($_GET['hide_past']) && $_GET['hide_past'] === '0');
if ($highlight_entry_key !== '' && isset($entries_by_key[$highlight_entry_key]) && $entries_by_key[$highlight_entry_key]['is_read_only']) {
    $hide_past_entries = false;
}

$auto_open_entry_key = '';
if (!$reopen_dialog && $updated_code === '' && $highlight_entry_key !== '' && isset($entries_by_key[$highlight_entry_key])) {
    $auto_open_entry_key = $highlight_entry_key;
}

$all_show_tag_ids = [];
foreach ($show_data['entries'] as $entry) {
    foreach ($entry['tag_ids'] as $tid) {
        $all_show_tag_ids[(int) $tid] = true;
    }
}
$all_show_tag_ids = array_keys($all_show_tag_ids);

$is_show_read_only = !$show_data['can_edit_show'];
$can_add_entry = !empty($allowed_tag_ids) && $show_data['primary_asset_id'] > 0;
$status_colors = [
    'Recurring' => 'var(--accent-color)',
    'Live' => 'var(--error-color)',
    'Exception' => 'orange',
    'Past' => '#555',
    'Ended' => '#555',
    'Future' => '#aaa',
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $is_show_read_only ? 'View Show' : 'Edit Show'; ?> - <?php echo htmlspecialchars($show_data['show_name']); ?> - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
</head>

<body>

    <?php include 'navbar.php'; ?>

    <div class="container">
        <div style="margin-bottom: 20px;">
            <a href="index.php?<?php echo htmlspecialchars($back_query); ?>"
                style="color:var(--accent-color); text-decoration:none;">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:15px; margin-bottom: 20px;">
            <div style="display:flex; align-items:center; gap:15px; flex-wrap:wrap;">
                <h1 style="margin:0;">
                    <?php echo $is_show_read_only ? 'View Show' : 'Edit Show'; ?>:
                    <?php echo htmlspecialchars($show_data['show_name']); ?>
                </h1>
                <?php if ($show_data['active_count'] === 0): ?>
                    <span class="badge" style="background:#555; color:#ccc;">Read Only (Past / Ended)</span>
                <?php endif; ?>
            </div>

            <?php if ($show_data['can_delete_show']): ?>
                <form action="edit_event.php?<?php echo htmlspecialchars($form_action_query); ?>" method="POST"
                    onsubmit="return confirm('End or delete all active schedules for this show? Past occurrences will be preserved.');"
                    style="margin:0;">
                    <input type="hidden" name="action" value="delete_show">
                    <button type="submit" class="btn-delete" style="padding: 8px 14px; font-size: 0.9em; width:auto;">
                        <i class="bi bi-trash"></i> Delete Active Schedules
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="message error">
                <ul><?php foreach ($errors as $e)
                    echo "<li>" . htmlspecialchars($e) . "</li>"; ?></ul>
            </div>
        <?php endif; ?>
        <?php if ($success_message !== ''): ?>
            <div class="message success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <?php if ($show_data['has_restricted_entries']): ?>
            <div class="message" style="background:rgba(255,165,0,0.12); border:1px solid orange; color:orange;">
                Some schedule entries for this show belong to tags you are not assigned to and are read-only for your account.
            </div>
        <?php endif; ?>

        <!-- Card 1: Shared Show Details -->
        <div class="card">
            <h2 style="margin-top:0;">Show Details (Shared Across Active Schedules)</h2>
            <p style="color:#aaa; margin-top:-6px; margin-bottom:1.25em; font-size:0.92em;">
                Updating the show name, description, or graphic applies to all active recurring and upcoming one-off entries with this name while preserving past history.
            </p>

            <?php if ($show_data['has_mixed_assets']): ?>
                <div class="message" style="background:rgba(255,165,0,0.12); border:1px solid orange; color:orange;">
                    Matched schedule entries currently use different graphics. Saving Show Details will unify all active entries to the selected graphic.
                </div>
            <?php endif; ?>

            <?php if ($show_data['has_mixed_descriptions']): ?>
                <div class="message" style="background:rgba(255,165,0,0.12); border:1px solid orange; color:orange;">
                    Matched schedule entries currently have different descriptions. Saving Show Details will apply this description to all active entries.
                </div>
            <?php endif; ?>

            <form action="edit_event.php?<?php echo htmlspecialchars($form_action_query); ?>" method="POST">
                <input type="hidden" name="action" value="update_show">

                <div class="form-group">
                    <label for="show_name_input">Show Name</label>
                    <input type="text" id="show_name_input" name="event_name"
                        value="<?php echo htmlspecialchars($show_name_val); ?>" required
                        <?php echo $is_show_read_only ? 'disabled' : ''; ?>>
                </div>

                <div class="form-group">
                    <label for="show_description_input">Description <span class="label-optional">(Optional)</span></label>
                    <textarea id="show_description_input" name="description" rows="3"
                        maxlength="<?php echo ShowHelper::MAX_DESCRIPTION_LENGTH; ?>"
                        class="event-description-textarea"
                        aria-describedby="show-description-help"
                        placeholder="Add an optional description to display on the public schedule..."
                        <?php echo $is_show_read_only ? 'disabled' : ''; ?>><?php echo htmlspecialchars($show_description_val); ?></textarea>
                    <small id="show-description-help" class="form-field-help">Optional. Displayed on the public schedule view (up to 2,000 characters).</small>
                </div>

                <div class="form-group">
                    <label for="selected_asset_name">Show Graphic</label>
                    <div class="show-graphic-row">
                        <div class="show-graphic-thumb" id="showGraphicThumb">
                            <?php if ($show_asset_id > 0 && strpos($selected_asset_mime, 'image') !== false): ?>
                                <img src="serve_asset.php?id=<?php echo $show_asset_id; ?>" alt="">
                            <?php elseif ($show_asset_id > 0 && strpos($selected_asset_mime, 'video') !== false): ?>
                                <span>&#9654; Video</span>
                            <?php else: ?>
                                <span>No Graphic</span>
                            <?php endif; ?>
                        </div>
                        <div style="flex:1; min-width:220px; display:flex; gap:10px; align-items:center;">
                            <input type="hidden" name="existing_asset_id" id="selected_asset_id" value="<?php echo $show_asset_id; ?>">
                            <input type="text" id="selected_asset_name" readonly
                                value="<?php echo htmlspecialchars($selected_asset_name); ?>"
                                style="flex:1; background:#333; border:1px solid #444; color:#fff; padding:8px;">
                            <?php if (!$is_show_read_only): ?>
                                <button type="button" class="btn btn-secondary" onclick="openAssetModal()">Select Asset</button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div id="asset-warning" style="color:orange; display:none; margin-top:5px;"></div>
                </div>

                <?php if (!$is_show_read_only): ?>
                    <button type="submit" class="btn">Save Show Details</button>
                <?php endif; ?>
            </form>
        </div>

        <!-- Card 2: Schedule Times Table -->
        <div class="card">
            <div class="show-times-header">
                <div>
                    <h2 id="schedule-times-heading" style="margin:0;">Schedule Times</h2>
                    <div style="color:#aaa; font-size:0.9em; margin-top:4px;">
                        <?php echo (int) $show_data['active_count']; ?> active &middot;
                        <?php echo (int) $show_data['past_count']; ?> past / ended
                    </div>
                </div>
                <div class="show-times-controls">
                    <label class="filter-checkbox-label show-hide-past-label" for="toggle-hide-past-entries">
                        <input type="checkbox" id="toggle-hide-past-entries" <?php echo $hide_past_entries ? 'checked' : ''; ?>>
                        <span>Hide past / ended entries</span>
                    </label>
                    <?php if ($can_add_entry): ?>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openNewTimeEntryDialog()">
                            <i class="bi bi-plus-lg"></i> Add Time Entry
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div tabindex="0" role="region" aria-labelledby="schedule-times-heading" class="table-wrapper show-times-wrapper">
                <table class="show-times-table">
                    <thead>
                        <tr>
                            <th scope="col">Status</th>
                            <th scope="col">Schedule</th>
                            <th scope="col">Time</th>
                            <th scope="col">Tags</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="showTimesTableBody">
                        <?php foreach ($show_data['entries'] as $entry):
                            $st = $entry['status'];
                            $stColor = $status_colors[$st] ?? '#aaa';
                            $isPastRow = !empty($entry['is_read_only']);
                            $isHighlighted = ($highlight_entry_key !== '' && $highlight_entry_key === $entry['entry_key']);
                            $rowHidden = ($hide_past_entries && $isPastRow);
                            ?>
                            <tr class="<?php echo $isHighlighted ? 'show-entry-highlighted' : ''; ?>"
                                data-entry-key="<?php echo htmlspecialchars($entry['entry_key'], ENT_QUOTES); ?>"
                                data-is-past="<?php echo $isPastRow ? '1' : '0'; ?>"
                                <?php echo $rowHidden ? 'hidden' : ''; ?>>
                                <td data-label="Status">
                                    <span style="color:<?php echo $stColor; ?>; font-weight:bold;"><?php echo htmlspecialchars($st); ?></span>
                                </td>
                                <td data-label="Schedule">
                                    <strong><?php echo htmlspecialchars($entry['schedule_label']); ?></strong>
                                    <?php if ($show_data['has_mixed_assets'] && $entry['asset_id'] !== $show_data['primary_asset_id']): ?>
                                        <div class="show-mixed-badge"><?php echo htmlspecialchars($entry['filename_original']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($show_data['has_mixed_descriptions'] && $entry['description'] !== $show_data['primary_description']): ?>
                                        <div class="show-mixed-badge">Custom description</div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Time">
                                    <?php echo htmlspecialchars($entry['time_display']); ?>
                                    <br><small style="color:#aaa;"><?php echo htmlspecialchars($entry['date_range_display']); ?></small>
                                </td>
                                <td data-label="Tags"><?php echo htmlspecialchars($entry['tag_names'] ?: 'None'); ?></td>
                                <td data-label="Priority">
                                    <span class="priority-badge <?php echo htmlspecialchars($entry['prio_class']); ?>"><?php echo htmlspecialchars($entry['prio_label']); ?></span>
                                </td>
                                <td data-label="Actions">
                                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <?php if (!$isPastRow && $entry['can_edit']): ?>
                                            <button type="button" class="btn btn-sm btn-secondary"
                                                onclick="openEditTimeEntryDialog(<?php echo htmlspecialchars(json_encode($entry['entry_key']), ENT_QUOTES); ?>)">
                                                Edit
                                            </button>
                                            <form action="edit_event.php?<?php echo htmlspecialchars($form_action_query); ?>" method="POST"
                                                onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($entry['delete_confirm_msg']), ENT_QUOTES, 'UTF-8'); ?>);"
                                                style="margin:0;">
                                                <input type="hidden" name="action" value="delete_entry">
                                                <input type="hidden" name="entry_key" value="<?php echo htmlspecialchars($entry['entry_key']); ?>">
                                                <button type="submit" class="btn btn-sm btn-delete">Delete</button>
                                            </form>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm"
                                                style="background:#555; color:#ccc;"
                                                onclick="openEditTimeEntryDialog(<?php echo htmlspecialchars(json_encode($entry['entry_key']), ENT_QUOTES); ?>)">
                                                View
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="showTimesEmptyRow" class="empty-state-row" hidden>
                            <td colspan="6">
                                No active schedule entries. Uncheck &ldquo;Hide past / ended entries&rdquo; to view previous iterations.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <footer>
        &copy;<?php echo date("Y") > 2025 ? "2025-" . date("Y") : "2025"; ?> WRHU Radio Hofstra University. Written by
        Gregory Pocali for WRHU with assistance from Google Gemini 3.
    </footer>

    <!-- Schedule Time Entry Dialog -->
    <dialog id="timeEntryDialog" class="ext-dialog show-entry-dialog" closedby="any" aria-labelledby="timeEntryDialogTitle">
        <div class="ext-dialog-header">
            <h1 id="timeEntryDialogTitle">Edit Time Entry</h1>
            <button type="button" class="ext-dialog-close" onclick="closeTimeEntryDialog()" aria-label="Close dialog">&times;</button>
        </div>
        <div class="ext-dialog-body">
            <form id="timeEntryForm" action="edit_event.php?<?php echo htmlspecialchars($form_action_query); ?>" method="POST">
                <input type="hidden" name="action" value="save_entry">
                <input type="hidden" name="entry_key" id="dialog_entry_key" value="">

                <div class="form-group">
                    <label for="dialog_start_date">Start Date</label>
                    <input type="date" name="start_date" id="dialog_start_date" required>
                </div>

                <div class="row">
                    <div class="col">
                        <div class="form-group">
                            <label for="dialog_start_time">Start Time</label>
                            <input type="time" name="start_time" id="dialog_start_time" required>
                        </div>
                    </div>
                    <div class="col">
                        <div class="form-group">
                            <label for="dialog_end_time">End Time</label>
                            <input type="time" name="end_time" id="dialog_end_time" required>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label for="dialog_recurrence">Recurrence</label>
                    <select name="recurrence" id="dialog_recurrence" onchange="toggleDialogRecurrence()">
                        <option value="none">None (One-time)</option>
                        <option value="daily">Daily</option>
                        <option value="weekly">Weekly</option>
                    </select>
                </div>

                <div id="dialog-recur-options" style="display:none; padding:12px; background:#2a2a2a; margin-bottom:15px; border-radius:4px;">
                    <div class="form-group">
                        <label for="dialog_recur_until">Repeat Until</label>
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                            <input type="date" name="recur_until" id="dialog_recur_until" style="flex:1; min-width:160px;">
                            <label style="display:inline-flex; align-items:center; gap:6px; margin:0; font-weight:normal; color:#ddd; cursor:pointer;">
                                <input type="checkbox" name="recur_forever" id="dialog_recur_forever" onchange="toggleDialogRecurForever()" style="width:auto;">
                                Forever
                            </label>
                        </div>
                    </div>

                    <div class="form-group" id="dialog-recur-days-group" style="display:none; margin-bottom:0;">
                        <label>Repeat On (Weekly)</label>
                        <div style="display:flex; gap:12px; flex-wrap:wrap;">
                            <?php
                            $dayLabels = ['0' => 'Sun', '1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat'];
                            foreach ($dayLabels as $dVal => $dLabel): ?>
                                <label style="display:inline-flex; align-items:center; gap:5px; margin:0; font-weight:normal; color:#ddd; cursor:pointer;">
                                    <input type="checkbox" name="recur_days[]" class="dialog-recur-day" value="<?php echo $dVal; ?>" style="width:auto;">
                                    <?php echo $dLabel; ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col">
                        <div class="form-group">
                            <label>Output Tags</label>
                            <div class="tag-button-group" id="dialogTagButtons" style="display:flex; flex-wrap:wrap; gap:8px;">
                                <?php foreach ($tags as $tag): ?>
                                    <button type="button" class="tag-btn" data-id="<?php echo $tag['id']; ?>"
                                        onclick="toggleDialogTag(this)"
                                        style="padding:6px 12px; background:#333; border:1px solid #555; color:#ccc; border-radius:20px; cursor:pointer; font-size:0.9em;">
                                        <?php echo htmlspecialchars($tag['tag_name']); ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <div id="dialogTagInputs"></div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="form-group">
                            <label for="dialog_priority">Priority</label>
                            <select name="priority" id="dialog_priority">
                                <option value="0">Normal (Default)</option>
                                <option value="1">Low (Preempts Normal)</option>
                                <option value="2">Medium</option>
                                <option value="3">High (Preempts others)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-group" style="margin-top:15px;">
                    <label for="dialog_description">Description <span class="label-optional">(Optional)</span></label>
                    <textarea name="description" id="dialog_description" rows="3"
                        maxlength="<?php echo ShowHelper::MAX_DESCRIPTION_LENGTH; ?>"
                        class="event-description-textarea"
                        aria-describedby="dialog-description-help"
                        placeholder="Optional description shown on the public schedule..."></textarea>
                    <small id="dialog-description-help" class="form-field-help">Optional. Displayed on the public schedule view (up to 2,000 characters).</small>
                </div>

                <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:10px;">
                    <button type="button" class="btn ext-btn-outline" onclick="closeTimeEntryDialog()">Cancel</button>
                    <button type="submit" id="dialogSaveBtn" class="btn">Save Time Entry</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Asset Selection Modal -->
    <div id="assetSelectionModal" class="modal">
        <div class="modal-content" style="width: 80%; max-width: 800px;">
            <span class="close" onclick="closeAssetModal()">&times;</span>
            <h2>Select Asset</h2>
            <div style="margin-bottom: 15px; display:flex; justify-content:space-between; gap:10px;">
                <input type="text" id="assetModalSearch" placeholder="Search assets..." onkeyup="filterAssetModal()" style="flex:1;">
                <select id="assetModalTagFilter" onchange="filterAssetModal()"
                    style="flex:0 0 150px; padding: 5px; background: #333; color: #fff; border: 1px solid #444; border-radius: 4px;">
                    <option value="">All Tags</option>
                    <?php foreach ($tags as $tag): ?>
                        <option value="<?php echo $tag['id']; ?>"><?php echo htmlspecialchars($tag['tag_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm" onclick="toggleAssetModalUpload()">+ Upload New</button>
            </div>

            <div id="assetModalUpload" style="display:none; margin-bottom:15px; padding:15px; background:#222; border-radius:4px;">
                <h3>Upload New Asset</h3>
                <input type="file" id="modalAssetFile" style="margin-bottom:10px;">
                <button type="button" class="btn btn-sm" onclick="uploadAssetInModal(this)">Upload & Select</button>
            </div>

            <div id="assetModalList" style="display:grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap:10px; max-height:400px; overflow-y:auto;"></div>
        </div>
    </div>

    <script>
        let assets = <?php echo str_replace('</', '<\/', json_encode($all_assets)); ?>;
        const showEntriesMap = <?php
            $jsEntries = [];
            foreach ($show_data['entries'] as $e) {
                $jsEntries[$e['entry_key']] = $e;
            }
            echo str_replace('</', '<\/', json_encode($jsEntries, JSON_UNESCAPED_UNICODE));
        ?>;
        const showTagIds = <?php echo json_encode(array_map('strval', $all_show_tag_ids)); ?>;
        const defaultNewEntry = {
            entry_key: '',
            start_date: <?php echo json_encode(date('Y-m-d')); ?>,
            start_time: <?php echo json_encode(date('H:i', strtotime('+5 minutes'))); ?>,
            end_time: <?php echo json_encode(date('H:i', strtotime('+65 minutes'))); ?>,
            recurrence: 'none',
            recur_until: '',
            recur_forever: true,
            recur_days: [],
            tag_ids: showTagIds,
            priority: 0,
            description: <?php echo str_replace('</', '<\/', json_encode($show_data['primary_description'], JSON_UNESCAPED_UNICODE)); ?>
        };
        const reopenDialogOnLoad = <?php echo $reopen_dialog ? 'true' : 'false'; ?>;
        const reopenDialogState = <?php echo str_replace('</', '<\/', json_encode($dialog_state)); ?>;
        const autoOpenEntryKey = <?php echo json_encode($auto_open_entry_key); ?>;

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str).replace(/[&<>"']/g, function (m) {
                return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
            });
        }

        // Hide past/ended rows toggle
        function updatePastRowsVisibility() {
            const checkbox = document.getElementById('toggle-hide-past-entries');
            const hidePast = checkbox ? checkbox.checked : true;
            const rows = document.querySelectorAll('#showTimesTableBody tr[data-entry-key]');
            let visibleCount = 0;
            rows.forEach(function (row) {
                const isPast = row.getAttribute('data-is-past') === '1';
                const shouldHide = hidePast && isPast;
                row.hidden = shouldHide;
                if (!shouldHide) visibleCount++;
            });
            const emptyRow = document.getElementById('showTimesEmptyRow');
            if (emptyRow) {
                emptyRow.hidden = visibleCount > 0;
            }
        }

        // Schedule Time Entry Dialog
        const timeDialog = document.getElementById('timeEntryDialog');

        function toggleDialogRecurrence() {
            const val = document.getElementById('dialog_recurrence').value;
            document.getElementById('dialog-recur-options').style.display = val === 'none' ? 'none' : 'block';
            document.getElementById('dialog-recur-days-group').style.display = val === 'weekly' ? 'block' : 'none';
        }

        function toggleDialogRecurForever() {
            const foreverCheckbox = document.getElementById('dialog_recur_forever');
            const recurUntil = document.getElementById('dialog_recur_until');
            if (foreverCheckbox.disabled) {
                recurUntil.disabled = true;
                return;
            }
            const forever = foreverCheckbox.checked;
            recurUntil.disabled = forever;
            if (forever) recurUntil.value = '';
        }

        function setDialogTagButtonStyle(btn, active) {
            if (active) {
                btn.classList.add('active');
                btn.style.background = 'var(--accent-color)';
                btn.style.color = '#000';
                btn.style.borderColor = 'var(--accent-color)';
                btn.style.fontWeight = 'bold';
            } else {
                btn.classList.remove('active');
                btn.style.background = '#333';
                btn.style.color = '#ccc';
                btn.style.borderColor = '#555';
                btn.style.fontWeight = 'normal';
            }
        }

        function syncDialogTagInputs() {
            const container = document.getElementById('dialogTagInputs');
            container.innerHTML = '';
            document.querySelectorAll('#dialogTagButtons .tag-btn.active').forEach(function (btn) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'tag_ids[]';
                input.value = btn.dataset.id;
                container.appendChild(input);
            });
        }

        function toggleDialogTag(btn) {
            if (btn.disabled) return;
            setDialogTagButtonStyle(btn, !btn.classList.contains('active'));
            syncDialogTagInputs();
        }

        function populateTimeEntryDialog(cfg, isReadOnly, titleText) {
            document.getElementById('timeEntryDialogTitle').textContent = titleText;
            document.getElementById('dialog_entry_key').value = cfg.entry_key || '';
            document.getElementById('dialog_start_date').value = cfg.start_date || '';
            document.getElementById('dialog_start_time').value = cfg.start_time || '';
            document.getElementById('dialog_end_time').value = cfg.end_time || '';
            document.getElementById('dialog_recurrence').value = cfg.recurrence || 'none';
            document.getElementById('dialog_recur_until').value = cfg.recur_until || '';
            document.getElementById('dialog_recur_forever').checked = Boolean(cfg.recur_forever);
            document.getElementById('dialog_priority').value = String(cfg.priority ?? 0);
            document.getElementById('dialog_description').value = cfg.description || '';

            const recurDaysSet = new Set((cfg.recur_days || []).map(String));
            document.querySelectorAll('#timeEntryForm .dialog-recur-day').forEach(function (cb) {
                cb.checked = recurDaysSet.has(String(cb.value));
                cb.disabled = isReadOnly;
            });

            const tagSet = new Set((cfg.tag_ids || []).map(String));
            document.querySelectorAll('#dialogTagButtons .tag-btn').forEach(function (btn) {
                setDialogTagButtonStyle(btn, tagSet.has(String(btn.dataset.id)));
                btn.disabled = isReadOnly;
                btn.style.cursor = isReadOnly ? 'default' : 'pointer';
            });
            syncDialogTagInputs();

            ['dialog_start_date', 'dialog_start_time', 'dialog_end_time', 'dialog_recurrence', 'dialog_recur_until', 'dialog_recur_forever', 'dialog_priority', 'dialog_description'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.disabled = isReadOnly;
            });

            const saveBtn = document.getElementById('dialogSaveBtn');
            if (saveBtn) {
                saveBtn.hidden = isReadOnly;
                saveBtn.disabled = isReadOnly;
            }

            toggleDialogRecurrence();
            toggleDialogRecurForever();
        }

        function openNewTimeEntryDialog() {
            populateTimeEntryDialog(defaultNewEntry, false, 'Add Schedule Time Entry');
            if (typeof timeDialog.showModal === 'function') {
                timeDialog.showModal();
            } else {
                timeDialog.setAttribute('open', 'open');
            }
        }

        function openEditTimeEntryDialog(entryKey) {
            const entry = showEntriesMap[entryKey];
            if (!entry) return;
            const isReadOnly = Boolean(entry.is_read_only || !entry.can_edit);
            const title = isReadOnly ? 'View Schedule Time Entry' : 'Edit Schedule Time Entry';
            populateTimeEntryDialog({
                entry_key: entry.entry_key,
                start_date: entry.start_date,
                start_time: entry.start_time_local,
                end_time: entry.end_time_local,
                recurrence: entry.recurrence_type,
                recur_until: entry.end_date || '',
                recur_forever: Boolean(entry.recur_forever),
                recur_days: entry.recurrence_days || [],
                tag_ids: entry.tag_ids || [],
                priority: entry.priority,
                description: entry.description || ''
            }, isReadOnly, title);

            if (typeof timeDialog.showModal === 'function') {
                timeDialog.showModal();
            } else {
                timeDialog.setAttribute('open', 'open');
            }
        }

        function closeTimeEntryDialog() {
            if (typeof timeDialog.close === 'function') {
                timeDialog.close();
            } else {
                timeDialog.removeAttribute('open');
            }
        }

        // Asset Selection Modal
        function openAssetModal() {
            document.getElementById('assetSelectionModal').style.display = 'block';
            filterAssetModal();
        }

        function closeAssetModal() {
            document.getElementById('assetSelectionModal').style.display = 'none';
        }

        function filterAssetModal() {
            const search = document.getElementById('assetModalSearch').value.toLowerCase();
            const tagFilter = document.getElementById('assetModalTagFilter').value;
            const list = document.getElementById('assetModalList');
            list.innerHTML = '';

            assets.forEach(function (asset) {
                const label = asset.display_name || asset.filename_original;
                const name = label.toLowerCase();
                const assetTags = asset.tag_ids ? String(asset.tag_ids).split(',').map(s => s.trim()).filter(Boolean) : [];

                const matchesSearch = name.includes(search);
                const matchesTag = !tagFilter || assetTags.includes(tagFilter);

                if (matchesSearch && matchesTag) {
                    const div = document.createElement('div');
                    div.className = 'asset-item';
                    div.style.border = '1px solid #444';
                    div.style.padding = '10px';
                    div.style.cursor = 'pointer';
                    div.style.borderRadius = '4px';
                    div.style.background = '#2a2a2a';

                    let tagMatch = showTagIds.length === 0;
                    if (!tagMatch) {
                        showTagIds.forEach(function (t) {
                            if (assetTags.includes(t)) tagMatch = true;
                        });
                    }
                    if (!tagMatch && showTagIds.length > 0) {
                        div.style.opacity = '0.5';
                        div.title = 'Tag Mismatch';
                    }

                    let thumb = '';
                    const mimeType = asset.mime_type || '';
                    if (mimeType.includes('image')) {
                        thumb = `<img src="serve_asset.php?id=${asset.id}" style="width:100%; aspect-ratio:16/9; object-fit:cover; margin-bottom:5px;">`;
                    } else if (mimeType.includes('video')) {
                        thumb = `<div style="width:100%; aspect-ratio:16/9; background:#000; display:flex; align-items:center; justify-content:center; margin-bottom:5px;"><span style="font-size:20px;">&#9654;</span></div>`;
                    }

                    div.innerHTML = `${thumb}<div style="font-weight:bold; font-size:0.9em; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${escapeHtml(label)}</div>`;
                    div.onclick = function () {
                        selectAsset(asset.id, label, mimeType);
                    };
                    list.appendChild(div);
                }
            });
        }

        function updateAssetTagWarning() {
            const warning = document.getElementById('asset-warning');
            if (!warning) return;
            const selectedId = document.getElementById('selected_asset_id')?.value;
            if (!selectedId || selectedId === '0') {
                warning.style.display = 'none';
                return;
            }
            const asset = assets.find(a => String(a.id) === String(selectedId));
            if (!asset) {
                warning.style.display = 'none';
                return;
            }
            const assetTags = asset.tag_ids ? String(asset.tag_ids).split(',').map(s => s.trim()).filter(Boolean) : [];
            let match = showTagIds.length === 0;
            if (!match) {
                showTagIds.forEach(function (t) {
                    if (assetTags.includes(t)) match = true;
                });
            }
            if (!match) {
                warning.style.display = 'block';
                warning.textContent = 'Warning: Selected asset does not share any tags with this show.';
            } else {
                warning.style.display = 'none';
            }
        }

        function selectAsset(id, name, mimeType) {
            document.getElementById('selected_asset_id').value = id;
            document.getElementById('selected_asset_name').value = name;

            const thumbEl = document.getElementById('showGraphicThumb');
            if (thumbEl) {
                const asset = assets.find(a => String(a.id) === String(id));
                const mime = mimeType || (asset ? (asset.mime_type || '') : '');
                if (mime.includes('image')) {
                    thumbEl.innerHTML = `<img src="serve_asset.php?id=${encodeURIComponent(id)}" alt="">`;
                } else if (mime.includes('video')) {
                    thumbEl.innerHTML = '<span>&#9654; Video</span>';
                } else {
                    thumbEl.innerHTML = '<span>Selected</span>';
                }
            }

            closeAssetModal();
            updateAssetTagWarning();
        }

        function toggleAssetModalUpload() {
            const div = document.getElementById('assetModalUpload');
            div.style.display = div.style.display === 'none' ? 'block' : 'none';
        }

        function uploadAssetInModal(btn) {
            const fileInput = document.getElementById('modalAssetFile');
            const file = fileInput.files[0];
            if (!file) return;

            const formData = new FormData();
            formData.append('action', 'upload_asset');
            formData.append('asset', file);
            showTagIds.forEach(t => formData.append('tag_ids[]', t));

            btn = btn || document.querySelector('#assetModalUpload button');
            const originalLabel = btn ? btn.innerText : 'Upload & Select';
            if (btn) {
                btn.disabled = true;
                btn.innerText = 'Uploading...';
            }

            fetch('api_upload.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerText = originalLabel;
                    }
                    if (data.success) {
                        const uploadedAsset = data.asset || {
                            id: data.asset_id,
                            filename_original: file.name,
                            display_name: file.name,
                            mime_type: file.type || '',
                            tag_ids: showTagIds.join(',')
                        };
                        assets.unshift(uploadedAsset);
                        fileInput.value = '';
                        filterAssetModal();
                        toggleAssetModalUpload();
                        selectAsset(uploadedAsset.id, uploadedAsset.display_name || uploadedAsset.filename_original, uploadedAsset.mime_type || '');
                    } else {
                        alert('Upload failed: ' + (data.error || (data.errors ? data.errors.join(', ') : 'Unknown error')));
                    }
                })
                .catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerText = originalLabel;
                    }
                    alert('Upload error.');
                    console.error(err);
                });
        }

        document.addEventListener('DOMContentLoaded', function () {
            const hidePastCb = document.getElementById('toggle-hide-past-entries');
            if (hidePastCb) {
                hidePastCb.addEventListener('change', updatePastRowsVisibility);
                updatePastRowsVisibility();
            }

            if (timeDialog) {
                timeDialog.addEventListener('click', function (e) {
                    if (e.target === timeDialog) {
                        closeTimeEntryDialog();
                    }
                });
            }

            updateAssetTagWarning();

            if (reopenDialogOnLoad) {
                const title = reopenDialogState.entry_key ? 'Edit Schedule Time Entry' : 'Add Schedule Time Entry';
                populateTimeEntryDialog(reopenDialogState, false, title);
                if (typeof timeDialog.showModal === 'function') {
                    timeDialog.showModal();
                } else {
                    timeDialog.setAttribute('open', 'open');
                }
            } else if (autoOpenEntryKey && showEntriesMap[autoOpenEntryKey]) {
                openEditTimeEntryDialog(autoOpenEntryKey);
            }
        });
    </script>

</body>

</html>
