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

# Kept in variables, because a query that fails inside <( ) would go unnoticed: two empty lists are equal.
rows="$(query "$counts")"
# CHECKSUM TABLE answers with "database.table".
sums="$(query "CHECKSUM TABLE $names EXTENDED")"
result="$(join -t $'\t' <(sed '/^$/d' <<<"$rows" | sort) <(sed -e '/^$/d' -e 's/^[^.]*\.//' <<<"$sums" | sort))"
[[ "$(grep -c . <<<"$result")" -eq ${#tables[@]} ]] || { echo "Not every table of $SITE was read. Don't use this result." >&2; exit 1; }
printf '%s\n' "$result"
