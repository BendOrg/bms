#!/usr/bin/env bash
# Tests scripts/import-old-bms.sh without Sail and without a server: the refusals (no arguments,
# an unknown target, a server without its SSH target, a folder missing a file, a CSV
# folder inside the local import folder or inside the repository where git does not ignore it, a server
# that is not production), the local run in a made-up
# repository with a stand-in for Sail, and the staging and production runs against a stand-in for ssh. The stand-ins
# record what they were asked to do, so we can see that the server folder is removed whatever happens,
# a second Ctrl-C during the clean-up included.
# Never touches this repository's storage or database.
# CI runs it in the test job.
# Usage: bash scripts/test-import-old-bms.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script="$here/import-old-bms.sh"
tracked_fixture=$(cd "$here/../tests/Support/OldBms" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
# The made-up CSVs, copied out of the repository: the script refuses a folder inside it that git does
# not ignore, and tests/Support/OldBms is tracked.
mkdir "$tmp/csv"
cp "$tracked_fixture"/*.csv "$tmp/csv/"
fixture="$tmp/csv"

# A stand-in for ssh: each call is one line in a log, starting with "-n" when it was given. Like the
# real ssh it reads its stdin unless given -n (into a file, so the copies can be compared). It answers
# the PHP version question with FAKE_PHP_VERSION, the APP_ENV question with FAKE_APP_ENV, and the check
# and the write with FAKE_CHECK_RC and FAKE_WRITE_RC. scp must not be used at all.
mkdir -p "$tmp/bin"
cat >"$tmp/bin/ssh" <<'SH'
#!/usr/bin/env bash
flag="  "
if [ "${1:-}" = "-n" ]; then
  flag="-n"
  shift
fi
host="$1"
shift
echo "$flag $host :: $*" >>"$FAKE_LOG/ssh.log"
if [ "$flag" != "-n" ]; then
  cat >>"$FAKE_LOG/stdin"
fi
case "$*" in
  *"rm -rf"*)
    # A second Ctrl-C while the clean-up runs: the signal reaches the script, not this stand-in.
    if [ -n "${FAKE_INT_ON_RM:-}" ]; then
      kill -INT "$PPID"
      sleep 0.3
    fi
    ;;
  *PHP_MAJOR_VERSION*) echo "${FAKE_PHP_VERSION:-8.5}" ;;
  *IMPORT_ADMIN_EMAIL*) echo "IMPORT_ADMIN_EMAIL=staging-admin@example.test" ;;
  *"[ ! -e "*) exit "${FAKE_LEFTOVER_RC:-0}" ;;
  *migrate:fresh*)
    # Ctrl-C while the server works.
    if [ -n "${FAKE_INT_ON_FRESH:-}" ]; then
      kill -INT "$PPID"
      exit 255
    fi
    exit "${FAKE_FRESH_RC:-0}" ;;
  *--ready*) echo "ready output"; exit "${FAKE_READY_RC:-0}" ;;
  *APP_ENV*) echo "  export APP_ENV = \"${FAKE_APP_ENV-production}\"  # set by hand" ;;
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

# A made-up repository for the local runs: a copy of the script, a .env and a stand-in for Sail,
# which logs each call and answers the check with FAKE_CHECK_RC.
repo="$tmp/repo"
mkdir -p "$repo/scripts" "$repo/vendor/bin" "$repo/storage/app/private/import"
cp "$script" "$repo/scripts/import-old-bms.sh"
cat >"$repo/vendor/bin/sail" <<'SH'
#!/usr/bin/env bash
echo "$*" >>"$FAKE_LOG/sail.log"
case "$*" in
  *bms:import*--check*) exit "${FAKE_CHECK_RC:-0}" ;;
esac
exit 0
SH
chmod +x "$repo/vendor/bin/sail"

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

under_test="$script"
run() { # stdin, arguments... -> sets out and rc; resets the stand-ins' logs
  local input="$1"
  shift
  rm -f "$tmp/ssh.log" "$tmp/scp.log" "$tmp/sail.log" "$tmp/stdin"
  touch "$tmp/ssh.log" "$tmp/scp.log" "$tmp/sail.log" "$tmp/stdin"
  rc=0
  out=$(printf '%s' "$input" | PATH="$tmp/bin:$PATH" FAKE_LOG="$tmp" bash "$under_test" "$@" 2>&1) || rc=$?
}

expect "the script parses (bash -n)" "$(bash -n "$script" && echo 0 || echo 1)"

run ""
expect "no arguments exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "no arguments prints the usage" "$(has "$out" 'Usage: scripts/import-old-bms.sh local <csv-folder>')"

rc=0
out=$(env -u BMS_STAGING_SSH PATH="$tmp/bin:$PATH" FAKE_LOG="$tmp" bash "$script" staging "$fixture" --access-group residents 2>&1 </dev/null) || rc=$?
expect "staging without BMS_STAGING_SSH exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "staging without BMS_STAGING_SSH says so" "$(has "$out" 'BMS_STAGING_SSH is not set.')"

run "" elsewhere "$fixture"
expect "an unknown target exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "an unknown target prints the usage" "$(has "$out" 'Usage:')"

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

BMS_PRODUCTION_SSH=import-test-host run $'y\n' production "$tracked_fixture" --as admin@example.test --access-group residents
expect "a CSV folder tracked in the repository exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a CSV folder tracked in the repository is explained" "$(has "$out" 'is inside the repository, and git does not ignore people.csv there')"
expect "a CSV folder tracked in the repository never reaches the server" "$([ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"

# Local runs, in the made-up repository.
under_test="$repo/scripts/import-old-bms.sh"
import_dir="$repo/storage/app/private/import"
printf 'APP_NAME=BMS\nIMPORT_ADMIN_EMAIL=old@example.test\n  export IMPORT_ADMIN_EMAIL = admin@example.test   # the admin for local runs\n' >"$repo/.env"

# A CSV folder inside the repository is taken only when git ignores its files. The made-up repository
# becomes a git repository for these two runs, and stops being one after.
git init -q "$repo"
printf '/ignored/\n' >"$repo/.gitignore"
mkdir -p "$repo/csv" "$repo/ignored/csv"
cp "$fixture"/*.csv "$repo/csv/"
cp "$fixture"/*.csv "$repo/ignored/csv/"
run $'n\n' local "$repo/csv" --access-group residents
expect "a CSV folder in the repository that git does not ignore exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a CSV folder in the repository that git does not ignore is explained" "$(has "$out" 'is inside the repository, and git does not ignore people.csv there')"
expect "a CSV folder in the repository that git does not ignore runs nothing" "$([ ! -s "$tmp/sail.log" ] && echo 0 || echo 1)"
run $'n\n' local "$repo/ignored/csv" --access-group residents
expect "a CSV folder that git ignores is taken (rc=$rc)" "$([ "$rc" -eq 0 ] && grep -q 'bms:import' "$tmp/sail.log" && echo 0 || echo 1)"
rm -rf "$repo/.git" "$repo/.gitignore" "$repo/csv" "$repo/ignored"

# A CSV folder inside the import folder would be emptied before it is copied: refused, nothing removed.
mkdir -p "$import_dir/batch"
cp "$fixture"/*.csv "$import_dir/batch/"
echo "kept" >"$import_dir/earlier.txt"
run $'y\n' local "$import_dir/batch" --access-group residents
expect "a CSV folder inside the import folder exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a CSV folder inside the import folder is explained" "$(has "$out" 'which a local run empties before it copies the files there')"
expect "a CSV folder inside the import folder is not removed" "$([ -f "$import_dir/batch/lots.csv" ] && [ -f "$import_dir/earlier.txt" ] && echo 0 || echo 1)"
expect "a CSV folder inside the import folder runs nothing" "$([ ! -s "$tmp/sail.log" ] && echo 0 || echo 1)"
rm -rf "$import_dir/batch"
cp "$fixture"/*.csv "$import_dir/"
run $'y\n' local "$import_dir" --access-group residents
expect "the import folder itself as the CSV folder exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "the import folder itself is not emptied" "$([ -f "$import_dir/lots.csv" ] && [ -f "$import_dir/earlier.txt" ] && echo 0 || echo 1)"

# A fresh local run: the import folder emptied and filled, the database rebuilt and prepared, the
# check, then the write, as the admin from .env (export, spaces and a comment allowed).
run $'y\n' local "$fixture" --fresh --access-group residents
expect "a fresh local run exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "the import folder is emptied first" "$([ ! -e "$import_dir/earlier.txt" ] && echo 0 || echo 1)"
expect "the import folder holds the eight files as they are" "$(diff -r "$fixture" "$import_dir" >/dev/null && echo 0 || echo 1)"
expect "the import folder is private" "$(ls -ld "$import_dir" | grep -q '^drwx------' && echo 0 || echo 1)"
expected_sail="artisan migrate:fresh --force
artisan db:seed --class=Modules\WorkHours\Seeders\ImportPreparationSeeder --force
artisan bms:import storage/app/private/import --as=admin@example.test --access-group=residents --check
artisan bms:import storage/app/private/import --as=admin@example.test --access-group=residents"
expect "a fresh local run rebuilds, prepares, checks and writes, in that order" "$([ "$(cat "$tmp/sail.log")" = "$expected_sail" ] && echo 0 || echo 1)"

# Without --fresh, answering n: the check only. A quoted address with a comment is read without either.
printf 'IMPORT_ADMIN_EMAIL="quoted@example.test" # the admin\n' >"$repo/.env"
run $'n\n' local "$fixture" --access-group residents
expect "a local run answered n exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "a local run answered n only checks" "$([ "$(cat "$tmp/sail.log")" = "artisan bms:import storage/app/private/import --as=quoted@example.test --access-group=residents --check" ] && echo 0 || echo 1)"

# A check with problems: nothing is written.
FAKE_CHECK_RC=1 run $'y\n' local "$fixture" --access-group residents
expect "a failed local check exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a failed local check writes nothing" "$([ "$(grep -c 'bms:import' "$tmp/sail.log")" -eq 1 ] && echo 0 || echo 1)"

printf 'IMPORT_ADMIN_EMAIL=\n' >"$repo/.env"
run $'y\n' local "$fixture" --access-group residents
expect "an empty IMPORT_ADMIN_EMAIL exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "an empty IMPORT_ADMIN_EMAIL is named" "$(has "$out" 'IMPORT_ADMIN_EMAIL is empty in .env')"
expect "an empty IMPORT_ADMIN_EMAIL runs nothing" "$([ ! -s "$tmp/sail.log" ] && echo 0 || echo 1)"
under_test="$script"

export BMS_PRODUCTION_SSH=import-test-host
run "" production "$fixture" --as admin@example.test --fresh
expect "production refuses --fresh (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
run "" production "$fixture" --access-group residents
expect "production needs --as (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "production without --as never reaches the server" "$([ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"
run "" production "$fixture" --as admin@example.test --frobnicate
expect "an unknown option exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "an unknown option is named" "$(has "$out" 'Unknown option: --frobnicate')"

# The server's PHP is not 8.5: nothing is copied.
FAKE_PHP_VERSION=8.1 run "" production "$fixture" --as admin@example.test --access-group residents
expect "a PHP that is not 8.5 exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a PHP that is not 8.5 is named" "$(has "$out" "reports PHP '8.1', not 8.5")"
expect "a PHP that is not 8.5 makes no folder" "$([ "$(has "$(cat "$tmp/ssh.log")" 'mkdir')" -eq 1 ] && echo 0 || echo 1)"
expect "the default PHP is /usr/local/bin/php" "$(has "$(cat "$tmp/ssh.log")" '/usr/local/bin/php -r')"
expect "a PHP that is not 8.5 copies nothing" "$([ ! -s "$tmp/stdin" ] && echo 0 || echo 1)"

# The server's .env does not say production (a staging host, say): nothing is copied.
FAKE_APP_ENV=staging run $'y\n' production "$fixture" --as admin@example.test --access-group residents
expect "a server that is not production exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "a server that is not production is named" "$(has "$out" "says APP_ENV is 'staging', not production")"
expect "a server that is not production gets no folder" "$([ "$(has "$(cat "$tmp/ssh.log")" 'mkdir')" -eq 1 ] && echo 0 || echo 1)"
expect "a server that is not production gets no file" "$([ ! -s "$tmp/stdin" ] && echo 0 || echo 1)"
expect "APP_ENV is read from the app root's .env" "$(has "$(cat "$tmp/ssh.log")" "APP_ENV[[:space:]]*=' bms-production.bend.org.au/.env")"
FAKE_APP_ENV= run $'y\n' production "$fixture" --as admin@example.test --access-group residents
expect "a server .env with no APP_ENV is refused (rc=$rc)" "$([ "$rc" -eq 1 ] && [ ! -s "$tmp/stdin" ] && echo 0 || echo 1)"

folder_of() { # the server folder named in the mkdir call
  sed -n 's/.*mkdir -m 700 \(storage\/app\/private\/import-[0-9TZ]*\).*/\1/p' "$tmp/ssh.log" | head -n 1
}
removed() { # 0 when the last ssh call removed that folder
  tail -n 1 "$tmp/ssh.log" | grep -qF -- "rm -rf -- $1" && echo 0 || echo 1
}
only_copies_read_stdin() { # 0 when every ssh call but the eight copies had -n
  [ "$(grep -v '^-n ' "$tmp/ssh.log" | grep -c ' && umask 077 && cat > ')" -eq 8 ] \
    && [ "$(grep -vc '^-n ' "$tmp/ssh.log")" -eq 8 ] && echo 0 || echo 1
}

# A check with problems: no write, and the folder goes.
FAKE_CHECK_RC=1 run $'y\n' production "$fixture" --as admin@example.test --access-group residents
made=$(folder_of)
expect "a failed check exits 1 (rc=$rc)" "$([ "$rc" -eq 1 ] && echo 0 || echo 1)"
expect "the folder is made under the app root, private" "$(has "$(cat "$tmp/ssh.log")" "cd bms-production.bend.org.au && mkdir -p storage/app/private && mkdir -m 700 $made")"
expect "the eight files are copied into it as they are" "$(cat "$fixture"/{people,lots,lot_owners,households,occupants,work_categories,work_periods,work_entries}.csv | cmp -s - "$tmp/stdin" && echo 0 || echo 1)"
expect "the copy goes to that folder, readable by the account only" "$(has "$(cat "$tmp/ssh.log")" "cd bms-production.bend.org.au && umask 077 && cat > $made/lots.csv")"
expect "scp is not used" "$([ ! -s "$tmp/scp.log" ] && echo 0 || echo 1)"
expect "every ssh call but the copies leaves stdin alone (-n)" "$(only_copies_read_stdin)"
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

# A clean run, with the access group read from the question (no --access-group) and overrides for the
# PHP and the app root, which has a space in it.
BMS_PRODUCTION_PHP=/opt/php85/bin/php BMS_PRODUCTION_ROOT='~/bms other' run $'residents\ny\n' production "$fixture" --as admin@example.test
made=$(folder_of)
expect "a clean run exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "a clean run copies into a root with a space, quoted" "$(has "$(cat "$tmp/ssh.log")" "cd bms\\ other && umask 077 && cat > $made/people.csv")"
expect "a clean run writes with the same options" "$(has "$(cat "$tmp/ssh.log")" "cd bms\\ other && /opt/php85/bin/php current/artisan bms:import $made --as=admin@example.test --access-group=residents")"
expect "a clean run gives the answers to the questions, not to ssh" "$(only_copies_read_stdin)"
expect "a clean run says it finished" "$(has "$out" 'The import on production finished.')"
expect "a clean run removes the folder last" "$(removed "$made")"
expect "a clean run says it removes the files" "$(has "$out" 'Removing the CSV files from the server ...')"

# A second Ctrl-C while the folder is being removed: the clean-up carries on and says so.
FAKE_INT_ON_RM=1 run $'y\n' production "$fixture" --as admin@example.test --access-group residents
made=$(folder_of)
expect "a Ctrl-C during the clean-up does not stop it (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "a Ctrl-C during the clean-up still removes the folder" "$(removed "$made")"
expect "a Ctrl-C during the clean-up still reports it" "$(has "$out" 'Removed the CSV files from the server.')"

# Staging, for a review with the real data (#430).
export BMS_STAGING_SSH=staging-test-host
run "" staging "$fixture" --as admin@example.test --access-group residents
expect "staging refuses --as (rc=$rc)" "$([ "$rc" -eq 1 ] && [ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"
run "" staging "$fixture" --fresh --access-group residents
expect "staging refuses --fresh (rc=$rc)" "$([ "$rc" -eq 1 ] && [ ! -s "$tmp/ssh.log" ] && echo 0 || echo 1)"

untouched() { # 0 when staging got no file, was not closed and lost nothing
  [ ! -s "$tmp/stdin" ] && ! grep -qE 'migrate:fresh|artisan down|mkdir|rm -rf' "$tmp/ssh.log" && echo 0 || echo 1
}
last_two() { # the clean-up: the CSV folder removed, then the site up
  tail -n 2 "$tmp/ssh.log" | head -n 1 | grep -qF 'rm -rf -- storage/app/private/import' \
    && tail -n 1 "$tmp/ssh.log" | grep -qF 'current/artisan up' && echo 0 || echo 1
}

FAKE_APP_ENV=production run $'y\ny\n' staging "$fixture" --access-group residents
expect "a staging run never touches production (rc=$rc)" "$([ "$rc" -eq 1 ] && untouched)"
expect "a staging run on production says why" "$(has "$out" "says APP_ENV is 'production', not staging")"

FAKE_APP_ENV=staging FAKE_READY_RC=1 run $'y\ny\n' staging "$fixture" --access-group residents
expect "staging without the safeguards is left alone (rc=$rc)" "$([ "$rc" -eq 1 ] && untouched)"
expect "staging without the safeguards says so" "$(has "$out" 'Staging is not ready for real data')"

FAKE_APP_ENV=staging run $'n\n' staging "$fixture" --access-group residents
expect "answering n to the wipe leaves staging alone (rc=$rc)" "$([ "$rc" -eq 0 ] && untouched)"

FAKE_APP_ENV=staging FAKE_LEFTOVER_RC=1 run $'y\ny\n' staging "$fixture" --access-group residents
expect "a folder left by an earlier run stops it, untouched (rc=$rc)" "$([ "$rc" -eq 1 ] && untouched)"

FAKE_APP_ENV=staging run $'y\ny\n' staging "$fixture" --access-group residents
expect "a staging run exits 0 (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
steps=$(grep -oE 'artisan (config:cache|down|up|migrate:fresh|db:seed)|--ready|mkdir -m 700|--check|bms:import .*--access-group=residents$' "$tmp/ssh.log" | sed 's/^bms:import.*/write/' | tr '\n' ',')
expect "a staging run goes in order ($steps)" "$([ "$steps" = 'artisan config:cache,--ready,mkdir -m 700,artisan down,artisan migrate:fresh,artisan db:seed,--check,write,artisan up,' ] && echo 0 || echo 1)"
expect "a staging run is on the staging host and root" "$(grep -v 'staging-test-host' "$tmp/ssh.log" | grep -q . && echo 1 || has "$(cat "$tmp/ssh.log")" 'cd bms-staging.bend.org.au && /usr/local/bin/php current/artisan migrate:fresh --force')"
expect "a staging run keeps the config cache private" "$(has "$(cat "$tmp/ssh.log")" 'umask 077 && /usr/local/bin/php current/artisan config:cache')"
expect "a staging run quotes the seeder's name" "$(has "$(cat "$tmp/ssh.log")" '--class=Modules\\WorkHours\\Seeders\\ImportPreparationSeeder --force')"
expect "a staging run imports as the server's admin" "$(has "$(cat "$tmp/ssh.log")" 'bms:import storage/app/private/import --as=staging-admin@example.test --access-group=residents')"
expect "a staging run copies the eight files as they are" "$(cat "$fixture"/{people,lots,lot_owners,households,occupants,work_categories,work_periods,work_entries}.csv | cmp -s - "$tmp/stdin" && echo 0 || echo 1)"
expect "a staging run gives the answers to the questions, not to ssh" "$(only_copies_read_stdin)"
expect "a staging run ends with the files gone and the site up" "$(last_two)"

for broken in FAKE_FRESH_RC FAKE_CHECK_RC FAKE_WRITE_RC; do
  export FAKE_APP_ENV=staging "$broken=1"
  run $'y\ny\n' staging "$fixture" --access-group residents
  unset FAKE_APP_ENV "$broken"
  expect "staging with $broken exits 1, the files gone and the site up (rc=$rc)" "$([ "$rc" -eq 1 ] && last_two)"
done

# Cut off while the server is working on the database: the files go, but the site stays closed.
for cut in FAKE_INT_ON_FRESH=1 FAKE_FRESH_RC=255 FAKE_WRITE_RC=255; do
  export FAKE_APP_ENV=staging "$cut"
  run $'y\ny\n' staging "$fixture" --access-group residents
  unset FAKE_APP_ENV "${cut%=*}"
  expect "staging cut off ($cut) removes the files and stays closed (rc=$rc)" "$([ "$rc" -ne 0 ] && [ "$(removed storage/app/private/import)" -eq 0 ] && ! grep -q 'artisan up' "$tmp/ssh.log" && has "$out" 'the site stays closed')"
done

if [ "$failures" -ne 0 ]; then
  echo "$out"
  echo "$failures import-script check(s) failed" >&2
  exit 1
fi
echo "All import-script checks passed"
