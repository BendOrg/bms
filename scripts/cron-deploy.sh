#!/usr/bin/env bash
# Runs on the server from cron, every minute. Deploys a release archive that the
# deploy workflow uploaded over FTPS to <app>/deploy-queue/.
# Usage: PHP_BIN=/path/to/php scripts/cron-deploy.sh <app-root>
#
# The workflow uploads, in this order:
#   deploy-queue/release-<token>.tar.gz   the release (app, vendor/, public/build)
#   deploy-queue/release-<token>.sha256   its SHA-256, hex
#   deploy-queue/request-deploy           the token
# <token> is <commit sha>-<run id>-<run attempt>. The answer goes to
# deploy-queue/state: "done <token>", or "failed <token>" plus the log tail.
#
# Layout under <app-root>, all links relative:
#   releases/<token>/      one unpacked release each; newest 3 are kept
#   current -> releases/<token>
#   public  -> current/public       (the cPanel document root)
#   .env, storage/, deploy-queue/   shared; each release links .env and storage
set -euo pipefail

# Everything lives in main, and `main "$@"; exit` is one line at the very end:
# bash has read that whole line before main runs, so if this file is overwritten
# in place mid-run, bash exits without reading anything new from it. Keep it so.
main() {
  local app_arg="${1:?usage: cron-deploy.sh <app-root>}"
  local php_bin="${PHP_BIN:-php}"
  local app queue log token
  local token_re='^[0-9a-f]{40}-[0-9]+-[0-9]+$'
  local keep_releases=3
  local give_up_minutes=10

  # Absolute and physical, so the links we compare and create are unambiguous.
  app=$(cd "$app_arg" && pwd -P)
  queue="$app/deploy-queue"
  log="$app/storage/logs/deploy.log"

  mkdir -p "$queue" "$app/storage/logs"

  # One run at a time: a slow migration must not be overlapped by the next minute.
  exec 9>"$queue/.lock"
  flock -n 9 || return 0

  say() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$log"; }

  write_state() { # contents (may be multi-line)
    printf '%s\n' "$1" >"$queue/state.tmp"
    mv "$queue/state.tmp" "$queue/state"
  }

  # The first line stays exactly "failed <token>"; the workflow matches on it.
  write_failed() { # token, reason
    say "deploy $1 FAILED: $2"
    write_state "failed $1
$(tail -n 40 "$log")"
  }

  older_than_minutes() { # file, minutes
    [ -n "$(find "$1" -maxdepth 0 -mmin +"$2" 2>/dev/null)" ]
  }

  # The old down/finish protocol is gone. Its request files would never be
  # answered, so drop them.
  local f
  for f in request-down request-finish; do
    if [ -e "$queue/$f" ]; then
      say "deleting $f: the down/finish protocol is no longer used"
      rm -f "$queue/$f"
    fi
  done

  # Uploads from runs that never sent a request (cancelled, or failed half way)
  # would otherwise pile up. Anything not for the waiting request goes after an hour.
  local waiting=""
  if [ -f "$queue/request-deploy" ]; then
    waiting=$(tr -d ' \t\r\n' <"$queue/request-deploy")
  fi
  for f in "$queue"/release-*; do
    [ -e "$f" ] || continue
    case "$(basename "$f")" in
      "release-$waiting.tar.gz" | "release-$waiting.sha256") continue ;;
    esac
    if older_than_minutes "$f" 60; then
      say "deleting stale upload $(basename "$f")"
      rm -f "$f"
    fi
  done

  [ -f "$queue/request-deploy" ] || return 0

  token=$waiting
  if [[ ! "$token" =~ $token_re ]]; then
    if older_than_minutes "$queue/request-deploy" "$give_up_minutes"; then
      say "deleting request-deploy: no deploy token (<sha>-<run id>-<attempt>) in it after $give_up_minutes minutes"
      rm -f "$queue/request-deploy"
    else
      say "ignoring request-deploy: content is not a deploy token (<sha>-<run id>-<attempt>) yet"
    fi
    return 0
  fi

  deploy "$token"
}

# Deploys one release. Runs inside main, so it sees main's locals and helpers.
deploy() {
  local token="$1"
  local archive="$queue/release-$token.tar.gz"
  local sumfile="$queue/release-$token.sha256"
  local releases="$app/releases"
  local rel="$releases/$token"
  local tmp="$releases/.tmp-$token"
  local expected actual old="" stamp

  # Removes the request (only if it is still ours) and this token's upload.
  finish_request() {
    if [ "$(tr -d ' \t\r\n' 2>/dev/null <"$queue/request-deploy")" = "$token" ]; then
      rm -f "$queue/request-deploy"
    fi
    rm -f "$archive" "$sumfile"
  }

  # 1. The archive must be complete. If not, the upload may still be running:
  # leave the request for the next minute, up to $give_up_minutes.
  expected=""
  actual=""
  if [ -f "$sumfile" ]; then
    expected=$(head -c 200 "$sumfile" | tr -d ' \t\r\n' | cut -c1-64)
  fi
  if [ -f "$archive" ] && [[ "$expected" =~ ^[0-9a-f]{64}$ ]]; then
    actual=$(sha256sum "$archive" | cut -d' ' -f1)
  fi
  if [ -z "$actual" ] || [ "$actual" != "$expected" ]; then
    if older_than_minutes "$queue/request-deploy" "$give_up_minutes"; then
      write_failed "$token" "archive missing or checksum mismatch after $give_up_minutes minutes"
      finish_request
    else
      say "deploy $token: archive missing or checksum mismatch, waiting for the upload"
    fi
    return 0
  fi

  say "deploy $token: archive checked, unpacking"
  mkdir -p "$releases"

  if [ -L "$app/current" ]; then
    old=$(readlink -f "$app/current" || true)
  fi

  # 2. Unpack into a temporary folder and rename it into place, so a half
  # unpacked release never exists under its real name.
  if [ -n "$old" ] && [ "$old" = "$rel" ]; then
    # A run that died after the switch: the release is already live, so finish it.
    say "deploy $token: release is already current, continuing"
  else
    rm -rf "$tmp" "$rel"
    mkdir -p "$tmp"
    if ! tar -xzf "$archive" -C "$tmp" >>"$log" 2>&1; then
      rm -rf "$tmp"
      write_failed "$token" "could not unpack the archive; the live site is unchanged"
      finish_request
      return 0
    fi
    if [ ! -f "$tmp/artisan" ] || [ ! -d "$tmp/public" ] || [ ! -f "$tmp/vendor/autoload.php" ]; then
      rm -rf "$tmp"
      write_failed "$token" "archive has no artisan, public/ or vendor/autoload.php; the live site is unchanged"
      finish_request
      return 0
    fi

    # 3. Shared state lives in the app root, outside every release.
    mkdir -p "$app"/storage/app/public "$app"/storage/framework/cache/data \
      "$app"/storage/framework/sessions "$app"/storage/framework/views "$app"/storage/logs
    rm -rf "$tmp/storage" "$tmp/.env"
    ln -s ../../storage "$tmp/storage"
    ln -s ../../.env "$tmp/.env"
    mkdir -p "$tmp/bootstrap/cache"
    chmod u+rwx "$tmp/bootstrap/cache"
    # 7 (early). Caches from elsewhere may not match this server; optimize rebuilds them.
    rm -f "$tmp"/bootstrap/cache/config.php "$tmp"/bootstrap/cache/events.php "$tmp"/bootstrap/cache/routes-*.php

    if ! mv -T "$tmp" "$rel"; then
      rm -rf "$tmp"
      write_failed "$token" "could not move the unpacked release into place; the live site is unchanged"
      finish_request
      return 0
    fi
    # The release's mtime orders releases for retention.
    touch "$rel"
  fi

  if [ ! -f "$app/.env" ]; then
    say "warning: $app/.env does not exist; the app will not boot without it"
  fi

  # 4. Maintenance mode, with the live release's artisan. The flag file is in
  # the shared storage/, so it stays across the switch.
  if [ -z "$old" ] || [ ! -f "$old/artisan" ]; then
    say "deploy $token: no current release yet, skipping down"
  elif [ "$old" = "$rel" ]; then
    :
  elif "$php_bin" "$old/artisan" down --retry=60 >>"$log" 2>&1; then
    say "deploy $token: site is in maintenance mode"
  elif [ -f "$app/storage/framework/down" ]; then
    # The live release cannot boot (a bad earlier deploy), but the site is
    # already in maintenance mode. Go on, so this deploy can bring the fix.
    say "artisan down failed, but the site is already in maintenance mode: continuing"
  else
    rm -rf "$rel"
    write_failed "$token" "artisan down failed; the live site is unchanged"
    finish_request
    return 0
  fi

  # 5. Switch current atomically: a new link renamed over the old one.
  rm -f "$app/current.tmp"
  ln -s "releases/$token" "$app/current.tmp"
  if ! mv -T "$app/current.tmp" "$app/current"; then
    rm -f "$app/current.tmp"
    write_failed "$token" "could not switch current to releases/$token; the site is in maintenance on the old release"
    finish_request
    return 0
  fi
  say "deploy $token: current is now releases/$token"

  # 6. Document root, first deploy only: replace cPanel's public/ folder with a link.
  if [ -L "$app/public" ]; then
    :
  elif [ -d "$app/public" ]; then
    stamp=$(date '+%Y%m%d%H%M%S')
    mv "$app/public" "$app/public.pre-release-$stamp"
    ln -s current/public "$app/public"
    say "moved the old public/ folder to public.pre-release-$stamp and linked public to current/public"
  elif [ ! -e "$app/public" ]; then
    ln -s current/public "$app/public"
    say "linked public to current/public"
  else
    say "warning: $app/public is neither a folder nor a link; left alone"
  fi

  # 8. Self-update, whatever happens next: current is the new release, so the
  # cron script should be its version. A rename leaves this running copy alone.
  # A script that does not even parse would stop every later deploy, so check.
  if [ -f "$rel/scripts/cron-deploy.sh" ]; then
    mkdir -p "$app/scripts"
    if bash -n "$rel/scripts/cron-deploy.sh" 2>>"$log"; then
      cp "$rel/scripts/cron-deploy.sh" "$app/scripts/cron-deploy.sh.new"
      mv "$app/scripts/cron-deploy.sh.new" "$app/scripts/cron-deploy.sh"
    else
      say "warning: the release's scripts/cron-deploy.sh does not parse; keeping the old one"
    fi
  fi

  # 7. Migrate, rebuild the caches, come back up, all with the new release.
  rm -f "$rel"/bootstrap/cache/config.php "$rel"/bootstrap/cache/events.php "$rel"/bootstrap/cache/routes-*.php
  if "$php_bin" "$rel/artisan" migrate --force >>"$log" 2>&1 \
    && "$php_bin" "$rel/artisan" optimize >>"$log" 2>&1 \
    && "$php_bin" "$rel/artisan" up >>"$log" 2>&1; then
    say "deploy $token done"
    write_state "done $token"
  else
    write_failed "$token" "site left in maintenance on releases/$token"
  fi

  # 9. Retention: the newest $keep_releases, plus whatever current points to
  # (after a rollback by hand that may be an older one). Never current.
  local cur n=0 name
  cur=$(readlink -f "$app/current" || true)
  while IFS= read -r name; do
    [[ "$name" =~ $token_re ]] || continue
    n=$((n + 1))
    if [ "$n" -gt "$keep_releases" ] && [ "$releases/$name" != "$cur" ]; then
      say "deleting old release $name"
      rm -rf "${releases:?}/$name"
    fi
  done < <(ls -1t "$releases")
  for f in "$releases"/.tmp-*; do
    if [ -e "$f" ]; then rm -rf "$f"; fi
  done

  # 10. The request and this token's upload are done with.
  finish_request
}

main "$@"; exit
