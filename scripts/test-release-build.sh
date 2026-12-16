#!/usr/bin/env bash
# Boots a release archive the way the server will (#240): unpacked on its own,
# without the dev packages, with the caches the cron job builds, and answering a request.
# The deploy workflow runs it on the archive it is about to upload, and the test
# workflow on one it packs the same way, so a dev-only class in production code or a
# config or route that cannot be cached fails the build instead of the deploy.
#
# Usage: scripts/test-release-build.sh <release.tar.gz> <release-token>
# Needs PHP and curl. With RELEASE_TEST_DB_HOST (and _PORT, _DATABASE, _USERNAME,
# _PASSWORD) set to an empty throwaway MariaDB database, it also migrates it and
# loads the log-in page; without, it checks only what needs no database.
set -euo pipefail

if [ $# -ne 2 ]; then
  echo "usage: $0 <release.tar.gz> <release-token>" >&2
  exit 2
fi
archive=$(cd "$(dirname "$1")" && pwd -P)/$(basename "$1")
token=$2
php_bin="${PHP_BIN:-php}"
port="${RELEASE_TEST_PORT:-8765}"

work=$(mktemp -d)
server_pid=""
cleanup() {
  if [ -n "$server_pid" ]; then kill "$server_pid" 2>/dev/null || true; fi
  rm -rf "$work"
}
trap cleanup EXIT

fail() {
  echo "::error::release build: $*" >&2
  if [ -f "$work/server.log" ]; then
    echo "--- PHP server log ---" >&2
    tail -n 40 "$work/server.log" >&2
  fi
  if [ -d "$work/app/storage/logs" ]; then
    for f in "$work"/app/storage/logs/*.log; do
      [ -f "$f" ] || continue
      echo "--- $(basename "$f") ---" >&2
      tail -n 40 "$f" >&2
    done
  fi
  exit 1
}

app="$work/app"
mkdir -p "$app"
tar -xzf "$archive" -C "$app" --no-same-owner --no-same-permissions || fail "could not unpack $archive"
cd "$app"

# As on the server: storage and .env live outside the release, and the cron job
# deletes any config, events and routes cache that came with it.
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
  storage/framework/views storage/logs bootstrap/cache
rm -f bootstrap/cache/config.php bootstrap/cache/events.php bootstrap/cache/routes-*.php

key="base64:$(head -c 32 /dev/urandom | base64)"
cat >.env <<EOF
APP_NAME="Bend BMS"
APP_ENV=production
APP_KEY=$key
APP_DEBUG=false
APP_URL=http://127.0.0.1:$port
APP_LOCALE=en_AU
APP_TIMEZONE=Australia/Sydney
APP_MAINTENANCE_DRIVER=file
LOG_CHANNEL=single
LOG_LEVEL=debug
DB_CONNECTION=mariadb
DB_HOST=${RELEASE_TEST_DB_HOST:-127.0.0.1}
DB_PORT=${RELEASE_TEST_DB_PORT:-3306}
DB_DATABASE=${RELEASE_TEST_DB_DATABASE:-none}
DB_USERNAME=${RELEASE_TEST_DB_USERNAME:-none}
DB_PASSWORD=${RELEASE_TEST_DB_PASSWORD:-none}
SESSION_DRIVER=file
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=false
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=array
EOF

# The packages Composer listed when it installed without the dev ones; a dev
# package named here would mean the archive was packed from a dev install.
if [ -f bootstrap/cache/packages.php ] && grep -qE "'(laravel/pail|laravel/sail|nunomaduro/collision|pestphp/[a-z-]+|larastan/larastan)'" bootstrap/cache/packages.php; then
  fail "bootstrap/cache/packages.php lists a dev package; pack after composer install --no-dev"
fi

echo "== artisan optimize (config, events, routes and views cached, as the cron job does)"
"$php_bin" artisan optimize --no-ansi || fail "artisan optimize failed"
echo "== artisan route:list"
"$php_bin" artisan route:list --no-ansi >"$work/routes.txt" || fail "artisan route:list failed"
echo "$(grep -c '' "$work/routes.txt") lines of routes"
echo "== artisan view:cache"
"$php_bin" artisan view:cache --no-ansi || fail "artisan view:cache failed"

if [ -n "${RELEASE_TEST_DB_HOST:-}" ]; then
  echo "== artisan migrate --force"
  "$php_bin" artisan migrate --force --no-ansi || fail "artisan migrate failed"
fi

echo "== requests to the cached release"
(cd public && exec "$php_bin" -S "127.0.0.1:$port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) \
  >"$work/server.log" 2>&1 &
server_pid=$!
up=""
for _ in $(seq 1 50); do
  if curl -s -o /dev/null "http://127.0.0.1:$port/robots.txt"; then up=1; break; fi
  sleep 0.2
done
[ -n "$up" ] || fail "the PHP server did not start on port $port"

code=$(curl -s -o "$work/up.html" -w '%{http_code}' --max-time 15 "http://127.0.0.1:$port/up" || true)
[ "$code" = "200" ] || fail "/up answered $code, not 200"
echo "PASS: /up answers 200"

served=$(curl -s --max-time 15 "http://127.0.0.1:$port/release.txt" | tr -d ' \r\n' || true)
[ "$served" = "$token" ] || fail "/release.txt says '$served', not '$token'"
echo "PASS: /release.txt names the release"

if [ -n "${RELEASE_TEST_DB_HOST:-}" ]; then
  # The throwaway database holds no policy versions, so the app answers its own
  # "Log-in is switched off" page with 503. Either way the page must be rendered through
  # the layout with the built assets; a 500 means the release is broken.
  code=$(curl -s -o "$work/login.html" -w '%{http_code}' --max-time 15 "http://127.0.0.1:$port/login" || true)
  case "$code" in
    200 | 503) ;;
    *) fail "/login answered $code, not 200 (or 503 with no policies)" ;;
  esac
  grep -q '/build/assets/' "$work/login.html" || fail "/login ($code) is not a page that links the built assets"
  echo "PASS: /login renders a page with the built assets ($code)"
fi

kill "$server_pid" 2>/dev/null || true
wait "$server_pid" 2>/dev/null || true
server_pid=""

echo "== artisan optimize:clear"
"$php_bin" artisan optimize:clear --no-ansi || fail "artisan optimize:clear failed"

echo "The release boots without the dev packages."
