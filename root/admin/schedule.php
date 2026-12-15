<?php
$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod !== 'GET' && $requestMethod !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method Not Allowed';
    exit;
}

header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

date_default_timezone_set('America/New_York');

require_once '../db_connect.php';
require_once 'ScheduleLogic.php';
require_once 'includes/EventRepository.php';
require_once 'includes/PublicScheduleHelper.php';

$stmtTags = $pdo->query("SELECT id, tag_name FROM tags ORDER BY tag_name");
$tags = $stmtTags ? $stmtTags->fetchAll(PDO::FETCH_ASSOC) : [];

$tagNamesById = [];
$validTagIds = [];
foreach ($tags as $t) {
    $tid = (int) $t['id'];
    $tagNamesById[$tid] = (string) $t['tag_name'];
    $validTagIds[] = $tid;
}

$view = PublicScheduleHelper::normalizeView($_GET['view'] ?? null);
$filterDate = PublicScheduleHelper::normalizeDate($_GET['date'] ?? null);
$filterTag = PublicScheduleHelper::normalizeTagId($_GET['tag_id'] ?? null, $validTagIds);

$periodMeta = PublicScheduleHelper::computePeriodMeta($view, $filterDate);
$repo = new EventRepository($pdo);
$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));

$resolved = $repo->getEvents($periodMeta['range_start_utc'], $periodMeta['range_end_utc'], $filterTag);
$groupedEvents = PublicScheduleHelper::groupEventsForView($view, $resolved, $periodMeta, $tagNamesById, $nowUtc);
$liveSummary = PublicScheduleHelper::buildLiveSummary($repo, $tags, $nowUtc);

$todayDate = $periodMeta['today_date'];
$prevUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
    'view' => $view,
    'date' => $periodMeta['prev_date'],
    'tag_id' => $filterTag,
]);
$nextUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
    'view' => $view,
    'date' => $periodMeta['next_date'],
    'tag_id' => $filterTag,
]);
$todayUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
    'view' => $view,
    'date' => $todayDate,
    'tag_id' => $filterTag,
]);

$prevLabelMap = [
    'day' => 'Previous Day',
    'week' => 'Previous Week',
    'month' => 'Previous Month',
];
$nextLabelMap = [
    'day' => 'Next Day',
    'week' => 'Next Week',
    'month' => 'Next Month',
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Program Schedule - WRHU</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>

<body>
    <header class="public-header">
        <div class="container public-header-inner">
            <a href="schedule.php" class="navbar-brand">
                <i class="bi bi-broadcast" aria-hidden="true"></i>
                <img src="wrhu-logo.png" alt="WRHU" width="192" height="52" class="navbar-brand-logo">
                <span>Schedule</span>
            </a>
            <div class="public-header-actions">
                <span class="public-readonly-pill">
                    <i class="bi bi-eye" aria-hidden="true"></i>
                    <span>Public Schedule &middot; Eastern Time (ET)</span>
                </span>
                <a href="login.php" class="btn btn-sm ext-btn-outline public-login-link">
                    <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Admin Login
                </a>
            </div>
        </div>
    </header>

    <main class="container public-schedule-main">
        <?php if (!empty($liveSummary)): ?>
            <section class="public-live-strip" aria-label="Currently on air">
                <?php foreach ($liveSummary as $chan):
                    $isActiveFilter = ($filterTag !== null && $filterTag === (int) $chan['tag_id']);
                    $chanHref = PublicScheduleHelper::buildQueryUrl('schedule.php', [
                        'view' => $view,
                        'date' => $filterDate,
                        'tag_id' => $isActiveFilter ? null : (int) $chan['tag_id'],
                    ]);
                    $cardClasses = 'public-live-pill';
                    if ($chan['is_live']) {
                        $cardClasses .= ' is-live';
                    }
                    if ($isActiveFilter) {
                        $cardClasses .= ' is-active-filter';
                    }
                    $chanAriaLabel = $isActiveFilter
                        ? 'Clear channel filter for ' . $chan['tag_name']
                        : 'Filter schedule by ' . $chan['tag_name'];
                    ?>
                    <a href="<?php echo htmlspecialchars($chanHref); ?>"
                        class="<?php echo $cardClasses; ?>"
                        aria-label="<?php echo htmlspecialchars($chanAriaLabel, ENT_QUOTES); ?>"
                        <?php if ($isActiveFilter): ?>aria-pressed="true"<?php endif; ?>>
                        <div class="public-live-pill-top">
                            <span class="public-live-channel"><?php echo htmlspecialchars($chan['tag_name']); ?></span>
                            <span class="badge <?php echo $chan['is_live'] ? 'badge-live' : 'badge-default'; ?>">
                                <?php echo $chan['is_live'] ? 'LIVE' : 'REGULAR'; ?>
                            </span>
                        </div>
                        <div class="public-live-show"><?php echo htmlspecialchars($chan['event_name']); ?></div>
                        <?php if ($chan['is_live'] && $chan['description'] !== ''): ?>
                            <div class="public-live-desc"><?php echo htmlspecialchars($chan['description'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                        <?php if ($chan['is_live'] && $chan['time_range'] !== ''): ?>
                            <div class="public-live-time"><?php echo htmlspecialchars($chan['time_range']); ?> ET</div>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <div class="controls public-controls">
            <search aria-label="Filter schedule">
                <form id="public-filter-form" class="filters" method="GET" action="schedule.php">
                    <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">

                    <div class="filter-field">
                        <label for="public-filter-tag">Channel</label>
                        <select id="public-filter-tag" name="tag_id">
                            <option value="">All Channels</option>
                            <?php foreach ($tags as $t): ?>
                                <option value="<?php echo (int) $t['id']; ?>" <?php if ($filterTag === (int) $t['id']) echo 'selected'; ?>>
                                    <?php echo htmlspecialchars($t['tag_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-field">
                        <label for="public-filter-date">Date</label>
                        <input type="date" id="public-filter-date" name="date"
                            min="2000-01-01" max="2100-12-31"
                            value="<?php echo htmlspecialchars($filterDate); ?>">
                    </div>

                    <div class="filter-field public-today-field">
                        <a href="<?php echo htmlspecialchars($todayUrl); ?>" class="btn btn-sm ext-btn-outline public-today-btn">Today</a>
                    </div>

                    <noscript>
                        <div class="filter-field">
                            <button type="submit" class="btn btn-sm btn-secondary">Apply</button>
                        </div>
                    </noscript>
                </form>
            </search>
        </div>

        <nav class="view-tabs public-view-tabs" aria-label="Schedule view">
            <?php
            $viewLabels = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'];
            foreach ($viewLabels as $vKey => $vLabel):
                $vUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
                    'view' => $vKey,
                    'date' => $filterDate,
                    'tag_id' => $filterTag,
                ]);
                $isActiveView = ($view === $vKey);
                ?>
                <a href="<?php echo htmlspecialchars($vUrl); ?>"
                    class="view-tab<?php echo $isActiveView ? ' active' : ''; ?>"
                    <?php if ($isActiveView): ?>aria-current="page"<?php endif; ?>>
                    <?php echo htmlspecialchars($vLabel); ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="public-period-nav">
            <a href="<?php echo htmlspecialchars($prevUrl); ?>" class="btn btn-sm btn-secondary">
                &laquo; <?php echo htmlspecialchars($prevLabelMap[$view]); ?>
            </a>
            <h1 class="public-period-heading"><?php echo htmlspecialchars($periodMeta['period_label']); ?></h1>
            <a href="<?php echo htmlspecialchars($nextUrl); ?>" class="btn btn-sm btn-secondary">
                <?php echo htmlspecialchars($nextLabelMap[$view]); ?> &raquo;
            </a>
        </div>

        <?php if ($view === 'day'): ?>
            <div class="public-day-list">
                <?php if (empty($groupedEvents)): ?>
                    <p class="public-empty-note">No events scheduled for this day.</p>
                <?php else: ?>
                    <?php foreach ($groupedEvents as $ev): ?>
                        <?php if ($ev['is_gap']): ?>
                            <div class="day-event public-day-gap">
                                <div>
                                    <div class="public-day-gap-time">
                                        <?php echo htmlspecialchars($ev['day_start_label'] . ' – ' . $ev['day_end_label']); ?>
                                    </div>
                                    <div class="public-day-gap-title">Regular Programming (Unscheduled)</div>
                                </div>
                            </div>
                        <?php else:
                            $evJson = htmlspecialchars((string) json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                            $statusClass = 'status-' . $ev['status'];
                            ?>
                            <div class="day-event public-day-event priority-<?php echo (int) $ev['priority']; ?> <?php echo htmlspecialchars($statusClass); ?>">
                                <div class="public-day-event-main">
                                    <div class="public-day-event-time-row">
                                        <span><?php echo htmlspecialchars($ev['day_start_label'] . ' – ' . $ev['day_end_label']); ?></span>
                                        <?php if ($ev['status'] === 'live'): ?>
                                            <span class="badge badge-live">LIVE</span>
                                        <?php elseif ($ev['status'] === 'past'): ?>
                                            <span class="badge public-badge-past">PAST</span>
                                        <?php endif; ?>
                                        <?php if ($ev['priority'] >= ScheduleLogic::PRIORITY_HIGH): ?>
                                            <span class="badge badge-live">HIGH PRIORITY</span>
                                        <?php elseif ($ev['priority'] > ScheduleLogic::PRIORITY_NORMAL): ?>
                                            <span class="priority-badge <?php echo htmlspecialchars($ev['priority_class']); ?>">
                                                <?php echo htmlspecialchars($ev['priority_label']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($ev['preemption_label'] !== ''): ?>
                                            <small class="preempted-label"><?php echo htmlspecialchars($ev['preemption_label']); ?></small>
                                        <?php endif; ?>
                                    </div>
                                    <div class="public-day-event-title">
                                        <?php echo htmlspecialchars($ev['event_name']); ?>
                                        <?php if ($ev['show_carryover_suffix']): ?>
                                            <span class="carryover-suffix">(cont'd.)</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($ev['description'] !== ''): ?>
                                        <p class="public-day-event-description"><?php echo htmlspecialchars($ev['description'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <?php endif; ?>
                                    <div class="public-day-meta">
                                        <?php if (!empty($ev['tag_names'])): ?>
                                            <span class="public-tag-list">
                                                <?php foreach ($ev['tag_names'] as $tName): ?>
                                                    <span class="tag-badge"><?php echo htmlspecialchars($tName); ?></span>
                                                <?php endforeach; ?>
                                            </span>
                                        <?php endif; ?>
                                        <span class="public-duration-note"><?php echo htmlspecialchars($ev['duration_label']); ?></span>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-sm ext-btn-outline public-event-trigger"
                                    data-event="<?php echo $evJson; ?>"
                                    aria-label="<?php echo htmlspecialchars('View details for ' . $ev['display_name'], ENT_QUOTES); ?>">
                                    Details
                                </button>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php elseif ($view === 'week'): ?>
            <div class="public-week-wrap">
                <div class="week-grid public-week-grid">
                    <?php foreach ($periodMeta['week_dates'] as $dateStr):
                        $dayDt = new DateTimeImmutable($dateStr . ' 00:00:00', new DateTimeZone(PublicScheduleHelper::LOCAL_TIMEZONE));
                        $isToday = ($dateStr === $todayDate);
                        $dayLinkUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
                            'view' => 'day',
                            'date' => $dateStr,
                            'tag_id' => $filterTag,
                        ]);
                        $dayEvents = $groupedEvents[$dateStr] ?? [];
                        ?>
                        <div class="week-col<?php echo $isToday ? ' current-day-col' : ''; ?>">
                            <div class="public-week-col-header">
                                <a href="<?php echo htmlspecialchars($dayLinkUrl); ?>" class="public-week-day-link">
                                    <?php echo htmlspecialchars($dayDt->format('D M j')); ?>
                                </a>
                            </div>
                            <?php if (empty($dayEvents)): ?>
                                <p class="public-week-empty">No scheduled shows</p>
                            <?php else: ?>
                                <?php foreach ($dayEvents as $ev):
                                    $evJson = htmlspecialchars((string) json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                                    $statusClass = 'status-' . $ev['status'];
                                    $titleAttr = $ev['title_tooltip'] !== '' ? ' title="' . htmlspecialchars($ev['title_tooltip'], ENT_QUOTES) . '"' : '';
                                    ?>
                                    <button type="button"
                                        class="cal-event public-cal-event public-week-event priority-<?php echo (int) $ev['priority']; ?> <?php echo htmlspecialchars($statusClass); ?> public-event-trigger"
                                        data-event="<?php echo $evJson; ?>"<?php echo $titleAttr; ?>>
                                        <span class="public-week-event-time">
                                            <?php echo htmlspecialchars($ev['start_compact'] . '–' . $ev['end_compact']); ?>
                                        </span>
                                        <span class="public-week-event-name">
                                            <?php echo htmlspecialchars($ev['event_name']); ?>
                                            <?php if ($ev['show_carryover_suffix']): ?>
                                                <span class="carryover-suffix">(cont'd.)</span>
                                            <?php endif; ?>
                                        </span>
                                        <?php if ($ev['description'] !== ''): ?>
                                            <span class="public-week-event-desc"><?php echo htmlspecialchars($ev['description'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php endif; ?>
                                        <?php if ($filterTag === null && !empty($ev['tag_names'])): ?>
                                            <span class="public-cal-tags">
                                                <?php echo htmlspecialchars(implode(', ', $ev['tag_names'])); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($ev['preemption_label'] !== ''): ?>
                                            <span class="preempted-label week-preempted-label"><?php echo htmlspecialchars($ev['preemption_label']); ?></span>
                                        <?php endif; ?>
                                    </button>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        <?php elseif ($view === 'month'): ?>
            <div class="public-month-scroll">
                <div class="calendar-grid public-calendar-grid">
                    <div class="cal-header">Sun</div>
                    <div class="cal-header">Mon</div>
                    <div class="cal-header">Tue</div>
                    <div class="cal-header">Wed</div>
                    <div class="cal-header">Thu</div>
                    <div class="cal-header">Fri</div>
                    <div class="cal-header">Sat</div>
                    <?php
                    $firstWeekday = (int) $periodMeta['first_weekday'];
                    $daysInMonth = (int) $periodMeta['days_in_month'];
                    $yearNum = (int) $periodMeta['year'];
                    $monthNum = (int) $periodMeta['month'];

                    for ($i = 0; $i < $firstWeekday; $i++) {
                        echo '<div class="cal-day public-cal-empty"></div>';
                    }

                    for ($d = 1; $d <= $daysInMonth; $d++):
                        $dayDateStr = sprintf('%04d-%02d-%02d', $yearNum, $monthNum, $d);
                        $isToday = ($dayDateStr === $todayDate);
                        $dayLinkUrl = PublicScheduleHelper::buildQueryUrl('schedule.php', [
                            'view' => 'day',
                            'date' => $dayDateStr,
                            'tag_id' => $filterTag,
                        ]);
                        $dayEvents = $groupedEvents[$d] ?? [];
                        ?>
                        <div class="cal-day<?php echo $isToday ? ' current-day' : ''; ?>">
                            <div class="cal-date">
                                <a href="<?php echo htmlspecialchars($dayLinkUrl); ?>" class="public-cal-date-link"
                                    aria-label="<?php echo htmlspecialchars('View schedule for ' . $dayDateStr, ENT_QUOTES); ?>">
                                    <?php echo $d; ?>
                                </a>
                            </div>
                            <?php foreach ($dayEvents as $ev):
                                $evJson = htmlspecialchars((string) json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                                $statusClass = 'status-' . $ev['status'];
                                $titleAttr = $ev['title_tooltip'] !== '' ? ' title="' . htmlspecialchars($ev['title_tooltip'], ENT_QUOTES) . '"' : '';
                                ?>
                                <button type="button"
                                    class="cal-event public-cal-event priority-<?php echo (int) $ev['priority']; ?> <?php echo htmlspecialchars($statusClass); ?> public-event-trigger"
                                    data-event="<?php echo $evJson; ?>"<?php echo $titleAttr; ?>>
                                    <?php if ($ev['show_carryover_suffix']): ?>
                                        <span class="month-event-title is-carryover">
                                            <span class="month-event-name"><?php echo htmlspecialchars($ev['start_compact'] . ' ' . $ev['event_name']); ?></span>
                                            <span class="carryover-suffix">(cont'd.)</span>
                                        </span>
                                    <?php else: ?>
                                        <span class="month-event-title"><?php echo htmlspecialchars($ev['start_compact'] . ' ' . $ev['event_name']); ?></span>
                                    <?php endif; ?>
                                    <?php if ($ev['preemption_label'] !== ''): ?>
                                        <span class="preempted-label month-preempted-label"><?php echo htmlspecialchars($ev['preemption_label']); ?></span>
                                    <?php endif; ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>
        <?php endif; ?>
    </main>

    <footer>
        &copy;<?php echo date("Y") > 2025 ? "2025-" . date("Y") : "2025"; ?> WRHU Radio Hofstra University.
    </footer>

    <dialog id="publicEventDialog" class="ext-dialog public-event-dialog" closedby="any" aria-labelledby="publicEventDialogTitle">
        <div class="ext-dialog-header">
            <h2 id="publicEventDialogTitle" class="public-dialog-title">Show Details</h2>
            <button type="button" id="publicEventDialogCloseX" class="ext-dialog-close" aria-label="Close details">&times;</button>
        </div>
        <div class="ext-dialog-body">
            <div id="publicDialogBadges" class="public-dialog-badges"></div>
            <section id="publicDialogDescriptionSection" class="public-dialog-description-section" aria-label="Show description" hidden>
                <p id="publicDialogDescription" class="public-dialog-description"></p>
            </section>
            <dl class="public-detail-grid">
                <dt>Air Time</dt>
                <dd id="publicDialogTime"></dd>

                <dt>Duration</dt>
                <dd id="publicDialogDuration"></dd>

                <dt>Channels</dt>
                <dd id="publicDialogChannels"></dd>

                <dt>Priority</dt>
                <dd id="publicDialogPriority"></dd>

                <dt>Schedule Type</dt>
                <dd id="publicDialogType"></dd>

                <dt id="publicDialogPreemptLabel" hidden>Preemption</dt>
                <dd id="publicDialogPreemptValue" class="preempted-label" hidden></dd>
            </dl>
            <div class="public-dialog-footer">
                <?php if ($view !== 'day'): ?>
                    <a id="publicDialogDayLink" href="schedule.php" class="btn btn-sm btn-secondary">View Day Schedule</a>
                <?php endif; ?>
                <button type="button" id="publicEventDialogCloseBtn" class="btn btn-sm ext-btn-outline">Close</button>
            </div>
        </div>
    </dialog>

    <script>
        (function () {
            const currentView = <?php echo json_encode($view); ?>;
            const currentTagId = <?php echo json_encode($filterTag !== null ? (string) $filterTag : ''); ?>;

            // Restore scroll position across filter reloads
            const savedScroll = sessionStorage.getItem('publicScheduleScrollPos');
            if (savedScroll !== null) {
                const scrollY = parseInt(savedScroll, 10);
                if (!Number.isNaN(scrollY)) {
                    window.scrollTo(0, scrollY);
                }
                sessionStorage.removeItem('publicScheduleScrollPos');
            }

            const filterForm = document.getElementById('public-filter-form');
            if (filterForm) {
                filterForm.addEventListener('submit', function () {
                    sessionStorage.setItem('publicScheduleScrollPos', String(window.scrollY));
                });

                ['public-filter-tag', 'public-filter-date'].forEach(function (id) {
                    const el = document.getElementById(id);
                    if (el) {
                        el.addEventListener('change', function () {
                            sessionStorage.setItem('publicScheduleScrollPos', String(window.scrollY));
                            filterForm.submit();
                        });
                    }
                });
            }

            const dialog = document.getElementById('publicEventDialog');
            const titleEl = document.getElementById('publicEventDialogTitle');
            const badgesEl = document.getElementById('publicDialogBadges');
            const descSectionEl = document.getElementById('publicDialogDescriptionSection');
            const descEl = document.getElementById('publicDialogDescription');
            const timeEl = document.getElementById('publicDialogTime');
            const durationEl = document.getElementById('publicDialogDuration');
            const channelsEl = document.getElementById('publicDialogChannels');
            const priorityEl = document.getElementById('publicDialogPriority');
            const typeEl = document.getElementById('publicDialogType');
            const preemptLabelEl = document.getElementById('publicDialogPreemptLabel');
            const preemptValEl = document.getElementById('publicDialogPreemptValue');
            const dayLinkEl = document.getElementById('publicDialogDayLink');
            const closeXBtn = document.getElementById('publicEventDialogCloseX');
            const closeBtn = document.getElementById('publicEventDialogCloseBtn');

            function closeDialog() {
                if (dialog && dialog.open) {
                    dialog.close();
                }
            }

            if (closeXBtn) closeXBtn.addEventListener('click', closeDialog);
            if (closeBtn) closeBtn.addEventListener('click', closeDialog);

            // Fallback light-dismiss for browsers without closedby="any" support (e.g. Safari)
            if (dialog && !('closedBy' in HTMLDialogElement.prototype)) {
                dialog.addEventListener('click', function (event) {
                    if (event.target !== dialog) return;
                    const rect = dialog.getBoundingClientRect();
                    const isDialogContent = (
                        rect.top <= event.clientY &&
                        event.clientY <= rect.top + rect.height &&
                        rect.left <= event.clientX &&
                        event.clientX <= rect.left + rect.width
                    );
                    if (!isDialogContent) {
                        dialog.close();
                    }
                });
            }

            function openPublicEventDialog(ev) {
                if (!dialog || !ev) return;

                titleEl.textContent = ev.display_name || ev.event_name || 'Show Details';

                badgesEl.replaceChildren();
                if (ev.status === 'live') {
                    const liveBadge = document.createElement('span');
                    liveBadge.className = 'badge badge-live';
                    liveBadge.textContent = 'LIVE NOW';
                    badgesEl.appendChild(liveBadge);
                } else if (ev.status === 'past') {
                    const pastBadge = document.createElement('span');
                    pastBadge.className = 'badge public-badge-past';
                    pastBadge.textContent = 'PAST';
                    badgesEl.appendChild(pastBadge);
                } else {
                    const upBadge = document.createElement('span');
                    upBadge.className = 'badge badge-default';
                    upBadge.textContent = 'SCHEDULED';
                    badgesEl.appendChild(upBadge);
                }

                if (descSectionEl && descEl) {
                    const descText = typeof ev.description === 'string' ? ev.description.trim() : '';
                    if (descText !== '') {
                        descEl.textContent = descText;
                        descSectionEl.hidden = false;
                    } else {
                        descEl.textContent = '';
                        descSectionEl.hidden = true;
                    }
                }

                timeEl.textContent = ev.full_time_range || '';
                durationEl.textContent = ev.duration_label || '';

                channelsEl.replaceChildren();
                const tagList = Array.isArray(ev.tag_names) ? ev.tag_names : [];
                if (tagList.length > 0) {
                    tagList.forEach(function (tagName) {
                        const badge = document.createElement('span');
                        badge.className = 'tag-badge';
                        badge.textContent = tagName;
                        channelsEl.appendChild(badge);
                    });
                } else {
                    channelsEl.textContent = 'Unassigned';
                }

                priorityEl.replaceChildren();
                const prioBadge = document.createElement('span');
                prioBadge.className = 'priority-badge ' + (ev.priority_class || 'p-0');
                prioBadge.textContent = ev.priority_label || 'Normal';
                priorityEl.appendChild(prioBadge);

                typeEl.textContent = ev.is_recurring ? 'Recurring Show' : 'One-off Event';

                if (ev.preemption_label) {
                    preemptLabelEl.hidden = false;
                    preemptValEl.hidden = false;
                    preemptValEl.textContent = ev.preemption_label;
                } else {
                    preemptLabelEl.hidden = true;
                    preemptValEl.hidden = true;
                    preemptValEl.textContent = '';
                }

                if (dayLinkEl && currentView !== 'day' && ev.date_str) {
                    const params = new URLSearchParams({ view: 'day', date: ev.date_str });
                    if (currentTagId !== '') {
                        params.set('tag_id', currentTagId);
                    }
                    dayLinkEl.href = 'schedule.php?' + params.toString();
                }

                dialog.showModal();
            }

            document.addEventListener('click', function (event) {
                const trigger = event.target.closest('.public-event-trigger');
                if (!trigger || !trigger.dataset.event) return;
                try {
                    const parsed = JSON.parse(trigger.dataset.event);
                    openPublicEventDialog(parsed);
                } catch (err) {
                    console.error('Unable to parse event payload:', err);
                }
            });

            // Auto-refresh every 60 seconds unless inspecting details or editing filters
            setTimeout(function autoReload() {
                const activeEl = document.activeElement;
                const isEditingFilter = filterForm && activeEl && filterForm.contains(activeEl) && /^(INPUT|SELECT|TEXTAREA)$/.test(activeEl.tagName);
                if ((dialog && dialog.open) || isEditingFilter) {
                    setTimeout(autoReload, 30000);
                    return;
                }
                window.location.reload();
            }, 60000);
        })();
    </script>
</body>

</html>
