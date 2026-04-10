#!/usr/bin/env bash
# Generate a summary of added/deleted/updated barcodes for each consecutive
# pair of snapshots. Outputs results/pairwise_summary.tsv.
#
# Usage: ./scripts/run_pairwise_stats.sh
#
# Requires: duckdb, macOS/BSD date, Parquet files in parquet/

set -euo pipefail

PARQUET_DIR="parquet"
SQL_FILE="sql/pairwise_stats.sql"
OUT_FILE="results/pairwise_summary.tsv"

mkdir -p results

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

# Sort by date using a temp file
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

echo "Found $n snapshots, will compare $((n - 1)) pairs."

# Write header
printf "from_ts\tto_ts\tfrom_rows\tto_rows\tdeleted\tadded\tupdated\n" > "$OUT_FILE"

i=0
while [ $i -lt $((n - 1)) ]; do
  from_date="${sorted_dates[$i]}"
  to_date="${sorted_dates[$((i + 1))]}"
  from_file="${sorted_files[$i]}"
  to_file="${sorted_files[$((i + 1))]}"

  echo "Comparing: $from_date -> $to_date"

  duckdb -noheader -csv -separator '	' -c "
    SET VARIABLE from_file = '$from_file';
    SET VARIABLE to_file   = '$to_file';
    SET VARIABLE from_ts   = '$from_date';
    SET VARIABLE to_ts     = '$to_date';
    $(cat "$SQL_FILE")
  " >> "$OUT_FILE"

  i=$((i + 1))
done

echo "Done. Results in $OUT_FILE"
