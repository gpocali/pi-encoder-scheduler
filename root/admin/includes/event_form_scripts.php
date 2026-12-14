<script>
    function toggleRecurrence() {
        const val = document.getElementById('recurrence').value;
        document.getElementById('recur-options').style.display = val === 'none' ? 'none' : 'block';
        document.getElementById('recur-days-group').style.display = val === 'weekly' ? 'block' : 'none';
    }

    function toggleRecurForever() {
        const foreverCheckbox = document.getElementById('recur_forever');
        const recurUntil = document.getElementById('recur_until');
        if (foreverCheckbox.disabled) {
            recurUntil.disabled = true;
            return;
        }
        const forever = foreverCheckbox.checked;
        recurUntil.disabled = forever;
        if (forever) recurUntil.value = '';
    }

    // Asset Modal Logic
    let assets = <?php echo json_encode($all_assets); ?>;

    function openAssetModal() {
        document.getElementById('assetSelectionModal').style.display = 'block';
        filterAssetModal();
    }

    function closeAssetModal() {
        document.getElementById('assetSelectionModal').style.display = 'none';
    }

    function getSelectedEventTagIds() {
        return Array.from(document.querySelectorAll('#eventTagInputs input[name="tag_ids[]"]'))
            .map(input => String(input.value))
            .filter(Boolean);
    }

    function filterAssetModal() {
        const search = document.getElementById('assetModalSearch').value.toLowerCase();
        const tagFilter = document.getElementById('assetModalTagFilter').value;
        const list = document.getElementById('assetModalList');
        list.innerHTML = '';

        // Get selected tags from main form
        const selectedTags = getSelectedEventTagIds();

        assets.forEach(asset => {
            const name = (asset.display_name || asset.filename_original).toLowerCase();
            const assetTags = asset.tag_ids ? String(asset.tag_ids).split(',').map(s => s.trim()).filter(Boolean) : [];

            let matchesSearch = name.includes(search);
            let matchesTag = true;
            if (tagFilter && !assetTags.includes(tagFilter)) {
                matchesTag = false;
            }

            if (matchesSearch && matchesTag) {
                const div = document.createElement('div');
                div.className = 'asset-item';
                div.style.border = '1px solid #444';
                div.style.padding = '10px';
                div.style.cursor = 'pointer';
                div.style.borderRadius = '4px';
                div.style.background = '#2a2a2a';

                // Check tag match
                let tagMatch = false;
                if (selectedTags.length === 0) tagMatch = true;
                else {
                    // If asset has ANY of the selected tags
                    selectedTags.forEach(t => {
                        if (assetTags.includes(t)) tagMatch = true;
                    });
                }

                if (!tagMatch && selectedTags.length > 0) {
                    div.style.opacity = '0.5';
                    div.title = "Tag Mismatch";
                }

                // Thumbnail
                let thumb = '';
                const mimeType = asset.mime_type || '';
                if (mimeType.includes('image')) {
                    thumb = `<img src="serve_asset.php?id=${asset.id}" style="width:100%; aspect-ratio:16/9; object-fit:cover; margin-bottom:5px;">`;
                } else if (mimeType.includes('video')) {
                    thumb = `<div style="width:100%; aspect-ratio:16/9; background:#000; display:flex; align-items:center; justify-content:center; margin-bottom:5px;"><span style="font-size:20px;">▶</span></div>`;
                }

                div.innerHTML = `
                    ${thumb}
                    <div style="font-weight:bold; font-size:0.9em; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${asset.display_name || asset.filename_original}</div>
                `;

                div.onclick = function () {
                    selectAsset(asset.id, asset.display_name || asset.filename_original);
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
            selectedTags.forEach(t => { if (assetTags.includes(t)) match = true; });
        }

        if (!match) {
            warning.style.display = 'block';
            warning.innerText = "Warning: Selected asset does not share any tags with this event.";
        } else {
            warning.style.display = 'none';
        }
    }

    function selectAsset(id, name) {
        document.getElementById('selected_asset_id').value = id;
        document.getElementById('selected_asset_name').value = name;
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

        // Add selected tags to upload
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
                    // Add to 'assets' array manually.
                    assets.unshift(uploadedAsset);
                    fileInput.value = '';
                    filterAssetModal();
                    toggleAssetModalUpload();
                    selectAsset(uploadedAsset.id, uploadedAsset.display_name || uploadedAsset.filename_original);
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

    function toggleEventTag(btn) {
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
        updateEventHiddenInputs();
        updateAssetTagWarning();
    }

    function updateEventHiddenInputs() {
        const container = document.getElementById('eventTagInputs');
        container.innerHTML = '';
        const activeBtns = document.querySelectorAll('#eventTagButtons .tag-btn.active');
        activeBtns.forEach(btn => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'tag_ids[]';
            input.value = btn.dataset.id;
            container.appendChild(input);
        });
    }
</script>