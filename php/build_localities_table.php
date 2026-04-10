<?php

// Build a localities reference table from BOLD snapshot data.
//
// Extracts distinct locality combinations across ALL snapshots (not just
// the latest), so we capture any locality that has ever appeared. Each
// unique combination of location fields gets a geocode_quality flag.
//
// Usage:
//   php build_localities_table.php [parquet_glob] | sqlite3 changes.db
//
// Output: SQL to stdout (CREATE TABLE + INSERTs)

//----------------------------------------------------------------------------------------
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
// Classify the quality of geocoding based on coord_source and coord values.
// Returns: 'gps', 'map', 'centroid_country', 'centroid_province',
//          'centroid_other', 'unknown', 'none'
function classify_geocode_quality($coord, $coord_source, $coord_accuracy)
{
    // No coordinates at all
    if ($coord === null || $coord === '' || $coord === 'None' ||
        $coord === '[None, None]' || $coord === '[, ]') {
        return 'none';
    }

    $src = ($coord_source !== null && $coord_source !== 'None') ? strtolower($coord_source) : '';

    // Centroid-derived (explicitly flagged)
    if (strpos($src, 'country centroid') !== false) {
        return 'centroid_country';
    }
    if (strpos($src, 'province centroid') !== false) {
        return 'centroid_province';
    }
    if (strpos($src, 'centroid') !== false) {
        return 'centroid_other';
    }

    // GPS device
    if (preg_match('/\bgps\b|\bgarmin\b|\bgpsmap\b|\bapp_gps\b|\bwgs\s*84\b|\betrex\b|\bgeoxh\b|\bgeo 7x\b/i', $src)) {
        return 'gps';
    }

    // Map-based (Google Earth/Maps, online tools)
    if (preg_match('/\bgoogle\b|\bmap\b|\bearth\b|\bnorgeskart\b/i', $src)) {
        return 'map';
    }

    // Has coordinates but source unknown
    if ($src === '' || $src === 'none') {
        return 'unknown';
    }

    // Has some other source description
    return 'other';
}

//----------------------------------------------------------------------------------------

$parquet_glob = ($argc >= 2) ? $argv[1] : 'parquet/*.parquet';

fwrite(STDERR, "Source: $parquet_glob\n");
fwrite(STDERR, "Extracting distinct localities across all snapshots...\n");

// Extract distinct locality combinations across ALL snapshots.
// We use a hash of the location fields as a locality ID since the
// combination of text fields is unwieldy as a primary key.
$sql = "
SELECT DISTINCT
    \"country/ocean\",
    country_iso,
    \"province/state\",
    region,
    sector,
    site,
    site_code,
    coord,
    coord_accuracy,
    coord_source
FROM read_parquet('$parquet_glob')
ORDER BY \"country/ocean\", \"province/state\", site;
";

$fh = duckdb_query_stream($sql);
if (!$fh) {
    fwrite(STDERR, "Failed to query DuckDB\n");
    exit(1);
}

// Output SQL
echo "DROP TABLE IF EXISTS localities;\n";
echo "CREATE TABLE localities (\n";
echo "    locality_hash TEXT PRIMARY KEY,\n";
echo "    country TEXT,\n";
echo "    country_iso TEXT,\n";
echo "    province TEXT,\n";
echo "    region TEXT,\n";
echo "    sector TEXT,\n";
echo "    site TEXT,\n";
echo "    site_code TEXT,\n";
echo "    coord TEXT,\n";
echo "    latitude REAL,\n";
echo "    longitude REAL,\n";
echo "    coord_accuracy TEXT,\n";
echo "    coord_source TEXT,\n";
echo "    geocode_quality TEXT\n";
echo ");\n";
echo "\n";
echo "BEGIN TRANSACTION;\n";

$count = 0;
$quality_counts = array();

while (($line = fgets($fh)) !== false) {
    $line = trim($line);
    if ($line === '') continue;

    $cols = explode("\t", $line);
    if (count($cols) < 10) continue;

    $country       = ($cols[0] !== '' && $cols[0] !== 'None') ? $cols[0] : null;
    $country_iso   = ($cols[1] !== '' && $cols[1] !== 'None') ? $cols[1] : null;
    $province      = ($cols[2] !== '' && $cols[2] !== 'None') ? $cols[2] : null;
    $region        = ($cols[3] !== '' && $cols[3] !== 'None') ? $cols[3] : null;
    $sector        = ($cols[4] !== '' && $cols[4] !== 'None') ? $cols[4] : null;
    $site          = ($cols[5] !== '' && $cols[5] !== 'None') ? $cols[5] : null;
    $site_code     = ($cols[6] !== '' && $cols[6] !== 'None') ? $cols[6] : null;
    $coord         = ($cols[7] !== '' && $cols[7] !== 'None') ? $cols[7] : null;
    $coord_accuracy = ($cols[8] !== '' && $cols[8] !== 'None') ? $cols[8] : null;
    $coord_source  = ($cols[9] !== '' && $cols[9] !== 'None') ? $cols[9] : null;

    // Parse lat/lon from coord string like "[lat, lon]"
    $latitude = null;
    $longitude = null;
    if ($coord !== null && preg_match('/\[\s*(-?[\d.]+)\s*,\s*(-?[\d.]+)\s*\]/', $coord, $m)) {
        $latitude = floatval($m[1]);
        $longitude = floatval($m[2]);
    }

    // Classify geocode quality
    $quality = classify_geocode_quality($coord, $coord_source, $coord_accuracy);

    // Generate a hash for this locality combination
    $hash_input = implode('|', array(
        $country, $country_iso, $province, $region, $sector,
        $site, $site_code, $coord, $coord_accuracy, $coord_source
    ));
    $locality_hash = md5($hash_input);

    // Track quality counts
    if (!isset($quality_counts[$quality])) $quality_counts[$quality] = 0;
    $quality_counts[$quality]++;

    // Escape for SQL
    $esc = function ($v) {
        return ($v !== null) ? "'" . str_replace("'", "''", $v) . "'" : "NULL";
    };

    $lat_sql = ($latitude !== null) ? $latitude : "NULL";
    $lon_sql = ($longitude !== null) ? $longitude : "NULL";

    echo "INSERT OR IGNORE INTO localities VALUES ("
        . "'$locality_hash', "
        . $esc($country) . ", "
        . $esc($country_iso) . ", "
        . $esc($province) . ", "
        . $esc($region) . ", "
        . $esc($sector) . ", "
        . $esc($site) . ", "
        . $esc($site_code) . ", "
        . $esc($coord) . ", "
        . "$lat_sql, $lon_sql, "
        . $esc($coord_accuracy) . ", "
        . $esc($coord_source) . ", "
        . "'$quality'"
        . ");\n";

    $count++;
    if ($count % 100000 == 0) {
        fwrite(STDERR, "  [$count localities processed]\n");
    }
}

echo "COMMIT;\n";
echo "\n";
echo "CREATE INDEX IF NOT EXISTS idx_loc_country ON localities(country);\n";
echo "CREATE INDEX IF NOT EXISTS idx_loc_country_iso ON localities(country_iso);\n";
echo "CREATE INDEX IF NOT EXISTS idx_loc_quality ON localities(geocode_quality);\n";
echo "CREATE INDEX IF NOT EXISTS idx_loc_coord ON localities(latitude, longitude) WHERE latitude IS NOT NULL;\n";

pclose($fh);

fwrite(STDERR, "\nTotal: $count distinct localities\n\n");
arsort($quality_counts);
foreach ($quality_counts as $key => $n) {
    fwrite(STDERR, "  $key: $n\n");
}

?>
