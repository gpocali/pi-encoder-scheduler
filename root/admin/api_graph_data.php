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
$dev_null = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
$range_start = $is_custom_range ? (string) $start_ts : $period;
$range_end = $is_custom_range ? (string) $end_ts : 'now';

function queryRrdMaxPeak($dev_null, $start_arg, $end_arg, $def_str, $target_var)
{
    $cmd_max = "rrdtool graph " . escapeshellarg($dev_null) .
        " --start " . escapeshellarg((string) $start_arg) .
        " --end " . escapeshellarg((string) $end_arg) .
        $def_str .
        " VDEF:vmax={$target_var},MAXIMUM PRINT:vmax:\"%lf\"";
    exec($cmd_max . " 2>/dev/null", $max_out, $max_ret);
    if ($max_ret === 0 && !empty($max_out)) {
        foreach ($max_out as $line) {
            $line = trim($line);
            if (is_numeric($line) && !is_nan((float) $line)) {
                return (float) $line;
            }
        }
    }
    return null;
}

if ($stream === 'Network_Total') {
    $files = glob("$storage_dir/*_Global.rrd");
    $i = 0;
    $sum_parts = [];
    $def_for_max = "";
    $m_parts = [];

    if ($files) {
        foreach ($files as $file) {
            $basename = basename($file, '_Global.rrd');
            if ($basename === 'Network_Total')
                continue;

            $safe_file = escapeshellarg($file);
            $cmd_parts[] = "DEF:max$i=$safe_file:listeners:MAX";
            $cmd_parts[] = "CDEF:maxCeil$i=max$i,CEIL";
            $xport_parts[] = "XPORT:maxCeil$i:\"$basename\"";
            $legends[] = $basename;

            $sum_parts[] = "max$i";
            $def_for_max .= " DEF:m$i=$safe_file:listeners:MAX";
            $m_parts[] = "m$i";
            $i++;
        }

        $net_rrd = "$storage_dir/Network_Total_Global.rrd";
        if (file_exists($net_rrd)) {
            $safe_net = escapeshellarg($net_rrd);
            $cmd_parts[] = "DEF:netMax=$safe_net:listeners:MAX";
            $cmd_parts[] = "CDEF:netMaxCeil=netMax,CEIL";
            $xport_parts[] = "XPORT:netMaxCeil:\"Total Peak\"";
            $legends[] = "Total Peak";
            $max_listeners = queryRrdMaxPeak($dev_null, $range_start, $range_end, " DEF:max_val=$safe_net:listeners:MAX", "max_val");
        } elseif (!empty($sum_parts)) {
            // Fallback if Network_Total_Global.rrd does not exist yet
            $cdef_expr = $sum_parts[0];
            $rpn_tot = $m_parts[0];
            for ($k = 1; $k < count($sum_parts); $k++) {
                $cdef_expr .= "," . $sum_parts[$k] . ",ADDNAN";
                $rpn_tot .= "," . $m_parts[$k] . ",ADDNAN";
            }
            $cmd_parts[] = "CDEF:totalMax=$cdef_expr";
            $cmd_parts[] = "CDEF:totalMaxCeil=totalMax,CEIL";
            $xport_parts[] = "XPORT:totalMaxCeil:\"Total Peak\"";
            $legends[] = "Total Peak";
            $max_listeners = queryRrdMaxPeak($dev_null, $range_start, $range_end, $def_for_max . " CDEF:totMax=$rpn_tot", "totMax");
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
    $max_parts = [];
    $def_for_max = "";
    $m_parts = [];

    foreach ($matched_files as $tag_label => $file) {
        $safe_file = escapeshellarg($file);
        $cmd_parts[] = "DEF:max$i=$safe_file:listeners:MAX";
        $cmd_parts[] = "CDEF:maxCeil$i=max$i,CEIL";
        $xport_parts[] = "XPORT:maxCeil$i:\"$tag_label\"";
        $legends[] = $tag_label;

        $max_parts[] = "max$i";
        $def_for_max .= " DEF:m$i=$safe_file:listeners:MAX";
        $m_parts[] = "m$i";
        $i++;
    }

    $all_streams_included = !empty($available_streams);
    foreach ($available_streams as $avail) {
        if (!isset($matched_files[$avail])) {
            $all_streams_included = false;
            break;
        }
    }
    $net_rrd = "$storage_dir/Network_Total_Global.rrd";

    if ($node === 'Global' && $all_streams_included && file_exists($net_rrd)) {
        $safe_net = escapeshellarg($net_rrd);
        $cmd_parts[] = "DEF:netMax=$safe_net:listeners:MAX";
        $cmd_parts[] = "CDEF:netMaxCeil=netMax,CEIL";
        $xport_parts[] = "XPORT:netMaxCeil:\"Total Peak\"";
        $legends[] = "Total Peak";
        $max_listeners = queryRrdMaxPeak($dev_null, $range_start, $range_end, " DEF:max_val=$safe_net:listeners:MAX", "max_val");
    } elseif (!empty($max_parts)) {
        $max_expr = $max_parts[0];
        $rpn_tot = $m_parts[0];
        for ($k = 1; $k < count($max_parts); $k++) {
            $max_expr .= "," . $max_parts[$k] . ",ADDNAN";
            $rpn_tot .= "," . $m_parts[$k] . ",ADDNAN";
        }
        $cmd_parts[] = "CDEF:totalMax=$max_expr";
        $cmd_parts[] = "CDEF:totalMaxCeil=totalMax,CEIL";
        $xport_parts[] = "XPORT:totalMaxCeil:\"Total Peak\"";
        $legends[] = "Total Peak";
        $max_listeners = queryRrdMaxPeak($dev_null, $range_start, $range_end, $def_for_max . " CDEF:totMax=$rpn_tot", "totMax");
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
        $safe_file = escapeshellarg($rrd_file);
        $cmd_parts[] = "DEF:max=$safe_file:listeners:MAX";
        $cmd_parts[] = "CDEF:maxCeil=max,CEIL";
        $xport_parts[] = "XPORT:maxCeil:\"Peak\"";
        $legends = ["Peak"];
        $max_listeners = queryRrdMaxPeak($dev_null, $range_start, $range_end, " DEF:max_val=$safe_file:listeners:MAX", "max_val");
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
$cmd = "rrdtool xport --start " . escapeshellarg((string) $range_start) .
    " --end " . escapeshellarg((string) $range_end) .
    " --maxrows 400 " . implode(" ", $cmd_parts) . " " . implode(" ", $xport_parts);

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