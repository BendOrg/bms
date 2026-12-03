#!/usr/bin/env bash
# Tests cron-deploy.sh against a temp app dir with a stub php. Needs flock (Linux).
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

stub="$tmp/php"
cat >"$stub" <<'STUB'
#!/usr/bin/env bash
# records "<command>" (the artisan arguments); fails migrate when FAIL_MIGRATE=1
echo "${*:2}" >>"$CALLS"
if [ "${FAIL_MIGRATE:-0}" = 1 ] && [ "$2" = migrate ]; then echo "migration error"; exit 1; fi
if [ "${FAIL_DOWN:-0}" = 1 ] && [ "$2" = down ]; then echo "down error"; exit 1; fi
STUB
chmod +x "$stub"

failures=0
ok() { echo "PASS: $1"; }
bad() { echo "FAIL: $1"; failures=$((failures + 1)); }
expect() { # description, actual, expected
  if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected '$3', got '$2')"; fi
}

new_app() {
  app="$tmp/app-$1"; mkdir -p "$app/deploy-queue"
  export CALLS="$app/calls"; : >"$CALLS"
  [ "${2:-}" = artisan ] && touch "$app/artisan"
  return 0
}
run() { PHP_BIN="$stub" bash "$here/cron-deploy.sh" "$app"; }
calls() { tr '\n' ';' <"$CALLS"; }

A=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
B=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
q() { echo "$app/deploy-queue/$1"; }
gone() { [ ! -e "$(q "$2")" ] && ok "$1" || bad "$1 (file remains)"; }

new_app 1 artisan
run
expect "no request: no php calls" "$(calls)" ""
[ ! -e "$(q state)" ] && ok "no request: state untouched" || bad "no request: state created"

new_app 2
echo $A >"$(q request-down)"; run
expect "down without artisan: no down call" "$(calls)" ""
expect "down without artisan: state" "$(cat "$(q state)")" "down $A"
gone "down without artisan: request deleted" request-down

new_app 3 artisan
echo $A >"$(q request-down)"; run
expect "down with artisan: down called" "$(calls)" "down --retry=60;"
expect "down with artisan: state" "$(cat "$(q state)")" "down $A"
gone "down with artisan: request deleted" request-down

new_app 4 artisan
echo $A >"$(q state)" ; echo "down $A" >"$(q state)"
echo $A >"$(q request-finish)"; run
expect "finish ok: order" "$(calls)" "migrate --force;optimize;up;"
expect "finish ok: state" "$(cat "$(q state)")" "done $A"
gone "finish ok: request deleted" request-finish

new_app 5 artisan
echo "down $A" >"$(q state)"
echo $A >"$(q request-finish)"; FAIL_MIGRATE=1 run
expect "migrate fails: up not called" "$(calls)" "migrate --force;"
expect "migrate fails: state first line" "$(head -n1 "$(q state)")" "failed $A"
grep -q "migration error" "$(q state)" && ok "migrate fails: log tail in state" || bad "migrate fails: no log tail"
gone "migrate fails: request deleted" request-finish

new_app 6 artisan
echo $B >"$(q request-down)"; echo $A >"$(q request-finish)"; run
expect "stale finish: no migrate/up, only down" "$(calls)" "down --retry=60;"
expect "stale finish: state is the new down" "$(cat "$(q state)")" "down $B"
gone "stale finish: finish deleted" request-finish
gone "stale finish: down deleted" request-down

new_app 7 artisan
echo "down $B" >"$(q state)"; echo $A >"$(q request-finish)"; run
expect "finish for other deploy: nothing run" "$(calls)" ""
expect "finish for other deploy: state untouched" "$(cat "$(q state)")" "down $B"
grep -q "discarding stale finish for $A (state belongs to $B)" "$app/storage/logs/deploy.log" \
  && ok "finish for other deploy: logged" || bad "finish for other deploy: not logged"
gone "finish for other deploy: request deleted" request-finish

new_app 7b artisan
echo $A >"$(q request-finish)"; run
expect "finish with no state: nothing run" "$(calls)" ""
expect "finish with no state: state" "$(head -n1 "$(q state)")" "failed $A"
gone "finish with no state: request deleted" request-finish

new_app 7c artisan
echo "done $B" >"$(q state)"; echo $A >"$(q request-finish)"; run
expect "finish after done: nothing run" "$(calls)" ""
expect "finish after done: state" "$(head -n1 "$(q state)")" "failed $A"
gone "finish after done: request deleted" request-finish

new_app 8 artisan
echo $A >"$(q request-down)"; FAIL_DOWN=1 run
expect "down fails: state" "$(head -n1 "$(q state)")" "failed $A"
grep -q "down error" "$(q state)" && ok "down fails: log tail in state" || bad "down fails: no log tail"
gone "down fails: request deleted" request-down

new_app 9 artisan
echo "abc" >"$(q request-down)"; run
expect "bad sha: nothing run" "$(calls)" ""
[ -e "$(q request-down)" ] && ok "bad sha: request left for next run" || bad "bad sha: request removed"
[ ! -e "$(q state)" ] && ok "bad sha: state untouched" || bad "bad sha: state written"


# Self-overwrite: FTP may replace cron-deploy.sh while it runs. The stub plays
# the upload: during `artisan down` it rewrites the running copy so that a new
# line follows `main "$@"`. Bash must not execute anything from the new file.
new_app 10 artisan
copy="$tmp/cron-deploy-copy.sh"; cp "$here/cron-deploy.sh" "$copy"
overwrite="$tmp/php-overwrite"
cat >"$overwrite" <<'STUB'
if [ "$2" = down ]; then
  at=$(grep -b '^main "\$@"' "$SELF_COPY" | cut -d: -f1)
  { head -c "$at" "$SELF_COPY"; printf 'main "$@"\necho INJECTED\necho INJECTED\n'; } >"$SELF_COPY.new"
  cat "$SELF_COPY.new" >"$SELF_COPY"   # in place, same inode, like an FTP upload
fi
STUB
chmod +x "$overwrite"
echo $A >"$(q request-down)"
out=$(SELF_COPY="$copy" PHP_BIN="$overwrite" bash "$copy" "$app" 2>&1 || true)
grep -q INJECTED "$copy" && ok "self-overwrite: copy was rewritten" || bad "self-overwrite: copy not rewritten"
case "$out" in
  *INJECTED*) bad "self-overwrite: new content executed" ;;
  *) ok "self-overwrite: new content not executed" ;;
esac
expect "self-overwrite: state" "$(cat "$(q state)")" "down $A"
expect "self-overwrite: last line" "$(tail -n1 "$here/cron-deploy.sh")" 'main "$@"; exit'

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "All cron-deploy checks passed"
