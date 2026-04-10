#!/usr/bin/env bash
# Generate column-level diff reports for each consecutive pair of snapshots.
# Outputs one TSV per column per pair in results/column_diffs/.
#
# Usage: ./scripts/run_column_diffs.sh [column1 column2 ...]
#
# If no columns are specified, defaults to: identification bin_uri species
#   identification_rank nuc_md5
#
# Requires: duckdb, macOS/BSD date, Parquet files in parquet/

set -euo pipefail

PARQUET_DIR="parquet"
SQL_TEMPLATE="sql/column_diff.sql"
OUT_DIR="results/column_diffs"

# Default columns to diff
DEFAULT_COLUMNS="identification bin_uri species identification_rank nuc_md5"

if [ $# -gt 0 ]; then
  COLUMNS=("$@")
else
  COLUMNS=($DEFAULT_COLUMNS)
fi

mkdir -p "$OUT_DIR"

# Build parallel arrays of (iso_date, parquet_file), then sort by date
dates=()
files=()

for f in "$PARQUET_DIR"/*.parquet; do
  [ -e "$f" ] || continue
  base="$(basename "$f" .parquet)"
  datestr="${base#*.}"
  iso="$(LC_ALL=C date -j -f "%d-%b-%Y" "$datestr" "+%F")"
  dates+=("$iso")
  files+=("$f")
done

paste <(printf '%s\n' "${dates[@]}") <(printf '%s\n' "${files[@]}") | sort -k1 > /tmp/bold_sorted_pairs.txt

sorted_dates=()
sorted_files=()
while IFS=$'\t' read -r d f; do
  sorted_dates+=("$d")
  sorted_files+=("$f")
done < /tmp/bold_sorted_pairs.txt
rm -f /tmp/bold_sorted_pairs.txt

n=${#sorted_dates[@]}
if [ "$n" -lt 2 ]; then
  echo "Need at least 2 parquet files to compare." >&2
  exit 1
fi

echo "Snapshots: $n, Columns: ${COLUMNS[*]}"

i=0
while [ $i -lt $((n - 1)) ]; do
  from_date="${sorted_dates[$i]}"
  to_date="${sorted_dates[$((i + 1))]}"
  from_file="${sorted_files[$i]}"
  to_file="${sorted_files[$((i + 1))]}"

  for col in "${COLUMNS[@]}"; do
    outfile="$OUT_DIR/${col}_${from_date}_to_${to_date}.tsv"
    echo "  $col: $from_date -> $to_date"

    # Substitute __COLUMN__ placeholder with actual column name
    sql=$(sed "s/__COLUMN__/$col/g" "$SQL_TEMPLATE")

    duckdb -c "
      SET VARIABLE from_file = '$from_file';
      SET VARIABLE to_file   = '$to_file';
      SET VARIABLE from_ts   = '$from_date';
      SET VARIABLE to_ts     = '$to_date';
      COPY (
        $sql
      ) TO '$outfile' (FORMAT CSV, DELIMITER '\t', HEADER);
    "
  done

  i=$((i + 1))
done

echo "Done. Results in $OUT_DIR/"
