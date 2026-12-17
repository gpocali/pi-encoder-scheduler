<?php
// poller.php
// Run in background: php poller.php &

// 1. CONFIGURATION
$storage_dir = '/etc/scheduler/data';
$json_file = $storage_dir . '/live_stats.json';
$ssh_user = 'root'; // The user allowed via Tailscale ACLs

// DEFINE NODES
// Use Tailscale IPs or MagicDNS names
$nodes = [
    'WRHU-Icecast01' => [
        'host' => '100.109.186.28',
        'map' => ['stream1' => 'WRHU', 'stream2' => 'HAWC', 'stream3' => 'SPEV']
    ],
    'WRHU-Server01' => [
        'host' => '100.100.63.43',
        'map' => ['stream1' => 'WRHU', 'stream2' => 'HAWC', 'stream3' => 'SPEV']
    ],
    'WRHU-Server02' => [
        'host' => '100.99.102.119',
        'map' => ['stream1' => 'WRHU', 'stream2' => 'HAWC', 'stream3' => 'SPEV']
    ],
    'WRHU-Server03' => [
        'host' => '100.76.127.104',
        'map' => ['stream1' => 'WRHU', 'stream2' => 'HAWC', 'stream3' => 'SPEV']
    ],
    'WRHU-Server04' => [
        'host' => '100.97.65.29',
        'map' => ['stream1' => 'WRHU', 'stream2' => 'HAWC', 'stream3' => 'SPEV']
    ]
];

// 2. SETUP STORAGE
if (!is_dir($storage_dir))
    mkdir($storage_dir, 0775, true);

// 3. RRD DEFINITIONS

// Unified Peak-Only Capacity Planning RRD:
// - 1m peak resolution for 30 days (43,200 rows)
// - 1h peak resolution for 10 years (87,660 rows)
// Coarsest condensation is 1 hour, peak-only (no averaging).
function create_peak_rrd($filename)
{
    $cmd = "rrdtool create " . escapeshellarg($filename) . " --step 60 " .
        "DS:listeners:GAUGE:120:0:U " .
        "RRA:MAX:0.5:1:43200 " .
        "RRA:MAX:0.5:60:87660";
    shell_exec($cmd);
}

function create_node_rrd($filename)
{
    create_peak_rrd($filename);
}

function create_aggregate_rrd($filename)
{
    create_peak_rrd($filename);
}

// Collect configured stream names so totals are consistently initialized
$configured_streams = [];
foreach ($nodes as $config) {
    foreach ($config['map'] as $stream_name) {
        $configured_streams[$stream_name] = true;
    }
}
$configured_streams = array_keys($configured_streams);

// 4. MAIN POLLER LOOP
echo "Starting Poller...\n";
$current_bucket = intdiv(time(), 60);
$bucket_peaks = [
    'nodes' => [],
    'streams' => [],
    'grand_total' => null
];

while (true) {
    $start_time = time();

    // Structure for JSON output
    $live_data = [
        'updated_at' => time(),
        'nodes_configured' => count($nodes),
        'nodes_responding' => 0,
        'grand_total' => 0,
        'totals' => [],
        'nodes' => []
    ];
    foreach ($configured_streams as $stream_name) {
        $live_data['totals'][$stream_name] = ['total' => 0, 'high' => 0, 'med' => 0, 'low' => 0];
    }

    // Per-cycle node metrics for 60s peak tracking
    $cycle_nodes = [];
    $polled_streams = [];

    // --- A. FETCH DATA ---
    foreach ($nodes as $node_name => $config) {

        // SSH Command (Tailscale optimized)
        // grep -r . outputs: filename:value
        $cmd = sprintf(
            "ssh -o BatchMode=yes -o StrictHostKeyChecking=no -o ConnectTimeout=2 %s@%s 'grep -r . /tmp/hls_stats' 2>/dev/null",
            $ssh_user,
            $config['host']
        );
        $output = shell_exec($cmd);

        if ($output) {
            $live_data['nodes_responding']++;
            $lines = explode("\n", trim($output));

            // Prepare node array in JSON
            $live_data['nodes'][$node_name] = [];
            $nodeTotal = 0;

            foreach ($lines as $line) {
                $line = trim($line);
                // Parse: /path/stream1_total:50
                if (preg_match('/\/([^\/]+)_(total|high|medium|low|max):(\d+)$/', $line, $matches)) {
                    $raw_stream = $matches[1];
                    $metric = $matches[2];
                    $val = intval($matches[3]);

                    // Only process if mapped in config
                    if (isset($config['map'][$raw_stream])) {
                        $k = $config['map'][$raw_stream]; // e.g., WRHU
                        $polled_streams[$k] = true;

                        // 1. Initialize Objects if needed
                        if (!isset($live_data['totals'][$k])) {
                            $live_data['totals'][$k] = ['total' => 0, 'high' => 0, 'med' => 0, 'low' => 0];
                        }
                        if (!isset($live_data['nodes'][$node_name][$k])) {
                            $live_data['nodes'][$node_name][$k] = ['total' => 0, 'high' => 0, 'med' => 0, 'low' => 0];
                        }

                        // 2. Populate JSON Data
                        if ($metric == 'total') {
                            $live_data['totals'][$k]['total'] += $val;
                            $live_data['nodes'][$node_name][$k]['total'] += $val;
                            $live_data['grand_total'] += $val;
                            $nodeTotal += $val;
                            echo $val . "\n";

                            $cycle_nodes["{$k}_{$node_name}"] = $val;
                        } elseif ($metric == 'high') {
                            $live_data['totals'][$k]['high'] += $val;
                            $live_data['nodes'][$node_name][$k]['high'] += $val;
                        } elseif ($metric == 'medium') {
                            $live_data['totals'][$k]['med'] += $val;
                            $live_data['nodes'][$node_name][$k]['med'] += $val;
                        } elseif ($metric == 'low') {
                            $live_data['totals'][$k]['low'] += $val;
                            $live_data['nodes'][$node_name][$k]['low'] += $val;
                        }
                    }
                }
            }
            echo $node_name . ": " . $nodeTotal . "\n";
        } else {
            echo "No output from " . $node_name . ".\n";
        }
    }

    // --- B. SAVE JSON (Instant Live View, atomic write) ---
    $tmp_file = $json_file . '.tmp';
    if (file_put_contents($tmp_file, json_encode($live_data), LOCK_EX) !== false) {
        @chmod($tmp_file, 0644);
        rename($tmp_file, $json_file);
    }

    // --- C. FLUSH COMPLETED 60s PEAK BUCKET ON MINUTE BOUNDARY ---
    $now_bucket = intdiv(time(), 60);
    if ($now_bucket > $current_bucket) {
        $flush_ts = ($current_bucket + 1) * 60;
        if (!empty($bucket_peaks['nodes']) || !empty($bucket_peaks['streams']) || $bucket_peaks['grand_total'] !== null) {
            echo "Updating RRDs at step {$flush_ts}... ";

            // 1. Node Specific RRDs
            foreach ($bucket_peaks['nodes'] as $key => $val) {
                $f = "$storage_dir/{$key}.rrd";
                if (!file_exists($f))
                    create_node_rrd($f);
                shell_exec("rrdtool update " . escapeshellarg($f) . " {$flush_ts}:{$val}");
            }

            // 2. Stream Aggregate RRDs (simultaneous sum peak within the 60s window)
            foreach ($bucket_peaks['streams'] as $key => $val) {
                $f = "$storage_dir/{$key}_Global.rrd";
                if (!file_exists($f))
                    create_aggregate_rrd($f);
                shell_exec("rrdtool update " . escapeshellarg($f) . " {$flush_ts}:{$val}");
            }

            // 3. Network Total RRD (simultaneous grand total peak within the 60s window)
            if ($bucket_peaks['grand_total'] !== null) {
                $f = "$storage_dir/Network_Total_Global.rrd";
                if (!file_exists($f))
                    create_aggregate_rrd($f);
                shell_exec("rrdtool update " . escapeshellarg($f) . " {$flush_ts}:{$bucket_peaks['grand_total']}");
            }

            echo "Done.\n";
        }

        $bucket_peaks = [
            'nodes' => [],
            'streams' => [],
            'grand_total' => null
        ];
        $current_bucket = $now_bucket;
    }

    // --- D. ACCUMULATE CURRENT CYCLE INTO 60s WORST-CASE PEAK BUCKET ---
    foreach ($cycle_nodes as $key => $val) {
        $bucket_peaks['nodes'][$key] = isset($bucket_peaks['nodes'][$key])
            ? max($bucket_peaks['nodes'][$key], $val)
            : $val;
    }
    foreach ($polled_streams as $key => $_) {
        $stream_total = $live_data['totals'][$key]['total'];
        $bucket_peaks['streams'][$key] = isset($bucket_peaks['streams'][$key])
            ? max($bucket_peaks['streams'][$key], $stream_total)
            : $stream_total;
    }
    if ($live_data['nodes_responding'] > 0) {
        $gt = $live_data['grand_total'];
        $bucket_peaks['grand_total'] = ($bucket_peaks['grand_total'] !== null)
            ? max($bucket_peaks['grand_total'], $gt)
            : $gt;
    }

    // Smart Sleep (aim for ~3s cycle)
    $elapsed = time() - $start_time;
    $sleep = max(1, 3 - $elapsed);
    sleep($sleep);
}
?>