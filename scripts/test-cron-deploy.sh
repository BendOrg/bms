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

new_app 1 artisan
run
expect "no request: no php calls" "$(calls)" ""
[ ! -e "$app/deploy-queue/state" ] && ok "no request: state untouched" || bad "no request: state created"

new_app 2
echo abc123 >"$app/deploy-queue/request-down"; run
expect "down without artisan: no down call" "$(calls)" ""
expect "down without artisan: state" "$(cat "$app/deploy-queue/state")" "down abc123"
[ ! -e "$app/deploy-queue/request-down" ] && ok "down request deleted" || bad "down request remains"

new_app 3 artisan
echo abc123 >"$app/deploy-queue/request-down"; run
expect "down with artisan: down called" "$(calls)" "down --retry=60;"

new_app 4 artisan
echo def456 >"$app/deploy-queue/request-finish"; run
expect "finish ok: order" "$(calls)" "migrate --force;optimize;up;"
expect "finish ok: state" "$(cat "$app/deploy-queue/state")" "done def456"
[ ! -e "$app/deploy-queue/request-finish" ] && ok "finish request deleted" || bad "finish request remains"

new_app 5 artisan
echo def456 >"$app/deploy-queue/request-finish"; FAIL_MIGRATE=1 run
expect "finish failed: up not called" "$(calls)" "migrate --force;"
expect "finish failed: state first line" "$(head -n1 "$app/deploy-queue/state")" "failed def456"
grep -q "migration error" "$app/deploy-queue/state" && ok "finish failed: log tail in state" || bad "finish failed: no log tail"
[ ! -e "$app/deploy-queue/request-finish" ] && ok "failed request deleted" || bad "failed request remains"

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "All cron-deploy checks passed"
