# ChatGPT Conversation: BOLD Snapshots with DuckDB



## User

I have 20 TSV files that represent difefrent snapshots of the same dataset as it changes over time. Individual calls can change, and new rows can be added. I want to query across all these snapshots to find what has changed and when. Would DuckDB be a good database for this?

####


## ChatGPT

Yes — DuckDB is a very good fit for this use case, especially if your “snapshots” are files on disk (TSV/CSV/Parquet) and you mostly want analytical queries like “what changed between snapshots?”, “when did this value first/last appear?”, “show me the history of a row/ID”, etc.

### Why DuckDB fits well

- **Reads TSV files directly** without loading into a server database first. You can query many files as if they were tables.

- **Great for “file-as-table” analytics**: fast scans, vectorized execution, good joins/aggregations.

- **No server to run** (it’s an embedded DB). Nice for local analysis, scripts, notebooks, CI jobs.

- **Easy to scale up** later: if you convert your TSVs to Parquet once, queries usually get much faster and cheaper.

### The one requirement: you need a stable key

To meaningfully detect changes, you need some notion of identity:

- ideally a primary key column like `call_id`, `record_id`, etc.

- if you don’t have one, you can create a **surrogate key** (e.g., hashing a subset of columns), but be careful: if the columns used to hash can change, the “identity” will appear to disappear/reappear.

### Typical pattern in DuckDB

1. Treat each snapshot file as a table and attach a `snapshot_ts` (or snapshot name/order).

2. Union all snapshots into one “history” view/table.

3. Compare rows per key over ordered snapshots.

You can do this entirely in SQL.

**Conceptually:**

- **New rows**: key appears in snapshot N but not in snapshot N-1

- **Deleted rows**: key appears in snapshot N-1 but not in snapshot N

- **Changed rows**: key exists in both, but one or more non-key columns differ

### DuckDB is especially good if…

- 20 snapshots is not huge, and even hundreds are fine.

- You want to iterate quickly, write SQL, and avoid standing up Postgres/BigQuery/etc.

- You’re okay with “append + query” style rather than transactional updates.

### When DuckDB might *not* be the best choice

Consider something else if:

- You need **concurrent writes/users** (DuckDB isn’t meant as a multi-user server).

- You need **high-frequency incremental updates** and OLTP-style patterns.

- You want built-in “time travel” semantics like Delta Lake/Iceberg/Hudi (though you can still *analyze* those with DuckDB too).

### A practical recommendation

- Start with DuckDB querying the TSVs.

- If it’s slow or you’ll do this repeatedly, do a one-time conversion:

  - TSV → **Parquet** per snapshot (or one partitioned Parquet dataset)

  - Then query Parquet going forward.

This usually gives the best of both worlds: easy ingestion + fast querying.


If you tell me:

1. what column uniquely identifies a “call/row”, and

2. whether “changes” means *any column change* or a specific subset,

I can sketch the exact DuckDB SQL pattern to produce a table like: `key, column, old_value, new_value, snapshot_ts`.

####



## User

Each table has a column called processid, a combination of processid and marker column is unique. Each table has at least 15 million rows.

####


## ChatGPT

That key is perfect for doing “row history” work in DuckDB: treat **(processid, marker)** as the identity, then track how the *rest* of the row changes over snapshot time.

The main thing: **15M rows × 20 snapshots = ~300M rows**. DuckDB can handle that, but **TSV is the bottleneck**. You’ll *want* to convert to a columnar format (Parquet) and ideally persist a “history table” once, then query it repeatedly.

## Is DuckDB still a good choice here?

Yes, **if your workload is analytical** (diffs, counts, timelines) and you’re okay with an embedded DB (single-writer, not a multi-user server). DuckDB is excellent at big scans/joins/aggregations, and 300M rows is in-range on a decent machine **as long as you avoid re-parsing TSV every time**.

## What I’d do (practical plan)

### 1) Convert each TSV snapshot → Parquet and add a snapshot column

TSV parsing 20×15M repeatedly will be painful. Convert once, then you can iterate fast.

- Add `snapshot` (date, sequence number, or derived from filename).

- Store each snapshot as its own Parquet file, or partitioned by `snapshot`.

### 2) (Optional but usually huge win) Compute a `row_hash` of non-key columns

This turns “did anything change?” into a cheap integer comparison instead of comparing many columns.

- `key = (processid, marker)`

- `row_hash = hash(all_non_key_columns…)`

### 3) Query changes with window functions

Once you have `(snapshot, processid, marker, row_hash, …maybe columns…)` you can detect:

- **first appearance** (new row)

- **change events** (hash differs from previous snapshot where it existed)

- **disappearance** (row existed in snapshot N but not in N+1)

## Example SQL pattern (hash-based change detection)

Assume you have a table/view `history` with columns:

`snapshot, processid, marker, row_hash`

```sql
WITH ordered AS (
  SELECT
    snapshot,
    processid,
    marker,
    row_hash,
    LAG(row_hash) OVER (
      PARTITION BY processid, marker
      ORDER BY snapshot
    ) AS prev_hash
  FROM history
)
SELECT *
FROM ordered
WHERE prev_hash IS NULL          -- first time we see the row (new)
   OR row_hash <> prev_hash;     -- changed since last seen
```

That gives you **“when did this row first appear or change?”**.

### Detect deletions (row disappears between consecutive snapshots)

For deletions you usually compare adjacent snapshots. One common pattern is to build a “presence” table and use `LEAD()` over snapshots (or do an anti-join between snapshot N and N+1). Conceptually:

- A row is “deleted at snapshot N+1” if it exists at N but not at N+1.

(Implementation depends on whether every snapshot is a complete snapshot or sometimes partial.)

## Performance notes for your scale (important)

- **Don’t run everything directly from TSV** for repeated analysis. Convert to Parquet.

- **Keep snapshots as separate Parquet files** and query them with globbing, or load into a single DuckDB table with a `snapshot` column.

- DuckDB doesn’t rely on traditional indexes like Postgres; performance comes from:

  - columnar storage (Parquet),

  - good join plans,

  - optionally ordering/sorting by `(processid, marker)` when you materialize.

- If you’re memory-limited, DuckDB can spill to disk; set a temp directory and a memory limit in your session.

## When you might choose something else

- If multiple people/processes need to query simultaneously and write results: consider Postgres/ClickHouse/BigQuery.

- If you want built-in versioning/time travel semantics with massive datasets and distributed compute: Delta/Iceberg/Spark ecosystem.


If you tell me:

1. are snapshots **full snapshots** (complete dataset each time) or **incremental extracts**, and

2. whether you want a **column-level diff** (which column changed to what), not just “row changed”,

…I can give you the exact DuckDB schema + SQL to produce a change-log table like:

`processid, marker, snapshot, change_type, column, old_value, new_value`.

####



## User

Each snapshot is complete and the snapshot file name includes a timestamp. Each successive snapshot will be larger as more data is added.

####


## ChatGPT

Great — “complete snapshots that only grow” is the easiest case. DuckDB is a very good choice here, and you can make it *fast* by converting once to Parquet and then building a change-log.

## Recommended approach in DuckDB

### 1) Convert TSV snapshots → Parquet, extracting timestamp from filename

TSV is the enemy at your scale. Do a one-time conversion per snapshot and add a `snapshot_ts` column (parsed from the filename).

You can query all Parquet snapshots with a glob later, and DuckDB can also auto-add `filename` via `read_parquet(..., filename=true)` / `read_csv(..., filename=true)` patterns (depending on function and version), then parse the timestamp.

### 2) Create a stable “row fingerprint” to detect changes cheaply

Because the dataset grows and rows can change, you want:

- key: `(processid, marker)`

- `row_hash`: hash of **all non-key columns** (or at least the columns you care about)

Then “did the row change?” becomes `row_hash != prev_row_hash`.

### 3) Build a history view/table and use window functions

Once you have `(snapshot_ts, processid, marker, row_hash, …)` you can get:

- **first_seen** (new row appears)

- **changed** (hash differs from previous snapshot)

- optionally **latest state** per key, or “what did it look like at time T?”

## Concrete SQL skeleton

### A) Create a single “all snapshots” view

Assuming you’ve converted to Parquet files like `snapshots/snap_2026-02-01T120000.parquet` etc.

```sql
CREATE OR REPLACE VIEW all_snapshots AS
SELECT
  -- parse from filename; adjust regex to your naming convention
  strptime(
    regexp_extract(filename, '(\\d{4}-\\d{2}-\\d{2}T\\d{6})', 1),
    '%Y-%m-%dT%H%M%S'
  ) AS snapshot_ts,
  *
FROM read_parquet('snapshots/*.parquet', filename=true);
```

### B) Add a row hash (excluding keys)

You can materialize this as a table to speed everything up:

```sql
CREATE OR REPLACE TABLE history AS
SELECT
  snapshot_ts,
  processid,
  marker,
  -- include every non-key column here (or build from a struct)
  hash(col1, col2, col3, col4 /* ... */) AS row_hash
FROM all_snapshots;
```

(If you have lots of columns, you can still do it — the key is: **hash exactly the columns you define as “meaningful change.”**)

### C) Find when each row first appeared or changed

```sql
WITH ordered AS (
  SELECT
    snapshot_ts,
    processid,
    marker,
    row_hash,
    LAG(row_hash) OVER (
      PARTITION BY processid, marker
      ORDER BY snapshot_ts
    ) AS prev_hash
  FROM history
)
SELECT
  snapshot_ts,
  processid,
  marker,
  CASE
    WHEN prev_hash IS NULL THEN 'insert'
    WHEN row_hash <> prev_hash THEN 'update'
  END AS change_type
FROM ordered
WHERE prev_hash IS NULL OR row_hash <> prev_hash
ORDER BY snapshot_ts, processid, marker;
```

That produces a clean **change log**: *what changed and when* (at row level).

## Column-level diffs (optional, heavier)

If you want *which column changed*, you typically:

1. detect the snapshots where the row changed (cheap using `row_hash`)

2. join back to the full row for those snapshots and compare column-by-column.

That’s doable in DuckDB, but it’s more work and more compute. Most teams start with the row-level changelog and only drill into columns for subsets.

## Performance tips (for 20 × 15M+ full snapshots)

- **Convert to Parquet** and never look back.

- **Materialize `history`** (snapshot_ts, keys, row_hash) as a table — it’s much smaller than storing all columns.

- Consider sorting/materializing by `(processid, marker, snapshot_ts)` if you repeatedly query history.

- If disk is fast (NVMe), DuckDB will fly even if it spills; if disk is slow, spilling hurts.

- Expect the “build history table” step to be the expensive one; after that, queries are quick.

## Bottom line

DuckDB is a strong choice for your scenario **provided you convert TSV → Parquet** and work from a compact hashed history table for change detection.

If you paste an example filename (one real snapshot filename) and list 3–5 representative non-key columns, I can write the exact `regexp_extract/strptime` and a robust hash expression that won’t break on NULLs / type quirks.

####



## User

On a Mac how would I convert to Parquet?

####


## ChatGPT

On a Mac, the **simplest and fastest** way is to use DuckDB itself to convert TSV → Parquet. No separate tooling needed.

I’ll show you three practical options, ordered from easiest to most scalable.


# Option 1 — Use DuckDB CLI (Recommended)

### 1 Install DuckDB

If you use Homebrew:

```bash
brew install duckdb
```

Verify:

```bash
duckdb --version
```


### 2 Convert a single TSV to Parquet

```bash
duckdb
```

Inside DuckDB:

```sql
COPY (
    SELECT *
    FROM read_csv(
        'snapshot_2026-02-01.tsv',
        delim='\t',
        header=true
    )
) TO 'snapshot_2026-02-01.parquet'
  (FORMAT PARQUET);
```

That’s it.


### 3 Convert all 20 TSVs at once

If your files are in a folder like:

```
snapshots/
  snapshot_2026-02-01.tsv
  snapshot_2026-02-02.tsv
  ...
```

You can do:

```sql
COPY (
    SELECT *
    FROM read_csv(
        'snapshots/*.tsv',
        delim='\t',
        header=true,
        filename=true
    )
) TO 'all_snapshots.parquet'
  (FORMAT PARQUET);
```

That produces **one large Parquet file**.


#  Option 2 — Produce One Parquet Per Snapshot (Better Long-Term)

This is usually better for your time-series case.

In bash:

```bash
for f in snapshots/*.tsv; do
  duckdb -c "
    COPY (
      SELECT *
      FROM read_csv('$f', delim='\t', header=true)
    )
    TO '${f%.tsv}.parquet'
    (FORMAT PARQUET);
  "
done
```

Now you’ll have:

```
snapshot_2026-02-01.parquet
snapshot_2026-02-02.parquet
...
```

DuckDB can query them all later via:

```sql
SELECT * FROM read_parquet('snapshots/*.parquet');
```


#  Option 3 — Add Snapshot Timestamp During Conversion (Recommended for You)

Since your filename includes a timestamp, extract it once during conversion.

Example if filenames look like:

```
snapshot_2026-02-01T120000.tsv
```

```bash
for f in snapshots/*.tsv; do
  duckdb -c "
    COPY (
      SELECT
        strptime(
          regexp_extract('$f', '(\\d{4}-\\d{2}-\\d{2}T\\d{6})', 1),
          '%Y-%m-%dT%H%M%S'
        ) AS snapshot_ts,
        *
      FROM read_csv('$f', delim='\t', header=true)
    )
    TO '${f%.tsv}.parquet'
    (FORMAT PARQUET);
  "
done
```

Now every Parquet file already contains `snapshot_ts`.

That makes all downstream history queries dramatically easier.


# Performance Tips (Important for 15M rows)

### Use parallelism

DuckDB automatically uses multiple cores.

You can increase threads:

```sql
PRAGMA threads=8;
```

(Use however many cores your Mac has.)


### Memory tuning (if needed)

If you have lots of RAM:

```sql
PRAGMA memory_limit='16GB';
```


### Compression

Parquet defaults are good, but you can specify:

```sql
(FORMAT PARQUET, COMPRESSION ZSTD);
```

ZSTD is excellent for large datasets.


# What to Expect

For 15M-row TSV files on a modern Mac:

- Conversion per file: usually seconds to a couple minutes depending on size

- Resulting Parquet: often **3–10× smaller**

- Future queries: dramatically faster


# What I Would Do in Your Case

Given:

- 20 full snapshots

- 15M+ rows each

- Growing over time

I would:

1. Convert each TSV → individual Parquet

2. Include `snapshot_ts` column during conversion

3. Then build a compact `history` table with `(snapshot_ts, processid, marker, row_hash)`

After that, change-detection queries become very fast.


If you paste one exact filename example, I’ll give you a ready-to-run conversion loop tailored exactly to your pattern.





## User

An example file name is BOLD_Public.16-Jan-2026.tar.gz so i would need to handle tar.gz files (I'd want to keep the original tar.gz archive), and the date would have to be parsed and converted to Y-m-d if I want to add a snapshot_ts field. All files show this pattern, another example is BOLD_Public.06-Jul-2022.tar.gz




## ChatGPT

Yep — that filename pattern is very workable on macOS, and you can keep the original `.tar.gz` archives untouched.

Below is a practical “extract → convert to Parquet → clean up temp” workflow that:

- reads `BOLD_Public.16-Jan-2026.tar.gz`

- parses `16-Jan-2026` into ISO `2026-01-16`

- adds a `snapshot_ts` column during conversion

- writes `parquet/BOLD_Public.16-Jan-2026.parquet`

- removes the temporary extracted TSV

## One-time setup

Install DuckDB CLI:

```bash
brew install duckdb
```

Make folders:

```bash
mkdir -p snapshots parquet tmp
```

(Assuming your archives are in `snapshots/`.)


## Convert all `.tar.gz` snapshots to Parquet (macOS-compatible)

Save this as `convert_snapshots.sh`:

```bash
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
      FROM read_csv('$tmpfile', delim='\t', header=true)
    )
    TO '$outfile'
    (FORMAT PARQUET, COMPRESSION ZSTD);
  "

  rm -f "$tmpfile"
done
```

Make it executable and run it:

```bash
chmod +x convert_snapshots.sh
./convert_snapshots.sh
```


## Notes / common tweaks

### If the TSV isn’t `.tsv`

Change the `awk` line to match your real inner file name(s), e.g. `.txt`:

```bash
inner="$(tar -tzf "$f" | awk 'tolower($0) ~ /\.txt$/ {print; exit}')"
```

### If there are multiple TSVs per archive

Right now it picks the **first** `.tsv`. If you need to combine multiple files from one archive, say so and I’ll give you a version that loops over all TSVs and either:

- writes one Parquet per inner file, or

- unions them into one Parquet per snapshot.

### If your `snapshot_ts` should be a TIMESTAMP, not DATE

You only have a date in the filename. If you want midnight UTC:

```sql
TIMESTAMP '${iso} 00:00:00' AS snapshot_ts
```

(or keep it as `DATE`, which is often ideal for daily snapshots).


## After conversion: querying across all snapshots

Once you have Parquet files:

```sql
SELECT count(*) FROM read_parquet('parquet/*.parquet');
```

And you can build your `(snapshot_ts, processid, marker, row_hash)` history from there.

If you tell me what the TSV inside the tar is called (or whether it varies), I can make the extractor more exact (so it never accidentally grabs the wrong file).

####



## User

Ok I got this error 

```
Converting: snapshots/BOLD_Public.29-Dec-2023.tar.gz  (date=2023-12-29, inner=BOLD_Public.29-Dec-2023.tsv) -> parquet/BOLD_Public.29-Dec-2023.parquet
Invalid Input Error:
CSV Error on Line: 139644
Original Line: ABGYD720-06	ROM 109135	F40681	109135	ABGYD720-06.COI-5P	303087	None	BOLD:AAA0874	2010-07-15	MAMM	Royal Ontario Museum	34051	Artibeus lituratus	speciesAnimalia	Chordata	Mammalia	Chiroptera	Phyllostomidae	Stenodermatinae	None	ArtibeuArtibeus lituratus	None	Olfers, 1818		None		None		None	M	None	None	None	None	None	None	Lim, BK; Scully, WMR; Arjoon, JD; Jafferally, DM	1997-11-12	None	None	None	None	557	Guyana	GY	Potaro-Siparuni		'S' Falls, Siparuni River, 50 Km Wsw Of Kurupukari, Iwokrama Reserve		None	[4.533, -59.083]	None	None	None	None	None	None	None	None	ACTTTATACCTATTATTTGGTGCTTGAGCAGGTATGGTAGGTACTGCACTAAGTCTCCTTATTCGTGCAGAACTTGGCCAACCTGGGGCCCTATTAGGTGATGATCAAATCTATAACGTAATCGTAACAGCTCATGCCTTCGTAATAATTTTCTTTATAGTAATGCCTATTATAATTGGGGGATTCGGTAATTGATTAGTACCACTAATAATTGGCGCACCCGATATAGCATTCCCACGAATAAACAATATAAGCTTCTGACTTCTCCCACCTTCCTTCCTACTTTTACTTGCTTCCTCTACAGTTGAAGCTGGCGTTGGAACAGGTTGAACCGTATACCCACCACTAGCTGGAAATCTAGCACATGCTGGAGCTTCAGTTGACCTAGCTATTTTCTCTCTTCACCTAGCCGGAGTTTCGTCAATCCTCGGAGCTATTAATTTTATTACTACAATTATTAATATAAAACCACCTGCCCTCTCTCAATATCAAACACCCTTATTTGTCTGATCCGTTTTAATCACTGCCGTCCTATTACTCCTGTCTCTTCCTGTTTTAGCAGCAGGTATTACTATACTCCTAACAGACCGAAACCTTAATACTACATTCTTTGACCCAGCTGGAGGAGGAGACCCTATTTTATATCAACACTTATTC	657	JF452584	None	COI-5P			Centre for Biodiversity Genomics	2007-02-27	['BCDR', 'DS-MOB113', 'DS-BDOB', 'DS-EBACMAMM', 'DS-MAM18', 'DS-ACTI1234', 'DS-MAMA4444']
Value with unterminated quote found.
```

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

####


## ChatGPT

That error is coming from DuckDB’s CSV/TSV parser auto-detecting **single-quote `'` as a quote character** (because there’s a value like ` 'S' Falls, ...` in the data). In TSVs, quotes are often *not* real quoting—so DuckDB thinks a field starts a quote and then can’t find the closing one → “unterminated quote”.

Fix: **turn off quoting** (or set quote to something that never appears). For TSVs like this, setting `quote=''` is usually the right move.

## Patch your conversion: disable quote handling (and optionally relax strictness)

In your script, change the `read_csv(...)` line to:

```sql
FROM read_csv('$tmpfile', delim='\t', header=true, quote='')
```

Optionally also add `strict_mode=false` (lets it be more forgiving) and/or `ignore_errors=true` (skips bad rows — usually not ideal unless you’re okay losing data).

### Recommended “safe” settings for messy TSVs

Use this:

```sql
FROM read_csv(
  '$tmpfile',
  delim='\t',
  header=true,
  quote='',
  strict_mode=false
)
```

That should fix your specific `'S' Falls` issue without skipping rows.


## Updated snippet for your script (drop-in replacement)

Replace:

```bash
duckdb -c "
  COPY (
    SELECT
      DATE '$iso' AS snapshot_ts,
      *
    FROM read_csv('$tmpfile', delim='\t', header=true)
  )
  TO '$outfile'
  (FORMAT PARQUET, COMPRESSION ZSTD);
"
```

with:

```bash
duckdb -c "
  COPY (
    SELECT
      DATE '$iso' AS snapshot_ts,
      *
    FROM read_csv(
      '$tmpfile',
      delim='\t',
      header=true,
      quote='',
      strict_mode=false
    )
  )
  TO '$outfile'
  (FORMAT PARQUET, COMPRESSION ZSTD);
"
```

Run again and it should get past that line.


## If you hit a *different* CSV error next

Two other common gotchas with TSV exports:

1. **Embedded newlines inside a field** (rare, but happens)

2. **Inconsistent number of columns** (missing tabs)

If that shows up, the next escalation is:

- keep `quote=''`

- add `ignore_errors=true` *only if you’re okay losing a tiny number of rows*, or

- force `all_varchar=true` to avoid type inference issues during conversion.

Example more-forgiving read:

```sql
FROM read_csv(
  '$tmpfile',
  delim='\t',
  header=true,
  quote='',
  strict_mode=false,
  all_varchar=true
)
```

(You can still cast types later when building your analysis tables.)


If you want, paste the first ~1–2 lines of the TSV header (column names) and I can suggest the best “robust import” settings (e.g., whether `all_varchar` is worth it, and how to standardize types after conversion).

####



## User

OK I have converted all the files to parquet. How would I track changes in a single record?

####


## ChatGPT

Nice — once everything’s Parquet, this becomes straightforward (and fast).

Below is a solid pattern for tracking the full “history” of **one key** `(processid, marker)` across all snapshots, including *when it changed*.

## 1) Create a view over all snapshot parquet files

Assuming your parquet filenames still contain the date like `BOLD_Public.16-Jan-2026.parquet`:

```sql
CREATE OR REPLACE VIEW snaps AS
SELECT
  strptime(
    regexp_extract(filename, '(\\d{2}-[A-Za-z]{3}-\\d{4})', 1),
    '%d-%b-%Y'
  )::DATE AS snapshot_ts,
  *
FROM read_parquet('parquet/*.parquet', filename=true);
```

(If you already baked `snapshot_ts` into the Parquet during conversion, just `SELECT snapshot_ts, * ...` and skip the parsing.)


## 2) Get the full history of one record (all columns)

Pick a processid + marker:

```sql
SELECT *
FROM snaps
WHERE processid = 'ABGYD720-06'
  AND marker = 'COI-5P'
ORDER BY snapshot_ts;
```

That shows the row as it looked in every snapshot.


## 3) Show only the snapshots where it changed (row-level change events)

Best practice: compute a hash of the non-key columns and compare with `LAG`.

### A) If you know the non-key columns you care about

Example (replace `col1, col2, ...` with real column names):

```sql
WITH h AS (
  SELECT
    snapshot_ts,
    processid,
    marker,
    hash(col1, col2, col3, col4) AS row_hash,
    *
  FROM snaps
  WHERE processid = 'ABGYD720-06'
    AND marker = 'COI-5P'
),
d AS (
  SELECT
    *,
    LAG(row_hash) OVER (ORDER BY snapshot_ts) AS prev_hash
  FROM h
)
SELECT
  snapshot_ts,
  CASE
    WHEN prev_hash IS NULL THEN 'first_seen'
    WHEN row_hash <> prev_hash THEN 'updated'
  END AS event
FROM d
WHERE prev_hash IS NULL OR row_hash <> prev_hash
ORDER BY snapshot_ts;
```

### B) If you want “any column changed” but you don’t want to list 100 columns

Two common approaches:

- **Hash a JSON representation** of the row (excluding keys), or

- **Hash a STRUCT** of columns.

DuckDB supports `struct_pack(...)`, so you can do:

```sql
hash(struct_pack(
  col1 := col1,
  col2 := col2,
  col3 := col3
  -- ... all non-key columns
))
```

In practice you still need to enumerate columns unless you generate SQL once (many people generate the column list from `DESCRIBE snaps`).

If you tell me a few column names (or paste `DESCRIBE` output), I can give you a generated “hash all non-key columns” statement.


## 4) Show what changed (column-level) for that record

Once you’ve identified the change snapshots, you can compare two consecutive versions.

Here’s a reusable way: take “current” and “previous” row and then compare fields. With many columns, you typically do this by unpivoting.

### Example for a small set of columns

```sql
WITH r AS (
  SELECT
    snapshot_ts,
    processid,
    marker,
    colA, colB, colC,
    LAG(colA) OVER w AS prev_colA,
    LAG(colB) OVER w AS prev_colB,
    LAG(colC) OVER w AS prev_colC
  FROM snaps
  WHERE processid = 'ABGYD720-06'
    AND marker = 'COI-5P'
  WINDOW w AS (ORDER BY snapshot_ts)
)
SELECT
  snapshot_ts,
  'colA' AS column, prev_colA AS old_value, colA AS new_value
FROM r WHERE prev_colA IS DISTINCT FROM colA
UNION ALL
SELECT
  snapshot_ts,
  'colB', prev_colB, colB
FROM r WHERE prev_colB IS DISTINCT FROM colB
UNION ALL
SELECT
  snapshot_ts,
  'colC', prev_colC, colC
FROM r WHERE prev_colC IS DISTINCT FROM colC
ORDER BY snapshot_ts, column;
```

That produces a tidy change log per column for that one record.


## What I recommend for your dataset

Because you have *huge* snapshots, don’t do column-level diffs across everything at once.

Instead:

1. build a compact table: `(snapshot_ts, processid, marker, row_hash)`

2. use it to find which records changed and when

3. only for records of interest, pull full rows and do column-level diffs


If you paste:

- the column name for `marker` (exact spelling/case), and

- 5–10 non-key columns you care most about (or a `DESCRIBE snaps;`),

I’ll give you:

- a “hash all non-key columns” query you can run once to create the compact history table, and

- a clean query that prints a per-column diff for a single `(processid, marker)` without you hand-writing dozens of `LAG()`s.

####



## User

Can you rewrite "Create a view over all snapshot parquet files" for when I already have the snapshot_ts field

####


## ChatGPT

Perfect — if `snapshot_ts` is already stored inside each Parquet file, the view becomes much simpler.

## Create a unified view over all snapshots (with existing `snapshot_ts`)

```sql
CREATE OR REPLACE VIEW snaps AS
SELECT *
FROM read_parquet('parquet/*.parquet');
```

That’s it.

DuckDB will:

- read all Parquet files matching the glob

- union them automatically (as long as schemas match)

- keep your existing `snapshot_ts` column


## Optional: sanity check

```sql
SELECT
  min(snapshot_ts) AS first_snapshot,
  max(snapshot_ts) AS last_snapshot,
  count(DISTINCT snapshot_ts) AS snapshot_count
FROM snaps;
```

You should see 20 snapshots and the correct date range.


## Optional (recommended): enforce ordering + projection view

Sometimes it’s nice to make the view explicit about structure:

```sql
CREATE OR REPLACE VIEW snaps AS
SELECT
  snapshot_ts,
  processid,
  marker,
  *
FROM read_parquet('parquet/*.parquet');
```

(You can also explicitly list columns if you want schema stability.)


## Important performance tip

Because each snapshot is a full dataset and they grow over time:

- Queries filtered on `snapshot_ts` will be fast.

- Queries filtered on `processid` without a snapshot filter will scan all files.

- If you repeatedly do change analysis, consider materializing:

```sql
CREATE TABLE history AS
SELECT snapshot_ts, processid, marker, ...
FROM snaps;
```

That avoids repeatedly scanning all Parquet files.


If you'd like, next I can show you the cleanest way to build a compact `(snapshot_ts, processid, marker, row_hash)` table that will make your change tracking very fast even at ~300M+ rows.

####



## User

Will the view created persist?

####


## ChatGPT

Short answer: **it depends on whether you're using a persistent DuckDB database file or just the in-memory session.**


## Case 1 — You started DuckDB like this:

```bash
duckdb
```

That creates an **in-memory database**.

- Your `CREATE VIEW snaps AS ...` will exist

- But **it disappears when you exit DuckDB**

So the view does *not* persist.


## Case 2 — You start DuckDB with a database file (recommended)

```bash
duckdb bold_analysis.duckdb
```

Now:

- `bold_analysis.duckdb` is a persistent database file

- Views, tables, etc. are saved inside it

- When you reopen the file later, the view is still there

In this case, **yes — the view persists.**


## How to check what you're using

Inside DuckDB, run:

```sql
PRAGMA database_list;
```

If you see `:memory:` → it's temporary.

If you see a filename like `bold_analysis.duckdb` → it's persistent.


## What I recommend for your workflow

Given:

- 20 large Parquet snapshots

- You’ll likely build history tables

- You’ll iterate on change queries

Use a persistent DB file:

```bash
duckdb bold.duckdb
```

Then create your view:

```sql
CREATE VIEW snaps AS
SELECT *
FROM read_parquet('parquet/*.parquet');
```

Now everything persists.


## Even better (performance tip)

Views over `read_parquet()` are convenient, but:

- Every query re-scans all files

- You can't cluster/sort physically

If you'll be doing lots of analysis, consider materializing once:

```sql
CREATE TABLE snaps AS
SELECT *
FROM read_parquet('parquet/*.parquet');
```

That stores all 300M+ rows inside the DuckDB file in optimized columnar format.

After that:

- Queries are faster

- You can add computed columns

- You can build derived tables (like a change log)


### Quick decision guide

If this is:

- 🔎 One-off analysis → view is fine

- 📊 Ongoing analytical project → use a persistent DB file + materialized table


If you tell me your Mac RAM size and approximate total Parquet size, I can tell you whether materializing everything into DuckDB is worth it or if you should query the Parquet files directly.

####



## User

Ok I've created the snaps view. Say I want to see something of the history of a object, e.g. one with processid = ASQSQ702-10, how would I do that?

####


## ChatGPT

Great — now that you have the `snaps` view, this is straightforward.

Since your unique key is:

```
(processid, marker)
```

you usually want to look at history for **both**, but I’ll show you both options.


# See the full history of one object (all snapshots)

If you know both `processid` and `marker`:

```sql
SELECT *
FROM snaps
WHERE processid = 'ASQSQ702-10'
  AND marker = 'COI-5P'   -- replace with real marker
ORDER BY snapshot_ts;
```

That shows the row exactly as it appeared in every snapshot.


# If you only know processid (may have multiple markers)

First see what markers exist:

```sql
SELECT DISTINCT marker
FROM snaps
WHERE processid = 'ASQSQ702-10';
```

Then inspect one marker at a time.


# Show only when the row changed (clean change events)

To see **when it first appeared or changed**, compute a row hash and compare with the previous snapshot.

Replace `col1, col2, col3...` with your non-key columns.

```sql
WITH h AS (
  SELECT
    snapshot_ts,
    processid,
    marker,
    hash(col1, col2, col3, col4) AS row_hash
  FROM snaps
  WHERE processid = 'ASQSQ702-10'
    AND marker = 'COI-5P'
),
d AS (
  SELECT
    *,
    LAG(row_hash) OVER (ORDER BY snapshot_ts) AS prev_hash
  FROM h
)
SELECT
  snapshot_ts,
  CASE
    WHEN prev_hash IS NULL THEN 'first_seen'
    WHEN row_hash <> prev_hash THEN 'updated'
  END AS event
FROM d
WHERE prev_hash IS NULL OR row_hash <> prev_hash
ORDER BY snapshot_ts;
```

That gives you a clean timeline like:

| snapshot_ts | event | 
|---|
| 2018-01-01 | first_seen | 
| 2020-03-01 | updated | 
| 2023-07-01 | updated | 


# See exactly what changed between snapshots

If you want to compare the row between two specific dates:

```sql
WITH versions AS (
  SELECT *
  FROM snaps
  WHERE processid = 'ASQSQ702-10'
    AND marker = 'COI-5P'
    AND snapshot_ts IN ('2022-07-06', '2023-12-29')
)
SELECT *
FROM versions
ORDER BY snapshot_ts;
```

That shows the two full versions side by side (mentally compare), or you can join them directly.


# Nice compact “history view” of just important fields

Often it’s cleaner to only look at important columns:

```sql
SELECT
  snapshot_ts,
  taxon,
  country,
  collection_date,
  some_other_field
FROM snaps
WHERE processid = 'ASQSQ702-10'
  AND marker = 'COI-5P'
ORDER BY snapshot_ts;
```

This makes trends very easy to see.


# Performance note

Since you're filtering on a single `(processid, marker)`, DuckDB will scan all parquet files but only materialize matching rows. That’s typically fast even at your scale.

If you later want to do this across *all* objects and build a full change log, we’d structure it slightly differently for performance.


If you paste:

- the actual marker for `ASQSQ702-10`

- 5–6 columns you care most about

I can give you a very clean “object history report” query tailored to your schema.

####



## User

When creating parquet files is there a way to include all but one column ?

####


## ChatGPT

Yes — but not with a simple `SELECT * EXCEPT(col)` like in BigQuery.

DuckDB does **not** currently support `SELECT * EXCEPT(column_name)` syntax.

However, you have three clean options.


# Option 1 (Best Practical Way): Generate Column List Automatically

You can dynamically generate a column list excluding one column using DuckDB’s system catalog.

### Step 1 — Inspect the schema

```sql
DESCRIBE read_csv('your_file.tsv', delim='\t', header=true);
```

### Step 2 — Generate a SELECT list excluding one column

Example: exclude column `sequence`

```sql
SELECT string_agg(quote_ident(column_name), ', ')
FROM pragma_table_info('your_table')
WHERE column_name <> 'sequence';
```

If you're reading directly from CSV (not a table), a simpler pattern is:


# Option 2 (Most Robust for Your Workflow): Create a Temp Table First

Since you're already converting from TSV → Parquet, do this:

```sql
CREATE TEMP TABLE tmp AS
SELECT *
FROM read_csv('file.tsv', delim='\t', header=true, quote='');

-- Then generate SQL excluding one column:
```

Then:

```sql
SELECT string_agg(quote_ident(name), ', ')
FROM pragma_table_info('tmp')
WHERE name <> 'sequence';
```

Copy the generated column list and use it in:

```sql
COPY (
  SELECT col1, col2, col3, ...
  FROM tmp
)
TO 'file.parquet'
(FORMAT PARQUET);
```


# Option 3 (Simple & Explicit — Often Best)

If this is a one-time conversion and the schema is stable:

Just list the columns manually once.

For large datasets, I actually recommend this because:

- You control ordering

- You control types

- You avoid surprises if schema changes

Example:

```sql
COPY (
  SELECT
    snapshot_ts,
    processid,
    marker,
    taxon,
    country,
    collection_date
    -- everything except sequence
  FROM read_csv(...)
)
TO 'file.parquet'
(FORMAT PARQUET);
```


# ⚡ Advanced Trick (If You Just Want to Drop One Column Later)

If you already created Parquet and want to remove one column:

```sql
CREATE TABLE cleaned AS
SELECT * EXCLUDE (sequence)
FROM snaps;
```

DuckDB *does* support `EXCLUDE` in table queries.

So you can do:

```sql
COPY (
  SELECT * EXCLUDE (sequence)
  FROM read_parquet('file.parquet')
)
TO 'new_file.parquet'
(FORMAT PARQUET);
```

This is actually the cleanest solution.


# For Your Dataset

Given your scale (15M rows × 20 snapshots), the best approach is:

1. Convert everything normally.

2. If you want to drop a large column like DNA sequence (which looks huge in your error sample),

3. Re-write Parquet using:

```sql
COPY (
  SELECT * EXCLUDE (nucleotides)
  FROM read_parquet('parquet/*.parquet')
)
TO 'parquet_no_seq/snapshot.parquet'
(FORMAT PARQUET, COMPRESSION ZSTD);
```

This avoids re-parsing TSV and is very fast.


If you tell me the exact column name you want to exclude (looks like the long DNA field in your earlier sample), I can give you the exact safest command for your case.

####



## User

Between successive snapshots it is possible for new records to be added, and some existing records to be deleted. Is there an easy way to find records that have been deleted between snapshots?

####


## ChatGPT

Yes. Because each snapshot is a *complete* copy, “deleted between snapshots” just means:

key exists in snapshot **T** but not in snapshot **T_next**

With DuckDB, the easiest way is an **anti-join** between successive snapshots on your key `(processid, marker)`.

## Deleted records between two specific snapshots

```sql
-- deleted going from 2023-12-29 to 2024-01-15 (example dates)
WITH a AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2023-12-29'
),
b AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2024-01-15'
)
SELECT a.processid, a.marker
FROM a
LEFT JOIN b USING (processid, marker)
WHERE b.processid IS NULL;
```

That returns the keys that disappeared.


## Deleted records across *all* successive snapshots (a deletion log)

This produces `(from_snapshot, to_snapshot, processid, marker)` for every disappearance:

```sql
WITH snap_list AS (
  SELECT DISTINCT snapshot_ts
  FROM snaps
),
pairs AS (
  SELECT
    snapshot_ts AS from_ts,
    LEAD(snapshot_ts) OVER (ORDER BY snapshot_ts) AS to_ts
  FROM snap_list
),
valid_pairs AS (
  SELECT from_ts, to_ts
  FROM pairs
  WHERE to_ts IS NOT NULL
),
deleted AS (
  SELECT
    p.from_ts,
    p.to_ts,
    a.processid,
    a.marker
  FROM valid_pairs p
  JOIN snaps a
    ON a.snapshot_ts = p.from_ts
  LEFT JOIN snaps b
    ON b.snapshot_ts = p.to_ts
   AND b.processid = a.processid
   AND b.marker = a.marker
  WHERE b.processid IS NULL
)
SELECT *
FROM deleted
ORDER BY from_ts, processid, marker;
```


## If you want “first time it disappeared” (ignore repeated missing)

Sometimes a record might be present → missing → missing (across multiple snapshots). The query above will emit a deletion at the first missing step only (which is usually what you want). If you need “missing streaks” (start/end of absence), say so and I’ll give that version.


## Tip: sanity-check counts quickly

```sql
WITH del AS (
  -- paste the deleted CTE query here or use it as a view
  SELECT * FROM deleted
)
SELECT from_ts, to_ts, count(*) AS deleted_count
FROM del
GROUP BY 1,2
ORDER BY 1;
```


If you tell me roughly how many distinct `snapshot_ts` values you have (should be 20) and whether you also want “added between snapshots”, I can give you the matching “inserts” query too (it’s the same pattern, just flipped).

####



## User

When I convert the TSV to parquet I don’t want the nuc field, but t it would be nice to store say the md5 hash of it just to check whether nucleotide sequences had changed. Can we do this as part of the conversion?

####


## ChatGPT

Yes — that’s a great approach, and DuckDB can do it **during the TSV → Parquet conversion** in the same `COPY (SELECT …) TO …` step.

The idea is:

- **drop** the big `nuc` column

- **add** a new column like `nuc_md5` computed from it

- keep everything else the same

## The clean DuckDB pattern

If your TSV has a column literally named `nuc`:

```sql
COPY (
  SELECT
    DATE '2023-12-29' AS snapshot_ts,
    * EXCLUDE (nuc),
    md5(COALESCE(nuc, '')) AS nuc_md5
  FROM read_csv('tmpfile.tsv', delim='\t', header=true, quote='', strict_mode=false)
) TO 'outfile.parquet'
  (FORMAT PARQUET, COMPRESSION ZSTD);
```

### Notes

- `* EXCLUDE (nuc)` drops the original nucleotide field.

- `md5(...)` computes a stable hash you can compare across snapshots.

- `COALESCE(nuc,'')` avoids `NULL` producing `NULL` (so missing values hash consistently). If you’d rather preserve NULL vs empty-string as distinct, use `CASE WHEN nuc IS NULL THEN NULL ELSE md5(nuc) END`.

If `nuc` is not a string type, cast it:

```sql
md5(COALESCE(CAST(nuc AS VARCHAR), '')) AS nuc_md5
```

## Drop-in change for your conversion script

In your bash script’s DuckDB command, change the `SELECT` to:

```bash
duckdb -c "
  COPY (
    SELECT
      DATE '$iso' AS snapshot_ts,
      * EXCLUDE (nuc),
      md5(COALESCE(nuc, '')) AS nuc_md5
    FROM read_csv(
      '$tmpfile',
      delim='\t',
      header=true,
      quote='',
      strict_mode=false
    )
  )
  TO '$outfile'
  (FORMAT PARQUET, COMPRESSION ZSTD);
"
```

## If the column name isn’t exactly `nuc`

Replace `nuc` with the exact column name (case-sensitive if it was quoted when created, but typically not). You can confirm with:

```sql
DESCRIBE snaps;
```

## If you want a stronger hash than MD5

MD5 is fine for “did it change?” checks, but you can also store SHA-256 if you prefer:

```sql
sha256(COALESCE(nuc, '')) AS nuc_sha256
```

(If `sha256` isn’t available in your build, tell me and I’ll give the portable alternative using `hash()`.)


If you paste the exact nucleotide column name (it might be something like `nucleotides` or `sequence` in BOLD exports), I’ll rewrite the exact conversion `SELECT` line for your schema.

####



## User

What is the SQL for additions between a pair of successive snapshots, and across all pairs of successive snapshots?

####


## ChatGPT

Here are the “additions” queries (new keys that appear) using your unique key **(processid, marker)**. They’re the mirror image of the deletions logic.

## Additions between two specific snapshots

A record is “added” going from **from_ts → to_ts** if it exists in `to_ts` but not in `from_ts`.

```sql
-- added going from 2023-12-29 to 2024-01-15 (example dates)
WITH a AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2023-12-29'
),
b AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2024-01-15'
)
SELECT b.processid, b.marker
FROM b
LEFT JOIN a USING (processid, marker)
WHERE a.processid IS NULL;
```


## Additions across all successive snapshot pairs (an insert log)

This produces `(from_snapshot, to_snapshot, processid, marker)` for every key that first appears in `to_snapshot` vs the immediately previous snapshot.

```sql
WITH snap_list AS (
  SELECT DISTINCT snapshot_ts
  FROM snaps
),
pairs AS (
  SELECT
    snapshot_ts AS from_ts,
    LEAD(snapshot_ts) OVER (ORDER BY snapshot_ts) AS to_ts
  FROM snap_list
),
valid_pairs AS (
  SELECT from_ts, to_ts
  FROM pairs
  WHERE to_ts IS NOT NULL
),
added AS (
  SELECT
    p.from_ts,
    p.to_ts,
    b.processid,
    b.marker
  FROM valid_pairs p
  JOIN snaps b
    ON b.snapshot_ts = p.to_ts
  LEFT JOIN snaps a
    ON a.snapshot_ts = p.from_ts
   AND a.processid = b.processid
   AND a.marker = b.marker
  WHERE a.processid IS NULL
)
SELECT *
FROM added
ORDER BY from_ts, processid, marker;
```


## Handy: counts of additions per pair

```sql
WITH snap_list AS (
  SELECT DISTINCT snapshot_ts FROM snaps
),
pairs AS (
  SELECT snapshot_ts AS from_ts,
         LEAD(snapshot_ts) OVER (ORDER BY snapshot_ts) AS to_ts
  FROM snap_list
),
valid_pairs AS (
  SELECT from_ts, to_ts FROM pairs WHERE to_ts IS NOT NULL
),
added AS (
  SELECT p.from_ts, p.to_ts, b.processid, b.marker
  FROM valid_pairs p
  JOIN snaps b ON b.snapshot_ts = p.to_ts
  LEFT JOIN snaps a
    ON a.snapshot_ts = p.from_ts
   AND a.processid = b.processid
   AND a.marker = b.marker
  WHERE a.processid IS NULL
)
SELECT from_ts, to_ts, COUNT(*) AS added_count
FROM added
GROUP BY 1, 2
ORDER BY 1;
```

If you also want a single report that shows **added vs deleted counts per pair** in one table, tell me and I’ll give the combined query.

####



## User

OK, I'd like to query each successive pair of snapshots, and get the total number of rows, and counts of the number of (processid,marker) pairs (=barcodes) that were deleted and the number that were added between each pair.

####


## ChatGPT

Here’s a single query that, for **each successive snapshot pair**, returns:

- `from_rows` = total rows in the earlier snapshot

- `to_rows` = total rows in the later snapshot

- `deleted_barcodes` = count of `(processid, marker)` keys present in `from` but missing in `to`

- `added_barcodes` = count of keys present in `to` but missing in `from`

```sql
WITH snap_list AS (
  SELECT DISTINCT snapshot_ts
  FROM snaps
),
pairs AS (
  SELECT
    snapshot_ts AS from_ts,
    LEAD(snapshot_ts) OVER (ORDER BY snapshot_ts) AS to_ts
  FROM snap_list
),
valid_pairs AS (
  SELECT from_ts, to_ts
  FROM pairs
  WHERE to_ts IS NOT NULL
),
row_counts AS (
  SELECT snapshot_ts, COUNT(*) AS rows
  FROM snaps
  GROUP BY snapshot_ts
),
keys AS (
  -- distinct barcodes per snapshot (much smaller than full rows)
  SELECT DISTINCT snapshot_ts, processid, marker
  FROM snaps
),
deleted AS (
  SELECT
    p.from_ts,
    p.to_ts,
    COUNT(*) AS deleted_barcodes
  FROM valid_pairs p
  JOIN keys k_from
    ON k_from.snapshot_ts = p.from_ts
  LEFT JOIN keys k_to
    ON k_to.snapshot_ts = p.to_ts
   AND k_to.processid = k_from.processid
   AND k_to.marker   = k_from.marker
  WHERE k_to.processid IS NULL
  GROUP BY p.from_ts, p.to_ts
),
added AS (
  SELECT
    p.from_ts,
    p.to_ts,
    COUNT(*) AS added_barcodes
  FROM valid_pairs p
  JOIN keys k_to
    ON k_to.snapshot_ts = p.to_ts
  LEFT JOIN keys k_from
    ON k_from.snapshot_ts = p.from_ts
   AND k_from.processid = k_to.processid
   AND k_from.marker   = k_to.marker
  WHERE k_from.processid IS NULL
  GROUP BY p.from_ts, p.to_ts
)
SELECT
  p.from_ts,
  p.to_ts,
  rc_from.rows AS from_rows,
  rc_to.rows   AS to_rows,
  COALESCE(d.deleted_barcodes, 0) AS deleted_barcodes,
  COALESCE(a.added_barcodes, 0)   AS added_barcodes
FROM valid_pairs p
JOIN row_counts rc_from ON rc_from.snapshot_ts = p.from_ts
JOIN row_counts rc_to   ON rc_to.snapshot_ts   = p.to_ts
LEFT JOIN deleted d     ON d.from_ts = p.from_ts AND d.to_ts = p.to_ts
LEFT JOIN added   a     ON a.from_ts = p.from_ts AND a.to_ts = p.to_ts
ORDER BY p.from_ts;
```

### Tip (important for speed on big data)

That `keys` CTE (`SELECT DISTINCT snapshot_ts, processid, marker FROM snaps`) can be expensive to recompute every time. If you’ll run this more than once, materialize it:

```sql
CREATE TABLE snap_keys AS
SELECT DISTINCT snapshot_ts, processid, marker
FROM snaps;
```

Then replace the `keys` CTE with `snap_keys` in the query, and it’ll run much faster.

If you also want the **distinct barcode counts per snapshot** (not just row counts), I can add `COUNT(DISTINCT (processid, marker))` alongside `rows` in the same report.

####



## User

OK this query uses a lot of RAM. How about we do it just for a single successive pair, and I then repeat that query for each pair? What is the query for one successive pair?

####


## ChatGPT

Yep — doing it pair-by-pair will use *way* less RAM because DuckDB doesn’t have to hold distinct keys for all snapshots at once.

Here’s a **single-pair** query that returns:

- total rows in `from_ts`

- total rows in `to_ts`

- deleted barcodes (keys in from, not in to)

- added barcodes (keys in to, not in from)

Just plug in your two dates.

```sql
WITH
from_rows AS (
  SELECT COUNT(*) AS n
  FROM snaps
  WHERE snapshot_ts = DATE '2023-12-29'
),
to_rows AS (
  SELECT COUNT(*) AS n
  FROM snaps
  WHERE snapshot_ts = DATE '2024-01-15'
),
from_keys AS (
  SELECT DISTINCT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2023-12-29'
),
to_keys AS (
  SELECT DISTINCT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2024-01-15'
),
deleted AS (
  SELECT COUNT(*) AS n
  FROM from_keys f
  LEFT JOIN to_keys t USING (processid, marker)
  WHERE t.processid IS NULL
),
added AS (
  SELECT COUNT(*) AS n
  FROM to_keys t
  LEFT JOIN from_keys f USING (processid, marker)
  WHERE f.processid IS NULL
)
SELECT
  DATE '2023-12-29' AS from_ts,
  DATE '2024-01-15' AS to_ts,
  (SELECT n FROM from_rows) AS from_rows,
  (SELECT n FROM to_rows)   AS to_rows,
  (SELECT n FROM deleted)   AS deleted_barcodes,
  (SELECT n FROM added)     AS added_barcodes;
```

### Make it even lighter (often faster): aggregate then join

This avoids materializing `DISTINCT` sets as separate CTEs by aggregating within each snapshot first:

```sql
WITH
from_keys AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2023-12-29'
  GROUP BY processid, marker
),
to_keys AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = DATE '2024-01-15'
  GROUP BY processid, marker
)
SELECT
  DATE '2023-12-29' AS from_ts,
  DATE '2024-01-15' AS to_ts,

  -- total rows
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = DATE '2023-12-29') AS from_rows,
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = DATE '2024-01-15') AS to_rows,

  -- deleted keys
  (SELECT COUNT(*)
   FROM from_keys f
   LEFT JOIN to_keys t USING (processid, marker)
   WHERE t.processid IS NULL) AS deleted_barcodes,

  -- added keys
  (SELECT COUNT(*)
   FROM to_keys t
   LEFT JOIN from_keys f USING (processid, marker)
   WHERE f.processid IS NULL) AS added_barcodes;
```

### Tip: if you’ll repeat this a lot

The cheapest long-term approach is to create a persisted “keys per snapshot” table once:

```sql
CREATE TABLE snap_keys AS
SELECT snapshot_ts, processid, marker
FROM snaps
GROUP BY snapshot_ts, processid, marker;
```

Then each pair query runs *much* faster and with less RAM because it scans a far smaller table.

If you want, tell me how you plan to “repeat for each pair” (manual, bash loop, or SQL), and I’ll give you the cleanest way to generate all pairs without blowing memory.

####



## User

The SQL statement repeats the date strings in a couple of places. Is there any way to have the dates entered just once and assigned to avariable, then the vaiatble is used?

####


## ChatGPT

Yes — DuckDB supports **session variables**, so you can define the two dates once and reuse them.


## Cleanest Way: Use `SET VARIABLE`

Define the two snapshot dates once:

```sql
SET VARIABLE from_ts = DATE '2023-12-29';
SET VARIABLE to_ts   = DATE '2024-01-15';
```

Then reference them using `getvariable()`:

```sql
WITH
from_keys AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = getvariable('from_ts')
  GROUP BY processid, marker
),
to_keys AS (
  SELECT processid, marker
  FROM snaps
  WHERE snapshot_ts = getvariable('to_ts')
  GROUP BY processid, marker
)
SELECT
  getvariable('from_ts') AS from_ts,
  getvariable('to_ts')   AS to_ts,

  -- total rows
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = getvariable('from_ts')) AS from_rows,
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = getvariable('to_ts'))   AS to_rows,

  -- deleted keys
  (SELECT COUNT(*)
   FROM from_keys f
   LEFT JOIN to_keys t USING (processid, marker)
   WHERE t.processid IS NULL) AS deleted_barcodes,

  -- added keys
  (SELECT COUNT(*)
   FROM to_keys t
   LEFT JOIN from_keys f USING (processid, marker)
   WHERE f.processid IS NULL) AS added_barcodes;
```

Now you only change the dates once at the top.


## Alternative (pure SQL, no session variables)

If you prefer a single self-contained query, define a `params` CTE:

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_keys AS (
  SELECT processid, marker
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
  GROUP BY processid, marker
),
to_keys AS (
  SELECT processid, marker
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
  GROUP BY processid, marker
)
SELECT
  params.from_ts,
  params.to_ts,

  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.from_ts) AS from_rows,
  (SELECT COUNT(*) FROM snaps WHERE snapshot_ts = params.to_ts)   AS to_rows,

  (SELECT COUNT(*)
   FROM from_keys f
   LEFT JOIN to_keys t USING (processid, marker)
   WHERE t.processid IS NULL) AS deleted_barcodes,

  (SELECT COUNT(*)
   FROM to_keys t
   LEFT JOIN from_keys f USING (processid, marker)
   WHERE f.processid IS NULL) AS added_barcodes
FROM params;
```

This also keeps the dates in one place.


## Which should you use?

- If you're working interactively in DuckDB CLI → **use `SET VARIABLE`**

- If you want a copy-paste standalone query → **use the `params` CTE**


If you want, I can also give you a small SQL snippet that automatically picks the *next chronological snapshot* after a given date so you only supply one date instead of two.

####



## User

OK, lets do the same query (pure SQL) but counting aditions and deletions of BIN (bin_uri)

####


## ChatGPT

Sure. Here’s the same **pure SQL** (single query, dates entered once) but counting **BIN additions/deletions** using `bin_uri` instead of `(processid, marker)`.

This counts **distinct BINs** present in each snapshot, then:

- **deleted_bins** = BINs in `from_ts` but not in `to_ts`

- **added_bins** = BINs in `to_ts` but not in `from_ts`

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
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

### Notes

- `AND bin_uri IS NOT NULL` means “unassigned BIN” rows won’t affect the BIN counts. If you *do* want to treat NULL as a category, remove that filter (but then joins on NULL won’t match; you’d need `COALESCE(bin_uri,'__NULL__')`).

- This is counting **distinct BINs**, not rows. If you want *row additions/deletions by BIN assignment* (i.e., how many records changed BIN), that’s a different query.

If you tell me whether “BIN additions/deletions” means **distinct BINs appearing/disappearing** (what I did) or **records gaining/losing/changing a BIN**, I’ll give the exact version you want.

####



## User

Ok, how about we have a script to list the deleted BINs between two snapshots

####


## ChatGPT

Here’s a simple **bash script** that lists the **BINs (bin_uri) that were present in snapshot A but missing in snapshot B** (i.e., deleted BINs between two snapshots).

It prints one `bin_uri` per line (you can also switch to CSV output).


## `deleted_bins.sh`

```bash
#!/usr/bin/env bash
set -euo pipefail

# Usage:
#   ./deleted_bins.sh my.duckdb 2023-12-29 2024-01-15
#
# Requirements:
#   - DuckDB CLI installed (brew install duckdb)
#   - A DuckDB database file that has the `snaps` view already created
#     (or adjust the query to read_parquet directly)

DB="${1:?DuckDB file required (e.g. bold.duckdb)}"
FROM_TS="${2:?from snapshot date required (YYYY-MM-DD)}"
TO_TS="${3:?to snapshot date required (YYYY-MM-DD)}"

duckdb "$DB" -c "
WITH params AS (
  SELECT DATE '${FROM_TS}' AS from_ts, DATE '${TO_TS}' AS to_ts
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
"
```

Make it executable:

```bash
chmod +x deleted_bins.sh
```

Run it:

```bash
./deleted_bins.sh bold.duckdb 2023-12-29 2024-01-15
```


## Optional: write results to CSV

Replace the last `duckdb ... -c "..."` with:

```bash
duckdb "$DB" -c "
COPY (
  WITH params AS (
    SELECT DATE '${FROM_TS}' AS from_ts, DATE '${TO_TS}' AS to_ts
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
  ORDER BY f.bin_uri
) TO 'deleted_bins_${FROM_TS}_to_${TO_TS}.csv' (HEADER, DELIMITER ',');
"
echo "Wrote deleted_bins_${FROM_TS}_to_${TO_TS}.csv"
```


### If you *don’t* have a persistent DB/view

Tell me where your Parquet files live (e.g. `parquet/*.parquet`) and I’ll give you a version that doesn’t rely on the `snaps` view at all (it will query the Parquet directly).

####



## User

For a given snapshot, e.g. 16-Jan-2026 I want to list all distinct values of identification and identification_rank, and have these output as a TSV file.

####


## ChatGPT

You can do this directly from DuckDB and export to TSV in one step.

Below are two versions:

- If you already have the `snaps` view

- If you want to read directly from Parquet files


# Version 1 — Using your existing `snaps` view

This will:

- filter to one snapshot

- get distinct `(identification, identification_rank)`

- write a TSV file

```sql
COPY (
  SELECT DISTINCT
    identification,
    identification_rank
  FROM snaps
  WHERE snapshot_ts = DATE '2026-01-16'
  ORDER BY identification, identification_rank
)
TO 'identifications_2026-01-16.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
```

DuckDB uses `FORMAT CSV` even for TSV — you just change the delimiter.


# Version 2 — Querying Parquet directly (no view needed)

If your Parquet files are in `parquet/*.parquet` and already contain `snapshot_ts`:

```sql
COPY (
  SELECT DISTINCT
    identification,
    identification_rank
  FROM read_parquet('parquet/*.parquet')
  WHERE snapshot_ts = DATE '2026-01-16'
  ORDER BY identification, identification_rank
)
TO 'identifications_2026-01-16.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
```


# Run from command line (non-interactive)

```bash
duckdb bold.duckdb -c "
COPY (
  SELECT DISTINCT
    identification,
    identification_rank
  FROM snaps
  WHERE snapshot_ts = DATE '2026-01-16'
  ORDER BY identification, identification_rank
)
TO 'identifications_2026-01-16.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
"
```


# Optional refinements

### Exclude NULL values

```sql
WHERE snapshot_ts = DATE '2026-01-16'
  AND identification IS NOT NULL
  AND identification_rank IS NOT NULL
```

### Also include counts

If you’d like counts of how many records per combination:

```sql
COPY (
  SELECT
    identification,
    identification_rank,
    COUNT(*) AS n_records
  FROM snaps
  WHERE snapshot_ts = DATE '2026-01-16'
  GROUP BY identification, identification_rank
  ORDER BY identification, identification_rank
)
TO 'identifications_2026-01-16.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
```


If you want, I can also give you a small script that automatically loops over **all snapshots** and produces one TSV per snapshot.

####



## User

If I have two snapshots, how can I generate a list of every edit made for a given column? I’d want to group the edits into distinct from- to pairs and have counts for each

####


## ChatGPT

Yes. For two snapshots, the pattern is:

- join the two snapshots on the stable key: `(processid, marker)`

- compare the column of interest between the two versions

- keep only rows where the value changed

- group by `old_value, new_value`

- count how many times each transition occurred

## Example for one column

Say the column you want to analyze is `identification`.

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
)
SELECT
  f.identification AS from_value,
  t.identification AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t USING (processid, marker)
WHERE f.identification IS DISTINCT FROM t.identification
GROUP BY 1, 2
ORDER BY n DESC, from_value, to_value;
```

## Why `IS DISTINCT FROM`

This is important because it treats `NULL` properly:

- `NULL -> value` counts as a change

- `value -> NULL` counts as a change

- `NULL -> NULL` does not

## Reusable pattern for any column

Replace `identification` with any column you want, for example `bin_uri`, `country`, `identification_rank`, etc.

Example for `identification_rank`:

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_snap AS (
  SELECT
    processid,
    marker,
    identification_rank
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    processid,
    marker,
    identification_rank
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
)
SELECT
  f.identification_rank AS from_value,
  t.identification_rank AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t USING (processid, marker)
WHERE f.identification_rank IS DISTINCT FROM t.identification_rank
GROUP BY 1, 2
ORDER BY n DESC, from_value, to_value;
```

## If you want the actual records too

This version shows each changed barcode, not grouped:

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
)
SELECT
  f.processid,
  f.marker,
  f.identification AS from_value,
  t.identification AS to_value
FROM from_snap f
JOIN to_snap t USING (processid, marker)
WHERE f.identification IS DISTINCT FROM t.identification
ORDER BY f.processid, f.marker;
```

## Export grouped edits to TSV

```sql
COPY (
  WITH params AS (
    SELECT
      DATE '2023-12-29' AS from_ts,
      DATE '2024-01-15' AS to_ts
  ),
  from_snap AS (
    SELECT processid, marker, identification
    FROM snaps, params
    WHERE snapshot_ts = params.from_ts
  ),
  to_snap AS (
    SELECT processid, marker, identification
    FROM snaps, params
    WHERE snapshot_ts = params.to_ts
  )
  SELECT
    f.identification AS from_value,
    t.identification AS to_value,
    COUNT(*) AS n
  FROM from_snap f
  JOIN to_snap t USING (processid, marker)
  WHERE f.identification IS DISTINCT FROM t.identification
  GROUP BY 1, 2
  ORDER BY n DESC, from_value, to_value
)
TO 'identification_edits_2023-12-29_to_2024-01-15.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
```

## Important note

This only counts **edits to records present in both snapshots**. It does not include:

- added records

- deleted records

That is usually what you want for “edits.” If you want a combined report that includes:

- additions,

- deletions,

- and value changes for a column,

I can give you that too.

####



## User

I’d only wa t to compare values for 
processids in common to the two snapshots

####


## ChatGPT

Yes — then restrict the comparison to the intersection first.

There are two possible meanings:

1. compare rows only where the full barcode key `(processid, marker)` exists in both snapshots

2. compare all rows whose `processid` exists in both snapshots, even if markers differ

Your earlier wording suggests you want **processids in common**, so here is that version.

## Compare a column only for processids present in both snapshots

Example for `identification`:

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
common_processids AS (
  SELECT processid
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts

  INTERSECT

  SELECT processid
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
),
from_snap AS (
  SELECT
    s.processid,
    s.marker,
    s.identification
  FROM snaps s, params
  JOIN common_processids cp USING (processid)
  WHERE s.snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    s.processid,
    s.marker,
    s.identification
  FROM snaps s, params
  JOIN common_processids cp USING (processid)
  WHERE s.snapshot_ts = params.to_ts
)
SELECT
  f.identification AS from_value,
  t.identification AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t
  USING (processid, marker)
WHERE f.identification IS DISTINCT FROM t.identification
GROUP BY 1, 2
ORDER BY n DESC, from_value, to_value;
```

## What this does

- finds `processid` values present in both snapshots

- keeps only rows belonging to those processids

- then compares matching rows on `(processid, marker)`

- groups the edits into distinct `from_value -> to_value` transitions

So this excludes:

- rows whose `processid` appears in only one snapshot

- added/deleted records for processids not shared between snapshots

## If you want to compare only full shared barcodes

Then the simpler version is enough, because this join already limits to keys in common:

```sql
...
FROM from_snap f
JOIN to_snap t USING (processid, marker)
...
```

That is stricter than “processids in common”.

## Same pattern for another column

For `identification_rank`, just swap the column name:

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
common_processids AS (
  SELECT processid
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts

  INTERSECT

  SELECT processid
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
),
from_snap AS (
  SELECT
    s.processid,
    s.marker,
    s.identification_rank
  FROM snaps s, params
  JOIN common_processids cp USING (processid)
  WHERE s.snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    s.processid,
    s.marker,
    s.identification_rank
  FROM snaps s, params
  JOIN common_processids cp USING (processid)
  WHERE s.snapshot_ts = params.to_ts
)
SELECT
  f.identification_rank AS from_value,
  t.identification_rank AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t
  USING (processid, marker)
WHERE f.identification_rank IS DISTINCT FROM t.identification_rank
GROUP BY 1, 2
ORDER BY n DESC, from_value, to_value;
```

If you want, I can turn this into a template where you only change the two dates and the one column name.

####



## User

Ah OK, I would want to distinguish by markers, and I’d want to have the marker code in the output

####


## ChatGPT

Yes — then group by `marker` as well, so the output becomes:

- `marker`

- `from_value`

- `to_value`

- `count`

That way you see, for each marker code, how many rows changed from one value to another.

## Example for `identification`

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    processid,
    marker,
    identification
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
)
SELECT
  f.marker,
  f.identification AS from_value,
  t.identification AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t
  USING (processid, marker)
WHERE f.identification IS DISTINCT FROM t.identification
GROUP BY
  f.marker,
  f.identification,
  t.identification
ORDER BY
  f.marker,
  n DESC,
  from_value,
  to_value;
```

This compares only rows where the full key `(processid, marker)` exists in both snapshots, which sounds like what you want.



## Same pattern for `identification_rank`

```sql
WITH params AS (
  SELECT
    DATE '2023-12-29' AS from_ts,
    DATE '2024-01-15' AS to_ts
),
from_snap AS (
  SELECT
    processid,
    marker,
    identification_rank
  FROM snaps, params
  WHERE snapshot_ts = params.from_ts
),
to_snap AS (
  SELECT
    processid,
    marker,
    identification_rank
  FROM snaps, params
  WHERE snapshot_ts = params.to_ts
)
SELECT
  f.marker,
  f.identification_rank AS from_value,
  t.identification_rank AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t
  USING (processid, marker)
WHERE f.identification_rank IS DISTINCT FROM t.identification_rank
GROUP BY
  f.marker,
  f.identification_rank,
  t.identification_rank
ORDER BY
  f.marker,
  n DESC,
  from_value,
  to_value;
```


## Export to TSV

```sql
COPY (
  WITH params AS (
    SELECT
      DATE '2023-12-29' AS from_ts,
      DATE '2024-01-15' AS to_ts
  ),
  from_snap AS (
    SELECT
      processid,
      marker,
      identification
    FROM snaps, params
    WHERE snapshot_ts = params.from_ts
  ),
  to_snap AS (
    SELECT
      processid,
      marker,
      identification
    FROM snaps, params
    WHERE snapshot_ts = params.to_ts
  )
  SELECT
    f.marker,
    f.identification AS from_value,
    t.identification AS to_value,
    COUNT(*) AS n
  FROM from_snap f
  JOIN to_snap t
    USING (processid, marker)
  WHERE f.identification IS DISTINCT FROM t.identification
  GROUP BY
    f.marker,
    f.identification,
    t.identification
  ORDER BY
    f.marker,
    n DESC,
    from_value,
    to_value
)
TO 'identification_edits_by_marker_2023-12-29_to_2024-01-15.tsv'
(FORMAT CSV, DELIMITER '\t', HEADER);
```

If you want, I can also give you a version that outputs `from_ts` and `to_ts` as columns too, so multiple pairwise results can be concatenated later.
