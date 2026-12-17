<?php
require_once 'auth.php';
// require_role(['admin', 'user']); // Allow all authenticated users
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stream Command Center</title>
    <?php include 'includes/favicon.php'; ?>
    <link rel="stylesheet" href="style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        /* --- GLOBAL STYLES --- */
        body {
            font-family: 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #121212;
            color: #e0e0e0;
            margin: 0;
            padding: 20px;
        }

        h2 {
            font-weight: 300;
            margin-bottom: 20px;
            letter-spacing: 1px;
            color: #fff;
        }

        /* --- LAYOUT GRID --- */
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(450px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }

        /* --- CARD COMPONENT --- */
        .card {
            background: #1e1e1e;
            border: 1px solid #333;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.3);
            transition: transform 0.2s ease;
        }

        /* Special Border for Network Total */
        .card.grand-total {
            border: 1px solid #4db8ff;
        }

        /* Card Header */
        .card-header {
            background: #252525;
            padding: 15px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #333;
        }

        .stream-title {
            font-size: 1.3rem;
            font-weight: 700;
            color: #4db8ff;
            text-transform: uppercase;
        }

        /* Stats Display */
        .stat-group {
            text-align: right;
        }

        .live-stat {
            font-size: 2rem;
            font-weight: 700;
            line-height: 1;
            color: #fff;
        }

        .peak-stat {
            font-size: 0.85rem;
            color: #ff5555;
            margin-top: 2px;
        }

        /* Sub-metrics Bar */
        .metrics-row {
            display: flex;
            background: #2a2a2a;
            padding: 10px 20px;
            justify-content: space-between;
            font-size: 0.9rem;
            color: #bbb;
            border-bottom: 1px solid #333;
        }

        .metrics-row b {
            color: #fff;
            margin-left: 5px;
        }

        /* Graph Container */
        .graph-container {
            padding: 10px;
            background: #1e1e1e;
            position: relative;
            height: 250px;
            width: 100%;
        }

        /* --- SERVER BREAKDOWN (Accordion) --- */
        .server-toggle {
            width: 100%;
            background: #222;
            border: none;
            color: #888;
            padding: 8px;
            font-size: 0.8rem;
            cursor: pointer;
            border-top: 1px solid #333;
            transition: background 0.2s;
        }

        .server-toggle:hover {
            background: #333;
            color: #fff;
        }

        .server-list {
            display: none;
            padding: 0;
            background: #151515;
        }

        .server-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 20px;
            border-bottom: 1px solid #222;
            font-size: 0.85rem;
        }

        .server-row:last-child {
            border-bottom: none;
        }

        .server-name {
            color: #aaa;
        }

        .server-val {
            color: #fff;
            font-weight: bold;
        }

        /* --- TIME CONTROLS --- */
        .controls-container {
            text-align: center;
            margin-bottom: 25px;
            background: #1e1e1e;
            display: inline-block;
            padding: 10px 20px;
            border-radius: 50px;
            border: 1px solid #333;
        }

        .time-btn {
            background: none;
            border: none;
            color: #666;
            cursor: pointer;
            font-size: 0.9rem;
            margin: 0 10px;
            font-weight: 600;
            transition: color 0.2s;
        }

        .time-btn:hover {
            color: #aaa;
        }

        .time-btn.active {
            color: #4db8ff;
            text-decoration: underline;
            text-underline-offset: 5px;
        }

        /* Helper for centering */
        .center-wrap {
            text-align: center;
        }

        /* --- STATUS & EMPTY STATES --- */
        .stats-status-banner {
            max-width: 800px;
            margin: 0 auto 20px auto;
            padding: 12px 16px;
            border-radius: 6px;
            font-size: 0.9rem;
            border: 1px solid #444;
            background: #252525;
            color: #ddd;
            text-align: center;
        }

        .stats-status-banner.warning {
            border-color: #ff9800;
            background: rgba(255, 152, 0, 0.12);
            color: #ffcc80;
        }

        .stats-status-banner.error {
            border-color: #ff5555;
            background: rgba(255, 85, 85, 0.12);
            color: #ff9999;
        }

        .chart-empty-msg {
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 16px;
            color: #777;
            font-size: 0.9rem;
            pointer-events: none;
        }

        .empty-grid-state {
            grid-column: 1 / -1;
            background: #1e1e1e;
            border: 1px dashed #333;
            border-radius: 8px;
            padding: 32px 20px;
            text-align: center;
            color: #888;
            font-size: 0.95rem;
        }
    </style>
</head>

<body>
    <?php include 'navbar.php'; ?>
    <div class="container">

        <div class="center-wrap">
            <h2>LIVE STREAM METRICS</h2>

            <!-- Time Selection Controls -->
            <div class="controls-container">
                <button class="time-btn" onclick="setPeriod('-1h', this)">1 Hour</button>
                <button class="time-btn" onclick="setPeriod('-3h', this)">3 Hours</button>
                <button class="time-btn active" onclick="setPeriod('-24h', this)">24 Hours</button>
                <button class="time-btn" onclick="setPeriod('-1week', this)">1 Week</button>
                <button class="time-btn" onclick="setPeriod('-30d', this)">30 Days</button>
                <button class="time-btn" onclick="setPeriod('-3month', this)">3 Months</button>
                <button class="time-btn" onclick="setPeriod('-1year', this)">1 Year</button>
                <button class="time-btn" onclick="setPeriod('-3year', this)">3 Years</button>
                <button class="time-btn" onclick="setPeriod('-10year', this)">10 Years</button>
            </div>
        </div>

        <div id="stats-status-banner" class="stats-status-banner" style="display:none;"></div>

        <!-- NETWORK TOTAL CARD (Fixed at Top) -->
        <div class="card grand-total" style="max-width: 800px; margin: 0 auto;">
            <div class="card-header">
                <span class="stream-title">Network Total Demand</span>
                <div class="stat-group">
                    <div class="live-stat" id="stat-Network_Total">--</div>
                    <div class="peak-stat">Period Peak: <span id="peak-Network_Total">0</span></div>
                </div>
            </div>
            <div class="graph-container">
                <canvas id="chart-Network_Total"></canvas>
                <div class="chart-empty-msg" id="chart-msg-Network_Total" style="display:none;"></div>
            </div>
        </div>

        <!-- STREAM CARDS GRID -->
        <div class="grid" id="grid-container">
            <!-- JavaScript will inject cards here -->
        </div>

        <!-- JAVASCRIPT LOGIC -->
        <script>
            // Configuration
            let currentPeriod = '-24h';
            const sessionPeaks = {}; // Tracks local session max values
            const charts = {}; // Store Chart instances

            // 1. Handle Time Period Switching
            function setPeriod(period, btn) {
                currentPeriod = period;

                // Update UI buttons
                document.querySelectorAll('.time-btn').forEach(b => b.classList.remove('active'));
                if (btn) {
                    btn.classList.add('active');
                }

                // Force refresh of graphs immediately
                updateDashboard(true);
            }

            // 2. Toggle Server Breakdown Accordion
            function toggleDetails(id) {
                const el = document.getElementById(id);
                if (!el) return;
                if (el.style.display === 'block') {
                    el.style.display = 'none';
                } else {
                    el.style.display = 'block';
                }
            }

            function escapeHtml(str) {
                if (str === null || str === undefined) return '';
                return String(str).replace(/[&<>"']/g, function (m) {
                    return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
                });
            }

            function toDomId(key) {
                return String(key).replace(/[^a-zA-Z0-9_-]/g, '_');
            }

            function setStatusBanner(message, level = 'warning') {
                const banner = document.getElementById('stats-status-banner');
                if (!banner) return;
                if (!message) {
                    banner.style.display = 'none';
                    banner.className = 'stats-status-banner';
                    banner.textContent = '';
                    return;
                }
                banner.className = 'stats-status-banner ' + level;
                banner.textContent = message;
                banner.style.display = 'block';
            }

            function setChartMessage(key, message) {
                const msgEl = document.getElementById(`chart-msg-${toDomId(key)}`);
                if (!msgEl) return;
                if (!message) {
                    msgEl.style.display = 'none';
                    msgEl.textContent = '';
                } else {
                    msgEl.textContent = message;
                    msgEl.style.display = 'flex';
                }
            }

            // 3. Main Update Function
            async function updateDashboard(forceGraphRefresh = false) {
                try {
                    if (typeof Chart === 'undefined') {
                        setStatusBanner('Chart.js library failed to load. Graphs cannot be rendered.', 'error');
                    }

                    // Fetch JSON with cache busting
                    const response = await fetch('api_stats.php?nocache=' + Date.now());
                    if (!response.ok) throw new Error('Network response was not ok (' + response.status + ')');

                    const contentType = response.headers.get('content-type') || '';
                    if (!contentType.includes('application/json')) {
                        setStatusBanner('Session expired or unexpected response from server. Please reload and log in.', 'error');
                        return;
                    }

                    const data = await response.json();
                    const grid = document.getElementById('grid-container');

                    // Update status banner based on poller / RRD state
                    if (typeof Chart !== 'undefined') {
                        if (data.error) {
                            const suffix = data.has_rrd_data ? ' Showing historical graphs where available.' : '';
                            setStatusBanner(data.error + '.' + suffix, 'warning');
                        } else if (data.stale) {
                            const ageText = (data.age_seconds !== null && data.age_seconds !== undefined)
                                ? ` (last updated ${data.age_seconds}s ago)`
                                : '';
                            setStatusBanner(`Live statistics are stale${ageText}. Check that the stats poller service is running.`, 'warning');
                        } else if (data.nodes_configured > 0 && data.nodes_responding === 0) {
                            setStatusBanner(`Stats poller is running, but 0 of ${data.nodes_configured} streaming nodes responded. Check Tailscale/SSH connectivity.`, 'warning');
                        } else {
                            setStatusBanner(null);
                        }
                    }

                    // --- A. UPDATE NETWORK TOTAL (Top Card) ---
                    if (data.grand_total !== undefined && data.grand_total !== null) {
                        document.getElementById('stat-Network_Total').innerText = Number(data.grand_total).toLocaleString();
                    } else {
                        document.getElementById('stat-Network_Total').innerText = '--';
                    }
                    // Always attempt to load Network_Total historical graph even if live_stats.json is missing
                    updateGraph('Network_Total', currentPeriod, forceGraphRefresh);

                    // --- B. UPDATE STREAM CARDS ---
                    const totalsObj = (data.totals && !Array.isArray(data.totals) && typeof data.totals === 'object')
                        ? data.totals
                        : {};

                    const streamKeys = new Set(Object.keys(totalsObj));
                    if (Array.isArray(data.available_streams)) {
                        for (const s of data.available_streams) {
                            if (s && s !== 'Network_Total') {
                                streamKeys.add(s);
                            }
                        }
                    }

                    if (streamKeys.size === 0) {
                        if (!grid.querySelector('.empty-grid-state')) {
                            grid.innerHTML = '<div class="empty-grid-state">No live or historical stream statistics are available yet. Ensure the stats poller service is running and nodes are reachable.</div>';
                        }
                        return;
                    }

                    const emptyStateEl = grid.querySelector('.empty-grid-state');
                    if (emptyStateEl) {
                        emptyStateEl.remove();
                    }

                    for (const key of streamKeys) {
                        const stats = totalsObj[key] || null;
                        const safeKey = escapeHtml(key);
                        const domKey = toDomId(key);

                        let card = document.getElementById(`card-${domKey}`);

                        // 1. Create Card if it doesn't exist
                        if (!card) {
                            card = document.createElement('div');
                            card.className = 'card';
                            card.id = `card-${domKey}`;
                            card.innerHTML = `
                            <div class="card-header">
                                <span class="stream-title">${safeKey}</span>
                                <div class="stat-group">
                                    <div class="live-stat" id="stat-${domKey}">--</div>
                                    <div class="peak-stat">Period Peak: <span id="peak-${domKey}">0</span></div>
                                </div>
                            </div>
                            <div class="metrics-row">
                                <span>High: <b id="h-${domKey}">0</b></span>
                                <span>Med: <b id="m-${domKey}">0</b></span>
                                <span>Low: <b id="l-${domKey}">0</b></span>
                            </div>
                            <div class="graph-container">
                                <canvas id="chart-${domKey}"></canvas>
                                <div class="chart-empty-msg" id="chart-msg-${domKey}" style="display:none;"></div>
                            </div>
                            <button class="server-toggle" onclick="toggleDetails('details-${domKey}')">Show Node Breakdown ▼</button>
                            <div class="server-list" id="details-${domKey}">
                                <!-- Node rows go here -->
                            </div>
                        `;
                            grid.appendChild(card);
                        }

                        // 2. Update Live Stats Text
                        if (stats) {
                            const total = stats.total || 0;
                            document.getElementById(`stat-${domKey}`).innerText = Number(total).toLocaleString();
                            document.getElementById(`h-${domKey}`).innerText = stats.high || 0;
                            document.getElementById(`m-${domKey}`).innerText = stats.med || 0;
                            document.getElementById(`l-${domKey}`).innerText = stats.low || 0;
                        } else {
                            document.getElementById(`stat-${domKey}`).innerText = '--';
                            document.getElementById(`h-${domKey}`).innerText = '0';
                            document.getElementById(`m-${domKey}`).innerText = '0';
                            document.getElementById(`l-${domKey}`).innerText = '0';
                        }

                        // 3. Update Graph
                        updateGraph(key, currentPeriod, forceGraphRefresh);

                        // 4. Update Server Breakdown List
                        const listContainer = document.getElementById(`details-${domKey}`);
                        let listHtml = '';

                        if (data.nodes && !Array.isArray(data.nodes) && typeof data.nodes === 'object') {
                            for (const [nodeName, nodeStreams] of Object.entries(data.nodes)) {
                                if (nodeStreams && nodeStreams[key]) {
                                    const nodeStats = nodeStreams[key];
                                    listHtml += `
                                    <div class="server-row">
                                        <span class="server-name">${escapeHtml(nodeName)}</span>
                                        <span class="server-val">${escapeHtml(nodeStats.total)}</span>
                                    </div>
                                `;
                                }
                            }
                        }

                        if (listHtml === '') listHtml = '<div class="server-row"><span class="server-name">No active nodes</span></div>';
                        listContainer.innerHTML = listHtml;
                    }

                } catch (error) {
                    console.error("Polling Error:", error);
                    setStatusBanner('Unable to load statistics: ' + error.message, 'error');
                }
            }

            // 4. Chart.js Update Function
            async function updateGraph(key, period, force) {
                // Throttle updates: only update if force is true or last update was > 60s ago
                if (!force && charts[key] && (Date.now() - charts[key]._lastUpdated < 60000)) {
                    return;
                }

                try {
                    const response = await fetch(`api_graph_data.php?s=${encodeURIComponent(key)}&n=Global&p=${encodeURIComponent(period)}`);
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }

                    const data = await response.json();

                    const domKey = toDomId(key);
                    const ctx = document.getElementById(`chart-${domKey}`);
                    if (!ctx) return;

                    const peakEl = document.getElementById(`peak-${domKey}`);

                    if (data.error || !Array.isArray(data.datasets) || !Array.isArray(data.labels)) {
                        if (charts[key]) {
                            charts[key].destroy();
                            delete charts[key];
                        }
                        if (peakEl) peakEl.innerText = '0';
                        const errMsg = data.error
                            ? (data.error + (data.details ? ' (' + data.details + ')' : ''))
                            : 'Graph data unavailable';
                        setChartMessage(key, errMsg);
                        return;
                    }

                    const hasNumericData = data.labels.length > 0 && data.datasets.some(ds =>
                        Array.isArray(ds.data) && ds.data.some(v => typeof v === 'number' && !isNaN(v))
                    );

                    if (!hasNumericData) {
                        if (charts[key]) {
                            charts[key].destroy();
                            delete charts[key];
                        }
                        if (peakEl) peakEl.innerText = '0';
                        setChartMessage(key, 'No data recorded for this time range');
                        return;
                    }

                    setChartMessage(key, null);

                    // Calculate Peak from Graph Data
                    let graphPeak = 0;
                    const isStacked = (key === 'Network_Total');

                    if (data.datasets.length > 0) {
                        // Check for "Total Peak" dataset first
                        const totalPeakIndex = data.datasets.findIndex(ds => ds.label === 'Total Peak');

                        if (totalPeakIndex !== -1) {
                            // Use Total Peak for the number
                            const totalPeakData = data.datasets[totalPeakIndex].data;
                            for (const val of totalPeakData) {
                                if (typeof val === 'number' && !isNaN(val) && val > graphPeak) graphPeak = val;
                            }
                            // Remove it from datasets so it doesn't show on graph
                            data.datasets.splice(totalPeakIndex, 1);
                        } else {
                            // Fallback logic
                            if (isStacked) {
                                // For stacked, we need to sum up all datasets at each point
                                const length = data.datasets[0].data.length;
                                for (let i = 0; i < length; i++) {
                                    let sum = 0;
                                    for (const ds of data.datasets) {
                                        const v = ds.data[i];
                                        if (typeof v === 'number' && !isNaN(v)) {
                                            sum += v;
                                        }
                                    }
                                    if (sum > graphPeak) graphPeak = sum;
                                }
                            } else {
                                // For individual streams
                                for (const ds of data.datasets) {
                                    for (const val of ds.data) {
                                        if (typeof val === 'number' && !isNaN(val) && val > graphPeak) graphPeak = val;
                                    }
                                }
                            }
                        }
                    }

                    // Update Peak UI (prefer un-averaged VDEF MAXIMUM from backend when present)
                    if (data.max_listeners !== null && data.max_listeners !== undefined && !isNaN(data.max_listeners)) {
                        graphPeak = Number(data.max_listeners);
                    }
                    if (peakEl) {
                        peakEl.innerText = Math.ceil(graphPeak).toLocaleString();
                    }

                    if (typeof Chart === 'undefined') {
                        setChartMessage(key, 'Chart.js failed to load');
                        return;
                    }

                    if (charts[key]) {
                        charts[key].destroy();
                    }

                    const datasets = data.datasets.map((ds, index) => {
                        const colors = ['#4db8ff', '#ff5555', '#4caf50', '#ffeb3b', '#9c27b0'];
                        const color = colors[index % colors.length];

                        return {
                            label: ds.label,
                            data: ds.data,
                            borderColor: color,
                            backgroundColor: color + '44', // Transparent
                            fill: isStacked || ds.label === 'Peak' || ds.label === 'Average',
                            borderWidth: 1,
                            pointRadius: 0,
                            pointHitRadius: 10
                        };
                    });

                    charts[key] = new Chart(ctx, {
                        type: 'line',
                        data: {
                            labels: data.labels.map(t => {
                                const d = new Date(t);
                                if (period === '-1h' || period === '-3h') {
                                    return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                                } else if (period === '-1year' || period === '-3year' || period === '-10year') {
                                    return d.toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                                } else {
                                    return d.toLocaleDateString([], { month: 'short', day: 'numeric' }) + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                                }
                            }),
                            datasets: datasets
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: false,
                            scales: {
                                x: {
                                    display: true,
                                    ticks: { maxTicksLimit: 8, color: '#888' },
                                    grid: { display: false }
                                },
                                y: {
                                    beginAtZero: true,
                                    grid: { color: '#333' },
                                    ticks: { color: '#888' },
                                    stacked: isStacked
                                }
                            },
                            plugins: {
                                legend: {
                                    display: true,
                                    labels: { color: '#ccc', boxWidth: 10 }
                                },
                                tooltip: {
                                    mode: 'index',
                                    intersect: false
                                }
                            },
                            interaction: {
                                mode: 'nearest',
                                axis: 'x',
                                intersect: false
                            },
                            elements: {
                                line: { tension: 0.2 }
                            }
                        }
                    });
                    charts[key]._lastUpdated = Date.now();

                } catch (e) {
                    console.error("Graph Error:", e);
                }
            }

            // Start the Loop
            // Poll every 2 seconds for live numbers
            setInterval(() => updateDashboard(false), 2000);

            // Initial Run
            updateDashboard(true);

        </script>
    </div>
</body>

</html>