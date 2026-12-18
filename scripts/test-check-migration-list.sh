#!/usr/bin/env bash
# Tests scripts/check-migration-list.sh in a throwaway git repository: the list may
# only grow at its end, and a rebaselined migration may change its line only in the
# pull request that lists it in tests/Support/rebaselined-migrations.txt, never
# after (#364); and scripts/new-rebaselines.sh, which names the migrations a pull
# request adds to that file. Needs git. CI runs it in the test job.
# Usage: bash scripts/test-check-migration-list.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

cd "$tmp"
git init -q
git config user.email made-up@example.test
git config user.name "Made-up Tester"
mkdir -p tests/Support
list=tests/Support/released-migrations.sha256
rebaselined=tests/Support/rebaselined-migrations.txt
header='# Released migrations changed in place by a ruling.'

failures=0
# expect <pass|fail> <what>: runs the script against the commit "base" with the working tree as it is.
expect() {
  local outcome=pass
  bash "$here/check-migration-list.sh" base >/dev/null 2>&1 || outcome=fail
  if [ "$outcome" = "$1" ]; then
    echo "ok   $2"
  else
    echo "FAIL $2 (expected $1, got $outcome)"
    failures=$((failures + 1))
  fi
}
# base <list lines> <rebaselined lines>: commits a base with that list and rebaselined file ("-" for none).
base() {
  git checkout -q --orphan "b$RANDOM$RANDOM" 2>/dev/null
  git rm -rq --cached . 2>/dev/null || true
  rm -f "$list" "$rebaselined"
  printf '%s\n' "$1" >"$list"
  if [ "$2" != "-" ]; then printf '%s\n%s\n' "$header" "$2" >"$rebaselined"; fi
  git add -A
  git commit -qm base
  git tag -f base >/dev/null
}

a='aaaa  db/2026_01_01_000000_a.php'
b='bbbb  db/2026_01_02_000000_b.php'
b2='b222  db/2026_01_02_000000_b.php'
c='cccc  db/2026_01_03_000000_c.php'

base "$a"$'\n'"$b" -
printf '%s\n' "$a" "$b" "$c" >"$list"
expect pass 'a line appended at the end'

base "$a"$'\n'"$b" -
printf '%s\n' "$a" "$b2" >"$list"
expect fail 'a released line changed'

base "$a"$'\n'"$b" -
printf '%s\n' "$a" "$b2" >"$list"
printf '%s\n' "$header" >"$rebaselined"
expect fail 'a released line changed, with a rebaselined file that lists nothing'

base "$a"$'\n'"$b" -
printf '%s\n' "$a" "$b2" >"$list"
: >"$rebaselined"
expect fail 'a released line changed, with an empty rebaselined file'

base "$a"$'\n'"$b" -
printf '%s\n' "$a" "$b2" >"$list"
printf '%s\n%s\n' "$header" 'db/2026_01_02_000000_b.php  #363' >"$rebaselined"
expect pass 'a rebaselined line changed in the pull request that lists it'

a2='a222  db/2026_01_01_000000_a.php'
base "$a"$'\n'"$b" -
printf '%s\n' "$a2" "$b2" >"$list"
printf '%s\n%s\n%s\n' "$header" 'db/2026_01_01_000000_a.php  #363' 'db/2026_01_02_000000_b.php  #363' >"$rebaselined"
expect pass 'two rebaselined lines changed in the pull request that lists them'

base "$a"$'\n'"$b" 'db/2026_01_02_000000_b.php  #363'
printf '%s\n' "$a" "$b2" >"$list"
expect fail 'a rebaselined line changed again after the pull request that listed it'

base "$a"$'\n'"$b" 'db/2026_01_02_000000_b.php  #363'
printf '%s\n' "$a" "$b2" >"$list"
printf '%s\n%s\n%s\n' "$header" 'db/2026_01_02_000000_b.php  #363' 'db/2026_01_03_000000_c.php  #400' >"$rebaselined"
expect fail 'a rebaselined line changed again while another pull request lists a new one'

# expect_new <expected paths, space-separated, or ""> <what>: new-rebaselines.sh against "base".
expect_new() {
  local got
  got=$(bash "$here/new-rebaselines.sh" base 2>/dev/null | tr '\n' ' ' | sed 's/ $//')
  if [ "$got" = "$1" ]; then
    echo "ok   $2"
  else
    echo "FAIL $2 (expected '$1', got '$got')"
    failures=$((failures + 1))
  fi
}

base "$a"$'\n'"$b" -
rm -f "$rebaselined"
expect_new '' 'no rebaselined file: nothing new'

base "$a"$'\n'"$b" -
: >"$rebaselined"
expect_new '' 'an empty rebaselined file: nothing new'

base "$a"$'\n'"$b" -
printf '%s\n%s\n' "$header" 'db/2026_01_02_000000_b.php  #363' >"$rebaselined"
expect_new 'db/2026_01_02_000000_b.php' 'a line the pull request adds is new'

base "$a"$'\n'"$b" 'db/2026_01_02_000000_b.php  #363'
expect_new '' 'a line the base lists already is not new'

base "$a"$'\n'"$b" 'db/2026_01_02_000000_b.php  #363'
printf '%s\n%s\n%s\n' "$header" 'db/2026_01_02_000000_b.php  #363' 'db/2026_01_03_000000_c.php  #400' >"$rebaselined"
expect_new 'db/2026_01_03_000000_c.php' 'only the line added after the base is new'

if [ "$failures" -gt 0 ]; then
  echo "$failures case(s) failed." >&2
  exit 1
fi
echo "PASS: check-migration-list.sh and new-rebaselines.sh"
