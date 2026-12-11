#!/usr/bin/env bash
# Starts the local BMS: the Sail stack (app, database, mailpit) and Vite.
# Vite runs in the foreground; Ctrl-C stops Vite and leaves the stack running.
# `./vendor/bin/sail down` stops the stack.
set -euo pipefail

cd "$(dirname "$0")/.."
SAIL=./vendor/bin/sail

if ! docker info >/dev/null 2>&1; then
  echo "Docker is not running. Start Docker (or OrbStack) and try again." >&2
  exit 1
fi
if [ ! -x "$SAIL" ]; then
  echo "Sail is missing: install the PHP dependencies first (README, step 3)." >&2
  exit 1
fi

port_free() { ! (echo >"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }

# Another project's mailpit may already hold 8025. Keep our own mailpit's port
# if it is running; otherwise take the first free port from 8025 up.
if [ -z "${FORWARD_MAILPIT_DASHBOARD_PORT:-}" ]; then
  port=$("$SAIL" port mailpit 8025 2>/dev/null | head -1 | sed 's/.*://' || true)
  if [ -z "$port" ]; then
    port=8025
    while ! port_free "$port"; do port=$((port + 1)); done
  fi
  export FORWARD_MAILPIT_DASHBOARD_PORT=$port
fi

"$SAIL" up -d

# Ask the server itself: the image's health check can report "unhealthy" on an
# older volume even when the database works. `ping` succeeds once it is up.
echo -n "Waiting for the database"
db=down
for _ in $(seq 1 60); do
  if "$SAIL" exec -T mariadb mariadb-admin ping -h 127.0.0.1 --silent >/dev/null 2>&1; then
    db=up
    break
  fi
  echo -n .
  sleep 1
done
echo " $db"

if [ ! -d node_modules ]; then
  "$SAIL" npm install
fi

app_port=$(grep -E '^APP_PORT=' .env 2>/dev/null | cut -d= -f2 || true)
echo
echo "BMS:     http://localhost${app_port:+:$app_port}"
echo "Mailpit: http://localhost:$FORWARD_MAILPIT_DASHBOARD_PORT"
echo "Ctrl-C stops Vite; the stack keeps running. './vendor/bin/sail down' stops it."
echo

# A Vite from an earlier run (another tab, or one left behind) keeps its lock,
# and a second one refuses to start. Use the one that is running.
if "$SAIL" exec -T laravel.test pgrep -f 'node_modules/.bin/vite' >/dev/null 2>&1; then
  echo "Vite is already running (http://localhost:5173)."
  echo "To restart it: ./vendor/bin/sail exec laravel.test pkill -f vite, then run this script again."
  exit 0
fi

exec "$SAIL" npm run dev
