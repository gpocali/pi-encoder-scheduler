<?php
require_once 'auth.php';
require_once '../db_connect.php';
require_once 'ScheduleLogic.php';
require_once '../includes/external_sources/ExternalSourceManager.php';

require_role('admin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_token'];

$manager = new ExternalSourceManager($pdo);
$manager->ensureSchema();

$sources = $manager->listSourcesWithState();
$tagsList = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name ASC")->fetchAll(PDO::FETCH_ASSOC);

$hasDisplayName = true;
try {
    $assetsList = $pdo->query(
        "SELECT id, filename_original, display_name, mime_type
         FROM assets
         ORDER BY created_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $hasDisplayName = false;
    $assetsList = $pdo->query(
        "SELECT id, filename_original, mime_type
         FROM assets
         ORDER BY id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
}

$assetTagsRaw = $pdo->query("SELECT asset_id, tag_id FROM asset_tags")->fetchAll(PDO::FETCH_ASSOC);
$assetTagsMap = [];
foreach ($assetTagsRaw as $atRow) {
    $assetTagsMap[(int) $atRow['asset_id']][] = (int) $atRow['tag_id'];
}

$assetsById = [];
$assetsPayload = [];
foreach ($assetsList as $a) {
    $aid = (int) $a['id'];
    $label = ($hasDisplayName && !empty($a['display_name'])) ? (string) $a['display_name'] : (string) $a['filename_original'];
    $entry = [
        'id' => $aid,
        'label' => $label,
        'filename_original' => (string) $a['filename_original'],
        'mime_type' => (string) $a['mime_type'],
        'tag_ids' => $assetTagsMap[$aid] ?? [],
    ];
    $assetsById[$aid] = $entry;
    $assetsPayload[] = $entry;
}

function formatExtUtcToEt(?string $utcStr): string
{
    if ($utcStr === null || trim($utcStr) === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($utcStr, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone('America/New_York'))->format('M j, Y g:i A T');
    } catch (Throwable $e) {
        return $utcStr;
    }
}

function formatIntervalLabel(int $minutes): string
{
    if ($minutes < 60) {
        return $minutes . ' min';
    }
    if ($minutes % 1440 === 0) {
        $days = (int) ($minutes / 1440);
        return $days === 1 ? 'Daily (24h)' : ($days . ' days');
    }
    if ($minutes % 60 === 0) {
        $hours = (int) ($minutes / 60);
        return $hours === 1 ? 'Hourly' : ($hours . ' hours');
    }
    return $minutes . ' min';
}

$intervalPresets = [
    15 => 'Every 15 minutes',
    30 => 'Every 30 minutes',
    60 => 'Every 1 hour',
    180 => 'Every 3 hours',
    360 => 'Every 6 hours',
    720 => 'Every 12 hours',
    1440 => 'Daily (every 24 hours)',
    4320 => 'Every 3 days',
    10080 => 'Weekly (every 7 days)',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>External Data Sources - WRHU Encoder Scheduler</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <?php include 'navbar.php'; ?>

    <div class="container">
        <div class="ext-page-header">
            <div>
                <h1><i class="bi bi-plug"></i> External Data Sources</h1>
                <p class="ext-subtitle">
                    Configure, enable/disable, schedule, and manually run external broadcast schedule integrations.
                </p>
            </div>
            <div class="ext-global-actions">
                <button type="button" id="runAllEnabledBtn" class="btn">
                    <i class="bi bi-play-fill"></i> Run All Enabled
                </button>
                <button type="button" id="dryRunAllBtn" class="btn btn-secondary">
                    <i class="bi bi-eye"></i> Dry Run All
                </button>
                <button type="button" id="openDevGuideBtn" class="btn btn-sm ext-btn-outline">
                    <i class="bi bi-code-square"></i> Developer Guide
                </button>
            </div>
        </div>

        <div id="extStatusBanner" class="message" role="status" aria-live="polite" hidden></div>

        <?php if (empty($sources)): ?>
            <div class="card">
                <p style="margin:0; color:#aaa;">
                    No external data sources found in <code>root/includes/sources/*Source.php</code>.
                    Click <strong>Developer Guide</strong> above to add a source plugin.
                </p>
            </div>
        <?php else: ?>
            <div class="ext-sources-grid" id="extSourcesGrid">
                <?php foreach ($sources as $src):
                    $sid = (string) $src['id'];
                    $meta = $src['metadata'];
                    $schema = $src['schema'];
                    $settings = $src['settings'];
                    $enabled = (bool) $src['enabled'];
                    $interval = (int) $src['interval_minutes'];
                    $isPreset = array_key_exists($interval, $intervalPresets);
                    $lastStatus = $src['last_status'];
                    $isRunning = (bool) $src['is_running'];
                    $lastRunEt = formatExtUtcToEt($src['last_run_at'] ?? null);
                    $nextRunEt = formatExtUtcToEt($src['next_run_at'] ?? null);

                    // Group schema fields
                    $groupedSchema = [];
                    foreach ($schema as $field) {
                        $grp = (string) ($field['group'] ?? 'General');
                        $groupedSchema[$grp][] = $field;
                    }

                    // Priority & tags quick summary
                    $prioVal = isset($settings['priority']) ? (int) $settings['priority'] : null;
                    $prioMeta = $prioVal !== null ? ScheduleLogic::getPriorityMeta($prioVal) : null;
                    $quickTags = [];
                    if (!empty($settings['tags']) && is_array($settings['tags'])) {
                        $quickTags = $settings['tags'];
                    } else {
                        if (!empty($settings['wrhu_tag'])) {
                            $quickTags[] = (string) $settings['wrhu_tag'];
                        }
                        if (!empty($settings['hawc_tag'])) {
                            $quickTags[] = (string) $settings['hawc_tag'];
                        }
                    }
                    ?>
                    <article class="card ext-source-card <?php echo $enabled ? '' : 'ext-source-disabled'; ?>" data-source-id="<?php echo htmlspecialchars($sid); ?>">
                        <header class="ext-source-header">
                            <div class="ext-source-identity">
                                <div class="ext-source-icon" aria-hidden="true">
                                    <i class="bi <?php echo htmlspecialchars((string) ($meta['icon'] ?? 'bi-plug')); ?>"></i>
                                </div>
                                <div>
                                    <div class="ext-source-title-row">
                                        <h2><?php echo htmlspecialchars((string) $meta['name']); ?></h2>
                                        <span class="ext-category-pill"><?php echo htmlspecialchars((string) ($meta['category'] ?? 'External')); ?></span>
                                        <code class="ext-key-pill"><?php echo htmlspecialchars($sid); ?></code>
                                    </div>
                                    <p class="ext-source-desc"><?php echo htmlspecialchars((string) ($meta['description'] ?? '')); ?></p>
                                </div>
                            </div>

                            <div class="ext-enable-control">
                                <label class="ext-switch-label" for="enable-switch-<?php echo htmlspecialchars($sid); ?>">
                                    <input
                                        type="checkbox"
                                        switch
                                        id="enable-switch-<?php echo htmlspecialchars($sid); ?>"
                                        class="ext-enable-toggle"
                                        data-source="<?php echo htmlspecialchars($sid); ?>"
                                        <?php echo $enabled ? 'checked' : ''; ?>
                                    >
                                    <span class="ext-switch-text"><?php echo $enabled ? 'Enabled' : 'Disabled'; ?></span>
                                </label>
                            </div>
                        </header>

                        <div class="ext-metrics-bar">
                            <div class="ext-metric">
                                <span class="ext-metric-label">Status</span>
                                <span class="ext-metric-value">
                                    <?php if ($isRunning): ?>
                                        <span class="ext-status-badge ext-status-running"><i class="bi bi-arrow-repeat"></i> Running</span>
                                    <?php elseif ($lastStatus === 'success'): ?>
                                        <span class="ext-status-badge ext-status-success"><i class="bi bi-check-circle"></i> Success</span>
                                    <?php elseif ($lastStatus === 'error'): ?>
                                        <span class="ext-status-badge ext-status-error"><i class="bi bi-exclamation-triangle"></i> Error</span>
                                    <?php else: ?>
                                        <span class="ext-status-badge ext-status-never"><i class="bi bi-dash-circle"></i> Never Run</span>
                                    <?php endif; ?>
                                </span>
                            </div>

                            <div class="ext-metric">
                                <span class="ext-metric-label">Interval</span>
                                <span class="ext-metric-value ext-interval-readout"><?php echo htmlspecialchars(formatIntervalLabel($interval)); ?></span>
                            </div>

                            <div class="ext-metric">
                                <span class="ext-metric-label">Last Run</span>
                                <span class="ext-metric-value ext-last-run-readout"><?php echo $lastRunEt !== '' ? htmlspecialchars($lastRunEt) : 'Never'; ?></span>
                            </div>

                            <div class="ext-metric">
                                <span class="ext-metric-label">Next Scheduled</span>
                                <span class="ext-metric-value ext-next-run-readout">
                                    <?php
                                    if (!$enabled) {
                                        echo 'Disabled';
                                    } elseif ($nextRunEt !== '') {
                                        echo htmlspecialchars($nextRunEt);
                                    } else {
                                        echo 'Due on next cron tick';
                                    }
                                    ?>
                                </span>
                            </div>

                            <div class="ext-metric">
                                <span class="ext-metric-label">Upcoming Events</span>
                                <span class="ext-metric-value">
                                    <button type="button" class="ext-link-btn ext-view-events-btn" data-source="<?php echo htmlspecialchars($sid); ?>" data-name="<?php echo htmlspecialchars((string) $meta['name']); ?>">
                                        <span class="ext-upcoming-count"><?php echo (int) $src['upcoming_event_count']; ?></span> scheduled
                                    </button>
                                </span>
                            </div>

                            <?php if ($prioMeta !== null || !empty($quickTags)): ?>
                                <div class="ext-metric">
                                    <span class="ext-metric-label">Integration</span>
                                    <span class="ext-metric-value ext-integration-chips">
                                        <?php if ($prioMeta !== null): ?>
                                            <span class="priority-badge <?php echo htmlspecialchars($prioMeta['class']); ?>">
                                                <?php echo htmlspecialchars($prioMeta['label']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php foreach ($quickTags as $qt): ?>
                                            <span class="tag-badge"><?php echo htmlspecialchars((string) $qt); ?></span>
                                        <?php endforeach; ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($lastStatus === 'error' && !empty($src['last_error'])): ?>
                            <div class="message error ext-last-error-box">
                                <strong>Last Error:</strong> <?php echo htmlspecialchars((string) $src['last_error']); ?>
                            </div>
                        <?php endif; ?>

                        <div class="ext-actions-row">
                            <div class="ext-actions-left">
                                <button type="button" class="btn btn-sm ext-run-btn" data-source="<?php echo htmlspecialchars($sid); ?>" data-dry-run="0">
                                    <i class="bi bi-play-fill"></i> Run Now
                                </button>
                                <button type="button" class="btn btn-sm btn-secondary ext-run-btn" data-source="<?php echo htmlspecialchars($sid); ?>" data-dry-run="1">
                                    <i class="bi bi-eye"></i> Dry Run
                                </button>
                                <label class="ext-inline-check" for="force-run-<?php echo htmlspecialchars($sid); ?>">
                                    <input type="checkbox" id="force-run-<?php echo htmlspecialchars($sid); ?>" class="ext-force-checkbox">
                                    <span>Force update</span>
                                </label>
                            </div>
                            <div class="ext-actions-right">
                                <button
                                    type="button"
                                    class="btn btn-sm ext-btn-outline ext-toggle-config-btn"
                                    aria-expanded="false"
                                    aria-controls="config-panel-<?php echo htmlspecialchars($sid); ?>"
                                >
                                    <i class="bi bi-sliders"></i>
                                    <span class="ext-toggle-label">Configure</span>
                                    <i class="bi bi-chevron-down ext-toggle-chevron" aria-hidden="true"></i>
                                </button>
                                <button
                                    type="button"
                                    class="btn btn-sm ext-btn-outline ext-history-btn"
                                    data-source="<?php echo htmlspecialchars($sid); ?>"
                                    data-name="<?php echo htmlspecialchars((string) $meta['name']); ?>"
                                >
                                    <i class="bi bi-clock-history"></i> Run History
                                </button>
                            </div>
                        </div>

                        <div class="ext-run-output" id="run-output-<?php echo htmlspecialchars($sid); ?>" hidden></div>

                        <section
                            id="config-panel-<?php echo htmlspecialchars($sid); ?>"
                            class="ext-config-panel"
                            hidden
                        >
                            <form class="ext-config-form" data-source="<?php echo htmlspecialchars($sid); ?>">
                                <fieldset class="ext-fieldset">
                                    <legend>Schedule &amp; Execution</legend>
                                    <div class="ext-form-grid">
                                        <div class="ext-field">
                                            <label class="ext-switch-label" for="cfg-enabled-<?php echo htmlspecialchars($sid); ?>">
                                                <input
                                                    type="checkbox"
                                                    switch
                                                    id="cfg-enabled-<?php echo htmlspecialchars($sid); ?>"
                                                    name="enabled"
                                                    class="ext-cfg-enabled"
                                                    <?php echo $enabled ? 'checked' : ''; ?>
                                                >
                                                <span>Enable periodic sync</span>
                                            </label>
                                            <span class="ext-field-help">When enabled, the 15-minute cron dispatcher syncs this source whenever its interval elapses.</span>
                                        </div>

                                        <div class="ext-field">
                                            <label for="cfg-interval-preset-<?php echo htmlspecialchars($sid); ?>">Sync Interval</label>
                                            <select
                                                id="cfg-interval-preset-<?php echo htmlspecialchars($sid); ?>"
                                                class="ext-interval-preset"
                                                data-custom-target="cfg-interval-custom-wrap-<?php echo htmlspecialchars($sid); ?>"
                                            >
                                                <?php foreach ($intervalPresets as $mins => $label): ?>
                                                    <option value="<?php echo $mins; ?>" <?php echo ($isPreset && $interval === $mins) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($label); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                <option value="custom" <?php echo !$isPreset ? 'selected' : ''; ?>>Custom (minutes)</option>
                                            </select>
                                        </div>

                                        <div
                                            id="cfg-interval-custom-wrap-<?php echo htmlspecialchars($sid); ?>"
                                            class="ext-field ext-interval-custom-wrap"
                                            <?php echo $isPreset ? 'hidden' : ''; ?>
                                        >
                                            <label for="cfg-interval-custom-<?php echo htmlspecialchars($sid); ?>">Custom Interval (minutes)</label>
                                            <input
                                                type="number"
                                                id="cfg-interval-custom-<?php echo htmlspecialchars($sid); ?>"
                                                class="ext-interval-custom"
                                                min="15"
                                                max="43200"
                                                step="15"
                                                value="<?php echo $interval; ?>"
                                            >
                                            <span class="ext-field-help">Minimum 15 minutes; maximum 43,200 minutes (30 days).</span>
                                        </div>
                                    </div>
                                </fieldset>

                                <?php foreach ($groupedSchema as $groupName => $fields): ?>
                                    <fieldset class="ext-fieldset">
                                        <legend><?php echo htmlspecialchars($groupName); ?></legend>
                                        <div class="ext-form-grid">
                                            <?php foreach ($fields as $field):
                                                $fkey = (string) $field['key'];
                                                $ftype = (string) $field['type'];
                                                $flabel = (string) ($field['label'] ?? $fkey);
                                                $fdesc = (string) ($field['description'] ?? '');
                                                $fval = $settings[$fkey] ?? ($field['default'] ?? null);
                                                $inputId = 'cfg-' . $sid . '-' . $fkey;
                                                $helpId = 'help-' . $sid . '-' . $fkey;
                                                $isFullWidth = in_array($ftype, ['asset_map', 'tags', 'asset'], true);
                                                ?>
                                                <div class="ext-field <?php echo $isFullWidth ? 'ext-field-full' : ''; ?>" data-schema-field="<?php echo htmlspecialchars($fkey); ?>" data-schema-type="<?php echo htmlspecialchars($ftype); ?>">
                                                    <?php if ($ftype === 'boolean'): ?>
                                                        <label class="ext-switch-label" for="<?php echo htmlspecialchars($inputId); ?>">
                                                            <input
                                                                type="checkbox"
                                                                switch
                                                                id="<?php echo htmlspecialchars($inputId); ?>"
                                                                data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                                aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                                <?php echo !empty($fval) ? 'checked' : ''; ?>
                                                            >
                                                            <span><?php echo htmlspecialchars($flabel); ?></span>
                                                        </label>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'priority'): ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>"><?php echo htmlspecialchars($flabel); ?></label>
                                                        <select
                                                            id="<?php echo htmlspecialchars($inputId); ?>"
                                                            data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                            aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                        >
                                                            <option value="0" <?php echo ((int) $fval === 0) ? 'selected' : ''; ?>>Normal (0 - Default)</option>
                                                            <option value="1" <?php echo ((int) $fval === 1) ? 'selected' : ''; ?>>Low (1 - Preempts Normal)</option>
                                                            <option value="2" <?php echo ((int) $fval === 2) ? 'selected' : ''; ?>>Medium (2)</option>
                                                            <option value="3" <?php echo ((int) $fval === 3) ? 'selected' : ''; ?>>High (3 - Preempts others)</option>
                                                        </select>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'tag_single'): ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>"><?php echo htmlspecialchars($flabel); ?></label>
                                                        <?php
                                                        $tagFoundInList = false;
                                                        foreach ($tagsList as $tl) {
                                                            if (strcasecmp((string) $tl['tag_name'], (string) $fval) === 0) {
                                                                $tagFoundInList = true;
                                                                break;
                                                            }
                                                        }
                                                        ?>
                                                        <select
                                                            id="<?php echo htmlspecialchars($inputId); ?>"
                                                            data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                            aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                        >
                                                            <?php if (!$tagFoundInList && (string) $fval !== ''): ?>
                                                                <option value="<?php echo htmlspecialchars((string) $fval); ?>" selected>
                                                                    <?php echo htmlspecialchars((string) $fval); ?> (not yet in Tags)
                                                                </option>
                                                            <?php endif; ?>
                                                            <?php foreach ($tagsList as $tl): ?>
                                                                <option value="<?php echo htmlspecialchars((string) $tl['tag_name']); ?>" <?php echo strcasecmp((string) $tl['tag_name'], (string) $fval) === 0 ? 'selected' : ''; ?>>
                                                                    <?php echo htmlspecialchars((string) $tl['tag_name']); ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'tags'): ?>
                                                        <span class="ext-group-label" id="<?php echo htmlspecialchars($inputId); ?>-label"><?php echo htmlspecialchars($flabel); ?></span>
                                                        <?php $selectedTags = is_array($fval) ? $fval : []; ?>
                                                        <div class="tag-button-group ext-tag-pill-group" role="group" aria-labelledby="<?php echo htmlspecialchars($inputId); ?>-label" data-setting-key="<?php echo htmlspecialchars($fkey); ?>">
                                                            <?php foreach ($tagsList as $tl):
                                                                $tName = (string) $tl['tag_name'];
                                                                $isActive = false;
                                                                foreach ($selectedTags as $st) {
                                                                    if (strcasecmp((string) $st, $tName) === 0) {
                                                                        $isActive = true;
                                                                        break;
                                                                    }
                                                                }
                                                                ?>
                                                                <button
                                                                    type="button"
                                                                    class="ext-tag-pill <?php echo $isActive ? 'active' : ''; ?>"
                                                                    data-tag-name="<?php echo htmlspecialchars($tName); ?>"
                                                                    aria-pressed="<?php echo $isActive ? 'true' : 'false'; ?>"
                                                                >
                                                                    <?php echo htmlspecialchars($tName); ?>
                                                                </button>
                                                            <?php endforeach; ?>
                                                            <?php foreach ($selectedTags as $st):
                                                                $exists = false;
                                                                foreach ($tagsList as $tl) {
                                                                    if (strcasecmp((string) $tl['tag_name'], (string) $st) === 0) {
                                                                        $exists = true;
                                                                        break;
                                                                    }
                                                                }
                                                                if (!$exists): ?>
                                                                    <button
                                                                        type="button"
                                                                        class="ext-tag-pill active"
                                                                        data-tag-name="<?php echo htmlspecialchars((string) $st); ?>"
                                                                        aria-pressed="true"
                                                                    >
                                                                        <?php echo htmlspecialchars((string) $st); ?> (missing)
                                                                    </button>
                                                                <?php endif;
                                                            endforeach; ?>
                                                        </div>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'select'): ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>"><?php echo htmlspecialchars($flabel); ?></label>
                                                        <select
                                                            id="<?php echo htmlspecialchars($inputId); ?>"
                                                            data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                            aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                        >
                                                            <?php foreach (($field['options'] ?? []) as $optVal => $optLabel): ?>
                                                                <option value="<?php echo htmlspecialchars((string) $optVal); ?>" <?php echo ((string) $fval === (string) $optVal) ? 'selected' : ''; ?>>
                                                                    <?php echo htmlspecialchars((string) $optLabel); ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'multiselect'): ?>
                                                        <span class="ext-group-label"><?php echo htmlspecialchars($flabel); ?></span>
                                                        <?php $selectedVals = is_array($fval) ? array_map('strval', $fval) : []; ?>
                                                        <div class="ext-multiselect-group" data-setting-key="<?php echo htmlspecialchars($fkey); ?>">
                                                            <?php foreach (($field['options'] ?? []) as $optVal => $optLabel):
                                                                $optId = $inputId . '-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $optVal);
                                                                $checked = in_array((string) $optVal, $selectedVals, true);
                                                                ?>
                                                                <label class="ext-check-chip" for="<?php echo htmlspecialchars($optId); ?>">
                                                                    <input type="checkbox" id="<?php echo htmlspecialchars($optId); ?>" value="<?php echo htmlspecialchars((string) $optVal); ?>" <?php echo $checked ? 'checked' : ''; ?>>
                                                                    <span><?php echo htmlspecialchars((string) $optLabel); ?></span>
                                                                </label>
                                                            <?php endforeach; ?>
                                                        </div>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'number'): ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>">
                                                            <?php echo htmlspecialchars($flabel); ?>
                                                            <?php if (!empty($field['unit'])): ?>
                                                                <span class="ext-unit">(<?php echo htmlspecialchars((string) $field['unit']); ?>)</span>
                                                            <?php endif; ?>
                                                        </label>
                                                        <input
                                                            type="number"
                                                            id="<?php echo htmlspecialchars($inputId); ?>"
                                                            data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                            value="<?php echo (int) $fval; ?>"
                                                            <?php if (isset($field['min'])): ?>min="<?php echo (int) $field['min']; ?>"<?php endif; ?>
                                                            <?php if (isset($field['max'])): ?>max="<?php echo (int) $field['max']; ?>"<?php endif; ?>
                                                            <?php if (isset($field['step'])): ?>step="<?php echo (int) $field['step']; ?>"<?php endif; ?>
                                                            aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                        >
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'asset'):
                                                        $aidVal = is_numeric($fval) && (int) $fval > 0 ? (int) $fval : 0;
                                                        $assetInfo = $aidVal > 0 ? ($assetsById[$aidVal] ?? null) : null;
                                                        $autoLabel = (string) ($field['auto_label'] ?? 'Use source default');
                                                        ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>"><?php echo htmlspecialchars($flabel); ?></label>
                                                        <div class="ext-asset-picker-row" data-auto-label="<?php echo htmlspecialchars($autoLabel); ?>">
                                                            <input
                                                                type="hidden"
                                                                id="<?php echo htmlspecialchars($inputId); ?>"
                                                                data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                                value="<?php echo $aidVal > 0 ? $aidVal : ''; ?>"
                                                            >
                                                            <div class="ext-asset-thumb" data-asset-preview>
                                                                <?php if ($assetInfo && strpos($assetInfo['mime_type'], 'image') !== false): ?>
                                                                    <img src="serve_asset.php?id=<?php echo $aidVal; ?>" alt="">
                                                                <?php elseif ($assetInfo): ?>
                                                                    <span>▶</span>
                                                                <?php else: ?>
                                                                    <span>Auto</span>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="ext-asset-meta">
                                                                <strong data-asset-label>
                                                                    <?php echo $assetInfo ? htmlspecialchars($assetInfo['label']) : htmlspecialchars($autoLabel); ?>
                                                                </strong>
                                                                <div class="ext-asset-btns">
                                                                    <button type="button" class="btn btn-sm btn-secondary ext-pick-asset-btn" data-target-input="<?php echo htmlspecialchars($inputId); ?>">
                                                                        Choose Asset
                                                                    </button>
                                                                    <button type="button" class="btn btn-sm ext-btn-outline ext-reset-asset-btn" data-target-input="<?php echo htmlspecialchars($inputId); ?>" data-auto-label="<?php echo htmlspecialchars($autoLabel); ?>">
                                                                        Use Default
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>

                                                    <?php elseif ($ftype === 'asset_map'): ?>
                                                        <span class="ext-group-label"><?php echo htmlspecialchars($flabel); ?></span>
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help" style="margin-bottom:8px;"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>
                                                        <?php
                                                        $mapItems = is_array($field['items'] ?? null) ? $field['items'] : [];
                                                        $mapValues = is_array($fval) ? $fval : [];
                                                        $minDur = (int) ($field['min_duration'] ?? 15);
                                                        $maxDur = (int) ($field['max_duration'] ?? 720);
                                                        ?>
                                                        <div class="ext-asset-map-wrap" data-setting-key="<?php echo htmlspecialchars($fkey); ?>">
                                                            <table class="ext-asset-map-table">
                                                                <thead>
                                                                    <tr>
                                                                        <th>Category / Sport</th>
                                                                        <th>Duration (min)</th>
                                                                        <th>Associated Asset</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php foreach ($mapItems as $itemKey => $itemDef):
                                                                        $entryVal = is_array($mapValues[$itemKey] ?? null) ? $mapValues[$itemKey] : [];
                                                                        $durVal = isset($entryVal['duration_minutes'])
                                                                            ? (int) $entryVal['duration_minutes']
                                                                            : (int) ($itemDef['default_duration'] ?? 120);
                                                                        $itemAssetId = isset($entryVal['asset_id']) && (int) $entryVal['asset_id'] > 0
                                                                            ? (int) $entryVal['asset_id']
                                                                            : 0;
                                                                        $itemAssetInfo = $itemAssetId > 0 ? ($assetsById[$itemAssetId] ?? null) : null;
                                                                        $defaultGraphic = (string) ($itemDef['default_graphic_filename'] ?? 'Bundled Default');
                                                                        $itemAutoLabel = 'Bundled: ' . $defaultGraphic;
                                                                        $itemInputId = $inputId . '-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $itemKey) . '-asset';
                                                                        $itemDurId = $inputId . '-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $itemKey) . '-dur';
                                                                        ?>
                                                                        <tr class="ext-asset-map-row" data-item-key="<?php echo htmlspecialchars((string) $itemKey); ?>">
                                                                            <td>
                                                                                <strong><?php echo htmlspecialchars((string) ($itemDef['label'] ?? $itemKey)); ?></strong>
                                                                                <div class="ext-row-sub"><code><?php echo htmlspecialchars((string) $itemKey); ?></code></div>
                                                                            </td>
                                                                            <td style="width:140px;">
                                                                                <label class="visually-hidden" for="<?php echo htmlspecialchars($itemDurId); ?>">
                                                                                    Duration for <?php echo htmlspecialchars((string) ($itemDef['label'] ?? $itemKey)); ?>
                                                                                </label>
                                                                                <input
                                                                                    type="number"
                                                                                    id="<?php echo htmlspecialchars($itemDurId); ?>"
                                                                                    class="ext-map-duration"
                                                                                    min="<?php echo $minDur; ?>"
                                                                                    max="<?php echo $maxDur; ?>"
                                                                                    step="15"
                                                                                    value="<?php echo $durVal; ?>"
                                                                                >
                                                                            </td>
                                                                            <td>
                                                                                <div class="ext-asset-picker-row ext-asset-picker-compact" data-auto-label="<?php echo htmlspecialchars($itemAutoLabel); ?>">
                                                                                    <input
                                                                                        type="hidden"
                                                                                        id="<?php echo htmlspecialchars($itemInputId); ?>"
                                                                                        class="ext-map-asset-id"
                                                                                        value="<?php echo $itemAssetId > 0 ? $itemAssetId : ''; ?>"
                                                                                    >
                                                                                    <div class="ext-asset-thumb" data-asset-preview>
                                                                                        <?php if ($itemAssetInfo && strpos($itemAssetInfo['mime_type'], 'image') !== false): ?>
                                                                                            <img src="serve_asset.php?id=<?php echo $itemAssetId; ?>" alt="">
                                                                                        <?php elseif ($itemAssetInfo): ?>
                                                                                            <span>▶</span>
                                                                                        <?php else: ?>
                                                                                            <span>PNG</span>
                                                                                        <?php endif; ?>
                                                                                    </div>
                                                                                    <div class="ext-asset-meta">
                                                                                        <span class="ext-asset-name" data-asset-label>
                                                                                            <?php echo $itemAssetInfo ? htmlspecialchars($itemAssetInfo['label']) : htmlspecialchars($itemAutoLabel); ?>
                                                                                        </span>
                                                                                        <div class="ext-asset-btns">
                                                                                            <button type="button" class="btn btn-sm btn-secondary ext-pick-asset-btn" data-target-input="<?php echo htmlspecialchars($itemInputId); ?>">
                                                                                                Override
                                                                                            </button>
                                                                                            <button type="button" class="btn btn-sm ext-btn-outline ext-reset-asset-btn" data-target-input="<?php echo htmlspecialchars($itemInputId); ?>" data-auto-label="<?php echo htmlspecialchars($itemAutoLabel); ?>">
                                                                                                Default
                                                                                            </button>
                                                                                        </div>
                                                                                    </div>
                                                                                </div>
                                                                            </td>
                                                                        </tr>
                                                                    <?php endforeach; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>

                                                    <?php else: // 'text' ?>
                                                        <label for="<?php echo htmlspecialchars($inputId); ?>"><?php echo htmlspecialchars($flabel); ?></label>
                                                        <input
                                                            type="text"
                                                            id="<?php echo htmlspecialchars($inputId); ?>"
                                                            data-setting-key="<?php echo htmlspecialchars($fkey); ?>"
                                                            value="<?php echo htmlspecialchars((string) $fval); ?>"
                                                            placeholder="<?php echo htmlspecialchars((string) ($field['placeholder'] ?? '')); ?>"
                                                            autocorrect="off"
                                                            autocapitalize="none"
                                                            spellcheck="false"
                                                            aria-describedby="<?php echo htmlspecialchars($helpId); ?>"
                                                            <?php echo !empty($field['required']) ? 'required' : ''; ?>
                                                        >
                                                        <?php if ($fdesc !== ''): ?>
                                                            <span id="<?php echo htmlspecialchars($helpId); ?>" class="ext-field-help"><?php echo htmlspecialchars($fdesc); ?></span>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                <?php endforeach; ?>

                                <div class="ext-form-actions">
                                    <button type="submit" class="btn ext-save-config-btn">
                                        <i class="bi bi-save"></i> Save Configuration
                                    </button>
                                    <button type="button" class="btn btn-secondary ext-reset-defaults-btn" data-source="<?php echo htmlspecialchars($sid); ?>">
                                        <i class="bi bi-arrow-counterclockwise"></i> Reset to Defaults
                                    </button>
                                    <button
                                        type="button"
                                        class="btn btn-sm ext-btn-outline ext-collapse-config-btn"
                                        data-panel-id="config-panel-<?php echo htmlspecialchars($sid); ?>"
                                    >
                                        <i class="bi bi-chevron-up" aria-hidden="true"></i> Collapse
                                    </button>
                                    <span class="ext-form-feedback" role="status" aria-live="polite" hidden></span>
                                </div>
                            </form>
                        </section>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Asset Picker Dialog -->
    <dialog id="assetPickerDialog" class="ext-dialog" closedby="any" aria-labelledby="assetPickerTitle">
        <div class="ext-dialog-header">
            <h1 id="assetPickerTitle">Select Associated Asset</h1>
            <button type="button" class="ext-dialog-close" data-close-dialog="assetPickerDialog" aria-label="Close dialog">&times;</button>
        </div>
        <div class="ext-dialog-body">
            <search>
                <div class="ext-picker-filters">
                    <label class="visually-hidden" for="extAssetSearch">Search assets</label>
                    <input type="search" id="extAssetSearch" placeholder="Search assets by name..." autofocus>
                    <label class="visually-hidden" for="extAssetTagFilter">Filter by tag</label>
                    <select id="extAssetTagFilter">
                        <option value="">All Tags</option>
                        <?php foreach ($tagsList as $tl): ?>
                            <option value="<?php echo (int) $tl['id']; ?>"><?php echo htmlspecialchars((string) $tl['tag_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" id="extAssetUseDefaultBtn" class="btn btn-sm ext-btn-outline">
                        Use Source Default
                    </button>
                </div>
            </search>
            <div id="extAssetGrid" class="ext-asset-picker-grid"></div>
        </div>
    </dialog>

    <!-- Run History Dialog -->
    <dialog id="runHistoryDialog" class="ext-dialog" closedby="any" aria-labelledby="runHistoryTitle">
        <div class="ext-dialog-header">
            <h1 id="runHistoryTitle">Run History</h1>
            <button type="button" class="ext-dialog-close" data-close-dialog="runHistoryDialog" aria-label="Close dialog">&times;</button>
        </div>
        <div class="ext-dialog-body" id="runHistoryBody">
            <p class="ext-muted">Loading...</p>
        </div>
    </dialog>

    <!-- Synced Events Dialog -->
    <dialog id="syncedEventsDialog" class="ext-dialog" closedby="any" aria-labelledby="syncedEventsTitle">
        <div class="ext-dialog-header">
            <h1 id="syncedEventsTitle">Upcoming Synced Events</h1>
            <button type="button" class="ext-dialog-close" data-close-dialog="syncedEventsDialog" aria-label="Close dialog">&times;</button>
        </div>
        <div class="ext-dialog-body" id="syncedEventsBody">
            <p class="ext-muted">Loading...</p>
        </div>
    </dialog>

    <!-- Developer Guide Dialog -->
    <dialog id="devGuideDialog" class="ext-dialog" closedby="any" aria-labelledby="devGuideTitle">
        <div class="ext-dialog-header">
            <h1 id="devGuideTitle">Adding a New External Data Source</h1>
            <button type="button" class="ext-dialog-close" data-close-dialog="devGuideDialog" aria-label="Close dialog">&times;</button>
        </div>
        <div class="ext-dialog-body ext-guide-body">
            <p>
                External data sources use an auto-discovered plugin contract. Drop a new class file in
                <code>root/includes/sources/*Source.php</code> extending <code>AbstractExternalSource</code>
                and it automatically appears in this UI, the database registry, and the 15-minute cron dispatcher.
            </p>
            <h2>1. Implement the 3 Required Methods</h2>
            <ul>
                <li><code>getMetadata()</code> &mdash; Declares <code>id</code>, <code>name</code>, <code>description</code>, <code>category</code>, <code>icon</code>, <code>default_enabled</code>, <code>default_interval_minutes</code>.</li>
                <li><code>getSettingsSchema()</code> &mdash; Declares UI &amp; CLI controls using types: <code>priority</code>, <code>tags</code>, <code>tag_single</code>, <code>asset</code>, <code>asset_map</code>, <code>number</code>, <code>boolean</code>, <code>select</code>, <code>multiselect</code>, <code>text</code>.</li>
                <li><code>fetchNormalizedSchedule($settings, $context)</code> &mdash; Fetches your API/feed (using <code>$this-&gt;httpGet(...)</code>) and returns normalized UTC events, <code>cancelled_ids</code>, <code>window_start_utc</code>, <code>window_end_utc</code>, and <code>required_tags</code>.</li>
            </ul>
            <h2>2. Let the Sync Engine Handle Everything Else</h2>
            <p>
                <code>ExternalSourceSyncEngine</code> handles tag resolution, asset lookup or bundled PNG import/repair,
                SHA-256 change detection, event creation/updating, untracked event adoption, safe future-only deletion,
                advisory locking, and run history logging.
            </p>
            <h2>3. Full Guide &amp; Starter Template</h2>
            <p>
                See <code>docs/EXTERNAL_SOURCES.md</code> in the repository for the complete schema reference,
                copy-paste starter plugin, and MariaDB test harness instructions.
            </p>
        </div>
    </dialog>

    <footer>
        &copy;<?php echo date("Y") > 2025 ? "2025-" . date("Y") : "2025"; ?> WRHU Radio Hofstra University. Written by Gregory Pocali for WRHU with assistance from Google Gemini.
    </footer>

    <script>
        (function () {
            const CSRF_TOKEN = <?php echo json_encode($csrfToken); ?>;
            const ASSETS = <?php echo json_encode($assetsPayload); ?>;
            const SOURCES_DATA = <?php echo json_encode(array_column($sources, null, 'id')); ?>;
            const PRIORITY_META = {
                0: { label: 'Normal', cls: 'p-0' },
                1: { label: 'Low', cls: 'p-1' },
                2: { label: 'Medium', cls: 'p-2' },
                3: { label: 'High', cls: 'p-3' }
            };

            const statusBanner = document.getElementById('extStatusBanner');
            const assetPickerDialog = document.getElementById('assetPickerDialog');
            const runHistoryDialog = document.getElementById('runHistoryDialog');
            const syncedEventsDialog = document.getElementById('syncedEventsDialog');
            const devGuideDialog = document.getElementById('devGuideDialog');

            let activeAssetTargetInputId = null;

            // Progressive enhancement fallback for browsers without <input type="checkbox" switch>
            if (!('switch' in HTMLInputElement.prototype)) {
                document.documentElement.classList.add('ext-no-native-switch');
            }

            // Safari fallback for <dialog closedby="any">
            if (!('closedBy' in HTMLDialogElement.prototype)) {
                const isOutside = (e, dialog) => {
                    const r = dialog.getBoundingClientRect();
                    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
                };
                document.querySelectorAll('dialog[closedby="any"]').forEach((dialog) => {
                    let pressedOutside = false;
                    dialog.addEventListener('pointerdown', (e) => {
                        pressedOutside = isOutside(e, dialog);
                    });
                    dialog.addEventListener('pointerup', (e) => {
                        if (pressedOutside && isOutside(e, dialog)) {
                            dialog.close();
                        }
                    });
                });
            }

            function escapeHtml(str) {
                return String(str ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            function showBanner(type, text) {
                statusBanner.hidden = false;
                statusBanner.className = 'message ' + (type === 'error' ? 'error' : 'success');
                statusBanner.textContent = text;
            }

            function setConfigPanelOpen(card, isOpen) {
                if (!card) return;
                const toggleBtn = card.querySelector('.ext-toggle-config-btn');
                const panelId = toggleBtn ? toggleBtn.getAttribute('aria-controls') : null;
                const panel = panelId ? document.getElementById(panelId) : card.querySelector('.ext-config-panel');
                if (!panel) return;

                panel.hidden = !isOpen;
                if (toggleBtn) {
                    toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                    const labelEl = toggleBtn.querySelector('.ext-toggle-label');
                    if (labelEl) {
                        labelEl.textContent = isOpen ? 'Hide Config' : 'Configure';
                    }
                }
            }

            function showFormFeedback(form, type, message) {
                if (!form) return;
                const el = form.querySelector('.ext-form-feedback');
                if (!el) return;

                const iconCls = type === 'error'
                    ? 'bi-exclamation-triangle-fill'
                    : (type === 'info' ? 'bi-info-circle-fill' : 'bi-check-circle-fill');
                const variantCls = type === 'error'
                    ? 'ext-feedback-error'
                    : (type === 'info' ? 'ext-feedback-info' : 'ext-feedback-success');

                el.hidden = false;
                el.className = 'ext-form-feedback ' + variantCls;
                el.innerHTML = '<i class="bi ' + iconCls + '" aria-hidden="true"></i> <span>' + escapeHtml(message) + '</span>';

                // Re-trigger subtle highlight animation so repeated saves give clear visual feedback
                el.classList.remove('ext-feedback-pop');
                void el.offsetWidth;
                el.classList.add('ext-feedback-pop');
            }

            function clearFormFeedback(form) {
                if (!form) return;
                const el = form.querySelector('.ext-form-feedback');
                if (!el) return;
                el.hidden = true;
                el.textContent = '';
                el.className = 'ext-form-feedback';
            }

            async function apiGet(params) {
                const qs = new URLSearchParams(params);
                const resp = await fetch('api_external_sources.php?' + qs.toString(), {
                    headers: { 'Accept': 'application/json' }
                });
                const data = await resp.json();
                if (!resp.ok || !data.success) {
                    throw new Error(data.error || 'Request failed (' + resp.status + ')');
                }
                return data;
            }

            async function apiPost(body) {
                const resp = await fetch('api_external_sources.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': CSRF_TOKEN
                    },
                    body: JSON.stringify(Object.assign({ csrf_token: CSRF_TOKEN }, body))
                });
                const data = await resp.json();
                if (!resp.ok || !data.success) {
                    throw new Error(data.error || 'Request failed (' + resp.status + ')');
                }
                return data;
            }

            function formatIntervalText(minutes) {
                if (minutes < 60) return minutes + ' min';
                if (minutes % 1440 === 0) {
                    const d = minutes / 1440;
                    return d === 1 ? 'Daily (24h)' : d + ' days';
                }
                if (minutes % 60 === 0) {
                    const h = minutes / 60;
                    return h === 1 ? 'Hourly' : h + ' hours';
                }
                return minutes + ' min';
            }

            function updateCardFromState(state) {
                if (!state || !state.id) return;
                SOURCES_DATA[state.id] = state;
                const card = document.querySelector('.ext-source-card[data-source-id="' + CSS.escape(state.id) + '"]');
                if (!card) return;

                card.classList.toggle('ext-source-disabled', !state.enabled);

                const headerToggle = card.querySelector('.ext-enable-toggle');
                if (headerToggle) {
                    headerToggle.checked = !!state.enabled;
                }
                const headerToggleText = card.querySelector('.ext-enable-control .ext-switch-text');
                if (headerToggleText) {
                    headerToggleText.textContent = state.enabled ? 'Enabled' : 'Disabled';
                }
                const cfgEnabled = card.querySelector('.ext-cfg-enabled');
                if (cfgEnabled) {
                    cfgEnabled.checked = !!state.enabled;
                }

                const statusEl = card.querySelector('.ext-status-badge');
                if (statusEl) {
                    statusEl.className = 'ext-status-badge';
                    if (state.is_running) {
                        statusEl.classList.add('ext-status-running');
                        statusEl.innerHTML = '<i class="bi bi-arrow-repeat"></i> Running';
                    } else if (state.last_status === 'success') {
                        statusEl.classList.add('ext-status-success');
                        statusEl.innerHTML = '<i class="bi bi-check-circle"></i> Success';
                    } else if (state.last_status === 'error') {
                        statusEl.classList.add('ext-status-error');
                        statusEl.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Error';
                    } else {
                        statusEl.classList.add('ext-status-never');
                        statusEl.innerHTML = '<i class="bi bi-dash-circle"></i> Never Run';
                    }
                }

                const intervalEl = card.querySelector('.ext-interval-readout');
                if (intervalEl) intervalEl.textContent = formatIntervalText(Number(state.interval_minutes || 1440));

                const lastRunEl = card.querySelector('.ext-last-run-readout');
                if (lastRunEl) lastRunEl.textContent = state.last_run_local || 'Never';

                const nextRunEl = card.querySelector('.ext-next-run-readout');
                if (nextRunEl) {
                    if (!state.enabled) {
                        nextRunEl.textContent = 'Disabled';
                    } else {
                        nextRunEl.textContent = state.next_run_local || 'Due on next cron tick';
                    }
                }

                const upcomingEl = card.querySelector('.ext-upcoming-count');
                if (upcomingEl) upcomingEl.textContent = String(state.upcoming_event_count ?? 0);

                // Refresh integration summary chips (priority + tags)
                const chipsEl = card.querySelector('.ext-integration-chips');
                if (chipsEl && state.settings) {
                    const chips = [];
                    if (state.settings.priority !== undefined) {
                        const pm = PRIORITY_META[Number(state.settings.priority)] || PRIORITY_META[0];
                        chips.push('<span class="priority-badge ' + pm.cls + '">' + escapeHtml(pm.label) + '</span>');
                    }
                    let qTags = [];
                    if (Array.isArray(state.settings.tags)) {
                        qTags = state.settings.tags;
                    } else {
                        if (state.settings.wrhu_tag) qTags.push(state.settings.wrhu_tag);
                        if (state.settings.hawc_tag) qTags.push(state.settings.hawc_tag);
                    }
                    qTags.forEach((t) => {
                        chips.push('<span class="tag-badge">' + escapeHtml(t) + '</span>');
                    });
                    chipsEl.innerHTML = chips.join(' ');
                }
            }

            function renderRunResult(sourceKey, result) {
                const container = document.getElementById('run-output-' + sourceKey);
                if (!container) return;

                if (result.status === 'error') {
                    container.hidden = false;
                    container.innerHTML = '<div class="message error" style="margin:0;"><strong>Run Failed:</strong> ' + escapeHtml(result.error || 'Unknown error') + '</div>';
                    return;
                }

                const s = result.summary || {};
                const badge = result.dry_run
                    ? '<span class="ext-status-badge ext-status-dry">Dry Run Preview</span>'
                    : '<span class="ext-status-badge ext-status-success">Completed</span>';

                let actionsHtml = '';
                const actions = Array.isArray(s.actions) ? s.actions : [];
                if (actions.length > 0) {
                    const rows = actions.slice(0, 50).map((act) => {
                        const tagsStr = Array.isArray(act.tags) ? act.tags.join(', ') : '';
                        const timeStr = act.action === 'deleted'
                            ? escapeHtml(act.reason || 'removed')
                            : escapeHtml((act.start_local || '') + ' → ' + (act.end_local || ''));
                        return '<tr>' +
                            '<td><code>' + escapeHtml(String(act.action || '').toUpperCase()) + '</code></td>' +
                            '<td>' + escapeHtml(act.event_name || '') + '</td>' +
                            '<td>' + escapeHtml(tagsStr) + '</td>' +
                            '<td>' + timeStr + '</td>' +
                        '</tr>';
                    }).join('');
                    const moreNote = actions.length > 50
                        ? '<p class="ext-muted" style="margin:6px 0 0;">Showing first 50 of ' + actions.length + ' changes.</p>'
                        : '';
                    actionsHtml = '<div class="ext-actions-table-wrap"><table><thead><tr><th>Action</th><th>Event</th><th>Tags</th><th>Window / Reason</th></tr></thead><tbody>' + rows + '</tbody></table>' + moreNote + '</div>';
                } else {
                    actionsHtml = '<p class="ext-muted" style="margin:8px 0 0;">No event changes required.</p>';
                }

                container.hidden = false;
                container.innerHTML =
                    '<div class="ext-run-summary-box">' +
                        '<div class="ext-run-summary-top">' +
                            badge +
                            '<span>Duration: <strong>' + Number(result.duration_ms || 0) + ' ms</strong></span>' +
                            '<span>Feed items: <strong>' + Number(s.total_feed_items ?? 0) + '</strong></span>' +
                            '<span>Matched: <strong>' + Number(s.matched_events ?? 0) + '</strong></span>' +
                        '</div>' +
                        '<div class="ext-run-counts">' +
                            '<span>Created: <strong>' + Number(s.created ?? 0) + '</strong></span>' +
                            '<span>Updated: <strong>' + Number(s.updated ?? 0) + '</strong></span>' +
                            '<span>Adopted: <strong>' + Number(s.adopted ?? 0) + '</strong></span>' +
                            '<span>Deleted: <strong>' + Number(s.deleted ?? 0) + '</strong></span>' +
                            '<span>Unchanged: <strong>' + Number(s.unchanged ?? 0) + '</strong></span>' +
                            '<span>Skipped past: <strong>' + Number(s.skipped_past ?? 0) + '</strong></span>' +
                            '<span>Assets imported: <strong>' + Number(s.assets_imported ?? 0) + '</strong></span>' +
                        '</div>' +
                        actionsHtml +
                    '</div>';
            }

            function collectFormSettings(form) {
                const settings = {};
                form.querySelectorAll('[data-schema-field]').forEach((fieldEl) => {
                    const key = fieldEl.dataset.schemaField;
                    const type = fieldEl.dataset.schemaType;

                    if (type === 'boolean') {
                        const cb = fieldEl.querySelector('input[type="checkbox"]');
                        settings[key] = cb ? cb.checked : false;
                    } else if (type === 'tags') {
                        const activePills = Array.from(fieldEl.querySelectorAll('.ext-tag-pill.active'))
                            .map((btn) => btn.dataset.tagName);
                        settings[key] = activePills;
                    } else if (type === 'multiselect') {
                        const checked = Array.from(fieldEl.querySelectorAll('input[type="checkbox"]:checked'))
                            .map((cb) => cb.value);
                        settings[key] = checked;
                    } else if (type === 'asset_map') {
                        const mapVal = {};
                        fieldEl.querySelectorAll('.ext-asset-map-row').forEach((row) => {
                            const itemKey = row.dataset.itemKey;
                            const durInput = row.querySelector('.ext-map-duration');
                            const assetInput = row.querySelector('.ext-map-asset-id');
                            const aid = assetInput && assetInput.value ? Number(assetInput.value) : null;
                            mapVal[itemKey] = {
                                duration_minutes: durInput ? Number(durInput.value) : 120,
                                asset_id: aid && aid > 0 ? aid : null
                            };
                        });
                        settings[key] = mapVal;
                    } else if (type === 'asset') {
                        const inp = fieldEl.querySelector('input[data-setting-key]');
                        const aid = inp && inp.value ? Number(inp.value) : null;
                        settings[key] = aid && aid > 0 ? aid : null;
                    } else if (type === 'number' || type === 'priority') {
                        const ctrl = fieldEl.querySelector('[data-setting-key]');
                        settings[key] = ctrl ? Number(ctrl.value) : 0;
                    } else {
                        const ctrl = fieldEl.querySelector('[data-setting-key]');
                        settings[key] = ctrl ? ctrl.value.trim() : '';
                    }
                });
                return settings;
            }

            function setAssetControlValue(inputId, assetId, autoLabel) {
                const inputEl = document.getElementById(inputId);
                if (!inputEl) return;
                clearFormFeedback(inputEl.closest('.ext-config-form'));
                const row = inputEl.closest('.ext-asset-picker-row');
                const preview = row ? row.querySelector('[data-asset-preview]') : null;
                const labelEl = row ? row.querySelector('[data-asset-label]') : null;
                const fallbackAuto = autoLabel || (row ? row.dataset.autoLabel : 'Default');

                const idNum = Number(assetId || 0);
                inputEl.value = idNum > 0 ? String(idNum) : '';

                const asset = idNum > 0 ? ASSETS.find((a) => a.id === idNum) : null;
                if (labelEl) {
                    labelEl.textContent = asset ? asset.label : fallbackAuto;
                }
                if (preview) {
                    if (asset && String(asset.mime_type).includes('image')) {
                        preview.innerHTML = '<img src="serve_asset.php?id=' + asset.id + '" alt="">';
                    } else if (asset) {
                        preview.innerHTML = '<span>▶</span>';
                    } else {
                        preview.innerHTML = '<span>' + (row && row.classList.contains('ext-asset-picker-compact') ? 'PNG' : 'Auto') + '</span>';
                    }
                }
            }

            function renderAssetPickerGrid() {
                const search = (document.getElementById('extAssetSearch').value || '').trim().toLowerCase();
                const tagFilter = Number(document.getElementById('extAssetTagFilter').value || 0);
                const grid = document.getElementById('extAssetGrid');

                const filtered = ASSETS.filter((a) => {
                    const matchesText = !search || a.label.toLowerCase().includes(search) || a.filename_original.toLowerCase().includes(search);
                    const matchesTag = !tagFilter || (Array.isArray(a.tag_ids) && a.tag_ids.includes(tagFilter));
                    return matchesText && matchesTag;
                });

                if (filtered.length === 0) {
                    grid.innerHTML = '<p class="ext-muted">No matching assets found.</p>';
                    return;
                }

                grid.innerHTML = filtered.map((a) => {
                    const isImg = String(a.mime_type).includes('image');
                    const thumb = isImg
                        ? '<img src="serve_asset.php?id=' + a.id + '" alt="" loading="lazy">'
                        : '<div class="ext-picker-video-thumb">▶</div>';
                    return '<button type="button" class="ext-picker-item" data-pick-asset-id="' + a.id + '">' +
                        thumb +
                        '<span class="ext-picker-item-title">' + escapeHtml(a.label) + '</span>' +
                        '<span class="ext-picker-item-sub">#' + a.id + ' &middot; ' + escapeHtml(a.filename_original) + '</span>' +
                    '</button>';
                }).join('');
            }

            // Event Delegation for cards and dialogs
            document.addEventListener('click', async (e) => {
                const closeBtn = e.target.closest('[data-close-dialog]');
                if (closeBtn) {
                    const dlg = document.getElementById(closeBtn.dataset.closeDialog);
                    if (dlg) dlg.close();
                    return;
                }

                const toggleCfgBtn = e.target.closest('.ext-toggle-config-btn');
                if (toggleCfgBtn) {
                    const card = toggleCfgBtn.closest('.ext-source-card');
                    const panelId = toggleCfgBtn.getAttribute('aria-controls');
                    const panel = document.getElementById(panelId);
                    if (!panel) return;
                    setConfigPanelOpen(card, panel.hidden);
                    return;
                }

                const collapseCfgBtn = e.target.closest('.ext-collapse-config-btn');
                if (collapseCfgBtn) {
                    const card = collapseCfgBtn.closest('.ext-source-card');
                    setConfigPanelOpen(card, false);
                    const toggleBtn = card ? card.querySelector('.ext-toggle-config-btn') : null;
                    if (toggleBtn) toggleBtn.focus();
                    return;
                }

                const tagPill = e.target.closest('.ext-tag-pill');
                if (tagPill) {
                    const active = tagPill.classList.toggle('active');
                    tagPill.setAttribute('aria-pressed', active ? 'true' : 'false');
                    clearFormFeedback(tagPill.closest('.ext-config-form'));
                    return;
                }

                const pickAssetBtn = e.target.closest('.ext-pick-asset-btn');
                if (pickAssetBtn) {
                    activeAssetTargetInputId = pickAssetBtn.dataset.targetInput;
                    document.getElementById('extAssetSearch').value = '';
                    document.getElementById('extAssetTagFilter').value = '';
                    renderAssetPickerGrid();
                    assetPickerDialog.showModal();
                    return;
                }

                const pickedItem = e.target.closest('[data-pick-asset-id]');
                if (pickedItem && activeAssetTargetInputId) {
                    setAssetControlValue(activeAssetTargetInputId, Number(pickedItem.dataset.pickAssetId));
                    assetPickerDialog.close();
                    activeAssetTargetInputId = null;
                    return;
                }

                const resetAssetBtn = e.target.closest('.ext-reset-asset-btn');
                if (resetAssetBtn) {
                    setAssetControlValue(resetAssetBtn.dataset.targetInput, 0, resetAssetBtn.dataset.autoLabel);
                    return;
                }

                const resetDefaultsBtn = e.target.closest('.ext-reset-defaults-btn');
                if (resetDefaultsBtn) {
                    const sid = resetDefaultsBtn.dataset.source;
                    const srcData = SOURCES_DATA[sid];
                    if (!srcData) return;
                    const card = resetDefaultsBtn.closest('.ext-source-card');
                    const form = card.querySelector('.ext-config-form');
                    const defs = srcData.defaults || {};
                    const meta = srcData.metadata || {};

                    const intervalVal = Number(meta.default_interval_minutes || 1440);
                    const presetSel = form.querySelector('.ext-interval-preset');
                    const customWrap = form.querySelector('.ext-interval-custom-wrap');
                    const customInp = form.querySelector('.ext-interval-custom');
                    if (presetSel) {
                        const hasOpt = Array.from(presetSel.options).some((o) => Number(o.value) === intervalVal);
                        presetSel.value = hasOpt ? String(intervalVal) : 'custom';
                        if (customWrap) customWrap.hidden = hasOpt;
                        if (customInp) customInp.value = String(intervalVal);
                    }

                    form.querySelectorAll('[data-schema-field]').forEach((fieldEl) => {
                        const key = fieldEl.dataset.schemaField;
                        const type = fieldEl.dataset.schemaType;
                        const dval = defs[key];
                        if (type === 'boolean') {
                            const cb = fieldEl.querySelector('input[type="checkbox"]');
                            if (cb) cb.checked = !!dval;
                        } else if (type === 'tags') {
                            const defList = Array.isArray(dval) ? dval.map((v) => String(v).toLowerCase()) : [];
                            fieldEl.querySelectorAll('.ext-tag-pill').forEach((pill) => {
                                const on = defList.includes(String(pill.dataset.tagName).toLowerCase());
                                pill.classList.toggle('active', on);
                                pill.setAttribute('aria-pressed', on ? 'true' : 'false');
                            });
                        } else if (type === 'multiselect') {
                            const defList = Array.isArray(dval) ? dval.map(String) : [];
                            fieldEl.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
                                cb.checked = defList.includes(cb.value);
                            });
                        } else if (type === 'asset') {
                            const inp = fieldEl.querySelector('input[data-setting-key]');
                            if (inp) setAssetControlValue(inp.id, dval || 0);
                        } else if (type === 'asset_map') {
                            const mapDef = dval && typeof dval === 'object' ? dval : {};
                            fieldEl.querySelectorAll('.ext-asset-map-row').forEach((row) => {
                                const itemKey = row.dataset.itemKey;
                                const entry = mapDef[itemKey] || {};
                                const durInp = row.querySelector('.ext-map-duration');
                                const assetInp = row.querySelector('.ext-map-asset-id');
                                if (durInp && entry.duration_minutes) durInp.value = String(entry.duration_minutes);
                                if (assetInp) setAssetControlValue(assetInp.id, entry.asset_id || 0);
                            });
                        } else {
                            const ctrl = fieldEl.querySelector('[data-setting-key]');
                            if (ctrl && dval !== undefined && dval !== null) {
                                ctrl.value = String(dval);
                            }
                        }
                    });
                    showFormFeedback(form, 'info', 'Reset to defaults — click Save Configuration to apply.');
                    showBanner('success', 'Form reset to plugin defaults. Click "Save Configuration" to persist.');
                    return;
                }

                const runBtn = e.target.closest('.ext-run-btn');
                if (runBtn) {
                    const sourceKey = runBtn.dataset.source;
                    const dryRun = runBtn.dataset.dryRun === '1';
                    const card = runBtn.closest('.ext-source-card');
                    const forceCb = card.querySelector('.ext-force-checkbox');
                    const force = forceCb ? forceCb.checked : false;

                    runBtn.disabled = true;
                    const origHtml = runBtn.innerHTML;
                    runBtn.innerHTML = '<i class="bi bi-hourglass-split"></i> Running...';
                    try {
                        const data = await apiPost({ action: 'run', source: sourceKey, dry_run: dryRun, force: force });
                        updateCardFromState(data.result.state);
                        renderRunResult(sourceKey, data.result);
                        const label = dryRun ? 'Dry run preview completed for ' : 'Sync completed for ';
                        showBanner('success', label + (data.result.state.metadata.name || sourceKey) + '.');
                    } catch (err) {
                        renderRunResult(sourceKey, { status: 'error', error: err.message });
                        showBanner('error', err.message);
                    } finally {
                        runBtn.disabled = false;
                        runBtn.innerHTML = origHtml;
                    }
                    return;
                }

                const historyBtn = e.target.closest('.ext-history-btn');
                if (historyBtn) {
                    const sourceKey = historyBtn.dataset.source;
                    const titleEl = document.getElementById('runHistoryTitle');
                    const bodyEl = document.getElementById('runHistoryBody');
                    titleEl.textContent = 'Run History — ' + (historyBtn.dataset.name || sourceKey);
                    bodyEl.innerHTML = '<p class="ext-muted">Loading run history...</p>';
                    runHistoryDialog.showModal();
                    try {
                        const data = await apiGet({ action: 'history', source: sourceKey, limit: 25 });
                        if (!data.runs || data.runs.length === 0) {
                            bodyEl.innerHTML = '<p class="ext-muted">No recorded runs yet.</p>';
                        } else {
                            const rows = data.runs.map((r) => {
                                const s = r.summary || {};
                                const badgeCls = r.status === 'success' ? 'ext-status-success' : 'ext-status-error';
                                const details = r.status === 'success'
                                    ? 'Created ' + (s.created ?? 0) + ', Updated ' + (s.updated ?? 0) + ', Adopted ' + (s.adopted ?? 0) + ', Deleted ' + (s.deleted ?? 0) + ', Unchanged ' + (s.unchanged ?? 0)
                                    : escapeHtml(r.error_message || 'Error');
                                return '<tr>' +
                                    '<td>' + escapeHtml(r.started_local || r.started_at) + '</td>' +
                                    '<td><code>' + escapeHtml(r.trigger_type) + '</code>' + (r.dry_run ? ' <span class="tag-badge">Dry Run</span>' : '') + '</td>' +
                                    '<td><span class="ext-status-badge ' + badgeCls + '">' + escapeHtml(r.status) + '</span></td>' +
                                    '<td>' + Number(r.duration_ms || 0) + ' ms</td>' +
                                    '<td>' + details + '</td>' +
                                '</tr>';
                            }).join('');
                            bodyEl.innerHTML = '<table><thead><tr><th>Started</th><th>Trigger</th><th>Status</th><th>Duration</th><th>Result</th></tr></thead><tbody>' + rows + '</tbody></table>';
                        }
                    } catch (err) {
                        bodyEl.innerHTML = '<div class="message error">' + escapeHtml(err.message) + '</div>';
                    }
                    return;
                }

                const eventsBtn = e.target.closest('.ext-view-events-btn');
                if (eventsBtn) {
                    const sourceKey = eventsBtn.dataset.source;
                    const titleEl = document.getElementById('syncedEventsTitle');
                    const bodyEl = document.getElementById('syncedEventsBody');
                    titleEl.textContent = 'Upcoming Synced Events — ' + (eventsBtn.dataset.name || sourceKey);
                    bodyEl.innerHTML = '<p class="ext-muted">Loading upcoming synced events...</p>';
                    syncedEventsDialog.showModal();
                    try {
                        const data = await apiGet({ action: 'events', source: sourceKey, limit: 75 });
                        if (!data.events || data.events.length === 0) {
                            bodyEl.innerHTML = '<p class="ext-muted">No upcoming events currently synced by this source.</p>';
                        } else {
                            const rows = data.events.map((ev) => {
                                const pm = PRIORITY_META[Number(ev.priority)] || PRIORITY_META[0];
                                const tagsHtml = (ev.tags || []).map((t) => '<span class="tag-badge">' + escapeHtml(t) + '</span>').join(' ');
                                return '<tr>' +
                                    '<td><a href="edit_event.php?id=' + ev.event_id + '">' + escapeHtml(ev.event_name) + '</a></td>' +
                                    '<td>' + escapeHtml(ev.start_local) + '</td>' +
                                    '<td>' + escapeHtml(ev.end_local) + '</td>' +
                                    '<td>' + tagsHtml + '</td>' +
                                    '<td><span class="priority-badge ' + pm.cls + '">' + escapeHtml(pm.label) + '</span></td>' +
                                    '<td>' + escapeHtml(ev.asset_label) + '</td>' +
                                '</tr>';
                            }).join('');
                            bodyEl.innerHTML = '<table><thead><tr><th>Event</th><th>Start</th><th>End</th><th>Tags</th><th>Priority</th><th>Asset</th></tr></thead><tbody>' + rows + '</tbody></table>';
                        }
                    } catch (err) {
                        bodyEl.innerHTML = '<div class="message error">' + escapeHtml(err.message) + '</div>';
                    }
                }
            });

            // Header enable/disable switch toggle
            document.addEventListener('change', async (e) => {
                const toggle = e.target.closest('.ext-enable-toggle');
                if (toggle) {
                    const sourceKey = toggle.dataset.source;
                    const enabled = toggle.checked;
                    toggle.disabled = true;
                    try {
                        const data = await apiPost({ action: 'toggle_enabled', source: sourceKey, enabled: enabled });
                        updateCardFromState(data.state);
                        showBanner('success', data.message);
                    } catch (err) {
                        toggle.checked = !enabled;
                        showBanner('error', err.message);
                    } finally {
                        toggle.disabled = false;
                    }
                    return;
                }

                const presetSel = e.target.closest('.ext-interval-preset');
                if (presetSel) {
                    const customWrap = document.getElementById(presetSel.dataset.customTarget);
                    if (customWrap) {
                        if (presetSel.value === 'custom') {
                            customWrap.hidden = false;
                        } else {
                            customWrap.hidden = true;
                            const customInput = customWrap.querySelector('.ext-interval-custom');
                            if (customInput) customInput.value = presetSel.value;
                        }
                    }
                    clearFormFeedback(presetSel.closest('.ext-config-form'));
                    return;
                }

                const changedForm = e.target.closest('.ext-config-form');
                if (changedForm) {
                    clearFormFeedback(changedForm);
                }
            });

            document.addEventListener('input', (e) => {
                const editedForm = e.target.closest('.ext-config-form');
                if (editedForm) {
                    clearFormFeedback(editedForm);
                }
            });

            // Save configuration form submit
            document.addEventListener('submit', async (e) => {
                const form = e.target.closest('.ext-config-form');
                if (!form) return;
                e.preventDefault();

                const sourceKey = form.dataset.source;
                const enabledCb = form.querySelector('.ext-cfg-enabled');
                const presetSel = form.querySelector('.ext-interval-preset');
                const customInp = form.querySelector('.ext-interval-custom');
                const submitBtn = form.querySelector('button[type="submit"]');
                const origSubmitHtml = submitBtn ? submitBtn.innerHTML : '';

                const enabled = enabledCb ? enabledCb.checked : true;
                const intervalMinutes = (presetSel && presetSel.value !== 'custom')
                    ? Number(presetSel.value)
                    : Number(customInp ? customInp.value : 1440);
                const settings = collectFormSettings(form);

                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.innerHTML = '<i class="bi bi-hourglass-split" aria-hidden="true"></i> Saving...';
                }
                try {
                    const data = await apiPost({
                        action: 'save_config',
                        source: sourceKey,
                        enabled: enabled,
                        interval_minutes: intervalMinutes,
                        settings: settings
                    });
                    updateCardFromState(data.state);
                    const timeStr = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
                    showFormFeedback(form, 'success', 'Configuration saved (' + timeStr + ')');
                    showBanner('success', data.message);
                } catch (err) {
                    showFormFeedback(form, 'error', err.message);
                    showBanner('error', err.message);
                } finally {
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = origSubmitHtml;
                    }
                }
            });

            // Global action buttons
            async function runAll(dryRun) {
                const btn = dryRun ? document.getElementById('dryRunAllBtn') : document.getElementById('runAllEnabledBtn');
                btn.disabled = true;
                try {
                    const data = await apiPost({ action: 'run_all', dry_run: dryRun, force: false });
                    if (Array.isArray(data.sources)) {
                        data.sources.forEach(updateCardFromState);
                    }
                    const results = data.results || {};
                    const keys = Object.keys(results);
                    keys.forEach((k) => renderRunResult(k, results[k]));
                    if (keys.length === 0) {
                        showBanner('success', 'No enabled sources to run.');
                    } else {
                        const errCount = keys.filter((k) => results[k].status === 'error').length;
                        if (errCount > 0) {
                            showBanner('error', 'Completed ' + keys.length + ' source(s) with ' + errCount + ' error(s).');
                        } else {
                            showBanner('success', (dryRun ? 'Dry run' : 'Sync') + ' completed for ' + keys.length + ' enabled source(s).');
                        }
                    }
                } catch (err) {
                    showBanner('error', err.message);
                } finally {
                    btn.disabled = false;
                }
            }

            document.getElementById('runAllEnabledBtn').addEventListener('click', () => runAll(false));
            document.getElementById('dryRunAllBtn').addEventListener('click', () => runAll(true));
            document.getElementById('openDevGuideBtn').addEventListener('click', () => devGuideDialog.showModal());

            // Asset picker filtering
            document.getElementById('extAssetSearch').addEventListener('input', renderAssetPickerGrid);
            document.getElementById('extAssetTagFilter').addEventListener('change', renderAssetPickerGrid);
            document.getElementById('extAssetUseDefaultBtn').addEventListener('click', () => {
                if (activeAssetTargetInputId) {
                    setAssetControlValue(activeAssetTargetInputId, 0);
                    assetPickerDialog.close();
                    activeAssetTargetInputId = null;
                }
            });
        })();
    </script>
</body>
</html>
