# BOLD data packages

## Packages

The latest and second latest packages have DOIs 10.5883/DP-Latest and 10.5883/DP-SecondLatest.

Data is licensed as CC-BY-SA.


| Date | DOI | Filename | Notes
|--|--|--|--|
| 16-JAN-2026 | | BOLD_Public.16-Jan-2026.tar.gz | “latest” |
| 2025 | | | |
| 26-Dec-2025 | 10.5883/DP-BOLD_Public.26-Dec-2025 | BOLD_Public.26-Dec-2025.tar.gz |  |
| 26-SEP-2025 | 10.5883/DP-BOLD_Public.26-Sep-2025 | BOLD_Public.26-Sep-2025.tar.gz | |
| 27-Jun-2025 | 10.5883/DP-BOLD_Public.27-Jun-2025 | BOLD_Public.27-Jun-2025.tar.gz |  |
| 28-Mar-2025 | 10.5883/DP-BOLD_Public.28-Mar-2025 | BOLD_Public.28-Mar-2025.tar.gz | https://bench.boldsystems.org/index.php/API_Datapackage?id=BOLD_Public.28-Mar-2025&uid=1699c6f9b69169 |
| 2024 | | | |
| 27-Dec-2024 | 10.5883/DP-BOLD_Public.27-Dec-2024 | BOLD_Public.27-Dec-2024.tar.gz | |
|20-Dec-2024| - |BOLD_Public.20-Dec-2024.tar.gz| |
|13-Dec-2024| - |BOLD_Public.13-Dec-2024.tar.gz| |
|06-Dec-2024| - |BOLD_Public.06-Dec-2024.tar.gz| |
|27-Sep-2024| 10.5883/DP-BOLD_Public.27-Sep-2024 |BOLD_Public.27-Sep-2024.tar.gz| |
|06-Sep-2024| - |BOLD_Public.06-Sep-2024.tar.gz| BOLD-View built on this |
|19-Jul-2024| 10.5883/DP-BOLD_Public.19-Jul-2024 |BOLD_Public.19-Jul-2024.tar.gz| |
|29-Mar-2024| 10.5883/DP-BOLD_Public.29-Mar-2024 |BOLD_Public.29-Mar-2024.tar.gz| |
| 2023 | | | |
|29-Dec-2023|10.5883/DP-BOLD_Public.29-Dec-2023 |BOLD_Public.29-Dec-2023.tar.gz| |
|29-Sep-2023| 10.5883/DP-BOLD_Public.29-Sep-2023 |BOLD_Public.29-Sep-2023.tar.gz| |
|30-Jun-2023| 10.5883/DP-BOLD_Public.30-Jun-2023 |BOLD_Public.30-Jun-2023.tar.gz| |
|31-Mar-2023| 10.5883/DP-BOLD_Public.31-Mar-2023 |BOLD_Public.31-Mar-2023.tar.gz| |
| 2022 | | | |
|30-Dec-2022| 10.5883/DP-BOLD_Public.30-Dec-2022|BOLD_Public.30-Dec-2022.tar.gz| |
|28-Sep-2022| 10.5883/DP-BOLD_Public.28-Sep-2022 |BOLD_Public.28-Sep-2022.tar.gz| |
|06-Jul-2022| 10.5883/DP-BOLD_Public.06-Jul-2022 |BOLD_Public.06-Jul-2022.tar.gz| |
|30-Mar-2022| 10.5883/DP-BOLD_Public.30-Mar-2022 |BOLD_Public.30-Mar-2022.tar.gz| |

## Convert to parquet

```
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
```

### Problems

Got the error below from one file, fixed this by adding `, quote=''` to `read_csv`.

```
Converting: snapshots/BOLD_Public.29-Dec-2023.tar.gz  (date=2023-12-29, inner=BOLD_Public.29-Dec-2023.tsv) -> parquet/BOLD_Public.29-Dec-2023.parquet
Invalid Input Error:
CSV Error on Line: 139644
Original Line: ABGYD720-06	ROM 109135	F40681	109135	ABGYD720-06.COI-5P	303087	None	BOLD:AAA0874	2010-07-15	MAMM	Royal Ontario Museum	34051	Artibeus lituratus	speciesAnimalia	Chordata	Mammalia	Chiroptera	Phyllostomidae	Stenodermatinae	None	ArtibeuArtibeus lituratus	None	Olfers, 1818		None		None		None	M	None	None	None	None	None	None	Lim, BK; Scully, WMR; Arjoon, JD; Jafferally, DM	1997-11-12	None	None	None	None	557	Guyana	GY	Potaro-Siparuni		'S' Falls, Siparuni River, 50 Km Wsw Of Kurupukari, Iwokrama Reserve		None	[4.533, -59.083]	None	None	None	None	None	None	None	None	ACTTTATACCTATTATTTGGTGCTTGAGCAGGTATGGTAGGTACTGCACTAAGTCTCCTTATTCGTGCAGAACTTGGCCAACCTGGGGCCCTATTAGGTGATGATCAAATCTATAACGTAATCGTAACAGCTCATGCCTTCGTAATAATTTTCTTTATAGTAATGCCTATTATAATTGGGGGATTCGGTAATTGATTAGTACCACTAATAATTGGCGCACCCGATATAGCATTCCCACGAATAAACAATATAAGCTTCTGACTTCTCCCACCTTCCTTCCTACTTTTACTTGCTTCCTCTACAGTTGAAGCTGGCGTTGGAACAGGTTGAACCGTATACCCACCACTAGCTGGAAATCTAGCACATGCTGGAGCTTCAGTTGACCTAGCTATTTTCTCTCTTCACCTAGCCGGAGTTTCGTCAATCCTCGGAGCTATTAATTTTATTACTACAATTATTAATATAAAACCACCTGCCCTCTCTCAATATCAAACACCCTTATTTGTCTGATCCGTTTTAATCACTGCCGTCCTATTACTCCTGTCTCTTCCTGTTTTAGCAGCAGGTATTACTATACTCCTAACAGACCGAAACCTTAATACTACATTCTTTGACCCAGCTGGAGGAGGAGACCCTATTTTATATCAACACTTATTC	657	JF452584	None	COI-5P			Centre for Biodiversity Genomics	2007-02-27	['BCDR', 'DS-MOB113', 'DS-BDOB', 'DS-EBACMAMM', 'DS-MAM18', 'DS-ACTI1234', 'DS-MAMA4444']
Value with unterminated quote found.

Possible fixes:
* Disable the parser's strict mode (strict_mode=false) to allow reading rows that do not comply with the CSV standard.
* Enable ignore errors (ignore_errors=true) to skip this row
* Set quote to empty or to a different value (e.g., quote='')

  file = tmp/BOLD_Public.29-Dec-2023.tsv
  delimiter = 	 (Set By User)
  quote = ' (Auto-Detected)
  escape = ' (Auto-Detected)
  new_line = \n (Auto-Detected)
  header = true (Set By User)
  skip_rows = 0 (Auto-Detected)
  comment = (empty) (Auto-Detected)
  strict_mode = true (Auto-Detected)
  date_format =  (Auto-Detected)
  timestamp_format =  (Auto-Detected)
  null_padding = 0
  sample_size = 20480
  ignore_errors = false
  all_varchar = 0

```

## Analysis

```
duckdb versions.duckdb
```

```
CREATE VIEW snaps AS
  SELECT *
  FROM read_parquet('parquet/*.parquet');
```

```
 SELECT
    min(snapshot_ts) AS first_snapshot,
    max(snapshot_ts) AS last_snapshot,
    count(DISTINCT snapshot_ts) AS snapshot_count
  FROM snaps;
┌────────────────┬───────────────┬────────────────┐
│ first_snapshot │ last_snapshot │ snapshot_count │
│      date      │     date      │     int64      │
├────────────────┼───────────────┼────────────────┤
│ 2022-07-06     │ 2026-01-16    │       15       │
└────────────────┴───────────────┴────────────────┘
```

History of a process:

```
SELECT bin_uri, identification, snapshot_ts
  FROM snaps
  WHERE processid = 'ASQSQ702-10'
  ORDER BY snapshot_ts;
```

History of a BIN

```
SELECT processid, identification, snapshot_ts
  FROM snaps
  WHERE bin_uri='BOLD:AAH8705'
  ORDER BY snapshot_ts;
```

### Get counts of added and deleted barcodes between snapshots


```
WITH params AS (
  SELECT
    DATE '2022-07-06' AS from_ts,
    DATE '2026-01-16' AS to_ts
),
from_keys AS (
  SELECT processid, marker_code
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
  GROUP BY processid, marker_code
),
to_keys AS (
  SELECT processid, marker_code
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
  GROUP BY processid, marker_code
)
SELECT
  params.from_ts,
  params.to_ts,

  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.from_ts) AS from_rows,
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.to_ts)   AS to_rows,

  (SELECT COUNT(*)
   FROM from_keys f
   LEFT JOIN to_keys t USING (processid, marker_code)
   WHERE t.processid IS NULL) AS deleted_barcodes,

  (SELECT COUNT(*)
   FROM to_keys t
   LEFT JOIN from_keys f USING (processid, marker_code)
   WHERE f.processid IS NULL) AS added_barcodes
FROM params;
```

### Get counts of BINs changed

06-Sep-2024

```
WITH params AS (
  SELECT
    DATE '2024-09-06' AS from_ts,
    DATE '2026-01-16' AS to_ts
),
from_bins AS (
  SELECT bin_uri
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
    AND bin_uri IS NOT NULL
  GROUP BY bin_uri
),
to_bins AS (
  SELECT bin_uri
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
    AND bin_uri IS NOT NULL
  GROUP BY bin_uri
)
SELECT
  params.from_ts,
  params.to_ts,

  -- total rows
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.from_ts) AS from_rows,
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.to_ts)   AS to_rows,

  -- distinct BINs (handy context)
  (SELECT COUNT(*) FROM from_bins) AS from_distinct_bins,
  (SELECT COUNT(*) FROM to_bins)   AS to_distinct_bins,

  -- deleted BINs
  (SELECT COUNT(*)
   FROM from_bins f
   LEFT JOIN to_bins t USING (bin_uri)
   WHERE t.bin_uri IS NULL) AS deleted_bins,

  -- added BINs
  (SELECT COUNT(*)
   FROM to_bins t
   LEFT JOIN from_bins f USING (bin_uri)
   WHERE f.bin_uri IS NULL) AS added_bins
FROM params;
```

### List deleted BINs

```
WITH params AS (
  SELECT
    DATE '2024-09-06' AS from_ts,
    DATE '2026-01-16' AS to_ts
),
from_bins AS (
  SELECT bin_uri
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
    AND bin_uri IS NOT NULL
  GROUP BY bin_uri
),
to_bins AS (
  SELECT bin_uri
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
    AND bin_uri IS NOT NULL
  GROUP BY bin_uri
)
SELECT f.bin_uri
FROM from_bins f
LEFT JOIN to_bins t USING (bin_uri)
WHERE t.bin_uri IS NULL
ORDER BY f.bin_uri;  
``` 

### Get list of distinct taxonomic names

```
COPY (
    SELECT DISTINCT
      kingdom,
      identification,
      identification_rank
    FROM read_parquet('parquet/*.parquet')
    WHERE snapshot_ts = DATE '2026-01-16'
    ORDER BY kingdom, identification, identification_rank
  )
  TO 'identifications_2026-01-16.tsv'
  (FORMAT CSV, DELIMITER '\t', HEADER);
```



