#!/usr/bin/env bash
# Runs on the server from cron, every minute. Acts on request files that the
# deploy workflow uploads over FTP to <app>/deploy-queue/.
# Usage: PHP_BIN=/path/to/php scripts/cron-deploy.sh <app-path>
set -euo pipefail

app="${1:?usage: cron-deploy.sh <app-path>}"
php_bin="${PHP_BIN:-php}"
queue="$app/deploy-queue"
log="$app/storage/logs/deploy.log"

mkdir -p "$queue" "$app/storage/logs"

# One run at a time: a slow migration must not be overlapped by the next minute.
exec 9>"$queue/.lock"
flock -n 9 || exit 0

say() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$log"; }

write_state() { # contents (may be multi-line)
  printf '%s\n' "$1" >"$queue/state.tmp"
  mv "$queue/state.tmp" "$queue/state"
}

read_sha() { # request file -> sha, empty if the upload is not complete yet
  tr -dc 'A-Za-z0-9' <"$1"
}

if [ -f "$queue/request-down" ]; then
  sha=$(read_sha "$queue/request-down")
  if [ -n "$sha" ]; then
    say "down requested for $sha"
    if [ -f "$app/artisan" ]; then
      "$php_bin" "$app/artisan" down --retry=60 >>"$log" 2>&1 || say "artisan down failed (continuing)"
    else
      say "no artisan yet, first deploy: skipping down"
    fi
    write_state "down $sha"
    rm -f "$queue/request-down"
  fi
fi

if [ -f "$queue/request-finish" ]; then
  sha=$(read_sha "$queue/request-finish")
  if [ -n "$sha" ]; then
    say "finish requested for $sha"
    cd "$app"
    if "$php_bin" artisan migrate --force >>"$log" 2>&1 \
      && "$php_bin" artisan optimize >>"$log" 2>&1 \
      && "$php_bin" artisan up >>"$log" 2>&1; then
      say "deploy $sha done"
      write_state "done $sha"
    else
      say "deploy $sha FAILED; site left in maintenance"
      write_state "failed $sha
$(tail -n 40 "$log")"
    fi
    rm -f "$queue/request-finish"
  fi
fi
