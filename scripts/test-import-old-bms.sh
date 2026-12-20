#!/usr/bin/env bash
# Tests scripts/import-old-bms.sh without Sail and without a server: the refusals (no arguments,
# staging, an unknown target, production without BMS_PRODUCTION_SSH, a folder missing a file), and the
# production run against stand-ins for ssh and scp, which record what they were asked to do, so we can
# see that the server folder is removed whatever happens. Never reaches the local database.
# CI runs it in the test job.
# Usage: bash scripts/test-import-old-bms.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script="$here/import-old-bms.sh"
fixture=$(cd "$here/../tests/Support/OldBms" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# Stand-ins for ssh and scp: each call is one line in a log. ssh answers the PHP version question
# with FAKE_PHP_VERSION, and the check and the write with FAKE_CHECK_RC and FAKE_WRITE_RC.
mkdir -p "$tmp/bin"
cat >"$tmp/bin/ssh" <<'SH'
#!/usr/bin/env bash
host="$1"
shift
echo "$host :: $*" >>"$FAKE_LOG/ssh.log"
case "$*" in
  *PHP_MAJOR_VERSION*) echo "${FAKE_PHP_VERSION:-8.3}" ;;
  *bms:import*--check*) echo "check output"; exit "${FAKE_CHECK_RC:-0}" ;;
  *bms:import*) echo "write output"; exit "${FAKE_WRITE_RC:-0}" ;;
esac
exit 0
SH
cat >"$tmp/bin/scp" <<'SH'
#!/usr/bin/env bash
echo "$*" >>"$FAKE_LOG/scp.log"
SH
chmod +x "$tmp/bin/ssh" "$tmp/bin/scp"

failures=0
expect() { # description, condition result (0 = true)
  if [ "$2" -eq 0 ]; then
    echo "ok: $1"
  else
    echo "NOT OK: $1"
    failures=$((failures + 1))
  fi
}

has() { # text, needle -> 0 when the text holds the needle
  grep -qF -- "$2" <<<"$1" && echo 0 || echo 1
}

run() { # stdin, arguments... -> sets out and rc; resets the stand-ins' logs
  local input="$1"
  shift
  rm -f "$tmp/ssh.log" "$tmp/scp.log"
  touch "$tmp/ssh.log" "$tmp/scp.log"
  rc=0
  out=$(printf '%s' "$input" | PATH="$tmp/bin:$PATH" FAKE_LOG="$tmp" bash "$script" "$@" 2>&1) || rc=$?
}

expect "the script parses (bash -n)" "$(bash -n "$script" && echo 0 || echo 1)"

run ""
expect "no arguments exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "no arguments prints the usage" "$(has "$out" 'Usage: scripts/import-old-bms.sh local <csv-folder>')"

run "" staging "$fixture"
expect "staging exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "staging prints the usage" "$(has "$out" 'Usage:')"
expect "staging says why" "$(has "$out" 'Staging holds made-up data only; the import never runs there.')"
expect "staging never reaches the server" "$([ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"

run "" elsewhere "$fixture"
expect "an unknown target exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "an unknown target prints the usage" "$(has "$out" 'Usage:')"
expect "an unknown target is not called staging" "$([ "$(has "$out" 'Staging holds')" -eq 1 ] && echo 0 || echo 1)"

rc=0
out=$(env -u BMS_PRODUCTION_SSH PATH="$tmp/bin:$PATH" FAKE_LOG="$tmp" bash "$script" production "$fixture" --as admin@example.test --access-group residents 2>&1 </dev/null) || rc=$?
expect "production without BMS_PRODUCTION_SSH exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "production without BMS_PRODUCTION_SSH says so" "$(has "$out" 'BMS_PRODUCTION_SSH is not set.')"
expect "production without BMS_PRODUCTION_SSH never reaches a server" "$([ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"

mkdir "$tmp/no-lots"
cp "$fixture"/*.csv "$tmp/no-lots/"
rm "$tmp/no-lots/lots.csv"
run "" local "$tmp/no-lots" --access-group residents
expect "a folder without lots.csv exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a folder without lots.csv names it" "$(has "$out" 'has no lots.csv.')"
expect "a folder without lots.csv names no file that is there" "$([ "$(has "$out" 'has no people.csv')" -eq 1 ] && echo 0 || echo 1)"

run "" local "$tmp/nowhere" --access-group residents
expect "a folder that is not there exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a folder that is not there is named" "$(has "$out" "There is no folder $tmp/nowhere.")"

run "" local "$fixture" --as admin@example.test
expect "a local run refuses --as (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a local run says where its admin comes from" "$(has "$out" 'IMPORT_ADMIN_EMAIL from .env')"

export BMS_PRODUCTION_SSH=import-test-host
run "" production "$fixture" --as admin@example.test --fresh
expect "production refuses --fresh (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
run "" production "$fixture" --access-group residents
expect "production needs --as (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "production without --as never reaches the server" "$([ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"
run "" production "$fixture" --as admin@example.test --frobnicate
expect "an unknown option exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "an unknown option is named" "$(has "$out" 'Unknown option: --frobnicate')"

# The server's PHP is not 8.3: nothing is copied.
FAKE_PHP_VERSION=8.1 run "" production "$fixture" --as admin@example.test --access-group residents
expect "a PHP that is not 8.3 exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a PHP that is not 8.3 is named" "$(has "$out" "reports PHP '8.1', not 8.3")"
expect "a PHP that is not 8.3 makes no folder" "$([ "$(has "$(cat "$tmp/ssh.log")" 'mkdir')" -eq 1 ] && echo 0 || echo 1)"
expect "the default PHP is /usr/local/bin/php" "$(has "$(cat "$tmp/ssh.log")" '/usr/local/bin/php -r')"
expect "a PHP that is not 8.3 copies nothing" "$([ ! -s "$tmp/scp.log" ] && echo 0 || echo 1)"

folder_of() { # the server folder named in the mkdir call
  sed -n 's/.*mkdir -m 700 \(storage\/app\/private\/import-[0-9TZ]*\).*/\1/p' "$tmp/ssh.log" | head -n 1
}
removed() { # 0 when the last ssh call removed that folder
  tail -n 1 "$tmp/ssh.log" | grep -qF -- "rm -rf -- $1" && echo 0 || echo 1
}

# A check with problems: no write, and the folder goes.
FAKE_CHECK_RC=1 run $'y\n' production "$fixture" --as admin@example.test --access-group residents
made=$(folder_of)
expect "a failed check exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "the folder is made under the app root, private" "$(has "$(cat "$tmp/ssh.log")" "cd bms-production.bend.org.au && mkdir -p storage/app/private && mkdir -m 700 $made")"
expect "the eight files are copied into it" "$(has "$(cat "$tmp/scp.log")" "lots.csv $fixture/lot_owners.csv")"
expect "the copy goes to that folder" "$(has "$(cat "$tmp/scp.log")" "import-test-host:bms-production.bend.org.au/$made/")"
expect "the check runs the live release with the server's PHP" "$(has "$(cat "$tmp/ssh.log")" "cd bms-production.bend.org.au && /usr/local/bin/php current/artisan bms:import $made --as=admin@example.test --access-group=residents --check")"
expect "a failed check writes nothing" "$(grep -c 'bms:import' "$tmp/ssh.log" | grep -qx 1 && echo 0 || echo 1)"
expect "a failed check removes the folder" "$(removed "$made")"

# A clean check, and "n": nothing written, the folder goes.
run $'n\n' production "$fixture" --as admin@example.test --access-group residents
made=$(folder_of)
expect "answering n exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "answering n says nothing was written" "$(has "$out" 'Nothing was written.')"
expect "answering n writes nothing" "$(grep -c 'bms:import' "$tmp/ssh.log" | grep -qx 1 && echo 0 || echo 1)"
expect "answering n removes the folder" "$(removed "$made")"

# A write that stops part way: the folder still goes.
FAKE_WRITE_RC=1 run $'y\n' production "$fixture" --as admin@example.test --access-group residents
made=$(folder_of)
expect "a failed write exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a failed write points to rebuilding" "$(has "$out" 'must be rebuilt before trying again')"
expect "a failed write removes the folder" "$(removed "$made")"

# A clean run, with the access group read from the question (no --access-group) and overrides for the PHP and the app root.
BMS_PRODUCTION_PHP=/opt/php83/bin/php BMS_PRODUCTION_ROOT='~/bms-other' run $'residents\ny\n' production "$fixture" --as admin@example.test
made=$(folder_of)
expect "a clean run exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "a clean run writes with the same options" "$(has "$(cat "$tmp/ssh.log")" "cd bms-other && /opt/php83/bin/php current/artisan bms:import $made --as=admin@example.test --access-group=residents")"
expect "a clean run says it finished" "$(has "$out" 'The import on production finished.')"
expect "a clean run removes the folder last" "$(removed "$made")"

if [ "$failures" -ne 0 ]; then
  echo "$out"
  echo "$failures import-script check(s) failed" >&2
  exit 1
fi
echo "All import-script checks passed"
