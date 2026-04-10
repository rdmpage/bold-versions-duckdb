#!/usr/bin/env bash
# Generate a summary of row counts, processid adds/deletes, and BIN
# adds/deletes for each consecutive pair of snapshots.
#
# Usage: ./scripts/run_snapshot_summary.sh
#
# Output: results/snapshot_summary.tsv

set -euo pipefail

PARQUET_DIR="parquet"
SQL_FILE="sql/snapshot_summary.sql"
OUT_FILE="results/snapshot_summary.tsv"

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
  echo "Need at least 2 parquet files." >&2
  exit 1
fi

echo "Found $n snapshots, comparing $((n - 1)) pairs."

# Write header
printf "from_ts\tto_ts\tfrom_rows\tto_rows\tfrom_processids\tto_processids\tpids_added\tpids_deleted\tfrom_bins\tto_bins\tbins_added\tbins_deleted\n" > "$OUT_FILE"

i=0
while [ $i -lt $((n - 1)) ]; do
  from_date="${sorted_dates[$i]}"
  to_date="${sorted_dates[$((i + 1))]}"
  from_file="${sorted_files[$i]}"
  to_file="${sorted_files[$((i + 1))]}"

  echo "  $from_date -> $to_date"

  duckdb -noheader -csv -separator '	' -c "
    SET VARIABLE from_file = '$from_file';
    SET VARIABLE to_file   = '$to_file';
    SET VARIABLE from_ts   = '$from_date';
    SET VARIABLE to_ts     = '$to_date';
    $(cat "$SQL_FILE")
  " >> "$OUT_FILE"

  i=$((i + 1))
done

echo ""
echo "Done. Results in $OUT_FILE"
echo ""

# Print a readable summary
column -t -s $'\t' "$OUT_FILE"
