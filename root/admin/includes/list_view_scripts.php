<script>
(function () {
    'use strict';

    function damerauDistance(a, b) {
        if (a.length > 64) a = a.slice(0, 64);
        if (b.length > 64) b = b.slice(0, 64);
        var lenA = a.length;
        var lenB = b.length;
        if (lenA === 0) return lenB;
        if (lenB === 0) return lenA;

        var d = new Array(lenA + 1);
        for (var i = 0; i <= lenA; i++) {
            d[i] = new Array(lenB + 1);
            d[i][0] = i;
        }
        for (var j = 0; j <= lenB; j++) {
            d[0][j] = j;
        }

        for (var i2 = 1; i2 <= lenA; i2++) {
            for (var j2 = 1; j2 <= lenB; j2++) {
                var cost = a.charCodeAt(i2 - 1) === b.charCodeAt(j2 - 1) ? 0 : 1;
                var val = Math.min(
                    d[i2 - 1][j2] + 1,
                    d[i2][j2 - 1] + 1,
                    d[i2 - 1][j2 - 1] + cost
                );
                if (
                    i2 > 1 &&
                    j2 > 1 &&
                    a.charCodeAt(i2 - 1) === b.charCodeAt(j2 - 2) &&
                    a.charCodeAt(i2 - 2) === b.charCodeAt(j2 - 1)
                ) {
                    val = Math.min(val, d[i2 - 2][j2 - 2] + cost);
                }
                d[i2][j2] = val;
            }
        }
        return d[lenA][lenB];
    }

    function isSubsequence(needle, haystack) {
        var nLen = needle.length;
        var hLen = haystack.length;
        var j = 0;
        for (var i = 0; i < hLen && j < nLen; i++) {
            if (haystack.charCodeAt(i) === needle.charCodeAt(j)) {
                j++;
            }
        }
        return j === nLen;
    }

    function isAlnumChar(ch) {
        var code = ch.charCodeAt(0);
        return (code >= 48 && code <= 57) || (code >= 65 && code <= 90) || (code >= 97 && code <= 122);
    }

    function scoreTextSubsequence(tok, text) {
        var tLen = tok.length;
        var xLen = text.length;
        if (xLen < tLen) return 0.0;

        var ti = 0;
        var firstIdx = -1;
        var lastIdx = -1;
        var prevMatchIdx = -2;
        var consecutive = 0;
        var boundaryHits = 0;

        for (var xi = 0; xi < xLen && ti < tLen; xi++) {
            if (text.charCodeAt(xi) === tok.charCodeAt(ti)) {
                if (firstIdx === -1) firstIdx = xi;
                if (prevMatchIdx === xi - 1) consecutive++;
                if (xi === 0 || !isAlnumChar(text[xi - 1])) boundaryHits++;
                prevMatchIdx = xi;
                lastIdx = xi;
                ti++;
            }
        }

        if (ti !== tLen) return 0.0;

        var span = lastIdx - firstIdx + 1;
        if (span <= tLen * 2.5 || boundaryHits >= 2) {
            return Math.min(62.0, 35.0 + boundaryHits * 6.0 + consecutive * 2.5);
        }
        return 0.0;
    }

    function scoreToken(tok, text, words, acronym) {
        var best = 0.0;
        for (var i = 0; i < words.length; i++) {
            var w = words[i];
            if (w === tok) return 95.0;
            if (w.indexOf(tok) === 0 && 90.0 > best) {
                best = 90.0;
            }
        }
        if (best >= 90.0) return best;

        if (text.indexOf(tok) !== -1) return 82.0;

        var len = tok.length;
        if (len >= 2 && acronym !== '') {
            if (acronym === tok) return 80.0;
            if (acronym.indexOf(tok) !== -1) {
                best = Math.max(best, 76.0);
            }
        }

        var maxDist = 0;
        if (len <= 2) {
            maxDist = 0;
        } else if (len <= 4) {
            maxDist = 1;
        } else if (len <= 7) {
            maxDist = 2;
        } else {
            maxDist = Math.min(3, Math.floor(len / 3));
        }

        if (maxDist > 0) {
            for (var wi = 0; wi < words.length; wi++) {
                var word = words[wi];
                var wLen = word.length;
                if (Math.abs(wLen - len) <= maxDist) {
                    var dist = damerauDistance(tok, word);
                    if (dist <= maxDist) {
                        var s = Math.max(50.0, 78.0 - dist * 12.0);
                        if (s > best) best = s;
                    }
                }
                if (len >= 4 && wLen > len) {
                    var prefixes = [word.slice(0, len)];
                    if (wLen >= len + 1) {
                        prefixes.push(word.slice(0, len + 1));
                    }
                    for (var pi = 0; pi < prefixes.length; pi++) {
                        var pDist = damerauDistance(tok, prefixes[pi]);
                        if (pDist <= maxDist) {
                            var ps = Math.max(50.0, 78.0 - pDist * 12.0) - 3.0;
                            if (ps > best) best = ps;
                        }
                    }
                }
            }
        }

        if (len >= 2) {
            for (var si = 0; si < words.length; si++) {
                var sw = words[si];
                var swLen = sw.length;
                if (swLen < len) continue;
                if (isSubsequence(tok, sw)) {
                    var ratio = len / swLen;
                    var sameFirst = tok[0] === sw[0];
                    if (ratio >= 0.4 || (sameFirst && ratio >= 0.35)) {
                        var subScore = Math.min(72.0, 45.0 + 25.0 * ratio + (sameFirst ? 5.0 : 0.0));
                        if (subScore > best) best = subScore;
                    }
                }
            }
        }

        if (len >= 3) {
            var textSubScore = scoreTextSubsequence(tok, text);
            if (textSubScore > best) best = textSubScore;
        }

        return best;
    }

    function fuzzyScore(query, text) {
        var q = String(query || '').toLowerCase().trim();
        if (q === '') return 100.0;
        var t = String(text || '').toLowerCase().trim();
        if (t === '') return 0.0;
        if (t === q) return 100.0;
        if (t.indexOf(q) === 0) return 96.0;
        if (t.indexOf(q) !== -1) return 92.0;

        var tokens = q.split(/\s+/).filter(Boolean);
        if (tokens.length === 0) return 100.0;

        var words = t.split(/[^a-z0-9]+/).filter(Boolean);
        var acronym = '';
        for (var i = 0; i < words.length; i++) {
            acronym += words[i][0];
        }

        var totalScore = 0.0;
        var positions = [];
        for (var ti = 0; ti < tokens.length; ti++) {
            var tok = tokens[ti];
            var tokScore = scoreToken(tok, t, words, acronym);
            if (tokScore <= 0.0) return 0.0;
            totalScore += tokScore;
            var pos = t.indexOf(tok);
            if (pos !== -1) positions.push(pos);
        }

        var avgScore = totalScore / tokens.length;
        if (tokens.length > 1 && positions.length === tokens.length) {
            var ordered = true;
            for (var pi = 1; pi < positions.length; pi++) {
                if (positions[pi] < positions[pi - 1]) {
                    ordered = false;
                    break;
                }
            }
            if (ordered) avgScore += 3.0;
        }

        return Math.min(100.0, avgScore);
    }

    function scoreEvent(query, ev) {
        var name = String(ev.event_name || '');
        var tags = String(ev.tag_names || '');
        var asset = String(ev.filename_original || '');
        var combined = (name + ' ' + tags + ' ' + asset).trim();

        var candidates = [
            [name, 1.0],
            [tags, 0.75],
            [asset, 0.70],
            [combined, 0.85]
        ];

        var best = 0.0;
        for (var i = 0; i < candidates.length; i++) {
            var field = candidates[i][0];
            var weight = candidates[i][1];
            if (!field) continue;
            var s = fuzzyScore(query, field) * weight;
            if (s > best) best = s;
        }
        return best;
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str).replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var dataEl = document.getElementById('list-events-data');
        var tableBody = document.getElementById('list-table-body');
        var tableEl = document.getElementById('list-view-table');
        var filterForm = document.getElementById('list-filter-form');
        if (!dataEl || !tableBody || !tableEl || !filterForm) {
            return;
        }

        var initialItems = [];
        try {
            initialItems = JSON.parse(dataEl.textContent || '[]');
        } catch (err) {
            initialItems = [];
        }

        var tagSelect = document.getElementById('filter-tag');
        var typeSelect = document.getElementById('filter-type');
        var perPageSelect = document.getElementById('filter-per-page');
        var hidePastCheckbox = document.getElementById('filter-hide-past');
        var hidePastHidden = document.getElementById('filter-hide-past-hidden');
        var searchInput = document.getElementById('filter-search');
        var clearBtn = document.getElementById('filter-search-clear');
        var metaTextEl = document.getElementById('list-meta-text');
        var metaRelevanceEl = document.getElementById('list-meta-relevance');
        var paginationEl = document.getElementById('list-pagination');
        var newEventBtn = document.getElementById('new-event-btn');
        var sortLinks = Array.prototype.slice.call(tableEl.querySelectorAll('thead a[data-sort-col]'));
        var viewTabs = Array.prototype.slice.call(document.querySelectorAll('.view-tabs .view-tab'));

        var state = {
            items: initialItems,
            tagId: tagSelect ? tagSelect.value : '',
            type: typeSelect ? typeSelect.value : 'all',
            perPage: perPageSelect ? (parseInt(perPageSelect.value, 10) || 20) : 20,
            hidePast: hidePastCheckbox ? hidePastCheckbox.checked : true,
            q: searchInput ? searchInput.value.trim() : '',
            sortCol: tableEl.dataset.sortCol || 'start_time',
            sortOrder: tableEl.dataset.sortOrder === 'desc' ? 'desc' : 'asc',
            hasExplicitSort: tableEl.dataset.hasExplicitSort === '1',
            page: parseInt(tableEl.dataset.page || '1', 10) || 1
        };

        var activeFetchController = null;
        var debounceTimer = null;

        function syncClearBtn() {
            if (clearBtn && searchInput) {
                clearBtn.hidden = searchInput.value.length === 0;
            }
        }

        function syncHidePastHidden() {
            if (hidePastCheckbox && hidePastHidden) {
                hidePastHidden.disabled = hidePastCheckbox.checked;
            }
        }

        function buildQueryParams(overrides, removeKeys) {
            var params = new URLSearchParams();
            params.set('view', 'list');
            if (state.tagId !== '') params.set('tag_id', state.tagId);
            if (state.type !== 'all') params.set('type', state.type);
            if (state.perPage !== 20) params.set('per_page', String(state.perPage));
            params.set('hide_past', state.hidePast ? '1' : '0');
            if (state.q !== '') params.set('q', state.q);
            if (state.hasExplicitSort) {
                params.set('sort', state.sortCol);
                params.set('order', state.sortOrder);
            }
            if (state.page > 1) params.set('page', String(state.page));

            if (Array.isArray(removeKeys)) {
                removeKeys.forEach(function (k) {
                    params.delete(k);
                });
            }
            if (overrides) {
                Object.keys(overrides).forEach(function (k) {
                    if (overrides[k] === null || overrides[k] === undefined) {
                        params.delete(k);
                    } else {
                        params.set(k, String(overrides[k]));
                    }
                });
            }
            return params;
        }

        function syncUrls() {
            var currentParams = buildQueryParams();
            var queryStr = currentParams.toString();
            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState(null, '', '?' + queryStr);
            }
            if (newEventBtn) {
                newEventBtn.setAttribute('href', 'create_event.php?' + queryStr);
            }
            viewTabs.forEach(function (tab) {
                var href = tab.getAttribute('href') || '';
                var tabViewMatch = href.match(/[?&]view=([^&]+)/);
                var tabView = tabViewMatch ? decodeURIComponent(tabViewMatch[1]) : 'list';
                var tabParams = buildQueryParams({ view: tabView }, tabView === 'list' ? [] : ['page']);
                tab.setAttribute('href', '?' + tabParams.toString());
            });
            return queryStr;
        }

        function updateSortHeaders() {
            var labels = {
                status: 'Status',
                priority: 'Priority',
                name: 'Event Name',
                start_time: 'Start Time'
            };
            sortLinks.forEach(function (link) {
                var col = link.dataset.sortCol;
                var nextOrder = (state.sortCol === col && state.sortOrder === 'asc') ? 'desc' : 'asc';
                var params = buildQueryParams({ sort: col, order: nextOrder }, ['page']);
                link.setAttribute('href', '?' + params.toString());
                var arrow = '';
                if (state.sortCol === col) {
                    arrow = state.sortOrder === 'asc' ? ' ▲' : ' ▼';
                }
                link.textContent = (labels[col] || col) + arrow;
            });
        }

        function getStatusColor(status) {
            switch (status) {
                case 'Recurring':
                    return 'var(--accent-color)';
                case 'Live':
                    return 'var(--error-color)';
                case 'Exception':
                    return 'orange';
                case 'Past':
                case 'Ended':
                    return '#555';
                case 'Future':
                default:
                    return '#aaa';
            }
        }

        function getPrioClass(prioClass) {
            if (prioClass === 'p-3' || prioClass === 'p-2' || prioClass === 'p-1' || prioClass === 'p-0') {
                return prioClass;
            }
            return 'p-0';
        }

        function renderRows(pageItems, currentQueryStr) {
            if (pageItems.length === 0) {
                var activeText = state.hidePast ? 'active ' : '';
                var matchText = state.q !== '' ? ' matching &ldquo;' + escapeHtml(state.q) + '&rdquo;' : '';
                var showPastHtml = state.hidePast
                    ? ' <a href="?' + escapeHtml(buildQueryParams({ hide_past: '0' }, ['page']).toString()) + '" data-action="show-past" style="color:var(--accent-color); margin-left:6px;">Show past events</a>'
                    : '';
                tableBody.innerHTML = '<tr class="empty-state-row"><td colspan="8">No ' + activeText + 'events found' + matchText + '.' + showPastHtml + '</td></tr>';
                return;
            }

            var html = '';
            for (var i = 0; i < pageItems.length; i++) {
                var ev = pageItems[i];

                // Status cell
                var liveHtml = '';
                if (Array.isArray(ev.live_tags)) {
                    for (var li = 0; li < ev.live_tags.length; li++) {
                        liveHtml += '<div class="badge badge-live" style="margin-bottom:2px;">Live: ' + escapeHtml(ev.live_tags[li]) + '</div>';
                    }
                }
                var statusColor = getStatusColor(ev.status);
                var excSuffix = (!ev.is_series && ev.is_exception && ev.is_past)
                    ? '<br><small style="color:orange;">(Exception)</small>'
                    : '';
                var statusCell = liveHtml +
                    '<span style="color:' + statusColor + '; font-weight:bold;">' + escapeHtml(ev.status) + '</span>' +
                    excSuffix;

                // Priority cell
                var prioCell = '<span class="priority-badge ' + getPrioClass(ev.prio_class) + '">' + escapeHtml(ev.prio_label) + '</span>';

                // Event name cell
                var nameCell = '';
                if (ev.status === 'Past' && ev.start_ts !== null && ev.end_ts !== null) {
                    nameCell = '<span class="event-name-stats-clickable" title="Click to view listener statistics"' +
                        ' style="cursor:pointer; text-decoration:underline; font-weight:600; color:var(--accent-color);"' +
                        ' data-event-id="' + escapeHtml(ev.id) + '"' +
                        ' data-event-name="' + escapeHtml(ev.event_name) + '"' +
                        ' data-start-ts="' + escapeHtml(ev.start_ts) + '"' +
                        ' data-end-ts="' + escapeHtml(ev.end_ts) + '"' +
                        ' data-start-display="' + escapeHtml(ev.start_display_plain) + '"' +
                        ' data-end-display="' + escapeHtml(ev.end_display_plain) + '"' +
                        ' data-tags="' + escapeHtml(ev.tags_csv) + '"' +
                        ' data-tag-names="' + escapeHtml(ev.tag_names) + '">' +
                        escapeHtml(ev.event_name) + ' <i class="bi bi-graph-up" style="font-size:0.8em;"></i>' +
                        '</span>';
                } else {
                    nameCell = escapeHtml(ev.event_name);
                }
                if (ev.preemption_label) {
                    nameCell += '<br><small class="preempted-label">' + escapeHtml(ev.preemption_label) + '</small>';
                } else if (ev.is_modified) {
                    nameCell += '<br><small class="preempted-label">Preempted</small>';
                }

                // Times
                var startHtml = escapeHtml(ev.start_main);
                if (Array.isArray(ev.start_sub_lines)) {
                    for (var sl = 0; sl < ev.start_sub_lines.length; sl++) {
                        startHtml += '<br><small>' + escapeHtml(ev.start_sub_lines[sl]) + '</small>';
                    }
                }
                var endHtml = escapeHtml(ev.end_main);
                if (Array.isArray(ev.end_sub_lines)) {
                    for (var el = 0; el < ev.end_sub_lines.length; el++) {
                        endHtml += '<br><small>' + escapeHtml(ev.end_sub_lines[el]) + '</small>';
                    }
                }

                // Actions
                var isReadOnlyView = (ev.status === 'Past' || ev.status === 'Ended');
                var btnText = isReadOnlyView ? 'View' : 'Edit';
                var btnClass = isReadOnlyView ? '' : 'btn-secondary';
                var btnStyle = isReadOnlyView ? ' style="background:#555; color:#aaa;"' : '';
                var editHref = 'edit_event.php?id=' + encodeURIComponent(ev.edit_id) + '&' + currentQueryStr;
                var actionCell = '<a href="' + escapeHtml(editHref) + '" class="btn btn-sm ' + btnClass + '"' +
                    ' aria-label="' + escapeHtml(btnText + ' ' + ev.event_name) + '"' +
                    btnStyle + '>' + btnText + '</a>';

                html += '<tr>' +
                    '<td>' + statusCell + '</td>' +
                    '<td>' + prioCell + '</td>' +
                    '<td>' + nameCell + '</td>' +
                    '<td>' + escapeHtml(ev.tag_names) + '</td>' +
                    '<td>' + startHtml + '</td>' +
                    '<td>' + endHtml + '</td>' +
                    '<td>' + escapeHtml(ev.filename_original || 'N/A') + '</td>' +
                    '<td>' + actionCell + '</td>' +
                    '</tr>';
            }
            tableBody.innerHTML = html;
        }

        function renderPagination(totalPages) {
            if (!paginationEl) return;
            if (totalPages <= 1) {
                paginationEl.hidden = true;
                paginationEl.innerHTML = '';
                return;
            }
            paginationEl.hidden = false;

            var parts = [];
            if (state.page > 1) {
                var prevHref = '?' + buildQueryParams({ page: state.page - 1 }).toString();
                parts.push('<a href="' + escapeHtml(prevHref) + '" data-page="' + (state.page - 1) + '" class="page-link">&laquo; Prev</a>');
            } else {
                parts.push('<span class="page-link disabled" aria-disabled="true">&laquo; Prev</span>');
            }

            var range = 5;
            var showFirst = state.page > range + 1;
            var showLast = state.page < totalPages - range;

            if (showFirst) {
                var firstHref = '?' + buildQueryParams({ page: 1 }).toString();
                parts.push('<a href="' + escapeHtml(firstHref) + '" data-page="1" class="page-link">1</a>');
                parts.push('<span class="page-link" style="border:none; background:none;">...</span>');
            }

            var startPage = Math.max(1, state.page - range);
            var endPage = Math.min(totalPages, state.page + range);
            for (var i = startPage; i <= endPage; i++) {
                var active = state.page === i ? ' active' : '';
                var ariaCurrent = state.page === i ? ' aria-current="page"' : '';
                var pageHref = '?' + buildQueryParams({ page: i }).toString();
                parts.push('<a href="' + escapeHtml(pageHref) + '" data-page="' + i + '" class="page-link' + active + '"' + ariaCurrent + '>' + i + '</a>');
            }

            if (showLast) {
                parts.push('<span class="page-link" style="border:none; background:none;">...</span>');
                var lastHref = '?' + buildQueryParams({ page: totalPages }).toString();
                parts.push('<a href="' + escapeHtml(lastHref) + '" data-page="' + totalPages + '" class="page-link">' + totalPages + '</a>');
            }

            if (state.page < totalPages) {
                var nextHref = '?' + buildQueryParams({ page: state.page + 1 }).toString();
                parts.push('<a href="' + escapeHtml(nextHref) + '" data-page="' + (state.page + 1) + '" class="page-link">Next &raquo;</a>');
            } else {
                parts.push('<span class="page-link disabled" aria-disabled="true">Next &raquo;</span>');
            }

            paginationEl.innerHTML = parts.join('');
        }

        function renderList() {
            syncClearBtn();

            var filtered = [];
            for (var i = 0; i < state.items.length; i++) {
                var item = state.items[i];
                if (state.type === 'recurring' && !item.is_series) continue;
                if (state.type === 'one_off' && item.is_series) continue;

                var score = 100.0;
                if (state.q !== '') {
                    score = scoreEvent(state.q, item);
                    if (score <= 0.0) continue;
                }
                filtered.push({ item: item, score: score });
            }

            var useRelevanceSort = (state.q !== '' && !state.hasExplicitSort);
            filtered.sort(function (entryA, entryB) {
                var a = entryA.item;
                var b = entryB.item;
                if (useRelevanceSort) {
                    if (entryB.score !== entryA.score) {
                        return entryB.score - entryA.score;
                    }
                    return a.sort_time < b.sort_time ? -1 : (a.sort_time > b.sort_time ? 1 : 0);
                }

                var valA = '';
                var valB = '';
                switch (state.sortCol) {
                    case 'status':
                        valA = a.status || 'Future';
                        valB = b.status || 'Future';
                        break;
                    case 'priority':
                        valA = Number(a.priority || 0);
                        valB = Number(b.priority || 0);
                        break;
                    case 'name':
                        valA = String(a.event_name || '').toLowerCase();
                        valB = String(b.event_name || '').toLowerCase();
                        break;
                    case 'start_time':
                    default:
                        valA = a.sort_time || '';
                        valB = b.sort_time || '';
                        break;
                }

                if (valA === valB) {
                    if (state.q !== '' && entryB.score !== entryA.score) {
                        return entryB.score - entryA.score;
                    }
                    return 0;
                }

                if (state.sortCol === 'priority') {
                    return state.sortOrder === 'asc' ? (valA - valB) : (valB - valA);
                }
                var cmp = valA < valB ? -1 : 1;
                return state.sortOrder === 'asc' ? cmp : -cmp;
            });

            var totalItems = filtered.length;
            var totalPages = Math.max(1, Math.ceil(totalItems / state.perPage));
            state.page = Math.max(1, Math.min(state.page, totalPages));
            var offset = (state.page - 1) * state.perPage;
            var pageSlice = filtered.slice(offset, offset + state.perPage).map(function (entry) {
                return entry.item;
            });

            var showingStart = totalItems > 0 ? offset + 1 : 0;
            var showingEnd = Math.min(offset + state.perPage, totalItems);

            if (metaTextEl) {
                var activeLabel = state.hidePast ? 'active ' : '';
                var plural = totalItems === 1 ? 'event' : 'events';
                var summary = totalItems > 0
                    ? ('Showing ' + showingStart + '–' + showingEnd + ' of ' + totalItems + ' ' + activeLabel + plural)
                    : ('0 ' + activeLabel + 'events');
                if (state.q !== '') {
                    summary += ' matching \u201c' + state.q + '\u201d';
                }
                metaTextEl.textContent = summary;
            }
            if (metaRelevanceEl) {
                metaRelevanceEl.hidden = !useRelevanceSort;
            }

            var currentQueryStr = syncUrls();
            updateSortHeaders();
            renderRows(pageSlice, currentQueryStr);
            renderPagination(totalPages);
        }

        function fetchListData() {
            if (activeFetchController) {
                activeFetchController.abort();
            }
            activeFetchController = typeof AbortController === 'function' ? new AbortController() : null;

            if (metaTextEl) {
                metaTextEl.textContent = 'Updating...';
            }

            var fetchParams = new URLSearchParams();
            fetchParams.set('view', 'list');
            fetchParams.set('ajax', '1');
            if (state.tagId !== '') fetchParams.set('tag_id', state.tagId);
            fetchParams.set('hide_past', state.hidePast ? '1' : '0');

            var options = { credentials: 'same-origin' };
            if (activeFetchController) {
                options.signal = activeFetchController.signal;
            }

            fetch('index.php?' + fetchParams.toString(), options)
                .then(function (resp) {
                    if (!resp.ok) throw new Error('HTTP ' + resp.status);
                    return resp.json();
                })
                .then(function (data) {
                    if (!data || !Array.isArray(data.items)) {
                        throw new Error('Invalid JSON response');
                    }
                    state.items = data.items;
                    renderList();
                })
                .catch(function (err) {
                    if (err && err.name === 'AbortError') return;
                    syncHidePastHidden();
                    filterForm.submit();
                });
        }

        syncClearBtn();

        filterForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (searchInput) {
                state.q = searchInput.value.trim();
            }
            state.page = 1;
            renderList();
        });

        if (searchInput) {
            searchInput.addEventListener('keydown', function (e) {
                if (e.isComposing && e.key === 'Enter') {
                    e.preventDefault();
                }
            });
            searchInput.addEventListener('input', function () {
                syncClearBtn();
                state.q = searchInput.value.trim();
                state.page = 1;
                if (debounceTimer) {
                    clearTimeout(debounceTimer);
                    debounceTimer = null;
                }
                if (state.items.length > 500) {
                    debounceTimer = setTimeout(renderList, 40);
                } else {
                    renderList();
                }
            });
        }

        if (clearBtn && searchInput) {
            clearBtn.addEventListener('click', function () {
                if (debounceTimer) {
                    clearTimeout(debounceTimer);
                    debounceTimer = null;
                }
                searchInput.value = '';
                state.q = '';
                state.page = 1;
                syncClearBtn();
                renderList();
                searchInput.focus();
            });
        }

        if (typeSelect) {
            typeSelect.addEventListener('change', function () {
                state.type = typeSelect.value;
                state.page = 1;
                renderList();
            });
        }

        if (perPageSelect) {
            perPageSelect.addEventListener('change', function () {
                state.perPage = parseInt(perPageSelect.value, 10) || 20;
                state.page = 1;
                renderList();
            });
        }

        if (tagSelect) {
            tagSelect.addEventListener('change', function () {
                state.tagId = tagSelect.value;
                state.page = 1;
                fetchListData();
            });
        }

        if (hidePastCheckbox) {
            hidePastCheckbox.addEventListener('change', function () {
                state.hidePast = hidePastCheckbox.checked;
                state.page = 1;
                fetchListData();
            });
        }

        sortLinks.forEach(function (link) {
            link.addEventListener('click', function (e) {
                e.preventDefault();
                var col = link.dataset.sortCol;
                if (!col) return;
                if (state.sortCol === col) {
                    state.sortOrder = state.sortOrder === 'asc' ? 'desc' : 'asc';
                } else {
                    state.sortCol = col;
                    state.sortOrder = 'asc';
                }
                state.hasExplicitSort = true;
                state.page = 1;
                renderList();
            });
        });

        if (paginationEl) {
            paginationEl.addEventListener('click', function (e) {
                var link = e.target.closest('a[data-page]');
                if (!link) return;
                e.preventDefault();
                var targetPage = parseInt(link.dataset.page || '1', 10);
                if (!isNaN(targetPage) && targetPage >= 1) {
                    state.page = targetPage;
                    renderList();
                }
            });
        }

        tableBody.addEventListener('click', function (e) {
            var showPastLink = e.target.closest('a[data-action="show-past"]');
            if (!showPastLink) return;
            e.preventDefault();
            if (hidePastCheckbox) {
                hidePastCheckbox.checked = false;
            }
            state.hidePast = false;
            state.page = 1;
            fetchListData();
        });
    });
})();
</script>
