#!/usr/bin/env bash
set -euo pipefail

IN_DIR="snapshots"
OUT_DIR="parquet"
TMP_DIR="tmp"

mkdir -p "$OUT_DIR" "$TMP_DIR"

for f in "$IN_DIR"/*.tar.gz; do
  [ -e "$f" ] || continue

  base="$(basename "$f" .tar.gz)"          # e.g. BOLD_Public.16-Jan-2026
  datestr="${base#*.}"                      # e.g. 16-Jan-2026

  # Parse to ISO date (YYYY-MM-DD) using macOS/BSD date
  # Force English month parsing just in case your locale isn't English.
  iso="$(LC_ALL=C date -j -f "%d-%b-%Y" "$datestr" "+%F")"

  # Find the first TSV inside the tar.gz (adjust pattern if needed)
  inner="$(tar -tzf "$f" | awk 'tolower($0) ~ /\.tsv$/ {print; exit}')"

  if [[ -z "${inner:-}" ]]; then
    echo "No .tsv found inside: $f" >&2
    continue
  fi

  tmpfile="$TMP_DIR/${base}.tsv"
  outfile="$OUT_DIR/${base}.parquet"

  echo "Converting: $f  (date=$iso, inner=$inner) -> $outfile"

  # Extract the TSV to a temp file (archive remains unchanged)
  tar -xOf "$f" "$inner" > "$tmpfile"

  # Convert to Parquet and add snapshot_ts
  duckdb -c "
    COPY (
      SELECT
        DATE '$iso' AS snapshot_ts,
        *
      FROM read_csv('$tmpfile', delim='\t', header=true, quote='')
    )
    TO '$outfile'
    (FORMAT PARQUET, COMPRESSION ZSTD);
  "

  rm -f "$tmpfile"
done
