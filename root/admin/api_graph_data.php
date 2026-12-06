<?php
require_once 'auth.php';
// require_role(['admin', 'user']); // Allow all authenticated users

header('Content-Type: application/json');

$storage_dir = '/etc/scheduler/data';
$stream = $_GET['s'] ?? 'WRHU';
$node = $_GET['n'] ?? 'Global';
$period = $_GET['p'] ?? '-24h';

$is_custom_range = false;
$start_ts = null;
$end_ts = null;

if (!empty($_GET['start']) && !empty($_GET['end'])) {
    $start_ts = is_numeric($_GET['start']) ? (int) $_GET['start'] : strtotime($_GET['start']);
    $end_ts = is_numeric($_GET['end']) ? (int) $_GET['end'] : strtotime($_GET['end']);
    if ($start_ts && $end_ts && $end_ts > $start_ts) {
        $is_custom_range = true;
    }
}

// Discover available streams from RRD files
$available_streams = [];
$stream_files = glob("$storage_dir/*_Global.rrd");
if ($stream_files) {
    foreach ($stream_files as $file) {
        $b = basename($file, '_Global.rrd');
        if ($b !== 'Network_Total') {
            $available_streams[] = $b;
        }
    }
}
if (empty($available_streams)) {
    // Fallback: check database tags
    try {
        require_once '../db_connect.php';
        if (isset($pdo)) {
            $stmt = $pdo->query("SELECT tag_name FROM tags ORDER BY tag_name");
            $db_tags = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($db_tags)) {
                $available_streams = $db_tags;
            }
        }
    } catch (\Throwable $t) {
        // Ignore fallback error
    }
    if (empty($available_streams)) {
        $available_streams = ['WRHU', 'HAWC', 'SPEV'];
    }
}

// Sanitize
$stream = preg_replace('/[^a-zA-Z0-9_-]/', '', $stream);
$node = preg_replace('/[^a-zA-Z0-9_-]/', '', $node);
if (!preg_match('/^-[0-9]+(s|m|h|d|w|week|weeks|month|months|y|year|years)$/i', $period)) {
    $period = '-24h';
}

$cmd_parts = [];
$xport_parts = [];
$legends = [];

$tags_param = $_GET['tags'] ?? $_GET['streams'] ?? '';
$is_total_aggregate = ($stream === 'Total' || $stream === 'Event_Total');

$max_listeners = null;

if ($stream === 'Network_Total') {
    $files = glob("$storage_dir/*_Global.rrd");
    $i = 0;
    $sum_parts = [];
    if ($files) {
        foreach ($files as $file) {
            $basename = basename($file, '_Global.rrd');
            if ($basename === 'Network_Total')
                continue;

            $cmd_parts[] = "DEF:val$i=$file:listeners:AVERAGE";
            $cmd_parts[] = "DEF:max$i=$file:listeners:MAX";
            $xport_parts[] = "XPORT:val$i:\"$basename\"";
            $legends[] = $basename;

            $sum_parts[] = "max$i";
            $i++;
        }

        if (!empty($sum_parts)) {
            // RPN: val1,val2,ADDNAN,val3,ADDNAN...
            $cdef_expr = $sum_parts[0];
            for ($k = 1; $k < count($sum_parts); $k++) {
                $cdef_expr .= "," . $sum_parts[$k] . ",ADDNAN";
            }
            $cmd_parts[] = "CDEF:totalMax=$cdef_expr";
            $cmd_parts[] = "CDEF:totalMaxCeil=totalMax,CEIL";
            $xport_parts[] = "XPORT:totalMaxCeil:\"Total Peak\"";
            $legends[] = "Total Peak";
        }
    }
} elseif ($is_total_aggregate) {
    // Total aggregate for specific requested tags (for multi-tag events)
    $requested_tags = array_filter(array_map('trim', explode(',', $tags_param)));
    if (empty($requested_tags)) {
        $requested_tags = $available_streams;
    }

    $all_rrds = glob("$storage_dir/*_{$node}.rrd") ?: [];
    $matched_files = [];

    foreach ($requested_tags as $req_tag) {
        $req_clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $req_tag);
        if (!$req_clean) continue;

        $target_file = "$storage_dir/{$req_clean}_{$node}.rrd";
        if (file_exists($target_file)) {
            $matched_files[$req_clean] = $target_file;
        } else {
            foreach ($all_rrds as $candidate) {
                $base = basename($candidate, "_{$node}.rrd");
                if (strcasecmp($base, $req_clean) === 0 || stripos($req_clean, $base) !== false || stripos($base, $req_clean) !== false) {
                    $matched_files[$base] = $candidate;
                    break;
                }
            }
        }
    }

    $i = 0;
    $avg_parts = [];
    $max_parts = [];

    foreach ($matched_files as $tag_label => $file) {
        $cmd_parts[] = "DEF:val$i=$file:listeners:AVERAGE";
        $cmd_parts[] = "DEF:max$i=$file:listeners:MAX";
        $xport_parts[] = "XPORT:val$i:\"$tag_label\"";
        $legends[] = $tag_label;

        $avg_parts[] = "val$i";
        $max_parts[] = "max$i";
        $i++;
    }

    if (!empty($avg_parts)) {
        $avg_expr = $avg_parts[0];
        for ($k = 1; $k < count($avg_parts); $k++) {
            $avg_expr .= "," . $avg_parts[$k] . ",ADDNAN";
        }
        $cmd_parts[] = "CDEF:totalAvg=$avg_expr";
        $xport_parts[] = "XPORT:totalAvg:\"Total Average\"";
        $legends[] = "Total Average";
    }

    if (!empty($max_parts)) {
        $max_expr = $max_parts[0];
        for ($k = 1; $k < count($max_parts); $k++) {
            $max_expr .= "," . $max_parts[$k] . ",ADDNAN";
        }
        $cmd_parts[] = "CDEF:totalMax=$max_expr";
        $cmd_parts[] = "CDEF:totalMaxCeil=totalMax,CEIL";
        $xport_parts[] = "XPORT:totalMaxCeil:\"Total Peak\"";
        $legends[] = "Total Peak";
    }

    // Compute un-averaged pure MAX aggregate listeners across the timeframe
    if ($is_custom_range && !empty($max_parts)) {
        $dev_null = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
        $def_str = "";
        $m_parts = [];
        $mi = 0;
        foreach ($matched_files as $tag_label => $file) {
            $def_str .= " DEF:m$mi=$file:listeners:MAX";
            $m_parts[] = "m$mi";
            $mi++;
        }
        $rpn_tot = $m_parts[0];
        for ($k = 1; $k < count($m_parts); $k++) {
            $rpn_tot .= "," . $m_parts[$k] . ",ADDNAN";
        }
        $cmd_max = "rrdtool graph $dev_null --start $start_ts --end $end_ts$def_str CDEF:totMax=$rpn_tot VDEF:vmax=totMax,MAXIMUM PRINT:vmax:\"%lf\"";
        exec($cmd_max, $max_out, $max_ret);
        if ($max_ret === 0 && !empty($max_out)) {
            foreach ($max_out as $line) {
                $line = trim($line);
                if (is_numeric($line) && !is_nan((float) $line)) {
                    $max_listeners = (float) $line;
                    break;
                }
            }
        }
    }
} else {
    $rrd_file = "$storage_dir/{$stream}_{$node}.rrd";
    if (!file_exists($rrd_file)) {
        // Try case-insensitive or prefix match in case stream name has different casing
        $all_rrds = glob("$storage_dir/*_{$node}.rrd");
        if ($all_rrds) {
            foreach ($all_rrds as $candidate) {
                $base = basename($candidate, "_{$node}.rrd");
                if (strcasecmp($base, $stream) === 0 || stripos($stream, $base) !== false || stripos($base, $stream) !== false) {
                    $stream = $base;
                    $rrd_file = $candidate;
                    break;
                }
            }
        }
    }
    if (file_exists($rrd_file)) {
        $cmd_parts[] = "DEF:avg=$rrd_file:listeners:AVERAGE";
        $cmd_parts[] = "DEF:max=$rrd_file:listeners:MAX";
        $cmd_parts[] = "CDEF:maxCeil=max,CEIL";
        $xport_parts[] = "XPORT:avg:\"Average\"";
        $xport_parts[] = "XPORT:maxCeil:\"Peak\"";
        $legends = ["Average", "Peak"];
    }

    // Compute pure MAX listeners across the timeframe with zero averaging
    if ($is_custom_range && !empty($rrd_file) && file_exists($rrd_file)) {
        $dev_null = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
        $cmd_max = "rrdtool graph $dev_null --start $start_ts --end $end_ts DEF:max_val=$rrd_file:listeners:MAX VDEF:vmax=max_val,MAXIMUM PRINT:vmax:\"%lf\"";
        exec($cmd_max, $max_out, $max_ret);
        if ($max_ret === 0 && !empty($max_out)) {
            foreach ($max_out as $line) {
                $line = trim($line);
                if (is_numeric($line) && !is_nan((float) $line)) {
                    $max_listeners = (float) $line;
                    break;
                }
            }
        }
    }
}

if (empty($cmd_parts)) {
    echo json_encode([
        'labels' => [],
        'datasets' => [],
        'max_listeners' => $max_listeners,
        'available_streams' => $available_streams
    ]);
    exit;
}

// Construct command
if ($is_custom_range) {
    $cmd = "rrdtool xport --start $start_ts --end $end_ts --maxrows 400 " . implode(" ", $cmd_parts) . " " . implode(" ", $xport_parts);
} else {
    $cmd = "rrdtool xport --start $period --end now --maxrows 400 " . implode(" ", $cmd_parts) . " " . implode(" ", $xport_parts);
}

// Execute
exec($cmd . " 2>&1", $output, $return_var);

if ($return_var !== 0) {
    error_log("RRDTool xport failed ($return_var): " . implode(' ', array_slice($output, 0, 5)));
    echo json_encode([
        'error' => 'RRDTool failed',
        'details' => trim(implode(' ', array_slice($output, 0, 3))),
        'max_listeners' => $max_listeners,
        'available_streams' => $available_streams
    ]);
    exit;
}

// Parse XML using Regex (fallback since simplexml might be missing)
$xml_string = implode("\n", $output);

// Debug logging
error_log("RRDTool Output Length: " . strlen($xml_string));
if (strlen($xml_string) < 100) {
    error_log("RRDTool Output Snippet: " . $xml_string);
}

$labels = [];
$datasets = [];

// Initialize datasets
foreach ($legends as $index => $legend) {
    $datasets[$index] = [
        'label' => $legend,
        'data' => [],
    ];
}

// Parse Meta for Start and Step
$start = 0;
$step = 300; // Default

if (preg_match('/<start>(\d+)<\/start>/', $xml_string, $m)) {
    $start = (int) $m[1];
}
if (preg_match('/<step>(\d+)<\/step>/', $xml_string, $m)) {
    $step = (int) $m[1];
}

// Regex to find rows: <row><v>VALUE</v><v>VALUE</v>...</row>
// Note: RRDTool xport XML might NOT have <t> tags inside <row>
if (preg_match_all('/<row>(.*?)<\/row>/si', $xml_string, $row_matches)) {
    error_log("Found " . count($row_matches[1]) . " rows.");

    $currentRow = 0;
    foreach ($row_matches[1] as $row_content) {
        // Calculate timestamp
        // Timestamp for row i is start + step * (currentRow + 1)
        $t = $start + ($step * ($currentRow + 1));

        // When custom range is specified, strictly exclude any data outside the event window
        if ($is_custom_range) {
            if ($t < $start_ts || $t > $end_ts) {
                $currentRow++;
                continue;
            }
        }

        $labels[] = $t * 1000;

        // Extract values
        if (preg_match_all('/<v>\s*(.*?)\s*<\/v>/i', $row_content, $v_matches)) {
            foreach ($v_matches[1] as $i => $val) {
                if (strcasecmp($val, 'NaN') === 0) {
                    $v = null;
                } else {
                    $v = (float) $val;
                }

                if (isset($datasets[$i])) {
                    $datasets[$i]['data'][] = $v;
                }
            }
        }
        $currentRow++;
    }
} else {
    error_log("No rows matched regex in RRDTool output.");
    // Log a snippet of the XML to see what it looks like
    error_log("XML Snippet: " . substr($xml_string, 0, 500));
}

echo json_encode([
    'labels' => $labels,
    'datasets' => $datasets,
    'max_listeners' => $max_listeners,
    'available_streams' => $available_streams
]);
?>