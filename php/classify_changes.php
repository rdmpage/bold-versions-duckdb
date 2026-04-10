<?php

// Classify changes between two BOLD snapshots.
//
// Queries DuckDB Parquet files for rows that were updated (same key,
// different row_hash) or added/deleted, then classifies each change
// using the logic in changes.php.
//
// Usage:
//   php classify_changes.php <from_parquet> <to_parquet> [<from_date> <to_date>]
//
// If dates are omitted, they are extracted from the filenames.
//
// Output: TSV to stdout with columns:
//   from_ts, to_ts, processid, marker_code, action, field, from_value, to_value

require_once(dirname(__FILE__) . '/changes.php');

//----------------------------------------------------------------------------------------
// Extract ISO date from a parquet filename like "parquet/BOLD_Public.30-Mar-2022.parquet"
function date_from_filename($path)
{
    $base = basename($path, '.parquet');
    // Extract date part after first dot: "BOLD_Public.30-Mar-2022" -> "30-Mar-2022"
    $parts = explode('.', $base);
    if (count($parts) >= 2) {
        $datestr = $parts[1];
        // Parse with strtotime
        $ts = strtotime($datestr);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
    }
    return $base;
}

//----------------------------------------------------------------------------------------
// Run a DuckDB query and return a file handle for streaming line-by-line.
// Caller must pclose() the handle when done.
// Writes SQL to a temp file to avoid shell quoting issues with embedded quotes.
function duckdb_query_stream($sql)
{
    $tmpfile = tempnam(sys_get_temp_dir(), 'duckdb_');
    file_put_contents($tmpfile, $sql);
    $cmd = 'duckdb -noheader -csv -separator "' . "\t" . '" < ' . escapeshellarg($tmpfile) . ' 2>/dev/null';
    $fh = popen($cmd, 'r');
    if ($fh === false) {
        fwrite(STDERR, "Failed to run DuckDB query\n");
        unlink($tmpfile);
        return false;
    }
    // Store tmpfile path so we can clean up — use a global for simplicity
    $GLOBALS['_duckdb_tmpfiles'][] = $tmpfile;
    return $fh;
}

// Clean up temp files at shutdown
$GLOBALS['_duckdb_tmpfiles'] = array();
register_shutdown_function(function() {
    foreach ($GLOBALS['_duckdb_tmpfiles'] as $f) {
        if (file_exists($f)) unlink($f);
    }
});

//----------------------------------------------------------------------------------------

// Parse arguments
if ($argc < 3) {
    fwrite(STDERR, "Usage: php classify_changes.php <from_parquet> <to_parquet> [<from_date> <to_date>]\n");
    exit(1);
}

$from_file = $argv[1];
$to_file   = $argv[2];

$from_ts = ($argc >= 4) ? $argv[3] : date_from_filename($from_file);
$to_ts   = ($argc >= 5) ? $argv[4] : date_from_filename($to_file);

fwrite(STDERR, "Classifying changes: $from_ts -> $to_ts\n");

// Step 1: Get updated rows (same key, different row_hash).
// Fetch all tracked fields (taxonomy + location) for classification.
// Column order: processid[0], marker_code[1],
//   from_bin_uri[2], to_bin_uri[3],
//   from_identification[4], to_identification[5],
//   from_identified_by[6], to_identified_by[7],
//   from_coord[8], to_coord[9],
//   from_country[10], to_country[11],
//   from_site[12], to_site[13]
$sql_updated = "
SELECT
    f.processid,
    f.marker_code,
    f.bin_uri           AS from_bin_uri,
    t.bin_uri           AS to_bin_uri,
    f.identification    AS from_identification,
    t.identification    AS to_identification,
    f.identified_by     AS from_identified_by,
    t.identified_by     AS to_identified_by,
    f.coord             AS from_coord,
    t.coord             AS to_coord,
    f.\"country/ocean\"   AS from_country,
    t.\"country/ocean\"   AS to_country,
    f.site              AS from_site,
    t.site              AS to_site
FROM read_parquet('$from_file') f
JOIN read_parquet('$to_file') t
    USING (processid, marker_code)
WHERE f.row_hash != t.row_hash;
";

// Step 2: Get deleted rows (in from but not in to)
$sql_deleted = "
SELECT
    f.processid,
    f.marker_code,
    f.bin_uri,
    f.identification,
    f.identified_by,
    f.coord,
    f.\"country/ocean\",
    f.site
FROM read_parquet('$from_file') f
LEFT JOIN read_parquet('$to_file') t
    USING (processid, marker_code)
WHERE t.processid IS NULL;
";

// Step 3: Get added rows (in to but not in from)
$sql_added = "
SELECT
    t.processid,
    t.marker_code,
    t.bin_uri,
    t.identification,
    t.identified_by,
    t.coord,
    t.\"country/ocean\",
    t.site
FROM read_parquet('$to_file') t
LEFT JOIN read_parquet('$from_file') f
    USING (processid, marker_code)
WHERE f.processid IS NULL;
";

// Output header
echo "from_ts\tto_ts\tprocessid\tmarker_code\taction\tfield\tfrom_value\tto_value\n";

$count = 0;
$row_count = 0;

// Helper to output one classified operation
function emit_op($op) {
    echo $op['from_ts'] . "\t"
       . $op['to_ts'] . "\t"
       . $op['processid'] . "\t"
       . $op['marker_code'] . "\t"
       . $op['action'] . "\t"
       . $op['field'] . "\t"
       . ($op['from'] !== null ? $op['from'] : '') . "\t"
       . ($op['to'] !== null ? $op['to'] : '') . "\n";
}

// --- Updated rows ---
fwrite(STDERR, "  Querying updated rows...\n");
$fh = duckdb_query_stream($sql_updated);
if ($fh) {
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '') continue;

        $cols = explode("\t", $line);
        if (count($cols) < 14) continue;

        $processid   = $cols[0];
        $marker_code = $cols[1];

        // SQL column order — see $sql_updated definition above
        $from_row = array(
            'bin_uri'        => $cols[2],
            'identification' => $cols[4],
            'identified_by'  => $cols[6],
            'coord'          => $cols[8],
            'country/ocean'  => $cols[10],
            'site'           => $cols[12],
        );
        $to_row = array(
            'bin_uri'        => $cols[3],
            'identification' => $cols[5],
            'identified_by'  => $cols[7],
            'coord'          => $cols[9],
            'country/ocean'  => $cols[11],
            'site'           => $cols[13],
        );

        $operations = classify_row_changes($processid, $marker_code, $from_ts, $to_ts, $from_row, $to_row);
        foreach ($operations as $op) {
            emit_op($op);
            $count++;
        }

        $row_count++;
        if ($row_count % 100000 == 0) {
            fwrite(STDERR, "    [$row_count rows processed]\n");
        }
    }
    pclose($fh);
}
fwrite(STDERR, "  $row_count updated rows classified\n");

// --- Deleted rows ---
fwrite(STDERR, "  Querying deleted rows...\n");
$del_count = 0;
$fh = duckdb_query_stream($sql_deleted);
if ($fh) {
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '') continue;

        $cols = explode("\t", $line);
        if (count($cols) < 8) continue;

        $processid   = $cols[0];
        $marker_code = $cols[1];

        // Columns: processid, marker_code, bin_uri, identification,
        //          identified_by, coord, country/ocean, site
        $tracked = array(
            'bin_uri'        => $cols[2],
            'identification' => $cols[3],
            'identified_by'  => $cols[4],
            'coord'          => $cols[5],
            'country/ocean'  => $cols[6],
            'site'           => $cols[7],
        );

        foreach ($tracked as $field => $val) {
            if ($val !== '' && $val !== 'None' && $val !== '[None, None]') {
                echo "$from_ts\t$to_ts\t$processid\t$marker_code\tdelete $field\t$field\t$val\t\n";
                $count++;
            }
        }
        $del_count++;
    }
    pclose($fh);
}
fwrite(STDERR, "  $del_count deleted rows\n");

// --- Added rows ---
fwrite(STDERR, "  Querying added rows...\n");
$add_count = 0;
$fh = duckdb_query_stream($sql_added);
if ($fh) {
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '') continue;

        $cols = explode("\t", $line);
        if (count($cols) < 8) continue;

        $processid   = $cols[0];
        $marker_code = $cols[1];

        $tracked = array(
            'bin_uri'        => $cols[2],
            'identification' => $cols[3],
            'identified_by'  => $cols[4],
            'coord'          => $cols[5],
            'country/ocean'  => $cols[6],
            'site'           => $cols[7],
        );

        foreach ($tracked as $field => $val) {
            if ($val !== '' && $val !== 'None' && $val !== '[None, None]') {
                echo "$from_ts\t$to_ts\t$processid\t$marker_code\tadd $field\t$field\t\t$val\n";
                $count++;
            }
        }
        $add_count++;
    }
    pclose($fh);
}
fwrite(STDERR, "  $add_count added rows\n");

fwrite(STDERR, "  Total classified operations: $count\n");

?>
