<script>
    let assets = <?php echo str_replace('</', '<\/', json_encode($all_assets)); ?>;
    const existingShowsMap = <?php
        $showsJsMap = [];
        if (isset($existing_shows) && is_array($existing_shows)) {
            foreach ($existing_shows as $es) {
                $showsJsMap[$es['show_key']] = $es;
            }
        }
        echo str_replace('</', '<\/', json_encode($showsJsMap, JSON_UNESCAPED_UNICODE));
    ?>;
    let userManuallyPickedAsset = <?php echo ($asset_id > 0) ? 'true' : 'false'; ?>;
    let lastAutoFilledShowKey = '';
    let userManuallyEditedDescription = <?php echo (isset($description) && $description !== '') ? 'true' : 'false'; ?>;
    let lastAutoFilledDescription = '';

    function normalizeShowNameJs(name) {
        return String(name || '').trim().toLowerCase();
    }

    function escapeHtmlForm(str) {
        if (str === null || str === undefined) return '';
        return String(str).replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function setAssetPreview(id, name, mimeType) {
        document.getElementById('selected_asset_id').value = id;
        document.getElementById('selected_asset_name').value = name;
        const thumbEl = document.getElementById('showGraphicThumb');
        if (thumbEl) {
            const asset = assets.find(a => String(a.id) === String(id));
            const mime = mimeType || (asset ? (asset.mime_type || '') : '');
            if (id && Number(id) > 0 && mime.includes('image')) {
                thumbEl.innerHTML = `<img src="serve_asset.php?id=${encodeURIComponent(id)}" alt="">`;
            } else if (id && Number(id) > 0 && mime.includes('video')) {
                thumbEl.innerHTML = '<span>&#9654; Video</span>';
            } else if (id && Number(id) > 0) {
                thumbEl.innerHTML = '<span>Selected</span>';
            } else {
                thumbEl.innerHTML = '<span>No Graphic</span>';
            }
        }
    }

    function onShowDescriptionInput() {
        userManuallyEditedDescription = true;
        const key = normalizeShowNameJs(document.getElementById('event_name')?.value || '');
        updateSyncOptionVisibility(key !== '' ? existingShowsMap[key] : null);
    }

    function updateSyncOptionVisibility(matchedShow) {
        const syncWrap = document.getElementById('sync-existing-asset-wrap');
        const currentAssetId = Number(document.getElementById('selected_asset_id')?.value || 0);
        const currentDesc = String(document.getElementById('event_description')?.value || '').replace(/\r\n?/g, '\n').trim();
        if (!syncWrap) return;
        if (!matchedShow || matchedShow.active_count <= 0) {
            syncWrap.hidden = true;
            return;
        }
        const matchedDesc = String(matchedShow.description || '').replace(/\r\n?/g, '\n').trim();
        const assetChanged = currentAssetId > 0 && currentAssetId !== Number(matchedShow.asset_id || 0);
        const descChanged = currentDesc !== matchedDesc;
        syncWrap.hidden = !(assetChanged || descChanged);
    }

    function onShowNameInput() {
        const input = document.getElementById('event_name');
        const banner = document.getElementById('show-correlation-banner');
        const titleEl = document.getElementById('show-correlation-title');
        const metaEl = document.getElementById('show-correlation-meta');
        const linkEl = document.getElementById('show-correlation-link');
        if (!input || !banner) return;

        const key = normalizeShowNameJs(input.value);
        const matched = key !== '' ? existingShowsMap[key] : null;

        if (!matched) {
            banner.hidden = true;
            const descEl = document.getElementById('event_description');
            if (descEl && !userManuallyEditedDescription && descEl.value === lastAutoFilledDescription) {
                descEl.value = '';
                lastAutoFilledDescription = '';
            }
            updateSyncOptionVisibility(null);
            return;
        }

        titleEl.textContent = 'Matches existing show "' + matched.show_name + '"';
        metaEl.textContent = matched.active_count + ' active, ' + matched.total_count + ' total schedule(s) — new times will attach to this show.';
        linkEl.href = 'edit_event.php?show=' + encodeURIComponent(matched.show_name);
        banner.hidden = false;

        const currentAssetId = Number(document.getElementById('selected_asset_id')?.value || 0);
        if ((!userManuallyPickedAsset || currentAssetId === 0 || lastAutoFilledShowKey !== key) && Number(matched.asset_id || 0) > 0 && !userManuallyPickedAsset) {
            setAssetPreview(matched.asset_id, matched.asset_name, matched.mime_type || '');
            lastAutoFilledShowKey = key;
            updateAssetTagWarning();
        }

        const descEl = document.getElementById('event_description');
        if (descEl && !userManuallyEditedDescription) {
            const nextDesc = matched.description || '';
            descEl.value = nextDesc;
            lastAutoFilledDescription = nextDesc;
        }

        updateSyncOptionVisibility(matched);
    }

    // Per-card Recurrence Controls
    function toggleEntryRecurrence(selectEl) {
        const card = selectEl.closest('.show-entry-card');
        if (!card) return;
        const val = selectEl.value;
        const opts = card.querySelector('.entry-recur-options');
        const days = card.querySelector('.entry-recur-days-group');
        if (opts) opts.style.display = val === 'none' ? 'none' : 'block';
        if (days) days.style.display = val === 'weekly' ? 'block' : 'none';
    }

    function toggleEntryRecurForever(checkboxEl) {
        const card = checkboxEl.closest('.show-entry-card');
        if (!card) return;
        const recurUntil = card.querySelector('.entry-recur-until');
        if (!recurUntil) return;
        if (checkboxEl.disabled) {
            recurUntil.disabled = true;
            return;
        }
        const forever = checkboxEl.checked;
        recurUntil.disabled = forever;
        if (forever) recurUntil.value = '';
    }

    function syncEntryTagInputs(card) {
        const container = card.querySelector('.entry-tag-inputs');
        const idx = card.dataset.entryIndex;
        if (!container) return;
        container.innerHTML = '';
        card.querySelectorAll('.entry-tag-buttons .tag-btn.active').forEach(function (btn) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'entries[' + idx + '][tag_ids][]';
            input.value = btn.dataset.id;
            container.appendChild(input);
        });
    }

    function toggleEntryTag(btn) {
        const card = btn.closest('.show-entry-card');
        if (!card) return;
        btn.classList.toggle('active');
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
        syncEntryTagInputs(card);
        updateAssetTagWarning();
    }

    function reindexScheduleEntries() {
        const container = document.getElementById('schedule-entries-container');
        if (!container) return;
        const cards = container.querySelectorAll('.show-entry-card');
        cards.forEach(function (card, idx) {
            card.dataset.entryIndex = String(idx);
            const title = card.querySelector('.entry-card-title');
            if (title) title.textContent = 'Schedule Time #' + (idx + 1);

            const removeBtn = card.querySelector('.entry-remove-btn');
            if (removeBtn) removeBtn.hidden = cards.length <= 1;

            const map = [
                ['.entry-start-date', 'start_date'],
                ['.entry-start-time', 'start_time'],
                ['.entry-end-time', 'end_time'],
                ['.entry-recurrence', 'recurrence'],
                ['.entry-recur-until', 'recur_until'],
                ['.entry-recur-forever', 'recur_forever'],
                ['.entry-priority', 'priority']
            ];
            map.forEach(function (pair) {
                const el = card.querySelector(pair[0]);
                if (el) el.name = 'entries[' + idx + '][' + pair[1] + ']';
            });

            card.querySelectorAll('.entry-recur-day').forEach(function (cb) {
                cb.name = 'entries[' + idx + '][recur_days][]';
            });

            syncEntryTagInputs(card);
        });
    }

    function addScheduleEntry() {
        const container = document.getElementById('schedule-entries-container');
        if (!container) return;
        const templateCard = container.querySelector('.show-entry-card');
        if (!templateCard) return;

        const clone = templateCard.cloneNode(true);
        // Keep date/times/tags from previous card for fast multi-schedule entry, reset weekly checkboxes cleanly
        clone.querySelectorAll('.entry-recur-day').forEach(function (cb) {
            cb.checked = false;
        });

        container.appendChild(clone);
        reindexScheduleEntries();

        const recSel = clone.querySelector('.entry-recurrence');
        const recFor = clone.querySelector('.entry-recur-forever');
        if (recSel) toggleEntryRecurrence(recSel);
        if (recFor) toggleEntryRecurForever(recFor);
        updateAssetTagWarning();
    }

    function removeScheduleEntry(btn) {
        const container = document.getElementById('schedule-entries-container');
        if (!container) return;
        const cards = container.querySelectorAll('.show-entry-card');
        if (cards.length <= 1) return;
        const card = btn.closest('.show-entry-card');
        if (card) {
            card.remove();
            reindexScheduleEntries();
            updateAssetTagWarning();
        }
    }

    // Asset Modal Logic
    function openAssetModal() {
        document.getElementById('assetSelectionModal').style.display = 'block';
        filterAssetModal();
    }

    function closeAssetModal() {
        document.getElementById('assetSelectionModal').style.display = 'none';
    }

    function getSelectedEventTagIds() {
        const set = new Set();
        document.querySelectorAll('.entry-tag-inputs input[type="hidden"]').forEach(function (input) {
            if (input.value) set.add(String(input.value));
        });
        return Array.from(set);
    }

    function filterAssetModal() {
        const search = document.getElementById('assetModalSearch').value.toLowerCase();
        const tagFilter = document.getElementById('assetModalTagFilter').value;
        const list = document.getElementById('assetModalList');
        list.innerHTML = '';

        const selectedTags = getSelectedEventTagIds();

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

                let tagMatch = selectedTags.length === 0;
                if (!tagMatch) {
                    selectedTags.forEach(function (t) {
                        if (assetTags.includes(t)) tagMatch = true;
                    });
                }

                if (!tagMatch && selectedTags.length > 0) {
                    div.style.opacity = '0.5';
                    div.title = "Tag Mismatch";
                }

                let thumb = '';
                const mimeType = asset.mime_type || '';
                if (mimeType.includes('image')) {
                    thumb = `<img src="serve_asset.php?id=${asset.id}" style="width:100%; aspect-ratio:16/9; object-fit:cover; margin-bottom:5px;">`;
                } else if (mimeType.includes('video')) {
                    thumb = `<div style="width:100%; aspect-ratio:16/9; background:#000; display:flex; align-items:center; justify-content:center; margin-bottom:5px;"><span style="font-size:20px;">&#9654;</span></div>`;
                }

                div.innerHTML = `
                    ${thumb}
                    <div style="font-weight:bold; font-size:0.9em; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${escapeHtmlForm(label)}</div>
                `;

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

        const selectedTags = getSelectedEventTagIds();
        const assetTags = asset.tag_ids ? String(asset.tag_ids).split(',').map(s => s.trim()).filter(Boolean) : [];

        let match = selectedTags.length === 0;
        if (!match) {
            selectedTags.forEach(function (t) { if (assetTags.includes(t)) match = true; });
        }

        if (!match) {
            warning.style.display = 'block';
            warning.innerText = "Warning: Selected asset does not share any tags with the selected schedule entries.";
        } else {
            warning.style.display = 'none';
        }
    }

    function selectAsset(id, name, mimeType) {
        userManuallyPickedAsset = true;
        setAssetPreview(id, name, mimeType);
        closeAssetModal();
        updateAssetTagWarning();

        const key = normalizeShowNameJs(document.getElementById('event_name')?.value || '');
        updateSyncOptionVisibility(key !== '' ? existingShowsMap[key] : null);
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

        const selectedTags = getSelectedEventTagIds();
        selectedTags.forEach(t => formData.append('tag_ids[]', t));

        btn = btn || document.querySelector('#assetModalUpload button');
        const originalLabel = btn ? btn.innerText : 'Upload & Select';
        if (btn) {
            btn.disabled = true;
            btn.innerText = 'Uploading...';
        }

        fetch('api_upload.php', {
            method: 'POST',
            body: formData
        })
            .then(response => response.json())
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
                        tag_ids: selectedTags.join(',')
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
        document.querySelectorAll('.show-entry-card').forEach(function (card) {
            const recSel = card.querySelector('.entry-recurrence');
            const recFor = card.querySelector('.entry-recur-forever');
            if (recSel) toggleEntryRecurrence(recSel);
            if (recFor) toggleEntryRecurForever(recFor);
        });
        onShowNameInput();
        updateAssetTagWarning();
    });
</script>
