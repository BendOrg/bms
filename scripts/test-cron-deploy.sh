#!/usr/bin/env bash
# Tests cron-deploy.sh against temporary app roots, with a stub php and real
# small release archives. Needs GNU coreutils, GNU tar and flock (Linux).
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# The stub plays artisan. It records "<release> <arguments>" per call, where
# <release> is the folder holding the artisan it was given. `down` and `up`
# create and remove the maintenance flag through the release's storage link,
# as Laravel does, so the tests see where the flag really lands.
stub="$tmp/php"
cat >"$stub" <<'STUB'
#!/usr/bin/env bash
rel_dir=$(dirname "$1")
echo "$(basename "$rel_dir") ${*:2}" >>"$CALLS"
case "$2" in
  down)
    readlink "$APP/current" >"$CALLS.current-at-down" || echo none >"$CALLS.current-at-down"
    if [ "${FAIL_DOWN:-0}" = 1 ]; then echo "down error"; exit 1; fi
    mkdir -p "$rel_dir/storage/framework"; echo '{}' >"$rel_dir/storage/framework/down"
    ;;
  migrate)
    cat "$rel_dir/.env" >"$CALLS.env-at-migrate"
    # MIGRATE_APPLIES=1: one migration is recorded before the failure.
    if [ "${FAIL_MIGRATE:-0}" = 1 ]; then
      if [ "${MIGRATE_APPLIES:-0}" = 1 ]; then echo $(($(cat "$APP/ran" 2>/dev/null || echo 3) + 1)) >"$APP/ran"; fi
      if [ "${MIGRATE_SQL:-0}" = 1 ]; then
        # As a QueryException prints, wrapped over several lines.
        echo "  SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry"
        echo "  'jane@example.test' for key 'email' (Connection: mariadb, SQL: insert"
        echo "  into contacts (email) values ('jane@example.test'))"
      fi
      echo "migration error"; exit 1
    fi
    echo $(($(cat "$APP/ran" 2>/dev/null || echo 3) + 1)) >"$APP/ran"
    ;;
  migrate:status)
    # As Laravel prints it: one line per migration, run ones end in "[batch] Ran".
    if [ "${FAIL_STATUS:-0}" = 1 ]; then echo "status error"; exit 1; fi
    echo "  Migration name ......................... Batch / Status  "
    for i in $(seq "$(cat "$APP/ran" 2>/dev/null || echo 3)"); do
      echo "  0001_01_01_00000${i}_m ................... [1] Ran  "
    done
    echo "  2099_01_01_000000_new ..................... Pending  "
    ;;
  bms:backup)
    if [ "${FAIL_BACKUP:-0}" = 1 ] || [ "${FAIL_BACKUP_ON:-}" = "$(basename "$rel_dir")" ]; then
      echo "backup error"; exit 1
    fi
    ;;
  optimize)
    # Like Laravel, write the config cache with the default mode; the deploy
    # must make it private.
    mkdir -p "$rel_dir/bootstrap/cache"
    (umask 022; echo "<?php return ['key' => 'secret'];" >"$rel_dir/bootstrap/cache/config.php")
    ;;
  migrate:fresh)
    if [ "${FAIL_SEED:-0}" = 1 ]; then echo "seed error"; exit 1; fi
    ;;
  bms:check-config)
    if [ "${FAIL_CHECK:-0}" = 1 ]; then echo "- APP_DEBUG is true"; exit 1; fi
    ;;
  up) rm -f "$rel_dir/storage/framework/down" ;;
esac
if [ -n "${SELF_COPY:-}" ] && [ "$2" = down ]; then
  # Plays an in-place overwrite of the running script (same inode), adding a
  # line after `main "$@"`. Bash must not run anything from the new content.
  at=$(grep -b '^main "\$@"' "$SELF_COPY" | cut -d: -f1)
  { head -c "$at" "$SELF_COPY"; printf 'main "$@"\necho INJECTED\necho INJECTED\n'; } >"$SELF_COPY.new"
  cat "$SELF_COPY.new" >"$SELF_COPY"
fi
exit 0
STUB
chmod +x "$stub"

failures=0
ok() { echo "PASS: $1"; }
bad() { echo "FAIL: $1"; failures=$((failures + 1)); }
expect() { # description, actual, expected
  if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected '$3', got '$2')"; fi
}
check() { # description, command...
  local d="$1"; shift
  if "$@"; then ok "$d"; else bad "$d"; fi
}

SHA_A=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
SHA_B=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
SHA_C=cccccccccccccccccccccccccccccccccccccccc
# Deploy tokens: <sha>-<run id>-<run attempt>. A2 is a re-run of A (same commit).
A=$SHA_A-100-1
A2=$SHA_A-100-2
B=$SHA_B-200-1
C=$SHA_C-300-1

# An app root as cPanel and the failed FTP upload left it: .env, storage/,
# deploy-queue/, scripts/ and a real public/ folder.
new_app() {
  app="$tmp/app-$1"
  mkdir -p "$app/deploy-queue" "$app/storage/logs" "$app/storage/framework" "$app/scripts" "$app/public"
  echo "APP_KEY=test-$1" >"$app/.env"
  chmod 600 "$app/.env"
  echo "cpanel placeholder" >"$app/public/index.html"
  cp "$here/cron-deploy.sh" "$app/scripts/cron-deploy.sh"
  export APP="$app" CALLS="$app/calls"
  : >"$CALLS"
}
run() { PHP_BIN="$stub" bash "$here/cron-deploy.sh" "$app"; }
calls() { tr '\n' ';' <"$CALLS"; }
q() { echo "$app/deploy-queue/$1"; }
state1() { head -n1 "$(q state)" 2>/dev/null || echo none; }
state_head() { state1 | cut -d' ' -f1-2; }   # "failed <token>" without the reason
gone() { if [ ! -e "$(q "$2")" ]; then ok "$1"; else bad "$1 ($2 remains)"; fi; }
there() { if [ -e "$(q "$2")" ]; then ok "$1"; else bad "$1 ($2 missing)"; fi; }
current() { readlink "$app/current" 2>/dev/null || echo none; }
logged() { grep -qF -- "$1" "$app/storage/logs/deploy.log"; }

# Builds a small release like the workflow's archive (members ./app, ./vendor,
# ...) and puts it with its checksum into the queue. Kinds: good, corrupt
# (not a tar.gz, but the checksum matches), noartisan, and the unsafe kinds
# symlink, hardlink, dotdot (a ../ member) and absolute (a /... member).
# CRON_SRC replaces the release's scripts/cron-deploy.sh.
release() { # token [kind]
  local t="$1" kind="${2:-good}" src
  src=$(mktemp -d "$tmp/src.XXXXXX")
  mkdir -p "$src"/{app,public,vendor,bootstrap/cache,scripts,storage/logs}
  echo "<?php // artisan $t" >"$src/artisan"
  echo "<?php // index $t" >"$src/public/index.php"
  echo "<?php // autoload" >"$src/vendor/autoload.php"
  echo "<?php // packages" >"$src/bootstrap/cache/packages.php"
  echo "<?php // services" >"$src/bootstrap/cache/services.php"
  echo "<?php // stale config" >"$src/bootstrap/cache/config.php"
  echo "<?php // stale routes" >"$src/bootstrap/cache/routes-v7.php"
  echo "from the archive" >"$src/storage/logs/archive.log"
  cp "${CRON_SRC:-$here/cron-deploy.sh}" "$src/scripts/cron-deploy.sh"
  echo "$t" >"$src/VERSION"
  local out
  out="$(q "release-$t.tar.gz")"
  case "$kind" in
    good) tar -czf "$out" -C "$src" . ;;
    noartisan) rm "$src/artisan"; tar -czf "$out" -C "$src" . ;;
    corrupt) head -c 4096 /dev/urandom >"$out" ;;
    symlink) ln -s /etc/passwd "$src/public/passwd"; tar -czf "$out" -C "$src" . ;;
    hardlink) ln "$src/artisan" "$src/public/artisan-copy"; tar -czf "$out" -C "$src" . ;;
    # -P keeps names that GNU tar would otherwise clean up when creating.
    dotdot) echo outside >"$src/../outside-$t"; tar -czPf "$out" -C "$src" . "../outside-$t" ;;
    absolute) echo outside >"$tmp/absolute-$t"; tar -czPf "$out" -C "$src" . "$tmp/absolute-$t" ;;
  esac
  sha256sum "$(q "release-$t.tar.gz")" | cut -d' ' -f1 >"$(q "release-$t.sha256")"
}
request() { echo "$1" >"$(q request-deploy)"; }
deploy_ok() { release "$1"; request "$1"; run; }

echo "--- 1. no request"
new_app 1
release "$A"
run
expect "no request: no php calls" "$(calls)" ""
check "no request: state untouched" test ! -e "$(q state)"
check "no request: no releases" test ! -e "$app/releases"
check "no request: public still a folder" test -d "$app/public" -a ! -L "$app/public"
there "no request: fresh upload kept" "release-$A.tar.gz"

echo "--- 2. archive missing or partial"
new_app 2a
request "$A"; run
expect "archive missing: no php calls" "$(calls)" ""
there "archive missing: request stays" request-deploy
check "archive missing: state untouched" test ! -e "$(q state)"
check "archive missing: logged" logged "archive missing or checksum mismatch, waiting"

new_app 2b
release "$A"; request "$A"
full=$(q "release-$A.tar.gz")
head -c "$(($(stat -c %s "$full") / 2))" "$full" >"$full.half"; mv "$full.half" "$full"
run
expect "partial archive: no php calls" "$(calls)" ""
there "partial archive: request stays" request-deploy
there "partial archive: archive stays" "release-$A.tar.gz"
check "partial archive: no release unpacked" test ! -e "$app/releases/$A"
check "partial archive: state untouched" test ! -e "$(q state)"

new_app 2c
release "$A"; request "$A"; rm "$(q "release-$A.sha256")"
run
there "checksum file missing: request stays" request-deploy
check "checksum file missing: nothing unpacked" test ! -e "$app/releases/$A"

echo "--- 3. checksum mismatch"
new_app 3
release "$A"; request "$A"
echo "0000000000000000000000000000000000000000000000000000000000000000" >"$(q "release-$A.sha256")"
run
there "mismatch, fresh request: request stays" request-deploy
check "mismatch, fresh request: state untouched" test ! -e "$(q state)"
touch -d '11 minutes ago' "$(q request-deploy)"
run
expect "mismatch after 10 min: state" "$(state_head)" "failed $A"
check "mismatch after 10 min: reason in state" grep -q "archive missing or checksum mismatch" "$(q state)"
gone "mismatch after 10 min: request deleted" request-deploy
gone "mismatch after 10 min: archive deleted" "release-$A.tar.gz"
gone "mismatch after 10 min: checksum deleted" "release-$A.sha256"
check "mismatch after 10 min: nothing unpacked" test ! -e "$app/releases/$A"
expect "mismatch after 10 min: no php calls" "$(calls)" ""

new_app 3b
request "$A"; touch -d '11 minutes ago' "$(q request-deploy)"; run
expect "archive never arrived: state" "$(state_head)" "failed $A"
gone "archive never arrived: request deleted" request-deploy

echo "--- 4. first deploy"
new_app 4
cat >"$app/public/.htaccess" <<'HT'
# php -- BEGIN cPanel-generated handler, do not edit
<IfModule mime_module>
  AddHandler application/x-httpd-ea-php85 .php .php8 .phtml
</IfModule>
# php -- END cPanel-generated handler, do not edit
HT
echo "memory_limit = 256M" >"$app/public/.user.ini"
deploy_ok "$A"
expect "first: state" "$(state1)" "done $A"
check "first: handler warning in the state" grep -q "WARNING: public.pre-release-.*cPanel PHP handler" "$(q state)"
check "first: handler warning in the log" logged "has a cPanel PHP handler block"
check "first: .user.ini warning in the log" logged ".user.ini is no longer in use"
expect "first: releases/ is 711" "$(stat -c %a "$app/releases")" "711"
expect "first: deploy.log is 600" "$(stat -c %a "$app/storage/logs/deploy.log")" "600"
expect "first: state is 600" "$(stat -c %a "$(q state)")" "600"
expect "first: cached config is 600" "$(stat -c %a "$app/releases/$A/bootstrap/cache/config.php")" "600"
check "first: lock file in storage/framework" test -e "$app/storage/framework/deploy.lock"
check "first: no lock file in deploy-queue" test ! -e "$(q .lock)"
expect "first: down skipped, then migrate, optimize, up on the new release" "$(calls)" \
  "$A migrate --force;$A optimize;$A bms:check-config --no-ansi;$A up;"
check "first: down skip logged" logged "no current release yet, skipping down"
expect "first: current" "$(current)" "releases/$A"
expect "first: current resolves to the release" "$(readlink -f "$app/current")" "$app/releases/$A"
check "first: public is a link" test -L "$app/public"
expect "first: public link" "$(readlink "$app/public")" "current/public"
expect "first: index served from the release" "$(cat "$app/public/index.php")" "<?php // index $A"
moved=$(find "$app" -maxdepth 1 -name 'public.pre-release-*' -type d)
check "first: old public moved aside" test -n "$moved"
check "first: old public content kept" grep -q "cpanel placeholder" "$moved/index.html"
expect "first: storage link" "$(readlink "$app/releases/$A/storage")" "../../storage"
expect "first: storage resolves to shared" "$(readlink -f "$app/releases/$A/storage")" "$app/storage"
check "first: archive's storage not used" test ! -e "$app/storage/logs/archive.log"
expect "first: .env link" "$(readlink "$app/releases/$A/.env")" "../../.env"
expect "first: .env readable through current" "$(cat "$app/current/.env")" "APP_KEY=test-4"
expect "first: .env seen by migrate" "$(cat "$CALLS.env-at-migrate")" "APP_KEY=test-4"
expect "first: .env stays private" "$(stat -c %a "$app/.env")" "600"
expect "first: storage/ is closed to other accounts" "$(stat -c %a "$app/storage")" "700"
expect "first: deploy-queue/ is closed to other accounts" "$(stat -c %a "$app/deploy-queue")" "700"
chmod 644 "$app/.env"; chmod 755 "$app/storage"
run
expect "a run with nothing to do closes .env again" "$(stat -c %a "$app/.env")" "600"
expect "a run with nothing to do closes storage/ again" "$(stat -c %a "$app/storage")" "700"
check "first: bootstrap/cache writable" test -w "$app/releases/$A/bootstrap/cache"
check "first: stale config cache replaced" bash -c '! grep -q "stale config" "$1"' _ "$app/releases/$A/bootstrap/cache/config.php"
check "first: stale routes cache removed" test ! -e "$app/releases/$A/bootstrap/cache/routes-v7.php"
check "first: packages.php kept" test -e "$app/releases/$A/bootstrap/cache/packages.php"
check "first: services.php kept" test -e "$app/releases/$A/bootstrap/cache/services.php"
check "first: site is up" test ! -e "$app/storage/framework/down"
gone "first: request deleted" request-deploy
gone "first: archive deleted" "release-$A.tar.gz"
gone "first: checksum deleted" "release-$A.sha256"
check "first: no temporary release folder left" test -z "$(find "$app/releases" -maxdepth 1 -name '.tmp-*')"
check "first: no temporary current link left" test ! -e "$app/current.tmp" -a ! -L "$app/current.tmp"

echo "--- 5. second deploy"
: >"$CALLS"
deploy_ok "$B"
expect "second: state" "$(cat "$(q state)")" "done $B"
expect "second: down and a backup on the old release, then the new one migrates" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B migrate:status --no-ansi;$B migrate --force;$B optimize;$B bms:check-config --no-ansi;$B up;"
expect "second: current was still the old release at down" "$(cat "$CALLS.current-at-down")" "releases/$A"
expect "second: current switched" "$(current)" "releases/$B"
expect "second: public link unchanged" "$(readlink "$app/public")" "current/public"
expect "second: index from the new release" "$(cat "$app/public/index.php")" "<?php // index $B"
expect "second: only one old public folder" "$(find "$app" -maxdepth 1 -name 'public.pre-release-*' | wc -l)" "1"
check "second: previous release kept" test -d "$app/releases/$A"
check "second: site is up" test ! -e "$app/storage/framework/down"

echo "--- 6. down fails"
new_app 6a
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_DOWN=1 run
expect "down fails: state" "$(state_head)" "failed $B"
check "down fails: log tail in state" grep -q "down error" "$(q state)"
expect "down fails: only down was called" "$(calls)" "$A down --retry=60;"
expect "down fails: current unchanged" "$(current)" "releases/$A"
check "down fails: new release removed" test ! -e "$app/releases/$B"
gone "down fails: request deleted" request-deploy
gone "down fails: archive deleted" "release-$B.tar.gz"

new_app 6b
deploy_ok "$A"; : >"$CALLS"
mkdir -p "$app/storage/framework"; echo '{}' >"$app/storage/framework/down"
release "$B"; request "$B"; FAIL_DOWN=1 run
expect "down fails, already down: state" "$(cat "$(q state)")" "done $B"
check "down fails, already down: logged" logged "already in maintenance mode: continuing"
expect "down fails, already down: deploy went ahead" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B migrate --force;$B optimize;$B bms:check-config --no-ansi;$B up;"
expect "down fails, already down: current switched" "$(current)" "releases/$B"
check "down fails, already down: site is up" test ! -e "$app/storage/framework/down"

echo "--- 7. migrate fails"
new_app 7
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_MIGRATE=1 MIGRATE_APPLIES=1 run
expect "migrate fails: up not called" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B migrate:status --no-ansi;$B migrate --force;$B migrate:status --no-ansi;"
expect "migrate fails: state" "$(state_head)" "failed $B"
check "migrate fails: log tail in state" grep -q "migration error" "$(q state)"
check "migrate fails: site stays down" test -e "$app/storage/framework/down"
expect "migrate fails: current is the new release" "$(current)" "releases/$B"
gone "migrate fails: request deleted" request-deploy
gone "migrate fails: archive deleted" "release-$B.tar.gz"
# The next deploy brings the fix: the stub's down succeeds again, so it goes up.
: >"$CALLS"
deploy_ok "$C"
expect "after failed migrate: next deploy done" "$(cat "$(q state)")" "done $C"
check "after failed migrate: site is up" test ! -e "$app/storage/framework/down"

echo "--- 8. unpack fails"
new_app 8
deploy_ok "$A"; : >"$CALLS"
release "$B" corrupt; request "$B"; run
expect "corrupt archive: state" "$(state_head)" "failed $B"
check "corrupt archive: reason in state" grep -q "could not read the archive" "$(q state)"
expect "corrupt archive: current unchanged" "$(current)" "releases/$A"
expect "corrupt archive: no php calls" "$(calls)" ""
check "corrupt archive: no release folder" test ! -e "$app/releases/$B"
check "corrupt archive: no temporary folder" test -z "$(find "$app/releases" -maxdepth 1 -name '.tmp-*')"
gone "corrupt archive: request deleted" request-deploy
gone "corrupt archive: archive deleted" "release-$B.tar.gz"

release "$C" noartisan; request "$C"; run
expect "archive without artisan: state" "$(state_head)" "failed $C"
expect "archive without artisan: current unchanged" "$(current)" "releases/$A"
check "archive without artisan: no release folder" test ! -e "$app/releases/$C"

echo "--- 9. retention"
# The host runs cron without /dev/fd, so process substitution fails there ("/dev/fd/62: No such file").
check "retention: no process substitution outside comments" \
  bash -c "! grep -v '^[[:space:]]*#' '$here/cron-deploy.sh' | grep -q '<('"
new_app 9
tokens=()
for i in 1 2 3 4 5; do
  t=$SHA_A-90$i-1
  tokens+=("$t")
  deploy_ok "$t"
  # Same-second deploys would tie on mtime; spread them out.
  touch -d "$((10 - i)) minutes ago" "$app/releases/$t"
done
expect "retention: last deploy done" "$(cat "$(q state)")" "done ${tokens[4]}"
expect "retention: three releases left" "$(find "$app/releases" -mindepth 1 -maxdepth 1 | wc -l)" "3"
for i in 0 1; do check "retention: release $((i + 1)) deleted" test ! -e "$app/releases/${tokens[$i]}"; done
for i in 2 3 4; do check "retention: release $((i + 1)) kept" test -d "$app/releases/${tokens[$i]}"; done
expect "retention: current is the newest" "$(current)" "releases/${tokens[4]}"
# After a rollback by hand, current points at an older release. The next deploy
# takes the site down on that release, switches, and keeps the newest three
# plus the one that was live before it.
ln -sfn "releases/${tokens[2]}" "$app/current"
touch -d '20 minutes ago' "$app/releases/${tokens[2]}"
deploy_ok "$B"
expect "retention after rollback: current is the new release" "$(current)" "releases/$B"
# The newest three are B, 5 and 4; 3 was live before this deploy, so it stays too.
expect "retention after rollback: four releases left" "$(find "$app/releases" -mindepth 1 -maxdepth 1 | wc -l)" "4"
check "retention after rollback: the release live before the deploy is kept" test -d "$app/releases/${tokens[2]}"
for i in 3 4; do check "retention after rollback: release $((i + 1)) kept" test -d "$app/releases/${tokens[$i]}"; done

echo "--- 10. stale and old protocol files"
new_app 10
echo "$A" >"$(q request-down)"; echo "$A" >"$(q request-finish)"
run
gone "old protocol: request-down deleted" request-down
gone "old protocol: request-finish deleted" request-finish
check "old protocol: logged" logged "down/finish protocol is no longer used"
expect "old protocol: no php calls" "$(calls)" ""
check "old protocol: no state" test ! -e "$(q state)"

new_app 10b
echo "abc" >"$(q request-deploy)"; run
there "bad token, fresh: request left for next run" request-deploy
check "bad token, fresh: no state" test ! -e "$(q state)"
echo "$SHA_A" >"$(q request-deploy)"; run
there "bare sha (no run id): request left for next run" request-deploy
touch -d '11 minutes ago' "$(q request-deploy)"; run
gone "bad token, old: request deleted" request-deploy
expect "bad token: no php calls" "$(calls)" ""

new_app 10c
release "$A"; release "$B"; release "$C"
touch -d '2 hours ago' "$(q "release-$A.tar.gz")" "$(q "release-$A.sha256")"
touch -d '2 hours ago' "$(q "release-$C.tar.gz")" "$(q "release-$C.sha256")"
echo partial >"$(q "release-$A.tar.gz.part")"; touch -d '2 hours ago' "$(q "release-$A.tar.gz.part")"
# C's own upload is just as old, but it is the one requested, so it must stay.
request "$C"
run
gone "stale upload: old archive deleted" "release-$A.tar.gz"
gone "stale upload: old checksum deleted" "release-$A.sha256"
gone "stale upload: old part file deleted" "release-$A.tar.gz.part"
there "stale upload: recent archive kept" "release-$B.tar.gz"
expect "stale upload: the requested old upload was still deployed" "$(cat "$(q state)")" "done $C"

new_app 10d
printf 'failed %s\nold log\n' "$A" >"$(q state)"
deploy_ok "$A2"
expect "re-run after failed: state is the re-run's" "$(cat "$(q state)")" "done $A2"

echo "--- 11. self-overwrite"
new_app 11
deploy_ok "$A"; : >"$CALLS"
copy="$tmp/cron-deploy-copy.sh"; cp "$here/cron-deploy.sh" "$copy"
release "$B"; request "$B"
out=$(SELF_COPY="$copy" PHP_BIN="$stub" bash "$copy" "$app" 2>&1 || true)
check "self-overwrite: copy was rewritten" grep -q INJECTED "$copy"
case "$out" in
  *INJECTED*) bad "self-overwrite: new content executed" ;;
  *) ok "self-overwrite: new content not executed" ;;
esac
expect "self-overwrite: state" "$(cat "$(q state)")" "done $B"
expect "self-overwrite: last line" "$(tail -n1 "$here/cron-deploy.sh")" 'main "$@"; exit'

echo "--- 12. self-update"
new_app 12
newer="$tmp/cron-newer.sh"
{ sed '$d' "$here/cron-deploy.sh"; echo '# newer version'; echo 'main "$@"; exit'; } >"$newer"
# The cron job runs the installed copy, which the deploy replaces while it runs.
CRON_SRC="$newer" release "$A"; request "$A"
PHP_BIN="$stub" bash "$app/scripts/cron-deploy.sh" "$app"
expect "self-update: state" "$(cat "$(q state)")" "done $A"
check "self-update: installed script is the release's" cmp -s "$newer" "$app/scripts/cron-deploy.sh"
check "self-update: no .new file left" test ! -e "$app/scripts/cron-deploy.sh.new"
broken="$tmp/cron-broken.sh"
printf '#!/usr/bin/env bash\nmain() { if then fi\n' >"$broken"
CRON_SRC="$broken" release "$B"; request "$B"
PHP_BIN="$stub" bash "$app/scripts/cron-deploy.sh" "$app"
expect "self-update, broken script: deploy still done" "$(cat "$(q state)")" "done $B"
check "self-update, broken script: not installed" cmp -s "$newer" "$app/scripts/cron-deploy.sh"
check "self-update, broken script: logged" logged "does not parse; keeping the old one"


echo "--- 13. one run at a time"
new_app 13
release "$A"; request "$A"
lock="$app/storage/framework/deploy.lock"
# The subshell becomes the sleep, so killing it releases the lock.
( exec 8>"$lock"; flock 8; exec sleep 30 ) &
holder=$!
for _ in $(seq 50); do flock -n "$lock" true || break; sleep 0.1; done
run
expect "locked: no php calls" "$(calls)" ""
check "locked: no state" test ! -e "$(q state)"
there "locked: request stays" request-deploy
check "locked: nothing unpacked" test ! -e "$app/releases"
kill "$holder"; wait "$holder" 2>/dev/null || true
run
expect "lock released: deploy runs" "$(state1)" "done $A"

echo "--- 14. crash after the switch"
new_app 14
deploy_ok "$A"; : >"$CALLS"
# A run that died right after switching current to B: the release is in place
# and live, the request and the upload are still queued.
release "$B"; request "$B"
mkdir -p "$app/releases/$B"
tar -xzf "$(q "release-$B.tar.gz")" -C "$app/releases/$B"
rm -rf "$app/releases/$B/storage"
ln -s ../../storage "$app/releases/$B/storage"; ln -s ../../.env "$app/releases/$B/.env"
ln -sfn "releases/$B" "$app/current"
mkdir -p "$app/storage/framework"; echo '{}' >"$app/storage/framework/down"
echo kept >"$app/releases/$B/marker"
run
check "crash recovery: live release not unpacked again" test -e "$app/releases/$B/marker"
expect "crash recovery: migrate, optimize, up and no down" "$(calls)" "$B migrate --force;$B optimize;$B bms:check-config --no-ansi;$B up;"
expect "crash recovery: state" "$(state1)" "done $B"
expect "crash recovery: current" "$(current)" "releases/$B"
check "crash recovery: site is up" test ! -e "$app/storage/framework/down"
gone "crash recovery: request deleted" request-deploy

echo "--- 15. retention never deletes current"
new_app 15
tokens=()
for i in 1 2 3 4; do
  t=$SHA_C-95$i-1; tokens+=("$t")
  deploy_ok "$t"
  touch -d "$((10 - i)) minutes ago" "$app/releases/$t"
done
# The fourth deploy already removed release 1; put it back as the oldest.
cp -a "$app/releases/${tokens[1]}" "$app/releases/${tokens[0]}"
touch -d '30 minutes ago' "$app/releases/${tokens[0]}"
# current points at it, older than the newest three, and its request comes
# round again (a run that died after switching back to it).
ln -sfn "releases/${tokens[0]}" "$app/current"
release "${tokens[0]}"; request "${tokens[0]}"
run
expect "current guard: state" "$(state1)" "done ${tokens[0]}"
check "current guard: current's release survives" test -d "$app/releases/${tokens[0]}"
for i in 1 2 3; do check "current guard: release $((i + 1)) kept" test -d "$app/releases/${tokens[$i]}"; done

echo "--- 16. switch fails"
new_app 16
deploy_ok "$A"; : >"$CALLS"
fakemv="$tmp/fakebin-mv"; mkdir -p "$fakemv"
realmv=$(command -v mv)
cat >"$fakemv/mv" <<FAKE
#!/usr/bin/env bash
for a in "\$@"; do
  case "\$a" in */current.tmp) echo "mv: simulated failure" >&2; exit 1 ;; esac
done
exec "$realmv" "\$@"
FAKE
chmod +x "$fakemv/mv"
release "$B"; request "$B"
PATH="$fakemv:$PATH" PHP_BIN="$stub" bash "$here/cron-deploy.sh" "$app"
expect "switch fails: state" "$(state_head)" "failed $B"
check "switch fails: reason in state" grep -q "could not switch current" "$(q state)"
expect "switch fails: old release still live" "$(current)" "releases/$A"
check "switch fails: site is in maintenance" test -e "$app/storage/framework/down"
expect "switch fails: no migrate" "$(calls)" "$A down --retry=60;$A bms:backup;"
check "switch fails: new release removed" test ! -e "$app/releases/$B"
check "switch fails: temporary link removed" test ! -L "$app/current.tmp"
gone "switch fails: request deleted" request-deploy

new_app 16b
mkdir -p "$app/current/old-stuff"
release "$A"; request "$A"; run
expect "current is a real folder: state" "$(state_head)" "failed $A"
check "current is a real folder: left alone" test -d "$app/current/old-stuff"
expect "current is a real folder: no php calls" "$(calls)" ""

echo "--- 17. unsafe archives"
for kind in symlink hardlink dotdot absolute; do
  new_app "17-$kind"
  deploy_ok "$A"; : >"$CALLS"
  release "$B" "$kind"; request "$B"; run
  expect "$kind member: state" "$(state_head)" "failed $B"
  check "$kind member: reason in state" grep -q "unsafe archive" "$(q state)"
  expect "$kind member: current unchanged" "$(current)" "releases/$A"
  expect "$kind member: no php calls" "$(calls)" ""
  check "$kind member: nothing extracted" test -z "$(find "$app/releases" -mindepth 1 -maxdepth 1 ! -name "$A")"
  check "$kind member: nothing written outside" test ! -e "$app/outside-$B" -a ! -e "$app/releases/outside-$B"
  gone "$kind member: request deleted" request-deploy
done

echo "--- 18. request too old"
new_app 18
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"
touch -d '16 minutes ago' "$(q request-deploy)"
run
expect "too old: state" "$(state1)" "failed $B request too old (cron was not running?)"
expect "too old: no php calls" "$(calls)" ""
expect "too old: current unchanged" "$(current)" "releases/$A"
check "too old: nothing unpacked" test ! -e "$app/releases/$B"
gone "too old: request deleted" request-deploy
gone "too old: archive deleted" "release-$B.tar.gz"

echo "--- 19. migrate fails on the first deploy"
new_app 19
release "$A"; request "$A"; FAIL_MIGRATE=1 run
expect "first deploy, migrate fails: state" "$(state_head)" "failed $A"
check "first deploy, migrate fails: says the site was never in maintenance" grep -q "never in maintenance mode" "$(q state)"
check "first deploy, migrate fails: does not claim maintenance" \
  bash -c '! head -n1 "$1" | grep -q "site left in maintenance"' _ "$(q state)"
new_app 19b
deploy_ok "$A"; release "$B"; request "$B"; FAIL_MIGRATE=1 MIGRATE_APPLIES=1 run
check "later deploy, migrate fails: says the site is left in maintenance" \
  bash -c 'head -n1 "$1" | grep -q "site left in maintenance on releases/"' _ "$(q state)"

echo "--- 20. reset staging data (request-seed)"
seed_request() { echo "$1" >"$(q request-seed)"; }
set_env() { printf '%s\n' "$@" >"$app/.env"; }
deployed_app() { # name, .env lines...
  local n="$1"; shift
  new_app "$n"
  deploy_ok "$A"
  : >"$CALLS"; rm -f "$(q state)"
  set_env "$@"
}
SEED_CALLS="$A down --retry=60;$A migrate:fresh --seed --force;$A up;"

deployed_app 20a "APP_KEY=x" "APP_ENV=staging"
seed_request "$B"; run
expect "seed on staging: state" "$(state1)" "done $B"
expect "seed on staging: down, migrate:fresh --seed, up on the current release" "$(calls)" "$SEED_CALLS"
gone "seed on staging: request removed" request-seed
expect "seed on staging: current unchanged" "$(current)" "releases/$A"
check "seed on staging: logged" logged "seed $B done"

for form in 'APP_ENV="staging"' "APP_ENV='staging'" ' APP_ENV = staging ' $'APP_ENV=staging\r'; do
  deployed_app 20b "APP_ENV=production" "$form"
  seed_request "$B"; run
  expect "seed with .env line [$form]: state" "$(state1)" "done $B"
done

for envlines in "APP_ENV=production" "APP_ENV=local" "APP_ENV=staging2" "APP_ENV=" "APP_KEY=x" "#APP_ENV=staging" "APP_ENV=staging
APP_ENV=production"; do
  deployed_app 20c $envlines
  seed_request "$B"; run
  expect "seed refused for [$(echo $envlines | tr '\n' ' ')]: state" "$(state_head)" "failed $B"
  expect "seed refused for [$(echo $envlines | tr '\n' ' ')]: no artisan calls" "$(calls)" ""
  gone "seed refused: request removed" request-seed
done
deployed_app 20d "APP_ENV=production"
seed_request "$B"; run
expect "seed refused on production: reason" "$(state1)" "failed $B seeding refused: APP_ENV is 'production', not staging"
new_app 20e
rm -f "$app/.env"
deploy_ok "$A"; : >"$CALLS"; rm -f "$(q state)"; rm -f "$app/.env"
seed_request "$B"; run
expect "seed refused without .env: reason" "$(state1)" "failed $B seeding refused: APP_ENV is '', not staging"
expect "seed refused without .env: no artisan calls" "$(calls)" ""

deployed_app 20f "APP_ENV=staging"
release "$C"; request "$C"; seed_request "$B"
touch -d '1 minute ago' "$(q request-seed)"
# Deploy C goes first; the seed request is not touched in that minute.
run
expect "seed waits for a queued deploy: deploy ran" "$(state1)" "done $C"
there "seed waits for a queued deploy: request-seed stays" request-seed
check "seed waits for a queued deploy: no seed call" bash -c '! grep -q migrate:fresh "$1"' _ "$CALLS"
: >"$CALLS"; run
expect "seed runs the next minute: state" "$(state1)" "done $B"
expect "seed runs the next minute: on the new current" "$(calls)" "$C down --retry=60;$C migrate:fresh --seed --force;$C up;"

deployed_app 20g "APP_ENV=staging"
seed_request "not-a-token"; run
expect "seed, bad token, fresh: no calls" "$(calls)" ""
there "seed, bad token, fresh: request stays" request-seed
check "seed, bad token: state untouched" test ! -e "$(q state)"
touch -d '11 minutes ago' "$(q request-seed)"; run
gone "seed, bad token after 10 min: request deleted" request-seed
expect "seed, bad token: still no calls" "$(calls)" ""

deployed_app 20h "APP_ENV=staging"
seed_request "$B"; touch -d '16 minutes ago' "$(q request-seed)"; run
expect "seed too old: state" "$(state1)" "failed $B request too old (cron was not running?)"
expect "seed too old: no artisan calls" "$(calls)" ""
gone "seed too old: request removed" request-seed

deployed_app 20i "APP_ENV=staging"
seed_request "$B"; FAIL_SEED=1 run
expect "seed fails: state" "$(state_head)" "failed $B"
check "seed fails: reason" grep -q "migrate:fresh --seed failed" "$(q state)"
check "seed fails: log tail in the state" grep -q "seed error" "$(q state)"
expect "seed fails: up still runs" "$(calls)" "$SEED_CALLS"
check "seed fails: site not left in maintenance" test ! -e "$app/storage/framework/down"
gone "seed fails: request removed" request-seed

deployed_app 20j "APP_ENV=staging"
seed_request "$B"; FAIL_DOWN=1 run
expect "seed, down fails: state" "$(state_head)" "failed $B"
expect "seed, down fails: nothing else runs" "$(calls)" "$A down --retry=60;"

new_app 20k
echo "APP_ENV=staging" >"$app/.env"
seed_request "$B"; run
expect "seed with no release: state" "$(state1)" "failed $B seeding needs a deployed release, and current is not one; deploy first"
expect "seed with no release: no artisan calls" "$(calls)" ""

echo "--- 21. deploy-marker.sh"
# A fake curl on PATH plays the FTP server: a folder, uploads with -T, the
# post-transfer quote commands (-Q "-RNFR ...", -Q "-RNTO ..."), and downloads.
fakecurl="$tmp/fakebin-curl"; server="$tmp/ftp-server"
mkdir -p "$fakecurl" "$server"
cat >"$fakecurl/curl" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$CURL_LOG"
url="" upload="" quotes=() prev=""
for a in "$@"; do
  case "$prev" in
    -T) upload=$a ;;
    -Q) quotes+=("${a#-}") ;;
  esac
  case "$a" in ftp://*) url=$a ;; esac
  prev=$a
done
name=${url##*/}
if [ -n "$upload" ]; then
  cp "$upload" "$FAKE_SERVER/$name"
  from=""
  for qc in "${quotes[@]}"; do
    case "$qc" in
      "RNFR "*) from=${qc#RNFR } ;;
      "RNTO "*)
        if [ "${FAKE_RNTO_FAIL:-0}" = 1 ]; then echo "curl: (21) Quote command returned error" >&2; exit 21; fi
        mv "$FAKE_SERVER/$from" "$FAKE_SERVER/${qc#RNTO }" ;;
    esac
  done
  exit 0
fi
cat "$FAKE_SERVER/$name" 2>/dev/null || { echo "curl: (78) RETR failed" >&2; exit 78; }
FAKE
chmod +x "$fakecurl/curl"
marker() {
  PATH="$fakecurl:$PATH" CURL_LOG="$tmp/curl.log" FAKE_SERVER="$server" \
    FTP_SERVER=ftp.example.test FTP_USERNAME=deployer FTP_PASSWORD='pw-not-on-the-command-line' FTP_SERVER_DIR=/ \
    POLL_INTERVAL=0 POLL_TIMEOUT=0 bash "$here/deploy-marker.sh" "$@"
}
: >"$tmp/curl.log"
head -c 5000 /dev/urandom >"$tmp/payload"
marker upload "$tmp/payload" "release-$A.tar.gz" >/dev/null
check "upload: arrives under the final name" cmp -s "$tmp/payload" "$server/release-$A.tar.gz"
check "upload: no .part left" test ! -e "$server/release-$A.tar.gz.part"
check "upload: sent to the .part name" grep -qF "ftp://ftp.example.test/deploy-queue/release-$A.tar.gz.part" "$tmp/curl.log"
check "upload: renames .part to the final name" grep -qF -- "-Q -RNFR release-$A.tar.gz.part -Q -RNTO release-$A.tar.gz" "$tmp/curl.log"
check "upload: password not on the command line" bash -c '! grep -q pw-not-on-the-command-line "$1"' _ "$tmp/curl.log"
rc=0; FAKE_RNTO_FAIL=1 marker upload "$tmp/payload" "release-$B.tar.gz" >/dev/null 2>&1 || rc=$?
check "upload, rename fails: exits non-zero" test "$rc" -ne 0
check "upload, rename fails: no file under the final name" test ! -e "$server/release-$B.tar.gz"
rc=0; marker upload "$tmp/payload" "bad name" >/dev/null 2>&1 || rc=$?
check "upload: bad remote name refused" test "$rc" -eq 2

wait_rc() { # state contents, token -> exit code of wait
  printf '%s\n' "$1" >"$server/state"
  local r=0; marker wait done,failed "$2" >"$tmp/wait.out" 2>&1 || r=$?; echo "$r"
}
expect "wait: own done" "$(wait_rc "done $A" "$A")" 0
expect "wait: done of a re-run does not match" "$(wait_rc "done $A2" "$A")" 1
check "wait: no match is a timeout" grep -q "did not answer" "$tmp/wait.out"
expect "wait: own failed with a reason" "$(wait_rc "failed $A request too old (cron was not running?)
log line" "$A")" 1
check "wait: failed prints the log tail" grep -q "log line" "$tmp/wait.out"
check "wait: failed is not a timeout" bash -c '! grep -q "did not answer" "$1"' _ "$tmp/wait.out"
expect "wait: token -1 does not match an answer for -10" "$(wait_rc "failed ${SHA_A}-100-10 reason" "$A")" 1
check "wait: -10 answer is a timeout for -1" grep -q "did not answer" "$tmp/wait.out"
expect "wait: done with warnings" "$(wait_rc "done $A
WARNING: something" "$A")" 0
check "wait: done prints warnings" grep -q "WARNING: something" "$tmp/wait.out"

echo "--- 22. backup before migrating"
new_app 22a
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_BACKUP=1 run
expect "backup fails: state" "$(state_head)" "failed $B"
check "backup fails: reason in state" grep -q "bms:backup failed, so nothing was migrated; the site is back up, unchanged" "$(q state)"
check "backup fails: log tail in state" grep -q "backup error" "$(q state)"
expect "backup fails: down, backup, up on the old release and nothing else" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$A up;"
expect "backup fails: current unchanged" "$(current)" "releases/$A"
check "backup fails: site is up" test ! -e "$app/storage/framework/down"
check "backup fails: new release removed" test ! -e "$app/releases/$B"
gone "backup fails: request deleted" request-deploy
gone "backup fails: archive deleted" "release-$B.tar.gz"

new_app 22b
deploy_ok "$A"; : >"$CALLS"
mkdir -p "$app/storage/framework"; echo '{}' >"$app/storage/framework/down"
# The live release cannot boot: down and its backup fail, the new release backs up.
release "$B"; request "$B"; FAIL_DOWN=1 FAIL_BACKUP_ON="$A" run
expect "old release broken: state" "$(state1)" "done $B"
expect "old release broken: the new release takes the backup" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B bms:backup;$B migrate --force;$B optimize;$B bms:check-config --no-ansi;$B up;"

new_app 22c
deploy_ok "$A"; : >"$CALLS"
mkdir -p "$app/storage/framework"; echo '{}' >"$app/storage/framework/down"
release "$B"; request "$B"; FAIL_DOWN=1 FAIL_BACKUP=1 run
expect "already down, no backup possible: state" "$(state_head)" "failed $B"
check "already down, no backup possible: reason" grep -q "already in maintenance mode and stays so" "$(q state)"
expect "already down, no backup possible: no migrate, no up" "$(calls)" "$A down --retry=60;$A bms:backup;$B bms:backup;"
expect "already down, no backup possible: current unchanged" "$(current)" "releases/$A"
check "already down, no backup possible: still in maintenance" test -e "$app/storage/framework/down"

echo "--- 23. migrate fails before any migration ran"
new_app 23a
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_MIGRATE=1 run
expect "nothing migrated: state" "$(state_head)" "failed $B"
check "nothing migrated: reason" grep -q "switched back to releases/$A and the site is up" "$(q state)"
check "nothing migrated: log tail in state" grep -q "migration error" "$(q state)"
expect "nothing migrated: back on the old release" "$(current)" "releases/$A"
check "nothing migrated: site is up" test ! -e "$app/storage/framework/down"
expect "nothing migrated: calls" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B migrate:status --no-ansi;$B migrate --force;$B migrate:status --no-ansi;$A optimize;$A up;"
expect "nothing migrated: old cached config is 600" "$(stat -c %a "$app/releases/$A/bootstrap/cache/config.php")" "600"
gone "nothing migrated: request deleted" request-deploy
: >"$CALLS"
deploy_ok "$C"
expect "after switching back: next deploy done" "$(state1)" "done $C"
expect "after switching back: it took the old release down" "$(head -n1 "$CALLS")" "$A down --retry=60"

new_app 23b
newer="$tmp/cron-newer-23.sh"
{ sed '$d' "$here/cron-deploy.sh"; echo '# release B version'; echo 'main "$@"; exit'; } >"$newer"
deploy_ok "$A"; : >"$CALLS"
CRON_SRC="$newer" release "$B"; request "$B"; FAIL_MIGRATE=1 run
check "switched back: the old release's cron script is installed again" cmp -s "$here/cron-deploy.sh" "$app/scripts/cron-deploy.sh"

new_app 23c
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_MIGRATE=1 FAIL_STATUS=1 run
check "cannot count migrations: stays in maintenance" test -e "$app/storage/framework/down"
expect "cannot count migrations: current is the new release" "$(current)" "releases/$B"
check "cannot count migrations: says so" bash -c 'head -n1 "$1" | grep -q "site left in maintenance on releases/"' _ "$(q state)"

new_app 23d
mkdir -p "$app/storage/framework"
deploy_ok "$A"; : >"$CALLS"
echo '{}' >"$app/storage/framework/down"
# The old release could not go down itself, so it is not trusted to come back up.
release "$B"; request "$B"; FAIL_DOWN=1 FAIL_MIGRATE=1 run
expect "already down, migrate fails: stays on the new release" "$(current)" "releases/$B"
check "already down, migrate fails: still in maintenance" test -e "$app/storage/framework/down"

echo "--- 24. unsafe .env"
new_app 24
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_CHECK=1 run
expect "unsafe .env: state" "$(state_head)" "failed $B"
check "unsafe .env: says check-config" bash -c 'head -n1 "$1" | grep -q "bms:check-config found unsafe settings"' _ "$(q state)"
check "unsafe .env: the problem is in the log tail" grep -q "APP_DEBUG is true" "$(q state)"
expect "unsafe .env: up not called" "$(calls)" \
  "$A down --retry=60;$A bms:backup;$B migrate:status --no-ansi;$B migrate --force;$B optimize;$B bms:check-config --no-ansi;"
expect "unsafe .env: current is the new release" "$(current)" "releases/$B"
check "unsafe .env: still in maintenance" test -e "$app/storage/framework/down"

echo "--- 25. leaks (#249)"
new_app 25
mkdir -p "$app/storage/framework/views"
echo "<?php // compiled for an old release" >"$app/storage/framework/views/0123abcd.php"
echo "keep" >"$app/storage/framework/views/.gitignore"
deploy_ok "$A"
check "old compiled views are cleared before optimize" test ! -e "$app/storage/framework/views/0123abcd.php"
check "other files in the views folder stay" test -e "$app/storage/framework/views/.gitignore"

new_app 25b
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_MIGRATE=1 MIGRATE_APPLIES=1 MIGRATE_SQL=1 run
expect "SQL error: state" "$(state_head)" "failed $B"
check "SQL error: the SQL is not in the state" bash -c '! grep -qE "SQLSTATE|jane@example|insert" "$1"' _ "$(q state)"
check "SQL error: the state says it was left out" grep -q "an SQL error is left out here" "$(q state)"
check "SQL error: the SQL is in the server's log" logged "jane@example.test"
check "SQL error: the reason line is in the state" grep -q "site left in maintenance on releases/$B" "$(q state)"

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "All cron-deploy checks passed"
