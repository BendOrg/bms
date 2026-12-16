#!/usr/bin/env bash
# Makes a .env for your own machine from .env.example (#241). .env.example holds the values for
# production; each "#dev KEY=value" line in it replaces the KEY= line that follows it.
#
#   scripts/dev-env.sh            writes .env, and refuses if it exists
#   scripts/dev-env.sh <file>     writes <file> instead
set -euo pipefail

cd "$(dirname "$0")/.."
target=${1:-.env}

if [ -e "$target" ]; then
  echo "$target exists already; move it away first if you want a new one." >&2
  exit 1
fi

awk '
  /^#dev [A-Z0-9_]+=/ { line = substr($0, 6); key = line; sub(/=.*/, "", key); dev[key] = line; next }
  /^[A-Z0-9_]+=/      { key = $0; sub(/=.*/, "", key); if (key in dev) { print dev[key]; delete dev[key]; next } }
  { print }
  END { for (key in dev) { print "#dev line for " key " has no " key "= line after it" > "/dev/stderr"; bad = 1 } exit bad }
' .env.example >"$target"

echo "Wrote $target. Set SEED_PASSWORD in it (12 characters or more) before you seed the database."
