-- Pairwise snapshot summary: processid and BIN adds/deletes.
--
-- Expects DuckDB variables:
--   from_file, to_file, from_ts, to_ts

WITH
from_pids AS (
    SELECT DISTINCT processid FROM read_parquet(getvariable('from_file'))
),
to_pids AS (
    SELECT DISTINCT processid FROM read_parquet(getvariable('to_file'))
),
from_bins AS (
    SELECT DISTINCT bin_uri FROM read_parquet(getvariable('from_file')) WHERE bin_uri IS NOT NULL
),
to_bins AS (
    SELECT DISTINCT bin_uri FROM read_parquet(getvariable('to_file')) WHERE bin_uri IS NOT NULL
)
SELECT
    getvariable('from_ts') AS from_ts,
    getvariable('to_ts')   AS to_ts,
    (SELECT COUNT(*) FROM read_parquet(getvariable('from_file'))) AS from_rows,
    (SELECT COUNT(*) FROM read_parquet(getvariable('to_file')))   AS to_rows,
    (SELECT COUNT(*) FROM from_pids) AS from_processids,
    (SELECT COUNT(*) FROM to_pids)   AS to_processids,
    (SELECT COUNT(*) FROM to_pids t LEFT JOIN from_pids f USING (processid)
     WHERE f.processid IS NULL) AS pids_added,
    (SELECT COUNT(*) FROM from_pids f LEFT JOIN to_pids t USING (processid)
     WHERE t.processid IS NULL) AS pids_deleted,
    (SELECT COUNT(*) FROM from_bins) AS from_bins,
    (SELECT COUNT(*) FROM to_bins)   AS to_bins,
    (SELECT COUNT(*) FROM to_bins t LEFT JOIN from_bins f USING (bin_uri)
     WHERE f.bin_uri IS NULL) AS bins_added,
    (SELECT COUNT(*) FROM from_bins f LEFT JOIN to_bins t USING (bin_uri)
     WHERE t.bin_uri IS NULL) AS bins_deleted;
