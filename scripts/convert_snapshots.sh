#!/usr/bin/env bash
# Convert BOLD snapshot tar.gz archives to Parquet files.
#
# For each tar.gz in snapshots/, extracts the TSV, converts to Parquet via
# DuckDB with: snapshot_ts (date), nuc excluded (replaced by nuc_md5),
# and a row_hash (md5 of all non-key columns) for change detection.
#
# Handles schema differences across snapshots: some have sovereign_inst,
# realm, biome, ecoregion; others have taxon_name, taxon_rank instead.
# All output Parquet files use the same superset schema (missing cols = NULL).
#
# Usage: ./scripts/convert_snapshots.sh
#
# Requires: duckdb, macOS/BSD date

set -euo pipefail

IN_DIR="snapshots"
OUT_DIR="parquet"
TMP_DIR="tmp"

mkdir -p "$OUT_DIR" "$TMP_DIR"

# The superset of all output columns (excluding processid, marker_code, nuc)
# in a fixed order. This is the canonical schema for all Parquet files.
# Columns that don't exist in a given snapshot will be NULL.

for f in "$IN_DIR"/*.tar.gz; do
  [ -e "$f" ] || continue

  base="$(basename "$f" .tar.gz)"
  datestr="${base#*.}"
  outfile="$OUT_DIR/${base}.parquet"

  # Skip if already converted
  if [ -f "$outfile" ]; then
    echo "Skipping (already exists): $outfile"
    continue
  fi

  # Parse to ISO date
  iso="$(LC_ALL=C date -j -f "%d-%b-%Y" "$datestr" "+%F")"

  # Find the TSV inside the tar.gz
  inner="$(tar -tzf "$f" | awk 'tolower($0) ~ /\.tsv$/ {print; exit}')"
  if [[ -z "${inner:-}" ]]; then
    echo "No .tsv found inside: $f" >&2
    continue
  fi

  tmpfile="$TMP_DIR/${base}.tsv"
  echo "Converting: $f  (date=$iso) -> $outfile"
  tar -xOf "$f" "$inner" > "$tmpfile"

  # Detect which columns are present in this TSV
  header="$(head -1 "$tmpfile")"
  has_col() { echo "$header" | tr '\t' '\n' | grep -qx "$1"; }

  # Build column expressions for variant columns.
  # _sel = for SELECT (with AS alias), _val = for hash (value only)
  if has_col "sovereign_inst"; then
    sovereign_inst_sel="sovereign_inst"
    sovereign_inst_val="sovereign_inst"
  else
    sovereign_inst_sel="NULL AS sovereign_inst"
    sovereign_inst_val="NULL"
  fi

  if has_col "taxon_name"; then
    taxon_name_sel="taxon_name"
    taxon_name_val="taxon_name"
    taxon_rank_sel="taxon_rank"
    taxon_rank_val="taxon_rank"
  else
    taxon_name_sel="NULL AS taxon_name"
    taxon_name_val="NULL"
    taxon_rank_sel="NULL AS taxon_rank"
    taxon_rank_val="NULL"
  fi

  # Build unified identification and identification_rank expressions.
  #
  # The identification column may be: present and populated, present but
  # empty, or absent entirely. Same for taxon_name. We use a COALESCE
  # chain that tries identification, taxon_name, then constructs from
  # the lowest populated taxonomic rank column.
  # "None" string values in the TSV are treated as absent via NULLIF.

  # The _from_ranks expressions construct identification/rank from the
  # taxonomy hierarchy. These are always the same regardless of schema.
  id_from_ranks="CASE
      WHEN NULLIF(subspecies, 'None') IS NOT NULL THEN subspecies
      WHEN NULLIF(species, 'None') IS NOT NULL THEN species
      WHEN NULLIF(genus, 'None') IS NOT NULL THEN genus
      WHEN NULLIF(tribe, 'None') IS NOT NULL THEN tribe
      WHEN NULLIF(subfamily, 'None') IS NOT NULL THEN subfamily
      WHEN NULLIF(family, 'None') IS NOT NULL THEN family
      WHEN NULLIF(\"order\", 'None') IS NOT NULL THEN \"order\"
      WHEN NULLIF(class, 'None') IS NOT NULL THEN class
      WHEN NULLIF(phylum, 'None') IS NOT NULL THEN phylum
      WHEN NULLIF(kingdom, 'None') IS NOT NULL THEN kingdom
      ELSE NULL
    END"

  rank_from_ranks="CASE
      WHEN NULLIF(subspecies, 'None') IS NOT NULL THEN 'subspecies'
      WHEN NULLIF(species, 'None') IS NOT NULL THEN 'species'
      WHEN NULLIF(genus, 'None') IS NOT NULL THEN 'genus'
      WHEN NULLIF(tribe, 'None') IS NOT NULL THEN 'tribe'
      WHEN NULLIF(subfamily, 'None') IS NOT NULL THEN 'subfamily'
      WHEN NULLIF(family, 'None') IS NOT NULL THEN 'family'
      WHEN NULLIF(\"order\", 'None') IS NOT NULL THEN 'order'
      WHEN NULLIF(class, 'None') IS NOT NULL THEN 'class'
      WHEN NULLIF(phylum, 'None') IS NOT NULL THEN 'phylum'
      WHEN NULLIF(kingdom, 'None') IS NOT NULL THEN 'kingdom'
      ELSE NULL
    END"

  # Build the COALESCE chain based on which columns are available
  if has_col "identification" && has_col "taxon_name"; then
    unified_id_val="COALESCE(NULLIF(identification, 'None'), NULLIF(taxon_name, 'None'), $id_from_ranks)"
    unified_rank_val="COALESCE(NULLIF(identification_rank, 'None'), NULLIF(taxon_rank, 'None'), $rank_from_ranks)"
  elif has_col "identification"; then
    unified_id_val="COALESCE(NULLIF(identification, 'None'), $id_from_ranks)"
    unified_rank_val="COALESCE(NULLIF(identification_rank, 'None'), $rank_from_ranks)"
  elif has_col "taxon_name"; then
    unified_id_val="COALESCE(NULLIF(taxon_name, 'None'), $id_from_ranks)"
    unified_rank_val="COALESCE(NULLIF(taxon_rank, 'None'), $rank_from_ranks)"
  else
    unified_id_val="$id_from_ranks"
    unified_rank_val="$rank_from_ranks"
  fi

  unified_id_sel="$unified_id_val AS identification"
  unified_rank_sel="$unified_rank_val AS identification_rank"

  if has_col "realm"; then
    realm_sel="realm"
    realm_val="realm"
    biome_sel="biome"
    biome_val="biome"
    ecoregion_sel="ecoregion"
    ecoregion_val="ecoregion"
  else
    realm_sel="NULL AS realm"
    realm_val="NULL"
    biome_sel="NULL AS biome"
    biome_val="NULL"
    ecoregion_sel="NULL AS ecoregion"
    ecoregion_val="NULL"
  fi

  # Convert to Parquet with canonical schema
  # All non-key, non-nuc columns in fixed order, plus nuc_md5 and row_hash
  duckdb -c "
    COPY (
      SELECT
        DATE '$iso' AS snapshot_ts,
        processid,
        marker_code,
        sampleid,
        fieldid,
        museumid,
        record_id,
        specimenid,
        processid_minted_date,
        bin_uri,
        bin_created_date,
        collection_code,
        inst,
        $sovereign_inst_sel,
        taxid,
        kingdom,
        phylum,
        class,
        \"order\",
        family,
        subfamily,
        tribe,
        genus,
        species,
        subspecies,
        species_reference,
        $unified_id_sel,
        identification_method,
        $unified_rank_sel,
        $taxon_name_sel,
        $taxon_rank_sel,
        identified_by,
        identifier_email,
        taxonomy_notes,
        sex,
        reproduction,
        life_stage,
        short_note,
        notes,
        voucher_type,
        tissue_type,
        specimen_linkout,
        associated_specimens,
        associated_taxa,
        collectors,
        collection_date_start,
        collection_date_end,
        collection_event_id,
        collection_time,
        collection_notes,
        geoid,
        \"country/ocean\",
        country_iso,
        \"province/state\",
        region,
        sector,
        site,
        site_code,
        coord,
        coord_accuracy,
        coord_source,
        elev,
        elev_accuracy,
        depth,
        depth_accuracy,
        habitat,
        $realm_sel,
        $biome_sel,
        $ecoregion_sel,
        sampling_protocol,
        nuc_basecount,
        insdc_acs,
        funding_src,
        primers_forward,
        primers_reverse,
        sequence_run_site,
        sequence_upload_date,
        bold_recordset_code_arr,
        md5(COALESCE(nuc, '')) AS nuc_md5,
        md5(CONCAT_WS('|',
          COALESCE(CAST(sampleid AS VARCHAR), ''),
          COALESCE(CAST(fieldid AS VARCHAR), ''),
          COALESCE(CAST(museumid AS VARCHAR), ''),
          COALESCE(CAST(record_id AS VARCHAR), ''),
          COALESCE(CAST(specimenid AS VARCHAR), ''),
          COALESCE(CAST(processid_minted_date AS VARCHAR), ''),
          COALESCE(CAST(bin_uri AS VARCHAR), ''),
          COALESCE(CAST(bin_created_date AS VARCHAR), ''),
          COALESCE(CAST(collection_code AS VARCHAR), ''),
          COALESCE(CAST(inst AS VARCHAR), ''),
          COALESCE(CAST($sovereign_inst_val AS VARCHAR), ''),
          COALESCE(CAST(taxid AS VARCHAR), ''),
          COALESCE(CAST(kingdom AS VARCHAR), ''),
          COALESCE(CAST(phylum AS VARCHAR), ''),
          COALESCE(CAST(class AS VARCHAR), ''),
          COALESCE(CAST(\"order\" AS VARCHAR), ''),
          COALESCE(CAST(family AS VARCHAR), ''),
          COALESCE(CAST(subfamily AS VARCHAR), ''),
          COALESCE(CAST(tribe AS VARCHAR), ''),
          COALESCE(CAST(genus AS VARCHAR), ''),
          COALESCE(CAST(species AS VARCHAR), ''),
          COALESCE(CAST(subspecies AS VARCHAR), ''),
          COALESCE(CAST(species_reference AS VARCHAR), ''),
          COALESCE(CAST(($unified_id_val) AS VARCHAR), ''),
          COALESCE(CAST(identification_method AS VARCHAR), ''),
          COALESCE(CAST(($unified_rank_val) AS VARCHAR), ''),
          COALESCE(CAST($taxon_name_val AS VARCHAR), ''),
          COALESCE(CAST($taxon_rank_val AS VARCHAR), ''),
          COALESCE(CAST(identified_by AS VARCHAR), ''),
          COALESCE(CAST(identifier_email AS VARCHAR), ''),
          COALESCE(CAST(taxonomy_notes AS VARCHAR), ''),
          COALESCE(CAST(sex AS VARCHAR), ''),
          COALESCE(CAST(reproduction AS VARCHAR), ''),
          COALESCE(CAST(life_stage AS VARCHAR), ''),
          COALESCE(CAST(short_note AS VARCHAR), ''),
          COALESCE(CAST(notes AS VARCHAR), ''),
          COALESCE(CAST(voucher_type AS VARCHAR), ''),
          COALESCE(CAST(tissue_type AS VARCHAR), ''),
          COALESCE(CAST(specimen_linkout AS VARCHAR), ''),
          COALESCE(CAST(associated_specimens AS VARCHAR), ''),
          COALESCE(CAST(associated_taxa AS VARCHAR), ''),
          COALESCE(CAST(collectors AS VARCHAR), ''),
          COALESCE(CAST(collection_date_start AS VARCHAR), ''),
          COALESCE(CAST(collection_date_end AS VARCHAR), ''),
          COALESCE(CAST(collection_event_id AS VARCHAR), ''),
          COALESCE(CAST(collection_time AS VARCHAR), ''),
          COALESCE(CAST(collection_notes AS VARCHAR), ''),
          COALESCE(CAST(geoid AS VARCHAR), ''),
          COALESCE(CAST(\"country/ocean\" AS VARCHAR), ''),
          COALESCE(CAST(country_iso AS VARCHAR), ''),
          COALESCE(CAST(\"province/state\" AS VARCHAR), ''),
          COALESCE(CAST(region AS VARCHAR), ''),
          COALESCE(CAST(sector AS VARCHAR), ''),
          COALESCE(CAST(site AS VARCHAR), ''),
          COALESCE(CAST(site_code AS VARCHAR), ''),
          COALESCE(CAST(coord AS VARCHAR), ''),
          COALESCE(CAST(coord_accuracy AS VARCHAR), ''),
          COALESCE(CAST(coord_source AS VARCHAR), ''),
          COALESCE(CAST(elev AS VARCHAR), ''),
          COALESCE(CAST(elev_accuracy AS VARCHAR), ''),
          COALESCE(CAST(depth AS VARCHAR), ''),
          COALESCE(CAST(depth_accuracy AS VARCHAR), ''),
          COALESCE(CAST(habitat AS VARCHAR), ''),
          COALESCE(CAST($realm_val AS VARCHAR), ''),
          COALESCE(CAST($biome_val AS VARCHAR), ''),
          COALESCE(CAST($ecoregion_val AS VARCHAR), ''),
          COALESCE(CAST(sampling_protocol AS VARCHAR), ''),
          COALESCE(CAST(nuc_basecount AS VARCHAR), ''),
          COALESCE(CAST(insdc_acs AS VARCHAR), ''),
          COALESCE(CAST(funding_src AS VARCHAR), ''),
          COALESCE(CAST(primers_forward AS VARCHAR), ''),
          COALESCE(CAST(primers_reverse AS VARCHAR), ''),
          COALESCE(CAST(sequence_run_site AS VARCHAR), ''),
          COALESCE(CAST(sequence_upload_date AS VARCHAR), ''),
          COALESCE(CAST(bold_recordset_code_arr AS VARCHAR), ''),
          COALESCE(md5(COALESCE(nuc, '')), '')
        )) AS row_hash
      FROM read_csv('$tmpfile', delim='\t', header=true, quote='', strict_mode=false)
    )
    TO '$outfile'
    (FORMAT PARQUET, COMPRESSION ZSTD);
  "

  rm -f "$tmpfile"
  echo "  Done: $outfile"
done

echo "All conversions complete."
