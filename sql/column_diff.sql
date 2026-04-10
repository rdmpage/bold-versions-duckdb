-- Column-level diff between two snapshots.
--
-- The placeholder __COLUMN__ is replaced by the shell script with the
-- actual column name before execution.
--
-- Expects DuckDB variables already set:
--   from_file  — path to the earlier Parquet file
--   to_file    — path to the later Parquet file
--   from_ts    — ISO date of the earlier snapshot
--   to_ts      — ISO date of the later snapshot

WITH
from_snap AS (
  SELECT processid, marker_code, __COLUMN__
  FROM read_parquet(getvariable('from_file'))
),
to_snap AS (
  SELECT processid, marker_code, __COLUMN__
  FROM read_parquet(getvariable('to_file'))
)
SELECT
  getvariable('from_ts') AS from_ts,
  getvariable('to_ts')   AS to_ts,
  f.marker_code,
  CAST(f.__COLUMN__ AS VARCHAR) AS from_value,
  CAST(t.__COLUMN__ AS VARCHAR) AS to_value,
  COUNT(*) AS n
FROM from_snap f
JOIN to_snap t USING (processid, marker_code)
WHERE f.__COLUMN__ IS DISTINCT FROM t.__COLUMN__
GROUP BY f.marker_code, f.__COLUMN__, t.__COLUMN__
ORDER BY n DESC, f.marker_code
