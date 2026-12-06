<?php
require_once 'auth.php';
// require_role(['admin', 'user']); // Allow all authenticated users

header('Content-Type: application/json');

$storage_dir = '/etc/scheduler/data';
$file = $storage_dir . '/live_stats.json';

// Discover available streams from historical RRD files
$available_streams = [];
$rrd_files = glob("$storage_dir/*_Global.rrd") ?: [];
foreach ($rrd_files as $rrd_file) {
    $stream_name = basename($rrd_file, '_Global.rrd');
    if ($stream_name !== '' && $stream_name !== 'Network_Total') {
        $available_streams[] = $stream_name;
    }
}
$has_rrd_data = !empty($rrd_files);

if (file_exists($file)) {
    $raw = @file_get_contents($file);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;

    if (is_array($decoded)) {
        $decoded['grand_total'] = $decoded['grand_total'] ?? 0;

        $totals = $decoded['totals'] ?? [];
        if (is_array($totals) && !empty($totals)) {
            foreach (array_keys($totals) as $stream_key) {
                if ($stream_key !== '' && $stream_key !== 'Network_Total' && !in_array($stream_key, $available_streams, true)) {
                    $available_streams[] = $stream_key;
                }
            }
            $decoded['totals'] = $totals;
        } else {
            $decoded['totals'] = new stdClass();
        }

        $nodes = $decoded['nodes'] ?? [];
        $decoded['nodes'] = (is_array($nodes) && !empty($nodes)) ? $nodes : new stdClass();

        $mtime = @filemtime($file) ?: null;
        $updated_at = isset($decoded['updated_at']) ? (int) $decoded['updated_at'] : $mtime;
        $age_seconds = $updated_at ? max(0, time() - $updated_at) : null;
        $stale = ($age_seconds !== null && $age_seconds > 30);

        $decoded['available_streams'] = $available_streams;
        $decoded['has_rrd_data'] = $has_rrd_data;
        $decoded['file_mtime'] = $mtime;
        $decoded['updated_at'] = $updated_at;
        $decoded['age_seconds'] = $age_seconds;
        $decoded['stale'] = $stale;

        echo json_encode($decoded);
    } else {
        echo json_encode([
            'error' => 'Live stats file is empty or unreadable',
            'grand_total' => null,
            'totals' => new stdClass(),
            'nodes' => new stdClass(),
            'available_streams' => $available_streams,
            'has_rrd_data' => $has_rrd_data,
            'stale' => true
        ]);
    }
} else {
    echo json_encode([
        'error' => 'Live stats file not found (stats poller service may not be running)',
        'grand_total' => null,
        'totals' => new stdClass(),
        'nodes' => new stdClass(),
        'available_streams' => $available_streams,
        'has_rrd_data' => $has_rrd_data,
        'stale' => true
    ]);
}
?>
