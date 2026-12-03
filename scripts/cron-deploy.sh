#!/usr/bin/env bash
# Runs on the server from cron, every minute. Acts on request files that the
# deploy workflow uploads over FTP to <app>/deploy-queue/.
# Usage: PHP_BIN=/path/to/php scripts/cron-deploy.sh <app-path>
set -euo pipefail

# Everything lives in main, and `main "$@"; exit` is one line at the very end:
# bash has read that whole line before main runs, so if FTP overwrites this file
# mid-run, bash exits without reading anything new from it. Keep it that way.
main() {
  local app="${1:?usage: cron-deploy.sh <app-path>}"
  local php_bin="${PHP_BIN:-php}"
  local queue="$app/deploy-queue"
  local log="$app/storage/logs/deploy.log"
  local token state_first

  mkdir -p "$queue" "$app/storage/logs"

  # One run at a time: a slow migration must not be overlapped by the next minute.
  exec 9>"$queue/.lock"
  flock -n 9 || return 0

  say() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$log"; }

  write_state() { # contents (may be multi-line)
    printf '%s\n' "$1" >"$queue/state.tmp"
    mv "$queue/state.tmp" "$queue/state"
  }

  write_failed() { # token, reason
    say "deploy $1 FAILED: $2"
    write_state "failed $1
$(tail -n 40 "$log")"
  }

  # Sets $token to the request's deploy token, <sha>-<run id>-<run attempt>.
  # The run id and attempt make every workflow run (re-runs included) unique,
  # so a state left by an earlier run of the same commit never matches. Returns
  # 1 (leaving the file for the next run, it may still be uploading) unless the
  # content is a complete token.
  read_token() { # request file
    token=$(tr -d ' \t\r\n' <"$1")
    if [[ ! "$token" =~ ^[0-9a-f]{40}-[0-9]+-[0-9]+$ ]]; then
      say "ignoring $(basename "$1"): content is not a deploy token (<sha>-<run id>-<attempt>) yet"
      return 1
    fi
  }

  if [ -f "$queue/request-down" ] && read_token "$queue/request-down"; then
    say "down requested for $token"
    if [ -f "$queue/request-finish" ]; then
      say "discarding stale finish for $(tr -d ' \t\r\n' <"$queue/request-finish")"
      rm -f "$queue/request-finish"
    fi
    if [ ! -f "$app/artisan" ]; then
      say "no artisan yet, first deploy: skipping down"
      write_state "down $token"
    elif "$php_bin" "$app/artisan" down --retry=60 >>"$log" 2>&1; then
      write_state "down $token"
    elif [ -f "$app/storage/framework/down" ]; then
      # The app cannot boot (a bad earlier deploy), but it is already in
      # maintenance mode. Go on, so this deploy can upload the fix.
      say "artisan down failed, but the site is already in maintenance mode: continuing"
      write_state "down $token"
    else
      write_failed "$token" "artisan down failed"
    fi
    rm -f "$queue/request-down"
  fi

  if [ -f "$queue/request-finish" ] && read_token "$queue/request-finish"; then
    say "finish requested for $token"
    state_first=$(head -n1 "$queue/state" 2>/dev/null || true)
    if [[ "$state_first" == down\ * && "$state_first" != "down $token" ]]; then
      # Another deploy owns the site now; leave its state alone so its own
      # finish still works.
      say "discarding stale finish for $token (state belongs to ${state_first#down })"
    elif [ "$state_first" != "down $token" ]; then
      write_failed "$token" "stale or unexpected finish request (state was '${state_first:-none}')"
    else
      cd "$app"
      # The cached config, events and routes come from the previous deploy and
      # may not match the new code; with them, a bad provider or config change
      # can stop artisan from booting at all. Plain deletes work even then.
      # `optimize` below rebuilds them.
      rm -f bootstrap/cache/config.php bootstrap/cache/events.php bootstrap/cache/routes-*.php
      if "$php_bin" artisan migrate --force >>"$log" 2>&1 \
        && "$php_bin" artisan optimize >>"$log" 2>&1 \
        && "$php_bin" artisan up >>"$log" 2>&1; then
        say "deploy $token done"
        write_state "done $token"
      else
        write_failed "$token" "site left in maintenance"
      fi
    fi
    rm -f "$queue/request-finish"
  fi
}

main "$@"; exit
