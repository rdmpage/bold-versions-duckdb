<?php

// Change classification functions for BOLD snapshot diffs.
//
// Adapted from bold-versions/changes.php. Classifies changes to
// bin_uri, identification, and identified_by as:
//   - add:     NULL -> value
//   - delete:  value -> NULL
//   - replace: value -> different value (substantive change)
//   - edit:    value -> different value (data cleaning / cosmetic)
//
// "edit" vs "replace" is determined by:
//   - identification: epithet stemming (Taxamatch algorithm)
//   - identified_by:  Levenshtein distance (threshold <= 5)

//----------------------------------------------------------------------------------------
// Taxamatch-style epithet stemming.
//
// doi:10.1186/1471-2105-14-16
//
// Equates Latin gender endings (-a, -us, -um, -is, etc.) by normalizing
// them all to -a. This lets us detect that "nitidus" and "nitidum" are
// the same epithet with different gender agreement.
function stem_epithet($epithet)
{
    $stem = $epithet;
    $matched = '';

    // Try suffixes from longest to shortest to avoid partial matches.

    // 6-letter
    if ($matched == '' && preg_match('/ulatum$/', $epithet)) {
        $matched = 'ulatum';
    }

    // 4-letter
    if ($matched == '' && preg_match('/atum$/', $epithet)) {
        $matched = 'atum';
    }

    // 3-letter
    if ($matched == '' && preg_match('/ata$/', $epithet)) {
        $matched = 'ata';
    }
    if ($matched == '' && preg_match('/lis$/', $epithet)) {
        $matched = 'lis';
    }
    if ($matched == '' && preg_match('/sis$/', $epithet)) {
        $matched = 'sis';
    }
    if ($matched == '' && preg_match('/uis$/', $epithet)) {
        $matched = 'uis';
    }

    // 2-letter
    if ($matched == '' && preg_match('/se$/', $epithet)) {
        $matched = 'se';
    }
    if ($matched == '' && preg_match('/ue$/', $epithet)) {
        $matched = 'ue';
    }
    if ($matched == '' && preg_match('/is$/', $epithet)) {
        $matched = 'is';
    }
    if ($matched == '' && preg_match('/us$/', $epithet)) {
        $matched = 'us';
    }
    if ($matched == '' && preg_match('/ys$/', $epithet)) {
        $matched = 'ys';
    }
    if ($matched == '' && preg_match('/es$/', $epithet)) {
        $matched = 'es';
    }
    if ($matched == '' && preg_match('/um$/', $epithet)) {
        $matched = 'um';
    }
    if ($matched == '' && preg_match('/as$/', $epithet)) {
        $matched = 'as';
    }
    if ($matched == '' && preg_match('/os$/', $epithet)) {
        $matched = 'os';
    }
    if ($matched == '' && preg_match('/le$/', $epithet)) {
        $matched = 'le';
    }

    if ($matched != '') {
        $stem = preg_replace('/' . $matched . '$/', 'a', $epithet);
    } else {
        // Handle -ii -> -i (patronymic normalization)
        if (preg_match('/ii$/', $epithet)) {
            $stem = preg_replace('/ii$/', 'i', $epithet);
        }
    }

    return $stem;
}

//----------------------------------------------------------------------------------------
// Test whether two taxonomic names are plausibly synonyms based on
// shared stemmed epithets. Returns true if the last word (epithet)
// of each name stems to the same form.
//
// Example: "Aus nitidus" and "Bus nitidum" -> true (same epithet)
//          "Aus nitidus" and "Aus albus"   -> false (different epithet)
function possible_synonyms($name1, $name2)
{
    $parts1 = explode(' ', $name1);
    $parts2 = explode(' ', $name2);

    $n1 = count($parts1);
    $n2 = count($parts2);

    if ($n1 >= 2 && $n2 >= 2) {
        $stem1 = stem_epithet($parts1[$n1 - 1]);
        $stem2 = stem_epithet($parts2[$n2 - 1]);
        return strcmp($stem1, $stem2) === 0;
    }

    return false;
}

//----------------------------------------------------------------------------------------
// Parse lat/lon from BOLD's "[lat, lon]" coord string.
// Returns array(lat, lon) or null if unparseable.
function parse_coord($coord)
{
    if ($coord !== null && preg_match('/\[\s*(-?[\d.]+)\s*,\s*(-?[\d.]+)\s*\]/', $coord, $m)) {
        return array(floatval($m[1]), floatval($m[2]));
    }
    return null;
}

//----------------------------------------------------------------------------------------
// Haversine distance between two lat/lon points, in kilometres.
function haversine_km($lat1, $lon1, $lat2, $lon2)
{
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $R * $c;
}

//----------------------------------------------------------------------------------------
// Classify a coordinate change. Returns an action string:
//   'refine coord'  — small shift (< 10 km), likely precision improvement
//   'edit coord'    — moderate shift (10-100 km), likely correction
//   'replace coord' — large shift (> 100 km), likely a different locality
function classify_coord_change($from_coord, $to_coord)
{
    $from_ll = parse_coord($from_coord);
    $to_ll   = parse_coord($to_coord);

    if ($from_ll === null || $to_ll === null) {
        return 'replace coord';
    }

    $dist = haversine_km($from_ll[0], $from_ll[1], $to_ll[0], $to_ll[1]);

    if ($dist < 10) {
        return 'refine coord';
    } elseif ($dist < 100) {
        return 'edit coord';
    } else {
        return 'replace coord';
    }
}

//----------------------------------------------------------------------------------------
// Classify a single field change. Returns an operation array with keys:
//   action, from, to
// or null if no change detected.
//
// $field: 'bin_uri', 'identification', 'identified_by', 'coord',
//         'country/ocean', 'site'
// $from_val and $to_val may be null/empty strings (treated as absent).
function classify_field_change($field, $from_val, $to_val)
{
    // Normalize empty strings and "None" to null
    if ($from_val === '' || $from_val === 'None') $from_val = null;
    if ($to_val === '' || $to_val === 'None') $to_val = null;

    // Normalize coord "[None, None]" to null
    if ($field === 'coord') {
        if ($from_val === '[None, None]' || $from_val === '[, ]') $from_val = null;
        if ($to_val === '[None, None]' || $to_val === '[, ]') $to_val = null;
    }

    // No change
    if ($from_val === $to_val) {
        return null;
    }

    $op = array(
        'field'  => $field,
        'action' => null,
        'from'   => $from_val,
        'to'     => $to_val,
    );

    $have_from = ($from_val !== null);
    $have_to   = ($to_val !== null);

    if ($have_from && $have_to) {
        // Both present but different — is it a substantive replace or a cosmetic edit?
        switch ($field) {
            case 'identification':
                if (possible_synonyms($from_val, $to_val)) {
                    $op['action'] = 'edit identification';
                } else {
                    $op['action'] = 'replace identification';
                }
                break;

            case 'identified_by':
                $d = levenshtein($from_val, $to_val);
                if ($d <= 5) {
                    $op['action'] = 'edit identified_by';
                } else {
                    $op['action'] = 'replace identified_by';
                }
                break;

            case 'bin_uri':
                $op['action'] = 'replace bin';
                break;

            case 'coord':
                $op['action'] = classify_coord_change($from_val, $to_val);
                break;

            case 'country/ocean':
                $op['action'] = 'replace country';
                break;

            case 'site':
                // Use Levenshtein for site name cleanup detection
                $d = levenshtein(
                    substr($from_val, 0, 255),
                    substr($to_val, 0, 255)
                );
                if ($d <= 5) {
                    $op['action'] = 'edit site';
                } else {
                    $op['action'] = 'replace site';
                }
                break;

            default:
                $op['action'] = 'replace ' . $field;
                break;
        }
    } elseif ($have_from && !$have_to) {
        $op['action'] = 'delete ' . $field;
    } elseif (!$have_from && $have_to) {
        $op['action'] = 'add ' . $field;
    }

    return $op;
}

//----------------------------------------------------------------------------------------
// Classify all tracked field changes for a single row (processid + marker_code)
// between two snapshots. Returns an array of operation arrays.
//
// $from_row and $to_row are associative arrays with at least:
//   bin_uri, identification, identified_by, coord, country/ocean, site
function classify_row_changes($processid, $marker_code, $from_ts, $to_ts, $from_row, $to_row)
{
    $operations = array();

    $tracked_fields = array(
        'bin_uri', 'identification', 'identified_by',
        'coord', 'country/ocean', 'site'
    );

    foreach ($tracked_fields as $field) {
        $from_val = isset($from_row[$field]) ? $from_row[$field] : null;
        $to_val   = isset($to_row[$field])   ? $to_row[$field]   : null;

        $op = classify_field_change($field, $from_val, $to_val);
        if ($op !== null) {
            $op['processid']   = $processid;
            $op['marker_code'] = $marker_code;
            $op['from_ts']     = $from_ts;
            $op['to_ts']       = $to_ts;
            $operations[] = $op;
        }
    }

    return $operations;
}

?>
