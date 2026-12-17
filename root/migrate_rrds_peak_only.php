<?php
/**
 * Lossless XML RRD migration to peak-only capacity planning schema:
 *   - RRA 0: MAX, 1m resolution (pdp_per_row=1), 43,200 rows (30 days)
 *   - RRA 1: MAX, 1h resolution (pdp_per_row=60), 87,660 rows (10 years)
 *
 * Usage:
 *   php migrate_rrds_peak_only.php <input.rrd> <output.rrd>
 *   php migrate_rrds_peak_only.php --dir <directory>
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

function migrateRrdFile(string $inputPath, string $outputPath): bool
{
    if (!is_file($inputPath)) {
        fwrite(STDERR, "Input RRD not found: $inputPath\n");
        return false;
    }

    $cmd = "rrdtool dump " . escapeshellarg($inputPath);
    $proc = popen($cmd, 'r');
    if ($proc === false) {
        fwrite(STDERR, "Failed to run rrdtool dump on $inputPath\n");
        return false;
    }

    $headerLines = [];
    $inHeader = true;
    $lastupdate = null;

    $currentCf = null;
    $currentPdp = null;
    $inCdpPrep = false;
    $cdpLines = [];
    $inDatabase = false;

    $cdpByPdp = [];
    $rows1m = [];
    $rows1h = [];
    $rows1d = [];

    while (($line = fgets($proc)) !== false) {
        if ($inHeader) {
            if (strpos($line, '<rra>') !== false) {
                $inHeader = false;
            } else {
                $headerLines[] = $line;
                if ($lastupdate === null && preg_match('/<lastupdate>(\d+)<\/lastupdate>/', $line, $m)) {
                    $lastupdate = (int) $m[1];
                }
                continue;
            }
        }

        if (strpos($line, '<rra>') !== false) {
            $currentCf = null;
            $currentPdp = null;
            $inCdpPrep = false;
            $cdpLines = [];
            $inDatabase = false;
            continue;
        }

        if (strpos($line, '</rra>') !== false) {
            $currentCf = null;
            $currentPdp = null;
            $inCdpPrep = false;
            $inDatabase = false;
            continue;
        }

        if ($currentCf === null && preg_match('/<cf>([^<]+)<\/cf>/', $line, $m)) {
            $currentCf = trim($m[1]);
            continue;
        }

        if ($currentPdp === null && preg_match('/<pdp_per_row>(\d+)<\/pdp_per_row>/', $line, $m)) {
            $currentPdp = (int) $m[1];
            continue;
        }

        if ($currentCf !== 'MAX') {
            continue;
        }

        if (strpos($line, '<cdp_prep>') !== false) {
            $inCdpPrep = true;
            $cdpLines = [$line];
            continue;
        }
        if ($inCdpPrep) {
            $cdpLines[] = $line;
            if (strpos($line, '</cdp_prep>') !== false) {
                $inCdpPrep = false;
                if ($currentPdp !== null && !isset($cdpByPdp[$currentPdp])) {
                    $cdpByPdp[$currentPdp] = implode('', $cdpLines);
                }
            }
            continue;
        }

        if (strpos($line, '<database>') !== false) {
            $inDatabase = true;
            continue;
        }
        if (strpos($line, '</database>') !== false) {
            $inDatabase = false;
            continue;
        }

        if ($inDatabase && preg_match('/<!-- .* \/ (\d+) -->\s*<row><v>([^<]+)<\/v><\/row>/', $line, $m)) {
            $ts = (int) $m[1];
            $val = trim($m[2]);
            if ($currentPdp === 1) {
                $rows1m[$ts] = $val;
            } elseif ($currentPdp === 60) {
                $rows1h[$ts] = $val;
            } elseif ($currentPdp === 1440) {
                $rows1d[$ts] = $val;
            }
        }
    }

    $rc = pclose($proc);
    if ($rc !== 0 || $lastupdate === null) {
        fwrite(STDERR, "rrdtool dump failed or missing <lastupdate> for $inputPath (rc=$rc)\n");
        return false;
    }

    $min1mTs = !empty($rows1m) ? min(array_keys($rows1m)) : PHP_INT_MAX;
    $min1hTs = !empty($rows1h) ? min(array_keys($rows1h)) : PHP_INT_MAX;

    $defaultCdp = "\t\t<cdp_prep>\n\t\t\t<ds>\n\t\t\t<primary_value>NaN</primary_value>\n\t\t\t<secondary_value>NaN</secondary_value>\n\t\t\t<value>NaN</value>\n\t\t\t<unknown_datapoints>0</unknown_datapoints>\n\t\t\t</ds>\n\t\t</cdp_prep>\n";
    $cdp1m = $cdpByPdp[1] ?? $defaultCdp;
    $cdp1h = $cdpByPdp[60] ?? $defaultCdp;

    $tmpXml = tempnam(sys_get_temp_dir(), 'rrd_mig_');
    if ($tmpXml === false) {
        fwrite(STDERR, "Failed to create temporary XML file\n");
        return false;
    }
    $fp = fopen($tmpXml, 'w');
    if ($fp === false) {
        @unlink($tmpXml);
        fwrite(STDERR, "Failed to open temporary XML file $tmpXml\n");
        return false;
    }

    fwrite($fp, implode('', $headerLines));

    // RRA 0: MAX, pdp_per_row=1 (60s), 43,200 rows (30 days)
    fwrite($fp, "\t<rra>\n");
    fwrite($fp, "\t\t<cf>MAX</cf>\n");
    fwrite($fp, "\t\t<pdp_per_row>1</pdp_per_row> <!-- 60 seconds -->\n");
    fwrite($fp, "\t\t<params>\n\t\t<xff>5.0000000000e-01</xff>\n\t\t</params>\n");
    fwrite($fp, $cdp1m);
    fwrite($fp, "\t\t<database>\n");

    $latest1m = intdiv($lastupdate, 60) * 60;
    $start1m = $latest1m - (43200 - 1) * 60;
    for ($ts = $start1m; $ts <= $latest1m; $ts += 60) {
        $val = 'NaN';
        if ($ts >= $min1mTs) {
            if (isset($rows1m[$ts])) {
                $val = $rows1m[$ts];
            }
        } else {
            $hourTs = intdiv($ts + 3599, 3600) * 3600;
            if (isset($rows1h[$hourTs])) {
                $val = $rows1h[$hourTs];
            }
        }
        fwrite($fp, "\t\t\t<row><v>{$val}</v></row>\n");
    }
    fwrite($fp, "\t\t</database>\n");
    fwrite($fp, "\t</rra>\n");

    // RRA 1: MAX, pdp_per_row=60 (3600s), 87,660 rows (10 years)
    fwrite($fp, "\t<rra>\n");
    fwrite($fp, "\t\t<cf>MAX</cf>\n");
    fwrite($fp, "\t\t<pdp_per_row>60</pdp_per_row> <!-- 3600 seconds -->\n");
    fwrite($fp, "\t\t<params>\n\t\t<xff>5.0000000000e-01</xff>\n\t\t</params>\n");
    fwrite($fp, $cdp1h);
    fwrite($fp, "\t\t<database>\n");

    $latest1h = intdiv($lastupdate, 3600) * 3600;
    $start1h = $latest1h - (87660 - 1) * 3600;
    for ($ts = $start1h; $ts <= $latest1h; $ts += 3600) {
        $val = 'NaN';
        if ($ts >= $min1hTs) {
            if (isset($rows1h[$ts])) {
                $val = $rows1h[$ts];
            }
        } else {
            $dayTs = intdiv($ts + 86399, 86400) * 86400;
            if (isset($rows1d[$dayTs])) {
                $val = $rows1d[$dayTs];
            }
        }
        fwrite($fp, "\t\t\t<row><v>{$val}</v></row>\n");
    }
    fwrite($fp, "\t\t</database>\n");
    fwrite($fp, "\t</rra>\n");
    fwrite($fp, "</rrd>\n");
    fclose($fp);

    $restoreCmd = "rrdtool restore -f " . escapeshellarg($tmpXml) . " " . escapeshellarg($outputPath) . " 2>&1";
    exec($restoreCmd, $restoreOut, $restoreRc);
    @unlink($tmpXml);

    if ($restoreRc !== 0 || !is_file($outputPath) || filesize($outputPath) === 0) {
        fwrite(STDERR, "rrdtool restore failed for $outputPath (rc=$restoreRc): " . implode("\n", $restoreOut) . "\n");
        return false;
    }

    return true;
}

if ($argc === 3 && $argv[1] === '--dir') {
    $dir = rtrim($argv[2], "/\\");
    $files = glob("$dir/*.rrd") ?: [];
    if (empty($files)) {
        fwrite(STDERR, "No .rrd files found in $dir\n");
        exit(1);
    }
    foreach ($files as $f) {
        $tmpOut = $f . '.new';
        echo "Migrating $f ... ";
        if (!migrateRrdFile($f, $tmpOut)) {
            @unlink($tmpOut);
            echo "FAILED\n";
            exit(1);
        }
        if (!rename($tmpOut, $f)) {
            @unlink($tmpOut);
            fwrite(STDERR, "Failed to replace $f\n");
            exit(1);
        }
        echo "OK (" . filesize($f) . " bytes)\n";
    }
    exit(0);
} elseif ($argc === 3) {
    if (!migrateRrdFile($argv[1], $argv[2])) {
        exit(1);
    }
    echo "Migrated {$argv[1]} -> {$argv[2]} (" . filesize($argv[2]) . " bytes)\n";
    exit(0);
} else {
    fwrite(STDERR, "Usage:\n  php {$argv[0]} <input.rrd> <output.rrd>\n  php {$argv[0]} --dir <directory>\n");
    exit(1);
}
