<?php
require_once 'auth.php';
require_once '../db_connect.php';

$user_id = $_SESSION['user_id'];
$is_admin = is_admin();
$allowed_tag_ids = [];

if ($is_admin || has_role('user')) {
    $stmt = $pdo->query("SELECT id FROM tags");
    $allowed_tag_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $stmt = $pdo->prepare("SELECT tag_id FROM user_tags WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $allowed_tag_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
}

$asset_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
// Fetch asset with default tag info
$stmt = $pdo->prepare("SELECT a.*, 
                       GROUP_CONCAT(DISTINCT t_def.tag_name SEPARATOR ', ') as default_for_tags
                       FROM assets a 
                       LEFT JOIN default_assets da ON a.id = da.asset_id
                       LEFT JOIN tags t_def ON da.tag_id = t_def.id
                       WHERE a.id = ?
                       GROUP BY a.id");
$stmt->execute([$asset_id]);
$asset = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$asset) {
    die("Asset not found.");
}

// Permission Check
$stmt_tags = $pdo->prepare("SELECT tag_id FROM asset_tags WHERE asset_id = ?");
$stmt_tags->execute([$asset_id]);
$current_tag_ids = $stmt_tags->fetchAll(PDO::FETCH_COLUMN);

$has_permission = false;
if ($is_admin)
    $has_permission = true;
elseif ($asset['uploaded_by'] == $user_id)
    $has_permission = true;
else {
    foreach ($current_tag_ids as $tid) {
        if (in_array($tid, $allowed_tag_ids)) {
            $has_permission = true;
            break;
        }
    }
}

if (!$has_permission) {
    die("Permission denied.");
}

// Check for protection (Future Events or Default Asset)
$is_default = !empty($asset['default_for_tags']);
$protection_reasons = [];
if ($is_default)
    $protection_reasons[] = "Default Asset (" . $asset['default_for_tags'] . ")";

// Check events
$stmt_ev = $pdo->prepare("SELECT event_name FROM events WHERE asset_id = ? AND end_time >= NOW()");
$stmt_ev->execute([$asset_id]);
$future_events = $stmt_ev->fetchAll(PDO::FETCH_COLUMN);

$stmt_rev = $pdo->prepare("SELECT event_name FROM recurring_events WHERE asset_id = ? AND (end_date IS NULL OR (end_date >= CURDATE() AND end_date >= start_date))");
$stmt_rev->execute([$asset_id]);
$recur_events = $stmt_rev->fetchAll(PDO::FETCH_COLUMN);

foreach ($future_events as $ev)
    $protection_reasons[] = "Assigned to " . $ev . " (Single)";
foreach ($recur_events as $ev)
    $protection_reasons[] = "Assigned to " . $ev . " (Recurring)";

$is_protected = !empty($protection_reasons);
$protection_tooltip = "Cannot delete: " . implode('; ', $protection_reasons);

$errors = [];
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $display_name = trim($_POST['display_name']);
    $tag_ids = $_POST['tag_ids'] ?? [];

    // DEBUG LOGGING
    error_log("Edit Asset POST: " . print_r($_POST, true));
    error_log("Allowed Tags: " . print_r($allowed_tag_ids, true));
    error_log("Selected Tags: " . print_r($tag_ids, true));

    if (empty($display_name)) {
        $errors[] = "Display Name is required.";
    }

    // Validate Tags
    foreach ($tag_ids as $tid) {
        if (!in_array((int)$tid, array_map('intval', $allowed_tag_ids))) {
            $errors[] = "You do not have permission for one or more selected tags.";
            break;
        }
    }

    if (empty($errors)) {
        $pdo->prepare("UPDATE assets SET display_name = ? WHERE id = ?")->execute([$display_name, $asset_id]);
        $asset['display_name'] = $display_name;

        // Update Tags
        $pdo->prepare("DELETE FROM asset_tags WHERE asset_id = ?")->execute([$asset_id]);
        $stmt_ins = $pdo->prepare("INSERT INTO asset_tags (asset_id, tag_id) VALUES (?, ?)");
        foreach ($tag_ids as $tid) {
            $stmt_ins->execute([$asset_id, $tid]);
        }

        $success_message = "Asset updated.";
        // Refresh current tags
        $stmt_tags->execute([$asset_id]);
        $current_tag_ids = $stmt_tags->fetchAll(PDO::FETCH_COLUMN);
    }
}

// Fetch all tags for selection
if (!empty($allowed_tag_ids)) {
    $in_clause = implode(',', array_fill(0, count($allowed_tag_ids), '?'));
    $stmt_all_tags = $pdo->prepare("SELECT * FROM tags WHERE id IN ($in_clause) ORDER BY tag_name");
    $stmt_all_tags->execute($allowed_tag_ids);
    $all_tags = $stmt_all_tags->fetchAll(PDO::FETCH_ASSOC);
} else {
    $all_tags = [];
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Edit Asset - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
</head>

<body>
    <?php include 'navbar.php'; ?>
    <div class="container">
        <div style="margin-bottom: 20px;">
            <a href="manage_assets.php" style="color:var(--accent-color); text-decoration:none;">
                <i class="fas fa-arrow-left"></i> Back to Assets
            </a>
        </div>
        <div style="display:flex; align-items:center; gap:15px; margin-bottom: 20px;">
            <h1 style="margin:0;">Edit Asset</h1>
            <?php if ($has_permission): ?>
                    <?php if ($is_protected): ?>
                            <button type="button" class="btn-delete" disabled 
                                    title="<?php echo htmlspecialchars($protection_tooltip); ?>"
                                    style="padding: 5px 10px; font-size: 0.8em; width:auto; opacity: 0.5; cursor: not-allowed;">Delete Asset</button>
                    <?php else: ?>
                            <form action="manage_assets.php" method="POST"
                                onsubmit="return confirm('Delete this asset? This cannot be undone.');" style="margin:0;">
                                <input type="hidden" name="action" value="delete_asset">
                                <input type="hidden" name="asset_id" value="<?php echo $asset['id']; ?>">
                                <button type="submit" class="btn-delete" style="padding: 5px 10px; font-size: 0.8em; width:auto;">Delete
                                    Asset</button>
                            </form>
                    <?php endif; ?>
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

        <div class="card">
            <form method="POST">
                <div class="form-group">
                    <label>Original Filename (Read-only)</label>
                    <input type="text" value="<?php echo htmlspecialchars($asset['filename_original']); ?>" readonly
                        disabled style="opacity:0.7;">
                </div>
                <div class="form-group">
                    <label>Display Name</label>
                    <input type="text" name="display_name"
                        value="<?php echo htmlspecialchars($asset['display_name'] ?? $asset['filename_original']); ?>"
                        required>
                </div>

                <div class="form-group">
                    <label>Tags</label>
                    <div class="tag-toggle-group">
                        <?php foreach ($all_tags as $tag): ?>
                                <label class="tag-toggle <?php echo in_array($tag['id'], $current_tag_ids) ? 'active' : ''; ?>">
                                    <?php echo htmlspecialchars($tag['tag_name']); ?>
                                    <input type="checkbox" name="tag_ids[]" value="<?php echo $tag['id']; ?>"
                                        onchange="this.closest('.tag-toggle').classList.toggle('active', this.checked)"
                                        <?php echo in_array($tag['id'], $current_tag_ids) ? 'checked' : ''; ?>>
                                </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div style="display:flex; gap:10px;">
                    <button type="submit" class="btn" style="width:100%;">Save Changes</button>

                </div>
            </form>
        </div>
    </div>
    <script>
        function syncEditAssetTagToggles() {
            document.querySelectorAll('.tag-toggle input[type="checkbox"]').forEach(cb => {
                cb.closest('.tag-toggle').classList.toggle('active', cb.checked);
            });
        }
        window.addEventListener('pageshow', syncEditAssetTagToggles);
    </script>
</body>

</html>