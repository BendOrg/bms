#!/usr/bin/env bash
# Names, one per line, the migrations this change adds to tests/Support/rebaselined-migrations.txt:
# listed in the working tree's copy but not in the base ref's (#363, #364). A path the base lists
# already is not new, so a rebaseline counts only in the pull request that adds its line. Prints
# nothing when there is no such file, or it adds nothing.
# scripts/check-migration-list.sh uses it to relax its check for those lines only, and CI's upgrade
# job skips the upgrade when it prints anything: a rebaselined migration cannot migrate a database
# an earlier release built, so staging is rebuilt from the seeders instead (docs/operations.md).
# Usage: scripts/new-rebaselines.sh <base-ref>
set -euo pipefail

if [ $# -ne 1 ]; then
  echo "usage: $0 <base-ref>" >&2
  exit 2
fi

rebaselined=tests/Support/rebaselined-migrations.txt
[ -f "$rebaselined" ] || exit 0

# The paths a rebaselined-migrations.txt lists (comments and blank lines left out).
paths() {
  awk '$0 !~ /^#/ && NF > 0 { print $1 }'
}

already=$(git show "$1:$rebaselined" 2>/dev/null | paths || true)
# Through the environment: an awk -v value may not hold a newline on every awk.
paths <"$rebaselined" | ALREADY="$already" awk '
  BEGIN { n = split(ENVIRON["ALREADY"], a, "\n"); for (i = 1; i <= n; i++) seen[a[i]] = 1 }
  !($1 in seen)'
