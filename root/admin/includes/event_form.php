<?php
// Expects:
// $event_name, $description, $asset_id, $selected_asset_name, $selected_asset_mime
// $entries (array of schedule entries)
// $tags, $existing_shows, $sync_existing_asset
// $dashboard_state (array)
?>

<form action="create_event.php" method="POST" id="createShowForm">
    <!-- Preserve Dashboard State for Create -->
    <input type="hidden" name="dashboard_view" value="<?php echo htmlspecialchars($dashboard_state['view']); ?>">
    <input type="hidden" name="dashboard_date" value="<?php echo htmlspecialchars($dashboard_state['date']); ?>">
    <input type="hidden" name="dashboard_page" value="<?php echo htmlspecialchars($dashboard_state['page']); ?>">
    <input type="hidden" name="dashboard_tag_id" value="<?php echo htmlspecialchars($dashboard_state['tag_id']); ?>">
    <input type="hidden" name="dashboard_hide_past" value="<?php echo htmlspecialchars($dashboard_state['hide_past']); ?>">
    <input type="hidden" name="dashboard_type" value="<?php echo htmlspecialchars($dashboard_state['type']); ?>">
    <input type="hidden" name="dashboard_per_page" value="<?php echo htmlspecialchars($dashboard_state['per_page']); ?>">
    <input type="hidden" name="dashboard_q" value="<?php echo htmlspecialchars($dashboard_state['q']); ?>">
    <input type="hidden" name="dashboard_sort" value="<?php echo htmlspecialchars($dashboard_state['sort']); ?>">
    <input type="hidden" name="dashboard_order" value="<?php echo htmlspecialchars($dashboard_state['order']); ?>">

    <!-- Section 1: Shared Show Details -->
    <div class="card">
        <h2 style="margin-top:0;">Show Details</h2>
        <p style="color:#aaa; margin-top:-6px; margin-bottom:1.25em; font-size:0.92em;">
            Events with the same name are grouped into one Show and share the show name, description, and graphic.
        </p>

        <div class="form-group">
            <label for="event_name">Show Name</label>
            <input type="text" id="event_name" name="event_name" list="existing-shows-list"
                value="<?php echo htmlspecialchars($event_name); ?>"
                placeholder="Enter a new or existing show name..."
                autocomplete="off" required oninput="onShowNameInput()">
            <datalist id="existing-shows-list">
                <?php foreach ($existing_shows as $es): ?>
                    <option value="<?php echo htmlspecialchars($es['show_name']); ?>">
                <?php endforeach; ?>
            </datalist>
        </div>

        <div id="show-correlation-banner" class="show-correlation-banner" hidden>
            <div class="show-correlation-top">
                <div>
                    <strong id="show-correlation-title">Matches existing show</strong>
                    <div id="show-correlation-meta" style="font-size:0.88em; color:#ccc; margin-top:2px;"></div>
                </div>
                <a id="show-correlation-link" href="#" class="btn btn-sm btn-secondary">Open Show Editor</a>
            </div>
            <label id="sync-existing-asset-wrap" class="show-correlation-sync" hidden>
                <input type="checkbox" name="sync_existing_asset" id="sync_existing_asset" value="1"
                    <?php echo !empty($sync_existing_asset) ? 'checked' : ''; ?>>
                <span>Also update the graphic and description on existing active schedules for this show</span>
            </label>
        </div>

        <div class="form-group">
            <label for="event_description">Description <span class="label-optional">(Optional)</span></label>
            <textarea id="event_description" name="description" rows="3"
                maxlength="<?php echo ShowHelper::MAX_DESCRIPTION_LENGTH; ?>"
                class="event-description-textarea"
                aria-describedby="event-description-help"
                placeholder="Add an optional description to display on the public schedule..."
                oninput="onShowDescriptionInput()"><?php echo htmlspecialchars($description ?? ''); ?></textarea>
            <small id="event-description-help" class="form-field-help">Optional. Displayed on the public schedule view (up to 2,000 characters).</small>
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="selected_asset_name">Show Graphic</label>
            <div class="show-graphic-row">
                <div class="show-graphic-thumb" id="showGraphicThumb">
                    <?php if (!empty($asset_id) && strpos((string) $selected_asset_mime, 'image') !== false): ?>
                        <img src="serve_asset.php?id=<?php echo (int) $asset_id; ?>" alt="">
                    <?php elseif (!empty($asset_id) && strpos((string) $selected_asset_mime, 'video') !== false): ?>
                        <span>&#9654; Video</span>
                    <?php else: ?>
                        <span>No Graphic</span>
                    <?php endif; ?>
                </div>
                <div style="flex:1; min-width:220px; display:flex; gap:10px; align-items:center;">
                    <input type="hidden" name="existing_asset_id" id="selected_asset_id" value="<?php echo (int) $asset_id; ?>">
                    <input type="text" id="selected_asset_name" readonly
                        value="<?php echo htmlspecialchars($selected_asset_name); ?>"
                        style="flex:1; background:#333; border:1px solid #444; color:#fff; padding:8px;">
                    <button type="button" class="btn btn-secondary" onclick="openAssetModal()">Select Asset</button>
                </div>
            </div>
            <div id="asset-warning" style="color:orange; display:none; margin-top:5px;"></div>
        </div>
    </div>

    <!-- Section 2: Schedule Times -->
    <div class="card">
        <div class="show-times-header">
            <div>
                <h2 style="margin:0;">Schedule Times</h2>
                <div style="color:#aaa; font-size:0.9em; margin-top:4px;">
                    Each time entry can have its own days, times, recurrence, output tags, and priority.
                </div>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" onclick="addScheduleEntry()">
                <i class="bi bi-plus-lg"></i> Add Another Time Entry
            </button>
        </div>

        <div id="schedule-entries-container">
            <?php foreach ($entries as $idx => $entry):
                $entry_tag_ids = array_map('intval', $entry['tag_ids'] ?? []);
                $entry_recur = (string) ($entry['recurrence'] ?? 'none');
                $entry_forever = !empty($entry['recur_forever']);
                $entry_days_arr = array_map('strval', $entry['recur_days'] ?? []);
                $entry_prio = (int) ($entry['priority'] ?? 0);
                ?>
                <div class="show-entry-card" data-entry-index="<?php echo $idx; ?>">
                    <div class="show-entry-card-header">
                        <strong class="entry-card-title">Schedule Time #<?php echo $idx + 1; ?></strong>
                        <button type="button" class="btn btn-sm btn-delete entry-remove-btn"
                            onclick="removeScheduleEntry(this)"
                            <?php echo count($entries) <= 1 ? 'hidden' : ''; ?>>Remove</button>
                    </div>

                    <div class="form-group">
                        <label>Start Date</label>
                        <input type="date" class="entry-start-date" name="entries[<?php echo $idx; ?>][start_date]"
                            value="<?php echo htmlspecialchars($entry['start_date']); ?>" required>
                    </div>

                    <div class="row">
                        <div class="col">
                            <div class="form-group">
                                <label>Start Time</label>
                                <input type="time" class="entry-start-time" name="entries[<?php echo $idx; ?>][start_time]"
                                    value="<?php echo htmlspecialchars($entry['start_time']); ?>" required>
                            </div>
                        </div>
                        <div class="col">
                            <div class="form-group">
                                <label>End Time</label>
                                <input type="time" class="entry-end-time" name="entries[<?php echo $idx; ?>][end_time]"
                                    value="<?php echo htmlspecialchars($entry['end_time']); ?>" required>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Recurrence</label>
                        <select class="entry-recurrence" name="entries[<?php echo $idx; ?>][recurrence]"
                            onchange="toggleEntryRecurrence(this)">
                            <option value="none" <?php if ($entry_recur === 'none') echo 'selected'; ?>>None (One-time)</option>
                            <option value="daily" <?php if ($entry_recur === 'daily') echo 'selected'; ?>>Daily</option>
                            <option value="weekly" <?php if ($entry_recur === 'weekly') echo 'selected'; ?>>Weekly</option>
                        </select>
                    </div>

                    <div class="entry-recur-options"
                        style="display:<?php echo $entry_recur === 'none' ? 'none' : 'block'; ?>; padding:10px; background:#2a2a2a; margin-bottom:15px; border-radius:4px;">
                        <div class="form-group">
                            <label>Repeat Until</label>
                            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                                <input type="date" class="entry-recur-until"
                                    name="entries[<?php echo $idx; ?>][recur_until]"
                                    value="<?php echo htmlspecialchars($entry['recur_until'] ?? ''); ?>"
                                    <?php echo $entry_forever ? 'disabled' : ''; ?>
                                    style="flex:1; min-width:160px;">
                                <label style="display:inline-flex; align-items:center; gap:6px; margin:0; font-weight:normal; color:#ddd; cursor:pointer;">
                                    <input type="checkbox" class="entry-recur-forever"
                                        name="entries[<?php echo $idx; ?>][recur_forever]" value="1"
                                        onchange="toggleEntryRecurForever(this)"
                                        <?php echo $entry_forever ? 'checked' : ''; ?>
                                        style="width:auto;">
                                    Forever
                                </label>
                            </div>
                        </div>

                        <div class="form-group entry-recur-days-group"
                            style="display:<?php echo $entry_recur === 'weekly' ? 'block' : 'none'; ?>; margin-bottom:0;">
                            <label>Repeat On (Weekly)</label>
                            <div style="display:flex; gap:12px; flex-wrap:wrap;">
                                <?php
                                $dayLabels = ['0' => 'Sun', '1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat'];
                                foreach ($dayLabels as $dVal => $dLabel): ?>
                                    <label style="display:inline-flex; align-items:center; gap:5px; margin:0; font-weight:normal; color:#ddd; cursor:pointer;">
                                        <input type="checkbox" class="entry-recur-day"
                                            name="entries[<?php echo $idx; ?>][recur_days][]"
                                            value="<?php echo $dVal; ?>"
                                            <?php echo in_array($dVal, $entry_days_arr, true) ? 'checked' : ''; ?>
                                            style="width:auto;">
                                        <?php echo $dLabel; ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col">
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Output Tags</label>
                                <div class="tag-button-group entry-tag-buttons" style="display:flex; flex-wrap:wrap; gap:8px;">
                                    <?php foreach ($tags as $tag):
                                        $isActiveTag = in_array((int) $tag['id'], $entry_tag_ids, true); ?>
                                        <button type="button"
                                            class="tag-btn <?php echo $isActiveTag ? 'active' : ''; ?>"
                                            data-id="<?php echo $tag['id']; ?>"
                                            onclick="toggleEntryTag(this)"
                                            style="padding:6px 12px; background:<?php echo $isActiveTag ? 'var(--accent-color)' : '#333'; ?>; border:1px solid <?php echo $isActiveTag ? 'var(--accent-color)' : '#555'; ?>; color:<?php echo $isActiveTag ? '#000' : '#ccc'; ?>; border-radius:20px; cursor:pointer; font-size:0.9em; font-weight:<?php echo $isActiveTag ? 'bold' : 'normal'; ?>;">
                                            <?php echo htmlspecialchars($tag['tag_name']); ?>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <div class="entry-tag-inputs">
                                    <?php foreach ($entry_tag_ids as $tid): ?>
                                        <input type="hidden" name="entries[<?php echo $idx; ?>][tag_ids][]" value="<?php echo $tid; ?>">
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col">
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Priority</label>
                                <select class="entry-priority" name="entries[<?php echo $idx; ?>][priority]">
                                    <option value="0" <?php if ($entry_prio === 0) echo 'selected'; ?>>Normal (Default)</option>
                                    <option value="1" <?php if ($entry_prio === 1) echo 'selected'; ?>>Low (Preempts Normal)</option>
                                    <option value="2" <?php if ($entry_prio === 2) echo 'selected'; ?>>Medium</option>
                                    <option value="3" <?php if ($entry_prio === 3) echo 'selected'; ?>>High (Preempts others)</option>
                                </select>
                                <small style="color:#aaa; display:block; margin-top:5px;">Higher priority events will interrupt lower priority events playing at the same time (High &gt; Medium &gt; Low &gt; Normal).</small>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div style="display:flex; gap:10px; align-items:center; margin-top:1.25em;">
            <button type="submit" class="btn" style="flex:1;">Create Show / Schedule</button>
        </div>
    </div>
</form>

<!-- Asset Selection Modal -->
<div id="assetSelectionModal" class="modal">
    <div class="modal-content" style="width: 80%; max-width: 800px;">
        <span class="close" onclick="closeAssetModal()">&times;</span>
        <h2>Select Asset</h2>
        <div style="margin-bottom: 15px; display:flex; justify-content:space-between; gap:10px;">
            <input type="text" id="assetModalSearch" placeholder="Search assets..." onkeyup="filterAssetModal()"
                style="flex:1;">
            <select id="assetModalTagFilter" onchange="filterAssetModal()"
                style="flex:0 0 150px; padding: 5px; background: #333; color: #fff; border: 1px solid #444; border-radius: 4px;">
                <option value="">All Tags</option>
                <?php foreach ($tags as $tag): ?>
                    <option value="<?php echo $tag['id']; ?>"><?php echo htmlspecialchars($tag['tag_name']); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="btn btn-sm" onclick="toggleAssetModalUpload()">+ Upload New</button>
        </div>

        <div id="assetModalUpload"
            style="display:none; margin-bottom:15px; padding:15px; background:#222; border-radius:4px;">
            <h3>Upload New Asset</h3>
            <input type="file" id="modalAssetFile" style="margin-bottom:10px;">
            <button type="button" class="btn btn-sm" onclick="uploadAssetInModal(this)">Upload & Select</button>
        </div>

        <div id="assetModalList"
            style="display:grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap:10px; max-height:400px; overflow-y:auto;">
            <!-- JS populates this -->
        </div>
    </div>
</div>
