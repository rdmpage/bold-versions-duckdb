#!/usr/bin/env bash
# Import classified change TSV files into a SQLite database.
#
# Usage: ./scripts/import_changes_to_sqlite.sh [db_file]
#
# Imports all results/changes_*.tsv files into a single 'changes' table.
# Default database: changes.db

set -euo pipefail

DB="${1:-changes.db}"
TSV_DIR="results"

# Find all change TSV files
shopt -s nullglob
files=("$TSV_DIR"/changes_*.tsv)
shopt -u nullglob

if [ ${#files[@]} -eq 0 ]; then
  echo "No changes_*.tsv files found in $TSV_DIR/" >&2
  exit 1
fi

echo "Importing ${#files[@]} file(s) into $DB"

# Create table (drop if exists)
sqlite3 "$DB" "
DROP TABLE IF EXISTS changes;
CREATE TABLE changes (
    from_ts TEXT,
    to_ts TEXT,
    processid TEXT,
    marker_code TEXT,
    action TEXT,
    field TEXT,
    from_value TEXT,
    to_value TEXT
);
"

# Import each file
for f in "${files[@]}"; do
  echo "  Importing: $f"
  # Skip the header line, then import
  tail -n +2 "$f" | sqlite3 "$DB" ".mode tabs" ".import /dev/stdin changes"
done

# Create indexes for common queries
echo "Creating indexes..."
sqlite3 "$DB" "
CREATE INDEX IF NOT EXISTS idx_changes_action ON changes(action);
CREATE INDEX IF NOT EXISTS idx_changes_processid ON changes(processid);
CREATE INDEX IF NOT EXISTS idx_changes_field ON changes(field);
CREATE INDEX IF NOT EXISTS idx_changes_from_ts ON changes(from_ts, to_ts);
CREATE INDEX IF NOT EXISTS idx_changes_from_value ON changes(from_value) WHERE field = 'bin_uri';
CREATE INDEX IF NOT EXISTS idx_changes_to_value ON changes(to_value) WHERE field = 'bin_uri';
"

# Summary
echo ""
echo "Done. Summary:"
sqlite3 "$DB" "
SELECT action, COUNT(*) AS n FROM changes GROUP BY action ORDER BY n DESC;
"
echo ""
sqlite3 "$DB" "SELECT COUNT(*) || ' total rows' FROM changes;"
echo "Database: $DB"
