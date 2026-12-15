<?php
require_once 'auth.php';
require_once '../db_connect.php';
require_once 'includes/ShowHelper.php';
date_default_timezone_set('America/New_York');

require_role(['admin', 'user', 'tag_editor']);

$errors = [];
$success_message = '';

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

// Existing shows for name correlation & graphic auto-fill
$existing_shows = ShowHelper::listExistingShowsSummary($pdo, $allowed_tag_ids, $is_unrestricted_role);
$existing_shows_by_key = [];
foreach ($existing_shows as $es) {
    $existing_shows_by_key[$es['show_key']] = $es;
}

// Default values
$default_start = new DateTime();
$default_start->modify('+5 minutes');
$default_date = $default_start->format('Y-m-d');
$default_time = $default_start->format('H:i');
$default_end = clone $default_start;
$default_end->modify('+1 hour');
$default_end_time = $default_end->format('H:i');

$event_name = '';
$description = '';
$asset_id = 0;
$sync_existing_asset = true;

$start_date = $default_date;
$start_time_val = $default_time;
$end_time_val = $default_end_time;
$selected_tag_ids = [];
$priority = 0;
$recurrence = 'none';
$recur_days = [];
$recur_forever = true;
$recur_until = '';

// Handle Duplicate Request
$event_id = 0;
if (isset($_GET['duplicate_id'])) {
    $event_id = (int) $_GET['duplicate_id'];
}

// Handle Pre-fill from URL (e.g. from Gap Filling)
if (isset($_GET['start_date']) && $_GET['start_date'] !== '') {
    $start_date = $_GET['start_date'];
}
if (isset($_GET['start_time']) && $_GET['start_time'] !== '') {
    $start_time_val = $_GET['start_time'];
    $dt = new DateTime($start_time_val);
    $dt->modify('+1 hour');
    $end_time_val = $dt->format('H:i');
}

// Capture Dashboard State
$dashboard_state = [
    'view' => $_GET['view'] ?? 'list',
    'date' => $_GET['date'] ?? date('Y-m-d'),
    'page' => $_GET['page'] ?? 1,
    'tag_id' => $_GET['tag_id'] ?? '',
    'type' => $_GET['type'] ?? '',
    'hide_past' => $_GET['hide_past'] ?? '',
    'per_page' => $_GET['per_page'] ?? '',
    'q' => $_GET['q'] ?? '',
    'sort' => $_GET['sort'] ?? '',
    'order' => $_GET['order'] ?? ''
];

if (isset($_GET['duplicate_id']) && $event_id > 0) {
    $stmt_dup = $pdo->prepare("SELECT * FROM events WHERE id = ?");
    $stmt_dup->execute([$event_id]);
    $dup_event = $stmt_dup->fetch(PDO::FETCH_ASSOC);

    if ($dup_event) {
        $event_name = $dup_event['event_name'] . " (Copy)";
        $description = ShowHelper::normalizeDescription($dup_event['description'] ?? null) ?? '';
        $stmt_tags = $pdo->prepare("SELECT tag_id FROM event_tags WHERE event_id = ?");
        $stmt_tags->execute([$event_id]);
        $selected_tag_ids = array_map('intval', $stmt_tags->fetchAll(PDO::FETCH_COLUMN));

        $priority = (int) $dup_event['priority'];
        $asset_id = (int) $dup_event['asset_id'];

        $recurrence = 'none';
        $recur_days = [];
        $recur_forever = false;
        $recur_until = '';

        $series_id = $dup_event['parent_event_id'] ?: $dup_event['id'];
        $stmt_check = $pdo->prepare("SELECT COUNT(*) FROM events WHERE parent_event_id = ? OR id = ?");
        $stmt_check->execute([$series_id, $series_id]);
        if ($stmt_check->fetchColumn() > 1) {
            $stmt_next = $pdo->prepare("SELECT start_time FROM events WHERE (parent_event_id = ? OR id = ?) AND start_time > ? ORDER BY start_time ASC LIMIT 1");
            $stmt_next->execute([$series_id, $series_id, $dup_event['start_time']]);
            $next_start = $stmt_next->fetchColumn();

            if ($next_start) {
                $d1 = new DateTime($dup_event['start_time']);
                $d2 = new DateTime($next_start);
                $diff = $d1->diff($d2);

                if ($diff->days == 1) {
                    $recurrence = 'daily';
                } elseif ($diff->days == 7) {
                    $recurrence = 'weekly';
                    $recur_days[] = $d1->format('w');
                }
            }

            $stmt_last = $pdo->prepare("SELECT start_time FROM events WHERE (parent_event_id = ? OR id = ?) ORDER BY start_time DESC LIMIT 1");
            $stmt_last->execute([$series_id, $series_id]);
            $last_start = $stmt_last->fetchColumn();

            if ($last_start) {
                $last_dt = new DateTime($last_start);
                $now = new DateTime();
                if ($last_dt->diff($now)->y > 5) {
                    $recur_forever = true;
                } else {
                    $recur_until = $last_dt->format('Y-m-d');
                }
            }
        }
    }
}

$entries = [
    [
        'start_date' => $start_date,
        'start_time' => $start_time_val,
        'end_time' => $end_time_val,
        'recurrence' => $recurrence,
        'recur_until' => $recur_until,
        'recur_forever' => $recur_forever,
        'recur_days' => $recur_days,
        'tag_ids' => $selected_tag_ids,
        'priority' => $priority,
    ]
];

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $event_name = trim((string) ($_POST['event_name'] ?? ''));
    $description_db = ShowHelper::normalizeDescription($_POST['description'] ?? null);
    $description = $description_db ?? '';
    $asset_id = (int) ($_POST['existing_asset_id'] ?? 0);
    $sync_existing_asset = isset($_POST['sync_existing_asset']);

    $raw_entries = $_POST['entries'] ?? null;
    if (!is_array($raw_entries) || empty($raw_entries)) {
        // Fallback for flat single-entry submission
        $raw_entries = [
            [
                'start_date' => $_POST['start_date'] ?? '',
                'start_time' => $_POST['start_time'] ?? '',
                'end_time' => $_POST['end_time'] ?? '',
                'recurrence' => $_POST['recurrence'] ?? 'none',
                'recur_until' => $_POST['recur_until'] ?? '',
                'recur_forever' => $_POST['recur_forever'] ?? null,
                'recur_days' => $_POST['recur_days'] ?? [],
                'tag_ids' => $_POST['tag_ids'] ?? [],
                'priority' => $_POST['priority'] ?? 0,
            ]
        ];
    }

    if ($event_name === '') {
        $errors[] = "Show name is required.";
    }
    if ($description_db !== null && ShowHelper::descriptionLength($description_db) > ShowHelper::MAX_DESCRIPTION_LENGTH) {
        $errors[] = "Description cannot exceed " . ShowHelper::MAX_DESCRIPTION_LENGTH . " characters.";
    }
    if ($asset_id <= 0) {
        $errors[] = "Please select a show graphic.";
    } else {
        $stmtAssetCheck = $pdo->prepare("SELECT id FROM assets WHERE id = ?");
        $stmtAssetCheck->execute([$asset_id]);
        if (!$stmtAssetCheck->fetchColumn()) {
            $errors[] = "Selected graphic asset does not exist.";
        }
    }

    $parsed_entries = [];
    $entries = [];
    $today_local = date('Y-m-d');
    $now_minus_one = (new DateTime())->modify('-1 minute');
    $valid_days = ['0', '1', '2', '3', '4', '5', '6'];

    $entry_num = 0;
    foreach ($raw_entries as $raw) {
        $entry_num++;
        $e_start_date = trim((string) ($raw['start_date'] ?? ''));
        $e_start_time = trim((string) ($raw['start_time'] ?? ''));
        $e_end_time = trim((string) ($raw['end_time'] ?? ''));
        $e_tag_ids = isset($raw['tag_ids']) && is_array($raw['tag_ids'])
            ? array_values(array_unique(array_map('intval', $raw['tag_ids'])))
            : [];
        $e_priority = (int) ($raw['priority'] ?? 0);
        if (!in_array($e_priority, [0, 1, 2, 3], true)) {
            $e_priority = 0;
        }
        $e_recurrence = (string) ($raw['recurrence'] ?? 'none');
        if (!in_array($e_recurrence, ['none', 'daily', 'weekly'], true)) {
            $e_recurrence = 'none';
        }
        $e_recur_until = trim((string) ($raw['recur_until'] ?? ''));
        $e_recur_forever = !empty($raw['recur_forever']);
        $raw_days = isset($raw['recur_days']) && is_array($raw['recur_days']) ? $raw['recur_days'] : [];
        $e_recur_days = array_values(array_unique(array_filter(array_map('strval', $raw_days), function ($d) use ($valid_days) {
            return in_array($d, $valid_days, true);
        })));
        sort($e_recur_days, SORT_NUMERIC);

        $entries[] = [
            'start_date' => $e_start_date,
            'start_time' => $e_start_time,
            'end_time' => $e_end_time,
            'recurrence' => $e_recurrence,
            'recur_until' => $e_recur_forever ? '' : $e_recur_until,
            'recur_forever' => $e_recur_forever,
            'recur_days' => $e_recur_days,
            'tag_ids' => $e_tag_ids,
            'priority' => $e_priority,
        ];

        $prefix = count($raw_entries) > 1 ? "Schedule #$entry_num: " : "";

        if ($e_start_date === '' || $e_start_time === '') {
            $errors[] = $prefix . "Start date and time are required.";
        }
        if ($e_end_time === '') {
            $errors[] = $prefix . "End time is required.";
        }
        if (empty($e_tag_ids)) {
            $errors[] = $prefix . "At least one tag is required.";
        }
        foreach ($e_tag_ids as $tid) {
            if (!in_array($tid, $allowed_tag_ids, true)) {
                $errors[] = $prefix . "Invalid tag selected: $tid";
                break;
            }
        }
        if ($e_recurrence === 'weekly' && empty($e_recur_days)) {
            $errors[] = $prefix . "Please select at least one day of the week for weekly recurrence.";
        }
        if ($e_recurrence !== 'none' && !$e_recur_forever && $e_recur_until !== '' && $e_start_date !== '' && $e_recur_until < $e_start_date) {
            $errors[] = $prefix . "Repeat Until date cannot be before Start Date.";
        }

        if ($e_start_date !== '' && $e_start_time !== '' && $e_end_time !== '') {
            try {
                $start_dt = new DateTime("$e_start_date $e_start_time");
                $end_dt = new DateTime("$e_start_date $e_end_time");
                if ($end_dt <= $start_dt) {
                    $end_dt->modify('+1 day');
                }

                if ($e_recurrence === 'none') {
                    if ($start_dt < $now_minus_one) {
                        $errors[] = $prefix . "Start time cannot be in the past.";
                    }
                } else {
                    if ($e_start_date < $today_local) {
                        $errors[] = $prefix . "Start date for recurring schedule cannot be in the past.";
                    }
                }

                $parsed_entries[] = [
                    'start_date' => $e_start_date,
                    'start_time' => $e_start_time,
                    'start_dt' => $start_dt,
                    'end_dt' => $end_dt,
                    'duration' => $end_dt->getTimestamp() - $start_dt->getTimestamp(),
                    'recurrence' => $e_recurrence,
                    'recur_days_str' => ($e_recurrence === 'weekly') ? implode(',', $e_recur_days) : '',
                    'end_date_db' => ($e_recur_forever || $e_recur_until === '') ? null : $e_recur_until,
                    'tag_ids' => $e_tag_ids,
                    'priority' => $e_priority,
                ];
            } catch (Exception $e) {
                $errors[] = $prefix . "Invalid date or time format.";
            }
        }
    }

    if (empty($parsed_entries) && empty($errors)) {
        $errors[] = "At least one schedule entry is required.";
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $show_key = ShowHelper::normalizeShowName($event_name);
            if ($sync_existing_asset && isset($existing_shows_by_key[$show_key])) {
                ShowHelper::syncShowDetails(
                    $pdo,
                    $existing_shows_by_key[$show_key]['show_name'],
                    $event_name,
                    $asset_id,
                    $allowed_tag_ids,
                    $is_unrestricted_role,
                    null,
                    null,
                    $description_db,
                    true
                );
            }

            $tzUtc = new DateTimeZone('UTC');
            foreach ($parsed_entries as $pe) {
                if ($pe['recurrence'] !== 'none') {
                    $sql_recur = "INSERT INTO recurring_events (event_name, description, start_time, duration, start_date, end_date, recurrence_type, recurrence_days, asset_id, priority) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt_recur = $pdo->prepare($sql_recur);
                    $stmt_recur->execute([
                        $event_name,
                        $description_db,
                        $pe['start_time'],
                        $pe['duration'],
                        $pe['start_date'],
                        $pe['end_date_db'],
                        $pe['recurrence'],
                        $pe['recur_days_str'],
                        $asset_id,
                        $pe['priority'],
                    ]);
                    $recur_id = (int) $pdo->lastInsertId();

                    $stmt_ret = $pdo->prepare("INSERT INTO recurring_event_tags (recurring_event_id, tag_id) VALUES (?, ?)");
                    foreach ($pe['tag_ids'] as $tid) {
                        $stmt_ret->execute([$recur_id, $tid]);
                    }
                } else {
                    $start_utc = (clone $pe['start_dt'])->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                    $end_utc = (clone $pe['end_dt'])->setTimezone($tzUtc)->format('Y-m-d H:i:s');
                    $primary_tag = $pe['tag_ids'][0];

                    $sql_event = "INSERT INTO events (event_name, description, start_time, end_time, asset_id, priority, tag_id) VALUES (?, ?, ?, ?, ?, ?, ?)";
                    $stmt_event = $pdo->prepare($sql_event);
                    $stmt_event->execute([$event_name, $description_db, $start_utc, $end_utc, $asset_id, $pe['priority'], $primary_tag]);
                    $new_event_id = (int) $pdo->lastInsertId();

                    $stmt_et = $pdo->prepare("INSERT INTO event_tags (event_id, tag_id) VALUES (?, ?)");
                    foreach ($pe['tag_ids'] as $tid) {
                        $stmt_et->execute([$new_event_id, $tid]);
                    }
                }
            }

            $pdo->commit();

            // Restore Dashboard State
            $redirect_params = [
                'view' => $_POST['dashboard_view'] ?? 'list',
                'date' => $_POST['dashboard_date'] ?? date('Y-m-d'),
                'page' => $_POST['dashboard_page'] ?? 1,
                'tag_id' => $_POST['dashboard_tag_id'] ?? '',
                'type' => $_POST['dashboard_type'] ?? '',
                'hide_past' => $_POST['dashboard_hide_past'] ?? '',
                'per_page' => $_POST['dashboard_per_page'] ?? '',
                'q' => $_POST['dashboard_q'] ?? '',
                'sort' => $_POST['dashboard_sort'] ?? '',
                'order' => $_POST['dashboard_order'] ?? ''
            ];
            $redirect_params = array_filter($redirect_params, fn($v) => $v !== '');

            header("Location: index.php?" . http_build_query($redirect_params));
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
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

// Pre-select asset name/mime if duplicating or re-rendering
$selected_asset_name = "No Asset Selected";
$selected_asset_mime = "";
if ($asset_id > 0) {
    foreach ($all_assets as $a) {
        if ((int) $a['id'] === $asset_id) {
            $selected_asset_name = $a['display_name'] ?: $a['filename_original'];
            $selected_asset_mime = (string) ($a['mime_type'] ?? '');
            break;
        }
    }
}

$is_edit = false;
$is_series = false;
$event_id = 0;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Event / Show - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
    <?php include 'includes/event_form_scripts.php'; ?>
</head>

<body>

    <?php include 'navbar.php'; ?>

    <div class="container">
        <div style="margin-bottom: 20px;">
            <a href="index.php?<?php echo htmlspecialchars(http_build_query($_GET)); ?>"
                style="color:var(--accent-color); text-decoration:none;">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
        </div>
        <h1>Create Show / Schedule Event</h1>

        <?php if (!empty($errors)): ?>
            <div class="message error">
                <ul><?php foreach ($errors as $e)
                    echo "<li>" . htmlspecialchars($e) . "</li>"; ?></ul>
            </div>
        <?php endif; ?>
        <?php if ($success_message): ?>
            <div class="message success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <?php include 'includes/event_form.php'; ?>
    </div>

    <footer>
        &copy;<?php echo date("Y") > 2025 ? "2025-" . date("Y") : "2025"; ?> WRHU Radio Hofstra University. Written by
        Gregory Pocali for WRHU with assistance from Google Gemini 3.
    </footer>

</body>

</html>
