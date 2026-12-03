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
    if [ "${FAIL_MIGRATE:-0}" = 1 ]; then echo "migration error"; exit 1; fi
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
  mkdir -p "$app/deploy-queue" "$app/storage/logs" "$app/scripts" "$app/public"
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
gone() { if [ ! -e "$(q "$2")" ]; then ok "$1"; else bad "$1 ($2 remains)"; fi; }
there() { if [ -e "$(q "$2")" ]; then ok "$1"; else bad "$1 ($2 missing)"; fi; }
current() { readlink "$app/current" 2>/dev/null || echo none; }
logged() { grep -qF -- "$1" "$app/storage/logs/deploy.log"; }

# Builds a small release like the workflow's archive (members ./app, ./vendor,
# ...) and puts it with its checksum into the queue. Kinds: good, corrupt
# (not a tar.gz, but the checksum matches), noartisan.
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
  [ "$kind" = noartisan ] && rm "$src/artisan"
  if [ "$kind" = corrupt ]; then
    head -c 4096 /dev/urandom >"$(q "release-$t.tar.gz")"
  else
    tar -czf "$(q "release-$t.tar.gz")" -C "$src" .
  fi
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
expect "mismatch after 10 min: state" "$(state1)" "failed $A"
check "mismatch after 10 min: reason in state" grep -q "archive missing or checksum mismatch" "$(q state)"
gone "mismatch after 10 min: request deleted" request-deploy
gone "mismatch after 10 min: archive deleted" "release-$A.tar.gz"
gone "mismatch after 10 min: checksum deleted" "release-$A.sha256"
check "mismatch after 10 min: nothing unpacked" test ! -e "$app/releases/$A"
expect "mismatch after 10 min: no php calls" "$(calls)" ""

new_app 3b
request "$A"; touch -d '11 minutes ago' "$(q request-deploy)"; run
expect "archive never arrived: state" "$(state1)" "failed $A"
gone "archive never arrived: request deleted" request-deploy

echo "--- 4. first deploy"
new_app 4
deploy_ok "$A"
expect "first: state" "$(cat "$(q state)")" "done $A"
expect "first: down skipped, then migrate, optimize, up on the new release" "$(calls)" \
  "$A migrate --force;$A optimize;$A up;"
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
check "first: bootstrap/cache writable" test -w "$app/releases/$A/bootstrap/cache"
check "first: stale config cache removed" test ! -e "$app/releases/$A/bootstrap/cache/config.php"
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
expect "second: down on the old release, then the new one migrates" "$(calls)" \
  "$A down --retry=60;$B migrate --force;$B optimize;$B up;"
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
expect "down fails: state" "$(state1)" "failed $B"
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
  "$A down --retry=60;$B migrate --force;$B optimize;$B up;"
expect "down fails, already down: current switched" "$(current)" "releases/$B"
check "down fails, already down: site is up" test ! -e "$app/storage/framework/down"

echo "--- 7. migrate fails"
new_app 7
deploy_ok "$A"; : >"$CALLS"
release "$B"; request "$B"; FAIL_MIGRATE=1 run
expect "migrate fails: up not called" "$(calls)" "$A down --retry=60;$B migrate --force;"
expect "migrate fails: state" "$(state1)" "failed $B"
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
expect "corrupt archive: state" "$(state1)" "failed $B"
check "corrupt archive: reason in state" grep -q "could not unpack" "$(q state)"
expect "corrupt archive: current unchanged" "$(current)" "releases/$A"
expect "corrupt archive: no php calls" "$(calls)" ""
check "corrupt archive: no release folder" test ! -e "$app/releases/$B"
check "corrupt archive: no temporary folder" test -z "$(find "$app/releases" -maxdepth 1 -name '.tmp-*')"
gone "corrupt archive: request deleted" request-deploy
gone "corrupt archive: archive deleted" "release-$B.tar.gz"

release "$C" noartisan; request "$C"; run
expect "archive without artisan: state" "$(state1)" "failed $C"
expect "archive without artisan: current unchanged" "$(current)" "releases/$A"
check "archive without artisan: no release folder" test ! -e "$app/releases/$C"

echo "--- 9. retention"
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
# takes the site down on that release, switches, and keeps the newest three.
ln -sfn "releases/${tokens[2]}" "$app/current"
touch -d '20 minutes ago' "$app/releases/${tokens[2]}"
deploy_ok "$B"
expect "retention after rollback: current is the new release" "$(current)" "releases/$B"
expect "retention after rollback: three releases left" "$(find "$app/releases" -mindepth 1 -maxdepth 1 | wc -l)" "3"
check "retention after rollback: the oldest one went" test ! -e "$app/releases/${tokens[2]}"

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

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "All cron-deploy checks passed"
