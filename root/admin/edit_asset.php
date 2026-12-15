<?php
require_once 'auth.php';
require_once '../db_connect.php';
require_once __DIR__ . '/includes/AssetReplacer.php';
require_once __DIR__ . '/includes/AssetUsageHelper.php';

if (!function_exists('formatBytes')) {
    function formatBytes($bytes, $precision = 2)
    {
        $units = array('B', 'KB', 'MB', 'GB', 'TB');
        $bytes = max((float) $bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}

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
$allowed_tag_ints = array_map('intval', $allowed_tag_ids);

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
$current_tag_ids = array_map('intval', $stmt_tags->fetchAll(PDO::FETCH_COLUMN));

$has_permission = false;
if ($is_admin)
    $has_permission = true;
elseif ($asset['uploaded_by'] == $user_id)
    $has_permission = true;
else {
    foreach ($current_tag_ids as $tid) {
        if (in_array($tid, $allowed_tag_ints, true)) {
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

// Check events
$stmt_ev = $pdo->prepare("SELECT id, event_name, start_time, end_time FROM events WHERE asset_id = ? AND end_time >= NOW() ORDER BY start_time ASC, id ASC");
$stmt_ev->execute([$asset_id]);
$future_event_rows = $stmt_ev->fetchAll(PDO::FETCH_ASSOC);

$stmt_rev = $pdo->prepare("SELECT id, event_name, start_time, recurrence_type, recurrence_days, start_date, end_date FROM recurring_events WHERE asset_id = ? AND (end_date IS NULL OR (end_date >= CURDATE() AND end_date >= start_date)) ORDER BY event_name ASC, id ASC");
$stmt_rev->execute([$asset_id]);
$recur_event_rows = $stmt_rev->fetchAll(PDO::FETCH_ASSOC);

$linked_events = AssetUsageHelper::normalizeEvents($recur_event_rows, $future_event_rows);
$linked_events_count = count($linked_events);
$is_protected = $is_default || $linked_events_count > 0;
$protection_tooltip = AssetUsageHelper::buildProtectionTooltip(
    $asset['default_for_tags'] ?? null,
    $linked_events
);

$errors = [];
$success_message = '';

if (isset($_GET['saved'])) {
    if ($_GET['saved'] === 'replaced') {
        $success_message = "Asset file replaced and changes saved. All linked events and defaults now use the new graphic.";
    } elseif ($_GET['saved'] === 'updated') {
        $success_message = "Asset updated.";
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 0) {
        $errors[] = "Uploaded file exceeds the server's maximum upload size limit.";
    } else {
        $display_name = trim((string) ($_POST['display_name'] ?? ''));
        $raw_tag_ids = is_array($_POST['tag_ids'] ?? null) ? $_POST['tag_ids'] : [];
        $tag_ids = array_values(array_unique(array_filter(array_map('intval', $raw_tag_ids), static function ($t) {
            return $t > 0;
        })));

        if ($display_name === '') {
            $errors[] = "Display Name is required.";
        }

        // Validate Tags
        foreach ($tag_ids as $tid) {
            if (!in_array($tid, $allowed_tag_ints, true)) {
                $errors[] = "You do not have permission for one or more selected tags.";
                break;
            }
        }

        $has_replacement_file = isset($_FILES['replacement_file'])
            && (int) ($_FILES['replacement_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if (empty($errors) && $has_replacement_file) {
            $replacer = new AssetReplacer($pdo);
            $replace_result = $replacer->replaceAssetFile($asset_id, $_FILES['replacement_file'], $tag_ids, (int) $user_id);
            if (empty($replace_result['success'])) {
                $errors[] = $replace_result['error'] ?? 'Failed to replace asset file.';
            }
        }

        if (empty($errors)) {
            $pdo->prepare("UPDATE assets SET display_name = ? WHERE id = ?")->execute([$display_name, $asset_id]);

            // Update Tags
            $pdo->prepare("DELETE FROM asset_tags WHERE asset_id = ?")->execute([$asset_id]);
            $stmt_ins = $pdo->prepare("INSERT INTO asset_tags (asset_id, tag_id) VALUES (?, ?)");
            foreach ($tag_ids as $tid) {
                $stmt_ins->execute([$asset_id, $tid]);
            }

            header("Location: edit_asset.php?id=" . $asset_id . "&saved=" . ($has_replacement_file ? 'replaced' : 'updated'));
            exit;
        }

        // Preserve user edits on validation/upload failure
        if ($display_name !== '') {
            $asset['display_name'] = $display_name;
        }
        $current_tag_ids = $tag_ids;
    }
}

// Fetch all tags for selection
if (!empty($allowed_tag_ints)) {
    $in_clause = implode(',', array_fill(0, count($allowed_tag_ints), '?'));
    $stmt_all_tags = $pdo->prepare("SELECT * FROM tags WHERE id IN ($in_clause) ORDER BY tag_name");
    $stmt_all_tags->execute($allowed_tag_ints);
    $all_tags = $stmt_all_tags->fetchAll(PDO::FETCH_ASSOC);
} else {
    $all_tags = [];
}

$version_param = !empty($asset['md5_hash']) ? '&v=' . urlencode((string) $asset['md5_hash']) : '';
$current_file_url = 'serve_asset.php?id=' . (int) $asset['id'] . $version_param;
$current_mime = (string) ($asset['mime_type'] ?? '');
$is_image = strpos($current_mime, 'image') !== false;
$is_video = strpos($current_mime, 'video') !== false;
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
                <i class="bi bi-arrow-left"></i> Back to Assets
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
                        <input type="hidden" name="asset_id" value="<?php echo (int) $asset['id']; ?>">
                        <button type="submit" class="btn-delete" style="padding: 5px 10px; font-size: 0.8em; width:auto;">Delete
                            Asset</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="message error">
                <ul><?php foreach ($errors as $e): ?>
                        <li><?php echo htmlspecialchars($e); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <?php if ($success_message): ?>
            <div class="message success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <div class="card">
            <div class="asset-edit-overview">
                <div class="asset-edit-preview">
                    <?php if ($is_image): ?>
                        <img src="<?php echo htmlspecialchars($current_file_url, ENT_QUOTES); ?>" alt="<?php echo htmlspecialchars($asset['display_name'] ?? $asset['filename_original']); ?>">
                    <?php elseif ($is_video): ?>
                        <video src="<?php echo htmlspecialchars($current_file_url, ENT_QUOTES); ?>" controls muted></video>
                    <?php else: ?>
                        <span style="color:#777;">No Preview</span>
                    <?php endif; ?>
                </div>
                <div class="asset-edit-meta">
                    <h3 style="margin:0 0 8px 0;">Current Graphic</h3>
                    <div class="asset-meta-line"><strong>Original Filename:</strong> <?php echo htmlspecialchars((string) $asset['filename_original']); ?></div>
                    <div class="asset-meta-line"><strong>File Size:</strong> <?php echo htmlspecialchars(formatBytes($asset['size_bytes'] ?? 0)); ?></div>
                    <div class="asset-meta-line"><strong>MIME Type:</strong> <?php echo htmlspecialchars($current_mime !== '' ? $current_mime : 'Unknown'); ?></div>
                    <?php if ($is_protected): ?>
                        <?php
                        $linked_summary_parts = [];
                        if ($is_default) {
                            $linked_summary_parts[] = 'Default Asset (' . $asset['default_for_tags'] . ')';
                        }
                        if ($linked_events_count > 0) {
                            $linked_summary_parts[] = $linked_events_count . ' active/upcoming ' . ($linked_events_count === 1 ? 'event' : 'events');
                        }
                        ?>
                        <div class="asset-usage-note">
                            <strong><i class="bi bi-link-45deg"></i> Currently Linked:</strong>
                            <?php echo htmlspecialchars(implode(' · ', $linked_summary_parts)); ?><?php if ($linked_events_count > 0): ?> (<a href="#linked-events">View full list below</a>)<?php endif; ?>.
                            Replacing the file below automatically updates all linked events and defaults without relinking.
                        </div>
                    <?php else: ?>
                        <div class="asset-usage-note asset-usage-note-neutral">
                            Replacing the file updates the graphic everywhere this asset entry is referenced while keeping its name and tags.
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" enctype="multipart/form-data" id="editAssetForm">
                <div class="form-group">
                    <label for="display_name">Display Name</label>
                    <input type="text" id="display_name" name="display_name"
                        value="<?php echo htmlspecialchars((string) ($asset['display_name'] ?? $asset['filename_original'])); ?>"
                        required>
                </div>

                <div class="form-group">
                    <label>Tags</label>
                    <div class="tag-toggle-group">
                        <?php foreach ($all_tags as $tag): ?>
                            <label class="tag-toggle <?php echo in_array((int) $tag['id'], $current_tag_ids, true) ? 'active' : ''; ?>">
                                <?php echo htmlspecialchars($tag['tag_name']); ?>
                                <input type="checkbox" name="tag_ids[]" value="<?php echo (int) $tag['id']; ?>"
                                    onchange="this.closest('.tag-toggle').classList.toggle('active', this.checked)"
                                    <?php echo in_array((int) $tag['id'], $current_tag_ids, true) ? 'checked' : ''; ?>>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-group">
                    <label for="replacement_file">Replace Underlying File (Optional)</label>
                    <p class="asset-replace-hint">
                        Upload a new graphic or video to substitute for the current file. The asset's name, ID, tags, and all linked events or default assignments remain intact.
                    </p>
                    <div id="replace-drop-zone" class="asset-replace-dropzone" role="button" tabindex="0"
                        aria-label="Choose a replacement file by clicking, pressing Enter, or dragging and dropping">
                        <i class="bi bi-arrow-repeat" style="font-size:1.8em; color:var(--accent-color);"></i>
                        <div style="margin-top:6px; font-weight:bold; color:#fff;">Drag &amp; drop a new file here, or click to browse</div>
                        <div style="margin-top:4px; font-size:0.85em; color:#aaa;">Supports images and video files</div>
                    </div>
                    <input type="file" name="replacement_file" id="replacement_file" accept="image/*,video/*" style="display:none;">

                    <div id="replacement-preview-box" class="asset-replace-preview" hidden>
                        <div id="replacement-preview-media" class="asset-replace-preview-media"></div>
                        <div class="asset-replace-preview-info">
                            <div id="replacement-file-name" style="font-weight:bold; word-break:break-word;"></div>
                            <div id="replacement-file-size" style="font-size:0.85em; color:#aaa; margin-top:2px;"></div>
                            <button type="button" id="clear-replacement-btn" class="btn btn-sm btn-secondary" style="margin-top:8px;">Clear Selection</button>
                        </div>
                    </div>
                </div>

                <div style="display:flex; gap:10px;">
                    <button type="submit" id="saveAssetBtn" class="btn" style="width:100%;">Save Changes</button>
                </div>
            </form>
        </div>

        <section id="linked-events" class="card asset-linked-events-card" aria-labelledby="linked-events-heading">
            <div class="asset-linked-events-header">
                <h2 id="linked-events-heading">Events Using This Asset</h2>
                <span class="asset-linked-events-count"><?php echo (int) $linked_events_count; ?></span>
            </div>
            <?php if ($linked_events_count > 6): ?>
                <div class="asset-linked-events-filter">
                    <label for="linkedEventsFilter" class="visually-hidden">Filter events using this asset</label>
                    <input type="search" id="linkedEventsFilter" placeholder="Filter linked events by name or schedule...">
                </div>
            <?php endif; ?>
            <?php if ($linked_events_count > 0): ?>
                <ul class="asset-linked-events-list" id="linkedEventsList">
                    <?php foreach ($linked_events as $ev): ?>
                        <li class="asset-linked-event-row"
                            data-search="<?php echo htmlspecialchars(strtolower($ev['label'] . ' ' . $ev['schedule_summary']), ENT_QUOTES); ?>">
                            <div class="asset-linked-event-main">
                                <div class="asset-linked-event-title-row">
                                    <?php if ($ev['edit_url'] !== ''): ?>
                                        <a href="<?php echo htmlspecialchars($ev['edit_url'], ENT_QUOTES); ?>"
                                            class="asset-linked-event-name"><?php echo htmlspecialchars($ev['event_name']); ?></a>
                                    <?php else: ?>
                                        <span class="asset-linked-event-name"><?php echo htmlspecialchars($ev['event_name']); ?></span>
                                    <?php endif; ?>
                                    <span class="asset-card-event-type asset-card-event-type-<?php echo $ev['type'] === 'recurring' ? 'recurring' : 'single'; ?>">
                                        <?php echo $ev['type'] === 'recurring' ? 'Recurring' : 'Single'; ?>
                                    </span>
                                </div>
                                <?php if ($ev['schedule_summary'] !== ''): ?>
                                    <div class="asset-linked-event-schedule"><?php echo htmlspecialchars($ev['schedule_summary']); ?></div>
                                <?php endif; ?>
                            </div>
                            <?php if ($ev['edit_url'] !== ''): ?>
                                <a href="<?php echo htmlspecialchars($ev['edit_url'], ENT_QUOTES); ?>"
                                    class="btn btn-sm btn-secondary asset-linked-event-edit">Edit Event<span class="visually-hidden"> <?php echo htmlspecialchars($ev['event_name']); ?></span></a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($linked_events_count > 6): ?>
                    <p id="linkedEventsNoMatches" class="asset-linked-event-empty" hidden>No matching events found.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="asset-linked-event-empty">No active or upcoming events currently use this asset.</p>
            <?php endif; ?>
        </section>
    </div>
    <script>
        function syncEditAssetTagToggles() {
            document.querySelectorAll('.tag-toggle input[type="checkbox"]').forEach(cb => {
                cb.closest('.tag-toggle').classList.toggle('active', cb.checked);
            });
        }
        window.addEventListener('pageshow', syncEditAssetTagToggles);

        (function () {
            const dropZone = document.getElementById('replace-drop-zone');
            const fileInput = document.getElementById('replacement_file');
            const previewBox = document.getElementById('replacement-preview-box');
            const previewMedia = document.getElementById('replacement-preview-media');
            const fileNameEl = document.getElementById('replacement-file-name');
            const fileSizeEl = document.getElementById('replacement-file-size');
            const clearBtn = document.getElementById('clear-replacement-btn');
            const submitBtn = document.getElementById('saveAssetBtn');
            const form = document.getElementById('editAssetForm');
            let currentObjectUrl = null;

            function formatClientBytes(bytes) {
                if (!bytes || bytes <= 0) return '0 B';
                const units = ['B', 'KB', 'MB', 'GB'];
                const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
                return (bytes / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 2) + ' ' + units[i];
            }

            function revokeCurrentUrl() {
                if (currentObjectUrl) {
                    URL.revokeObjectURL(currentObjectUrl);
                    currentObjectUrl = null;
                }
            }

            function updateReplacementPreview() {
                revokeCurrentUrl();
                previewMedia.innerHTML = '';

                const file = fileInput.files && fileInput.files[0];
                if (!file) {
                    previewBox.hidden = true;
                    submitBtn.textContent = 'Save Changes';
                    return;
                }

                fileNameEl.textContent = file.name;
                fileSizeEl.textContent = formatClientBytes(file.size) + (file.type ? ' · ' + file.type : '');

                if (file.type && file.type.startsWith('image/')) {
                    currentObjectUrl = URL.createObjectURL(file);
                    const img = document.createElement('img');
                    img.src = currentObjectUrl;
                    img.alt = file.name;
                    previewMedia.appendChild(img);
                } else if (file.type && file.type.startsWith('video/')) {
                    currentObjectUrl = URL.createObjectURL(file);
                    const video = document.createElement('video');
                    video.src = currentObjectUrl;
                    video.controls = true;
                    video.muted = true;
                    previewMedia.appendChild(video);
                } else {
                    const span = document.createElement('span');
                    span.style.color = '#aaa';
                    span.textContent = 'Selected file ready to upload';
                    previewMedia.appendChild(span);
                }

                previewBox.hidden = false;
                submitBtn.textContent = 'Replace File & Save Changes';
            }

            dropZone.addEventListener('click', function () {
                fileInput.click();
            });

            dropZone.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInput.click();
                }
            });

            dropZone.addEventListener('dragover', function (e) {
                e.preventDefault();
                dropZone.classList.add('is-dragover');
            });

            dropZone.addEventListener('dragleave', function () {
                dropZone.classList.remove('is-dragover');
            });

            dropZone.addEventListener('drop', function (e) {
                e.preventDefault();
                dropZone.classList.remove('is-dragover');
                if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                    const dt = new DataTransfer();
                    dt.items.add(e.dataTransfer.files[0]);
                    fileInput.files = dt.files;
                    updateReplacementPreview();
                }
            });

            fileInput.addEventListener('change', updateReplacementPreview);

            clearBtn.addEventListener('click', function () {
                fileInput.value = '';
                updateReplacementPreview();
            });

            form.addEventListener('submit', function () {
                if (fileInput.files && fileInput.files.length > 0) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Uploading & Saving...';
                }
            });

            window.addEventListener('beforeunload', revokeCurrentUrl);
        })();

        (function () {
            const filterInput = document.getElementById('linkedEventsFilter');
            const listEl = document.getElementById('linkedEventsList');
            const emptyEl = document.getElementById('linkedEventsNoMatches');
            if (!filterInput || !listEl) return;

            const rows = Array.from(listEl.querySelectorAll('.asset-linked-event-row'));
            filterInput.addEventListener('input', function () {
                const query = this.value.trim().toLowerCase();
                let visibleCount = 0;

                rows.forEach(function (row) {
                    const haystack = row.getAttribute('data-search') || '';
                    const matches = query === '' || haystack.includes(query);
                    row.hidden = !matches;
                    if (matches) {
                        visibleCount++;
                    }
                });

                if (emptyEl) {
                    emptyEl.hidden = visibleCount > 0;
                }
            });
        })();
    </script>
</body>

</html>
