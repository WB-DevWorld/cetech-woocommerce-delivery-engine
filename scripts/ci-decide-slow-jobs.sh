#!/usr/bin/env bash
# Prints wordpress=run or wordpress=skip for the slow WordPress/WooCommerce CI job.
#
# It is skipped only for a pull request that is a draft or changes only documentation
# (docs/, Markdown, issue templates). Anything unclear, including a file list that cannot
# be read, means run. Expects EVENT, DRAFT and a checkout of the merge commit with its parent.
set -uo pipefail

decide() {
  echo "wordpress=$1"
  echo "WordPress/WooCommerce job: $1 ($2)" >&2
  exit 0
}

[ "${EVENT:-}" = "pull_request" ] || decide run "not a pull request"
[ "${DRAFT:-}" = "true" ] && decide skip "draft pull request"

# --no-renames lists both sides of a move, so moving code into docs/ still counts as code.
files="$(git -c core.quotePath=false diff --name-only --no-renames HEAD^1 HEAD)" || decide run "changed files could not be read"
[ -n "$files" ] || decide run "no changed files found"

while IFS= read -r file; do
  case "$file" in
    docs/* | *.md | .github/ISSUE_TEMPLATE/*) ;;
    *) decide run "$file is not documentation" ;;
  esac
done <<< "$files"
decide skip "documentation only"
