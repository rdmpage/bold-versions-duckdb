<?php

// Visualise the changing composition of a BIN over time.
//
// Queries all Parquet snapshots to find every processid that has ever
// been in the target BIN, then tracks which BIN each processid belongs
// to at each snapshot. Outputs a Graphviz DOT file showing the temporal
// flow of barcodes between BINs.
//
// Usage:
//   php bin_composition.php <BIN_URI> [--changed-only] [parquet_glob]
//
// Options:
//   --changed-only   Only include processids whose BIN changes across
//                    snapshots (filters out invariant barcodes)
//
// Examples:
//   php bin_composition.php BOLD:AAA5893
//   php bin_composition.php BOLD:AAA5893 --changed-only
//   php bin_composition.php BOLD:AAA5893 --changed-only parquet/*.parquet
//
// Output: DOT format to stdout. Pipe to dot:
//   php bin_composition.php BOLD:AAA5893 | dot -Tpng -o bin.png
//   php bin_composition.php BOLD:AAA5893 | dot -Tsvg -o bin.svg

require_once(dirname(__FILE__) . '/colour.php');

//----------------------------------------------------------------------------------------
function duckdb_query($sql)
{
    $tmpfile = tempnam(sys_get_temp_dir(), 'duckdb_');
    file_put_contents($tmpfile, $sql);
    $cmd = 'duckdb -noheader -csv -separator "' . "\t" . '" < ' . escapeshellarg($tmpfile) . ' 2>/dev/null';
    $output = array();
    exec($cmd, $output);
    unlink($tmpfile);
    return $output;
}

//----------------------------------------------------------------------------------------

// Parse arguments
$bin = null;
$changed_only = false;
$parquet_glob = 'parquet/*.parquet';

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--changed-only') {
        $changed_only = true;
    } elseif ($bin === null) {
        $bin = $argv[$i];
    } else {
        $parquet_glob = $argv[$i];
    }
}

if ($bin === null) {
    fwrite(STDERR, "Usage: php bin_composition.php <BIN_URI> [--changed-only] [parquet_glob]\n");
    exit(1);
}

fwrite(STDERR, "BIN: $bin\n");
fwrite(STDERR, "Parquet: $parquet_glob\n");
if ($changed_only) {
    fwrite(STDERR, "Mode: changed-only (filtering out invariant processids)\n");
}

// Step 1: Find all processids that have ever been in this BIN
fwrite(STDERR, "Finding processids associated with $bin...\n");

$sql = "
SELECT DISTINCT processid
FROM read_parquet('$parquet_glob')
WHERE bin_uri = '$bin';
";

$lines = duckdb_query($sql);
$target_processids = array();
foreach ($lines as $line) {
    $pid = trim($line);
    if ($pid !== '') {
        $target_processids[] = $pid;
    }
}

$num_pids = count($target_processids);
fwrite(STDERR, "  Found $num_pids processids\n");

if ($num_pids == 0) {
    fwrite(STDERR, "No processids found for BIN $bin\n");
    exit(1);
}

// Step 2: For those processids, get their bin_uri at each snapshot
$pid_tmpfile = tempnam(sys_get_temp_dir(), 'pids_');
file_put_contents($pid_tmpfile, implode("\n", $target_processids));

fwrite(STDERR, "Querying BIN membership across all snapshots...\n");

$sql = "
SELECT
    s.snapshot_ts,
    s.processid,
    s.bin_uri
FROM read_parquet('$parquet_glob') s
JOIN read_csv('$pid_tmpfile', header=false, columns={'processid': 'VARCHAR'}) p
    ON s.processid = p.processid
ORDER BY s.snapshot_ts, s.processid;
";

$lines = duckdb_query($sql);
unlink($pid_tmpfile);

fwrite(STDERR, "  Got " . count($lines) . " rows\n");

// Step 3: Build time slices
$steps = array();
$items = array();       // processid => array(date => bin_uri)

foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '') continue;

    $cols = explode("\t", $line);
    if (count($cols) < 3) continue;

    $snapshot_ts = $cols[0];
    $processid   = $cols[1];
    $bin_uri     = $cols[2];

    if (!in_array($snapshot_ts, $steps)) {
        $steps[] = $snapshot_ts;
    }

    if (!isset($items[$processid])) {
        $items[$processid] = array();
    }

    $items[$processid][$snapshot_ts] = ($bin_uri !== '' && $bin_uri !== 'None') ? $bin_uri : 'none';
}

// Sort timestamps and convert to indices
sort($steps);
$step_index = array_flip($steps);
$num_steps = count($steps);

// Convert items from date keys to step index keys
$indexed_items = array();
foreach ($items as $processid => $date_bins) {
    $indexed_items[$processid] = array();
    foreach ($date_bins as $date => $b) {
        $idx = $step_index[$date];
        $indexed_items[$processid][$idx] = $b;
    }
    ksort($indexed_items[$processid]);
}
$items = $indexed_items;
unset($indexed_items);

// Filter out invariant processids if requested
if ($changed_only) {
    $before = count($items);
    foreach ($items as $processid => $path) {
        $unique_bins = array_unique(array_values($path));
        if (count($unique_bins) <= 1) {
            unset($items[$processid]);
        }
    }
    $after = count($items);
    fwrite(STDERR, "  Filtered: $before -> $after processids ($before invariant removed)\n");

    if ($after == 0) {
        fwrite(STDERR, "No processids with BIN changes found for $bin\n");
        exit(0);
    }
}

fwrite(STDERR, "  $num_steps time steps, " . count($items) . " processids\n");

// Step 4: Build Graphviz structures

$clusters = array();    // time_slice => bin => array of node_ids
$paths = array();
$nodes = array();

foreach ($items as $processid => $item) {
    $path = '';
    $first = true;

    foreach ($item as $time_slice => $bin_uri) {
        if (!$first) {
            $path .= '->';
        }
        $first = false;

        $node_id = str_replace('-', '', $processid) . '_' . $time_slice;
        $nodes[] = "node [label=\"$processid\"] $node_id;";
        $path .= $node_id;

        if (!isset($clusters[$time_slice])) {
            $clusters[$time_slice] = array();
        }
        if (!isset($clusters[$time_slice][$bin_uri])) {
            $clusters[$time_slice][$bin_uri] = array();
        }
        $clusters[$time_slice][$bin_uri][] = $node_id;
    }
    $path .= ';';
    $paths[] = $path;
}

// Collect all unique BIN names for colouring
$cluster_names = array();
foreach ($clusters as $time_slice => $cluster) {
    foreach ($cluster as $name => $members) {
        if (!in_array($name, $cluster_names)) {
            $cluster_names[] = $name;
        }
    }
}

// Assign colours using golden-ratio HCL spacing
$cluster_colours = array();
$num_clusters = count($cluster_names);
for ($i = 0; $i < $num_clusters; $i++) {
    $h = $i * 137.6;
    $c = 80;
    $l = 80;

    $rgb = fromHCL($h, $c, $l);

    $hex = array(
        str_pad(dechex(round($rgb[0], 0)), 2, '0', STR_PAD_LEFT),
        str_pad(dechex(round($rgb[1], 0)), 2, '0', STR_PAD_LEFT),
        str_pad(dechex(round($rgb[2], 0)), 2, '0', STR_PAD_LEFT)
    );

    $cluster_colours[$cluster_names[$i]] = '#' . join('', $hex);
}

// Step 5: Output DOT

echo "digraph {\n";
echo "rankdir=LR;\n";
echo "node [fontname=\"Helvetica,Arial,sans-serif\",style=\"filled\",shape=\"box\",fillcolor=\"white\",fontsize=10]\n";
echo "edge [arrowsize=0.5]\n";
echo "label=\"$bin\";\n";
echo "labelloc=t;\n";
echo "fontsize=16;\n";
echo "fontname=\"Helvetica,Arial,sans-serif\";\n";
echo "\n";

echo join("\n", $nodes) . "\n\n";

// Each time step gets an outer cluster subgraph (invisible border) containing
// the BIN clusters and a date label node. The outer cluster forces everything
// into the same column, and the date node sinks to the bottom.
$cluster_number = 0;
$ts_cluster_number = 0;

foreach ($clusters as $time_slice => $cluster) {
    $date_label = $steps[$time_slice];
    $did = "date_$time_slice";

    // Invisible outer subgraph groups BIN clusters + date into one column
    echo "subgraph cluster_ts_" . $ts_cluster_number++ . " {\n";
    echo "  style=invis;\n";
    echo "  label=\"\";\n";
    echo "\n";

    // Inner BIN clusters
    foreach ($cluster as $name => $members) {
        echo "  subgraph cluster_" . $cluster_number++ . " {\n";
        echo "    label=\"$name\";\n";
        echo "    fontname=\"Helvetica,Arial,sans-serif\";\n";
        echo "    fontsize=8;\n";

        if ($name === 'none') {
            echo "    style=\"invis\";\n";
        } else {
            echo "    style=\"filled,rounded\";\n";
        }
        echo "    color=\"" . $cluster_colours[$name] . "\";\n";
        echo "    " . join(' ', $members) . ";\n";
        echo "  }\n";
    }

    echo "}\n\n";
}

// Date labels: placed outside all cluster subgraphs.
// Each date node gets an invisible edge FROM the last node in its column,
// pushing it below the content. The date nodes are chained together.
echo "// Date labels\n";
$date_ids = array();
$bottom_anchors = array(); // time_slice => last node_id

foreach ($clusters as $time_slice => $cluster) {
    $date_label = $steps[$time_slice];
    $did = "date_$time_slice";
    $date_ids[] = $did;
    echo "$did [label=\"$date_label\",shape=plaintext,style=\"\",fillcolor=none,fontsize=9,fontname=\"Helvetica,Arial,sans-serif\"];\n";

    // Find the last member node in this time step (bottom of column)
    foreach ($cluster as $name => $members) {
        $bottom_anchors[$time_slice] = end($members);
    }
}

// Invisible edges from bottom of each column to its date node
foreach ($bottom_anchors as $time_slice => $anchor) {
    echo "$anchor -> date_$time_slice [style=invis];\n";
}

// Chain date nodes to keep them in order
if (count($date_ids) > 1) {
    echo "{ edge [style=invis]; " . implode(' -> ', $date_ids) . "; }\n";
}
echo "\n";

echo "\n";
echo join("\n", $paths) . "\n";
echo "}\n";

fwrite(STDERR, "DOT output complete.\n");

?>
