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
  local sha state_first

  mkdir -p "$queue" "$app/storage/logs"

  # One run at a time: a slow migration must not be overlapped by the next minute.
  exec 9>"$queue/.lock"
  flock -n 9 || return 0

  say() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$log"; }

  write_state() { # contents (may be multi-line)
    printf '%s\n' "$1" >"$queue/state.tmp"
    mv "$queue/state.tmp" "$queue/state"
  }

  write_failed() { # sha, reason
    say "deploy $1 FAILED: $2"
    write_state "failed $1
$(tail -n 40 "$log")"
  }

  # Sets $sha to the request's commit SHA. Returns 1 (leaving the file for the
  # next run, it may still be uploading) unless it is exactly 40 hex digits.
  read_sha() { # request file
    sha=$(tr -d ' \t\r\n' <"$1")
    if [[ ! "$sha" =~ ^[0-9a-f]{40}$ ]]; then
      say "ignoring $(basename "$1"): content is not a 40-digit commit SHA yet"
      return 1
    fi
  }

  if [ -f "$queue/request-down" ] && read_sha "$queue/request-down"; then
    say "down requested for $sha"
    if [ -f "$queue/request-finish" ]; then
      say "discarding stale finish for $(tr -d ' \t\r\n' <"$queue/request-finish")"
      rm -f "$queue/request-finish"
    fi
    if [ ! -f "$app/artisan" ]; then
      say "no artisan yet, first deploy: skipping down"
      write_state "down $sha"
    elif "$php_bin" "$app/artisan" down --retry=60 >>"$log" 2>&1; then
      write_state "down $sha"
    else
      write_failed "$sha" "artisan down failed"
    fi
    rm -f "$queue/request-down"
  fi

  if [ -f "$queue/request-finish" ] && read_sha "$queue/request-finish"; then
    say "finish requested for $sha"
    state_first=$(head -n1 "$queue/state" 2>/dev/null || true)
    if [[ "$state_first" == down\ * && "$state_first" != "down $sha" ]]; then
      # Another deploy owns the site now; leave its state alone so its own
      # finish still works.
      say "discarding stale finish for $sha (state belongs to ${state_first#down })"
    elif [ "$state_first" != "down $sha" ]; then
      write_failed "$sha" "stale or unexpected finish request (state was '${state_first:-none}')"
    else
      cd "$app"
      if "$php_bin" artisan migrate --force >>"$log" 2>&1 \
        && "$php_bin" artisan optimize >>"$log" 2>&1 \
        && "$php_bin" artisan up >>"$log" 2>&1; then
        say "deploy $sha done"
        write_state "done $sha"
      else
        write_failed "$sha" "site left in maintenance"
      fi
    fi
    rm -f "$queue/request-finish"
  fi
}

main "$@"; exit
