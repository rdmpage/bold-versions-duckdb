-- Pairwise snapshot comparison: added, deleted, and updated barcodes.
--
-- Expects DuckDB variables already set:
--   from_file  — path to the earlier Parquet file
--   to_file    — path to the later Parquet file
--   from_ts    — ISO date of the earlier snapshot
--   to_ts      — ISO date of the later snapshot

WITH
from_data AS (
  SELECT processid, marker_code, row_hash
  FROM read_parquet(getvariable('from_file'))
),
to_data AS (
  SELECT processid, marker_code, row_hash
  FROM read_parquet(getvariable('to_file'))
)
SELECT
  getvariable('from_ts') AS from_ts,
  getvariable('to_ts')   AS to_ts,
  (SELECT COUNT(*) FROM from_data) AS from_rows,
  (SELECT COUNT(*) FROM to_data)   AS to_rows,
  (SELECT COUNT(*)
   FROM from_data f
   LEFT JOIN to_data t USING (processid, marker_code)
   WHERE t.processid IS NULL) AS deleted,
  (SELECT COUNT(*)
   FROM to_data t
   LEFT JOIN from_data f USING (processid, marker_code)
   WHERE f.processid IS NULL) AS added,
  (SELECT COUNT(*)
   FROM from_data f
   JOIN to_data t USING (processid, marker_code)
   WHERE f.row_hash != t.row_hash) AS updated;
