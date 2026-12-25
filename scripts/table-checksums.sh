#!/usr/bin/env bash
# Prints the row count and checksum of every table of a shop, one line per table.
# Run it before a backup and after a restore, and compare the two files with diff.
# It only reads. Usage: scripts/table-checksums.sh /path/to/wordpress > before.txt
# Pause orders first: a shop that is in use changes between the two runs.
set -euo pipefail

SITE="${1:?Usage: $0 /path/to/wordpress}"

query() {
	wp --path="$SITE" db query "$1" --skip-column-names --batch
}

mapfile -t tables < <(wp --path="$SITE" db tables --all-tables-with-prefix --format=list)
[[ ${#tables[@]} -gt 0 ]] || { echo "No tables found in $SITE" >&2; exit 1; }

counts=""
names=""
for table in "${tables[@]}"; do
	counts+="${counts:+ UNION ALL }SELECT '$table', COUNT(*) FROM \`$table\`"
	names+="${names:+, }\`$table\`"
done

# CHECKSUM TABLE answers with "database.table".
join -t $'\t' <(query "$counts" | sed '/^$/d' | sort) <(query "CHECKSUM TABLE $names EXTENDED" | sed -e '/^$/d' -e 's/^[^.]*\.//' | sort)
