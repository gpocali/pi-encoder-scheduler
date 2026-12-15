<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$current_page = basename($_SERVER['PHP_SELF']);
$user_role = $_SESSION['role'] ?? 'guest';
$user_id_nav = $_SESSION['user_id'] ?? 0;
?>
<!-- Bootstrap Icons -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

<nav class="navbar">
    <div class="container navbar-content">
        <div class="navbar-left">
            <a href="index.php" class="navbar-brand">
                <i class="bi bi-broadcast" aria-hidden="true"></i>
                <img src="wrhu-logo.png" alt="WRHU" width="192" height="52" class="navbar-brand-logo">
                <span>Scheduler</span>
            </a>
            <ul class="navbar-nav">
                <li>
                    <a href="index.php" class="<?php echo $current_page == 'index.php' ? 'active' : ''; ?>">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </li>
                <li>
                    <a href="stats.php" class="<?php echo $current_page == 'stats.php' ? 'active' : ''; ?>">
                        <i class="bi bi-graph-up"></i> Statistics
                    </a>
                </li>
                <li>
                    <a href="manage_assets.php"
                        class="<?php echo $current_page == 'manage_assets.php' ? 'active' : ''; ?>">
                        <i class="bi bi-collection-play"></i> Assets
                    </a>
                </li>
                <li>
                    <a href="create_event.php"
                        class="<?php echo $current_page == 'create_event.php' ? 'active' : ''; ?>">
                        <i class="bi bi-calendar-plus"></i> Create Event
                    </a>
                </li>
                <?php if (has_role('admin')): ?>
                <li>
                    <a href="external_sources.php" class="<?php echo $current_page == 'external_sources.php' ? 'active' : ''; ?>">
                        <i class="bi bi-plug"></i> External Sources
                    </a>
                </li>
                <li>
                    <a href="import_export.php" class="<?php echo $current_page == 'import_export.php' ? 'active' : ''; ?>">
                        <i class="bi bi-arrow-down-up"></i> Import / Export
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>
        <div class="navbar-user">
            <button id="global-upload-btn" class="btn btn-sm upload-btn">
                <i class="bi bi-cloud-upload"></i> Upload Asset
            </button>

            <div class="dropdown">
                <a href="#" class="dropdown-toggle">
                    <i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($_SESSION['username'] ?? 'User'); ?>
                    <i class="bi bi-caret-down-fill" style="font-size:0.8em;"></i>
                </a>
                <div class="dropdown-content">
                    <a href="profile.php"><i class="bi bi-gear"></i> Profile Settings</a>
                    <?php if (has_role('admin')): ?>
                        <a href="manage_users.php"><i class="bi bi-people"></i> Manage Users</a>
                        <a href="external_sources.php"><i class="bi bi-plug"></i> External Sources</a>
                        <a href="import_export.php"><i class="bi bi-arrow-down-up"></i> Import / Export</a>
                    <?php endif; ?>
                    <?php if (has_role(['admin', 'user'])): ?>
                        <a href="default_assets.php"><i class="bi bi-images"></i> Default Assets</a>
                    <?php endif; ?>
                    <?php if (has_role('admin')): ?>
                        <a href="manage_tags.php"><i class="bi bi-tags"></i> Manage Tags</a>
                    <?php endif; ?>
                    <a href="schedule.php" target="_blank" rel="noopener"><i class="bi bi-calendar3"></i> Public Schedule</a>
                    <div class="dropdown-divider"></div>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
</nav>

<!-- Global Upload Modal -->
<div id="globalUploadModal" class="modal"
    style="display:none; position:fixed; z-index:1000; left:0; top:0; width:100%; height:100%; overflow:auto; background-color:rgba(0,0,0,0.8);">
    <div class="modal-content"
        style="background-color:#222; margin:10% auto; padding:20px; border:1px solid #444; width:80%; max-width:600px; color:#fff; border-radius:8px;">
        <span class="close" onclick="closeUploadModal()"
            style="color:#aaa; float:right; font-size:28px; font-weight:bold; cursor:pointer;">&times;</span>
        <h2><i class="bi bi-cloud-upload"></i> Upload Asset</h2>
        <form id="globalUploadForm" enctype="multipart/form-data">
            <div class="form-group" style="margin-bottom:15px;">
                <label style="display:block; margin-bottom:5px;">Select Tags</label>

                <!-- Tag Buttons Container -->
                <div class="tag-button-group" id="globalTagButtons"
                    style="display:flex; flex-wrap:wrap; gap:8px; max-height:150px; overflow-y:auto; padding:5px; border:1px solid #444; border-radius:4px; background:#1a1a1a;">
                    <?php
                    // Ensure tags are available
                    if (!isset($tags)) {
                        require_once '../db_connect.php'; // Ensure DB connection
                        if (has_role(['admin', 'user'])) {
                            $stmt = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name");
                            $tags_nav = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        } else {
                            $stmt = $pdo->prepare("SELECT t.id, t.tag_name FROM tags t JOIN user_tags ut ON t.id = ut.tag_id WHERE ut.user_id = ? ORDER BY t.tag_name");
                            $stmt->execute([$user_id_nav]);
                            $tags_nav = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        }
                    } else {
                        $tags_nav = $tags;
                    }

                    foreach ($tags_nav as $tag): ?>
                        <button type="button" class="tag-btn" data-id="<?php echo $tag['id']; ?>"
                            onclick="toggleGlobalTag(this)"
                            style="padding:6px 12px; background:#333; border:1px solid #555; color:#ccc; border-radius:20px; cursor:pointer; font-size:0.9em;">
                            <?php echo htmlspecialchars($tag['tag_name']); ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Hidden Inputs Container -->
                <div id="globalTagInputs"></div>
            </div>

            <div class="form-group" style="margin-bottom:15px;">
                <label style="display:block; margin-bottom:5px;">File</label>
                <div id="global-drop-zone" class="drop-zone"
                    style="border: 2px dashed #666; padding: 40px; text-align: center; cursor: pointer; margin-bottom: 15px; background: #222;">
                    <p style="font-size: 1.2em; color: var(--accent-color); margin-bottom: 10px;"><i
                            class="bi bi-cloud-arrow-up" style="font-size: 2em;"></i><br>Drag & Drop files here</p>
                    <p style="color: #aaa;">or click to select</p>
                    <div id="global-file-list" style="margin-top:10px; font-size:0.9em; color:#fff;"></div>
                </div>
                <input type="file" name="asset" id="global-file-input" style="display:none;">
            </div>
            <button type="submit" class="btn"
                style="background:var(--accent-color); color:#000; border:none; padding:10px 20px; border-radius:4px; cursor:pointer; font-weight:bold;">
                <i class="bi bi-upload"></i> Upload
            </button>
            <div id="uploadStatus" class="message"
                style="display:none; margin-top:10px; padding:10px; border-radius:4px;"></div>
        </form>
    </div>
</div>

<script>
    // Modal Logic
    const uploadModal = document.getElementById('globalUploadModal');
    const uploadBtn = document.getElementById('global-upload-btn');
    const globalDropZone = document.getElementById('global-drop-zone');
    const globalFileInput = document.getElementById('global-file-input');
    const globalFileList = document.getElementById('global-file-list');

    if (uploadBtn) {
        uploadBtn.onclick = function (e) {
            e.preventDefault();
            uploadModal.style.display = "block";
            loadLastTags();
        }
    }

    function closeUploadModal() {
        uploadModal.style.display = "none";
    }

    window.onclick = function (event) {
        if (event.target == uploadModal) {
            uploadModal.style.display = "none";
        }
    }

    // Drag and Drop Logic
    globalDropZone.onclick = () => globalFileInput.click();

    globalDropZone.ondragover = (e) => {
        e.preventDefault();
        globalDropZone.classList.add('dragover');
        globalDropZone.style.borderColor = 'var(--accent-color)';
        globalDropZone.style.background = 'rgba(187, 134, 252, 0.1)';
    };

    globalDropZone.ondragleave = () => {
        globalDropZone.classList.remove('dragover');
        globalDropZone.style.borderColor = '#666';
        globalDropZone.style.background = '#222';
    };

    globalDropZone.ondrop = (e) => {
        e.preventDefault();
        globalDropZone.classList.remove('dragover');
        globalDropZone.style.borderColor = '#666';
        globalDropZone.style.background = '#222';
        globalFileInput.files = e.dataTransfer.files;
        updateGlobalFileList();
    };

    globalFileInput.onchange = updateGlobalFileList;

    function updateGlobalFileList() {
        globalFileList.innerHTML = '';
        if (globalFileInput.files.length > 0) {
            for (let i = 0; i < globalFileInput.files.length; i++) {
                globalFileList.innerHTML += '<div>' + globalFileInput.files[i].name + '</div>';
            }
        } else {
            globalFileList.innerHTML = '';
        }
    }

    // Tag Selection Logic
    function toggleGlobalTag(btn) {
        btn.classList.toggle('active');
        updateGlobalTagStyles(btn);
        updateGlobalHiddenInputs();
    }

    function updateGlobalTagStyles(btn) {
        if (btn.classList.contains('active')) {
            btn.style.background = 'var(--accent-color)';
            btn.style.color = '#000';
            btn.style.borderColor = 'var(--accent-color)';
            btn.style.fontWeight = 'bold';
        } else {
            btn.style.background = '#333';
            btn.style.color = '#ccc';
            btn.style.borderColor = '#555';
            btn.style.fontWeight = 'normal';
        }
    }

    function updateGlobalHiddenInputs() {
        const container = document.getElementById('globalTagInputs');
        container.innerHTML = '';
        const activeBtns = document.querySelectorAll('#globalTagButtons .tag-btn.active');
        activeBtns.forEach(btn => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'tag_ids[]';
            input.value = btn.dataset.id;
            container.appendChild(input);
        });

        // Save to local storage
        const selectedIds = Array.from(activeBtns).map(btn => btn.dataset.id);
        localStorage.setItem('lastUploadTags', JSON.stringify(selectedIds));
    }

    function loadLastTags() {
        let lastTags = [];
        try {
            const parsed = JSON.parse(localStorage.getItem('lastUploadTags') || '[]');
            if (Array.isArray(parsed)) {
                lastTags = parsed.map(String);
            }
        } catch (e) {
            lastTags = [];
        }
        const buttons = document.querySelectorAll('#globalTagButtons .tag-btn');
        buttons.forEach(btn => {
            if (lastTags.includes(String(btn.dataset.id))) {
                btn.classList.add('active');
            } else {
                btn.classList.remove('active');
            }
            updateGlobalTagStyles(btn);
        });
        updateGlobalHiddenInputs();
    }

    // AJAX Upload
    document.getElementById('globalUploadForm').onsubmit = function (e) {
        e.preventDefault();
        const statusDiv = document.getElementById('uploadStatus');
        if (!globalFileInput.files || globalFileInput.files.length === 0) {
            statusDiv.style.display = 'block';
            statusDiv.className = 'message error';
            statusDiv.style.background = 'rgba(207, 102, 121, 0.2)';
            statusDiv.style.color = 'var(--error-color)';
            statusDiv.style.border = '1px solid var(--error-color)';
            statusDiv.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Please select a file to upload.';
            return;
        }
        const formData = new FormData(this);
        statusDiv.style.display = 'block';
        statusDiv.className = 'message';
        statusDiv.style.background = '#444';
        statusDiv.innerHTML = '<i class="bi bi-hourglass-split"></i> Uploading...';

        fetch('api_upload.php', {
            method: 'POST',
            body: formData
        })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    statusDiv.className = 'message success';
                    statusDiv.style.background = 'rgba(3, 218, 198, 0.2)';
                    statusDiv.style.color = 'var(--secondary-color)';
                    statusDiv.style.border = '1px solid var(--secondary-color)';
                    statusDiv.innerHTML = '<i class="bi bi-check-circle"></i> ' + data.message;
                    setTimeout(() => {
                        closeUploadModal();
                        statusDiv.style.display = 'none';
                        if (window.location.href.includes('manage_assets.php') || window.location.href.includes('create_event.php') || window.location.href.includes('edit_event.php')) {
                            window.location.reload();
                        }
                    }, 1500);
                } else {
                    statusDiv.className = 'message error';
                    statusDiv.style.background = 'rgba(207, 102, 121, 0.2)';
                    statusDiv.style.color = 'var(--error-color)';
                    statusDiv.style.border = '1px solid var(--error-color)';
                    statusDiv.innerHTML = '<i class="bi bi-exclamation-triangle"></i> ' + data.error;
                }
            })
            .catch(error => {
                statusDiv.className = 'message error';
                statusDiv.innerHTML = 'An error occurred.';
                console.error(error);
            });
    };
</script>