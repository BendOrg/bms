#!/usr/bin/env bash
# Refuses a change to tests/Support/released-migrations.sha256 that is not a pure
# append: every line the base commit holds must still be there, unchanged and in
# the same place (#338). Together with MigrationsTest, which requires every
# migration to be listed, this keeps the list of frozen migrations complete.
# Usage: scripts/check-migration-list.sh <base-ref>   (CI passes the pull request's base)
set -euo pipefail

if [ $# -ne 1 ]; then
  echo "usage: $0 <base-ref>" >&2
  exit 2
fi

list=tests/Support/released-migrations.sha256
if ! before=$(git show "$1:$list" 2>/dev/null); then
  echo "$1 has no $list yet; nothing to compare."
  exit 0
fi
after=$(cat "$list")
# A newline after each, so a line made longer does not pass as a prefix.
before+=$'\n'
after+=$'\n'

if [[ "$after" != "$before"* ]]; then
  echo "::error::$list may only grow at its end. These lines of $1 were changed, moved or removed:" >&2
  diff <(printf '%s\n' "$before") <(printf '%s\n' "$after") | grep '^<' >&2 || true
  echo "A released migration is frozen: put the change in a new migration (CONTRIBUTING.md)." >&2
  exit 1
fi
echo "$list only grows at its end."
