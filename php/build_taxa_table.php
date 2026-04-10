<?php

// Build a taxonomy reference table from BOLD snapshot data.
//
// Extracts distinct (identification, identification_rank, taxid, kingdom)
// tuples from a Parquet file, classifies each name as formal, informal,
// or open_nomenclature, and outputs SQL INSERT statements for a SQLite
// 'taxa' table.
//
// Usage:
//   php build_taxa_table.php [parquet_file] | sqlite3 changes.db
//
// If no parquet file is given, uses the latest snapshot.
//
// Output: SQL to stdout (CREATE TABLE + INSERTs)

//----------------------------------------------------------------------------------------
// Run a DuckDB query, streaming results line by line.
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
    $GLOBALS['_duckdb_tmpfiles'][] = $tmpfile;
    return $fh;
}

$GLOBALS['_duckdb_tmpfiles'] = array();
register_shutdown_function(function () {
    foreach ($GLOBALS['_duckdb_tmpfiles'] as $f) {
        if (file_exists($f)) unlink($f);
    }
});

//----------------------------------------------------------------------------------------
// Classify a taxonomic name. Returns an array with:
//   'status'  => 'formal' | 'informal' | 'open_nomenclature'
//   'pattern' => description of what triggered the classification
function classify_name($name, $rank)
{
    if ($name === null || $name === '' || $name === 'None') {
        return array('status' => 'informal', 'pattern' => 'empty');
    }

    $name_trimmed = trim($name);

    // --- Open nomenclature indicators ---

    // "sp." or "sp " at word boundary (but not "spp.")
    if (preg_match('/\bsp\.\b|\bsp\b(?!\w)/', $name_trimmed) && !preg_match('/\bspp\./', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'sp.');
    }

    // "spp."
    if (preg_match('/\bspp\./', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'spp.');
    }

    // "sp. nov." or "spec. nov."
    if (preg_match('/\bsp\.\s*nov\.|\bspec\.\s*nov\./', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'sp. nov.');
    }

    // "cf." or "cf "
    if (preg_match('/\bcf\.\b|\bcf\b/', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'cf.');
    }

    // "nr." or "nr "
    if (preg_match('/\bnr\.\b|\bnr\b/', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'nr.');
    }

    // "aff." or "aff "
    if (preg_match('/\baff\.\b|\baff\b/', $name_trimmed)) {
        return array('status' => 'open_nomenclature', 'pattern' => 'aff.');
    }

    // --- Informal indicators ---

    // "Unspecified", "Unknown", "Incertae sedis", etc.
    $lower = strtolower($name_trimmed);
    if (in_array($lower, array('unspecified', 'unknown', 'incertae sedis', 'not available', 'none'))) {
        return array('status' => 'informal', 'pattern' => 'placeholder');
    }

    // Contains digits (e.g., "BOLD Identification System [2017]", "Genus ABC123")
    if (preg_match('/\d/', $name_trimmed)) {
        return array('status' => 'informal', 'pattern' => 'contains_digits');
    }

    // Contains square brackets (e.g., "[Genus] species")
    if (preg_match('/[\[\]]/', $name_trimmed)) {
        return array('status' => 'informal', 'pattern' => 'contains_brackets');
    }

    // BIN URI used as name
    if (preg_match('/^BOLD:/', $name_trimmed)) {
        return array('status' => 'informal', 'pattern' => 'bin_uri');
    }

    // --- Rank-based checks ---

    $word_count = count(preg_split('/\s+/', $name_trimmed));

    // Species rank should be binomial (two or more words)
    if ($rank === 'species' && $word_count < 2) {
        return array('status' => 'informal', 'pattern' => 'species_not_binomial');
    }

    // Subspecies rank should be trinomial (three or more words)
    if ($rank === 'subspecies' && $word_count < 3) {
        return array('status' => 'informal', 'pattern' => 'subspecies_not_trinomial');
    }

    // --- Formal name checks ---

    // Uninomial: single capitalised word (valid for genus and above)
    if ($word_count === 1 && preg_match('/^[A-Z][a-z]+$/', $name_trimmed)) {
        if (in_array($rank, array('kingdom', 'phylum', 'class', 'order', 'family', 'subfamily', 'tribe', 'genus'))) {
            return array('status' => 'formal', 'pattern' => 'uninomial');
        }
    }

    // Binomial: "Genus epithet" (standard species name)
    if (preg_match('/^[A-Z][a-z]+ [a-z][a-z\-]+$/', $name_trimmed)) {
        return array('status' => 'formal', 'pattern' => 'binomial');
    }

    // Trinomial: "Genus epithet infraepithet" (subspecies)
    if (preg_match('/^[A-Z][a-z]+ [a-z][a-z\-]+ [a-z][a-z\-]+$/', $name_trimmed)) {
        return array('status' => 'formal', 'pattern' => 'trinomial');
    }

    // Binomial/trinomial with subgenus: "Genus (Subgenus) epithet"
    if (preg_match('/^[A-Z][a-z]+ \([A-Z][a-z]+\) [a-z][a-z\-]+/', $name_trimmed)) {
        return array('status' => 'formal', 'pattern' => 'binomial_with_subgenus');
    }

    // Higher taxon names ending in standard suffixes
    if (preg_match('/^[A-Z][a-z]+(idae|inae|ini|ales|aceae|opsida|phyta|mycota)$/', $name_trimmed)) {
        return array('status' => 'formal', 'pattern' => 'higher_taxon_suffix');
    }

    // If we get here, it's ambiguous. Apply a lenient check:
    // starts with capital letter, rest lowercase, and at the right rank
    if (preg_match('/^[A-Z]/', $name_trimmed) && !preg_match('/[^A-Za-z \-\(\)\.]/', $name_trimmed)) {
        return array('status' => 'formal', 'pattern' => 'alphanumeric_name');
    }

    // Default: informal
    return array('status' => 'informal', 'pattern' => 'unrecognised');
}

//----------------------------------------------------------------------------------------

// Parse arguments
$parquet_file = ($argc >= 2) ? $argv[1] : null;

if ($parquet_file === null) {
    // Find the latest parquet file by parsing dates from filenames
    $files = glob('parquet/*.parquet');
    if (empty($files)) {
        fwrite(STDERR, "No parquet files found\n");
        exit(1);
    }
    $latest_file = null;
    $latest_ts = 0;
    foreach ($files as $f) {
        // Extract date from "BOLD_Public.30-Mar-2022.parquet"
        if (preg_match('/\.(\d+-\w+-\d+)\.parquet$/', $f, $m)) {
            $ts = strtotime($m[1]);
            if ($ts !== false && $ts > $latest_ts) {
                $latest_ts = $ts;
                $latest_file = $f;
            }
        }
    }
    $parquet_file = $latest_file ?: end($files);
}

fwrite(STDERR, "Source: $parquet_file\n");

// Extract distinct taxa
fwrite(STDERR, "Extracting distinct taxa...\n");

$sql = "
SELECT DISTINCT
    identification,
    identification_rank,
    taxid,
    kingdom
FROM read_parquet('$parquet_file')
WHERE identification IS NOT NULL
ORDER BY kingdom, identification_rank, identification;
";

$fh = duckdb_query_stream($sql);
if (!$fh) {
    fwrite(STDERR, "Failed to query DuckDB\n");
    exit(1);
}

// Output SQL
echo "DROP TABLE IF EXISTS taxa;\n";
echo "CREATE TABLE taxa (\n";
echo "    identification TEXT,\n";
echo "    identification_rank TEXT,\n";
echo "    taxid INTEGER,\n";
echo "    kingdom TEXT,\n";
echo "    name_status TEXT,\n";
echo "    name_pattern TEXT,\n";
echo "    PRIMARY KEY (identification, identification_rank)\n";
echo ");\n";
echo "\n";
echo "BEGIN TRANSACTION;\n";

$count = 0;
$status_counts = array();

while (($line = fgets($fh)) !== false) {
    $line = trim($line);
    if ($line === '') continue;

    $cols = explode("\t", $line);
    if (count($cols) < 4) continue;

    $identification = $cols[0];
    $rank = $cols[1];
    $taxid = ($cols[2] !== '' && $cols[2] !== 'None') ? intval($cols[2]) : 'NULL';
    $kingdom = ($cols[3] !== '' && $cols[3] !== 'None') ? $cols[3] : null;

    $result = classify_name($identification, $rank);
    $status = $result['status'];
    $pattern = $result['pattern'];

    // Track counts
    $key = "$status/$pattern";
    if (!isset($status_counts[$key])) $status_counts[$key] = 0;
    $status_counts[$key]++;

    // Escape for SQL
    $id_escaped = str_replace("'", "''", $identification);
    $rank_escaped = str_replace("'", "''", $rank);
    $kingdom_sql = ($kingdom !== null) ? "'" . str_replace("'", "''", $kingdom) . "'" : "NULL";
    $pattern_escaped = str_replace("'", "''", $pattern);

    echo "INSERT OR IGNORE INTO taxa VALUES ('$id_escaped', '$rank_escaped', $taxid, $kingdom_sql, '$status', '$pattern_escaped');\n";

    $count++;
    if ($count % 50000 == 0) {
        fwrite(STDERR, "  [$count names processed]\n");
    }
}

echo "COMMIT;\n";
echo "\n";
echo "CREATE INDEX IF NOT EXISTS idx_taxa_status ON taxa(name_status);\n";
echo "CREATE INDEX IF NOT EXISTS idx_taxa_rank ON taxa(identification_rank);\n";
echo "CREATE INDEX IF NOT EXISTS idx_taxa_kingdom ON taxa(kingdom);\n";

pclose($fh);

// Summary to stderr
fwrite(STDERR, "\nTotal: $count distinct taxa\n\n");
arsort($status_counts);
foreach ($status_counts as $key => $n) {
    fwrite(STDERR, "  $key: $n\n");
}

?>
