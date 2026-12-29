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
# deploy-queue/state: "done <token>", or "failed <token> <reason>" plus the
# log tail on the following lines.
#
# The reset-staging workflow instead uploads only deploy-queue/request-seed (the
# token). The script then runs `migrate:fresh --seed --force` on the current
# release, between `down` and `up`, and answers the same way. If it also uploaded
# deploy-queue/request-seed-demo with the same token, `db:seed --class=DemoSeeder
# --force` follows, for the made-up contacts, register and work hours. A queued
# request-deploy always goes first; the seed request waits for a later minute.
# It is refused unless APP_ENV in <app-root>/.env is exactly "staging" (an
# allowlist, so a missing or odd value never wipes anything), with the same
# token check and 15-minute age limit as a deploy.
#
# Before migrating, the live release runs `artisan bms:backup`; no backup, no
# deploy, and the site comes back up unchanged. If migrate then fails before any
# migration is recorded, current goes back to the old release and the site up.
# After `optimize`, the new release runs `artisan bms:check-config`; an unsafe
# .env leaves the site in maintenance mode, with the reasons in the log tail.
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
  # A request this old means cron was not running while the workflow waited;
  # nobody is watching any more, so it must not migrate now.
  local too_old_minutes=15

  # Absolute and physical, so the links we compare and create are unambiguous.
  app=$(cd "$app_arg" && pwd -P)
  queue="$app/deploy-queue"
  log="$app/storage/logs/deploy.log"

  mkdir -p "$queue" "$app/storage/logs" "$app/storage/framework"

  # One run at a time: a slow migration must not be overlapped by the next
  # minute. The lock lives in storage/, not in the deploy-queue/ uploads go to.
  exec 9>"$app/storage/framework/deploy.lock"
  flock -n 9 || return 0

  # Shared hosting: other accounts live on the same machine. storage/ holds the residents' uploads, the logs
  # and the backups, deploy-queue/ the releases, .env the passwords, and only this account's PHP and FTP need
  # them (Apache serves public/ alone). Every run closes them, so a change made by hand does not last (#440).
  chmod 700 "$app/storage" "$queue"
  if [ -f "$app/.env" ]; then chmod 600 "$app/.env"; fi

  # The log and the state carry log lines that may show paths and errors.
  touch "$log"
  chmod 600 "$log"

  say() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$log"; }

  write_state() { # contents (may be multi-line)
    printf '%s\n' "$1" >"$queue/state.tmp"
    chmod 600 "$queue/state.tmp"
    mv "$queue/state.tmp" "$queue/state"
  }

  # The first line is "failed <token> <reason>"; the workflow matches on
  # "failed <token>" followed by a space or the end of the line.
  # The workflow prints the state into the Actions log, so an error that carries SQL
  # (and with it, perhaps, data) is left out there, from its line to the next line
  # of ours; the whole of it stays in deploy.log on the server (#249).
  log_tail() {
    tail -n 40 "$log" | awk '
      /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9] / { skip = 0 }
      skip { next }
      /SQLSTATE|SQL: / { print "[an SQL error is left out here; see storage/logs/deploy.log on the server]"; skip = 1; next }
      { print }'
  }

  write_failed() { # token, reason
    say "deploy $1 FAILED: $2"
    write_state "failed $1 $2
$(log_tail)"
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

  if [ ! -f "$queue/request-deploy" ]; then
    # A deploy always goes first; a seed request is looked at only when none is queued.
    if [ -f "$queue/request-seed" ]; then
      token=$(tr -d ' \t\r\n' <"$queue/request-seed")
      if [[ "$token" =~ $token_re ]]; then
        seed_staging "$token"
      elif older_than_minutes "$queue/request-seed" "$give_up_minutes"; then
        say "deleting request-seed: no deploy token (<sha>-<run id>-<attempt>) in it after $give_up_minutes minutes"
        rm -f "$queue/request-seed"
      else
        say "ignoring request-seed: content is not a deploy token (<sha>-<run id>-<attempt>) yet"
      fi
    fi
    return 0
  fi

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
  local expected actual old="" stamp moved bad_types bad_names
  local warnings=""

  # Removes the request (only if it is still ours) and this token's upload.
  finish_request() {
    if [ "$(tr -d ' \t\r\n' 2>/dev/null <"$queue/request-deploy")" = "$token" ]; then
      rm -f "$queue/request-deploy"
    fi
    rm -f "$archive" "$sumfile"
  }

  # Prints how many migrations the database has recorded as run, as the given
  # release's migrate:status shows them. Fails if it cannot tell.
  count_ran() { # release folder
    local out
    out=$("$php_bin" "$1/artisan" migrate:status --no-ansi 2>>"$log") || return 1
    printf '%s\n' "$out" | grep -cE '\] Ran[[:space:]]*$' || true
  }

  # migrate failed before any migration ran: current goes back to the release
  # that was live, with its own cron script, and the site comes back up.
  switch_back() {
    local back
    back="releases/$(basename "$old")"
    rm -f "$app/current.tmp"
    ln -s "$back" "$app/current.tmp"
    if ! mv -T "$app/current.tmp" "$app/current" 2>>"$log"; then
      rm -f "$app/current.tmp"
      write_failed "$token" "migrate failed before any migration ran, but current could not be switched back; site left in maintenance on releases/$token"
      return 0
    fi
    say "deploy $token: migrate failed before any migration ran; current is $back again"
    if [ -f "$old/scripts/cron-deploy.sh" ] && bash -n "$old/scripts/cron-deploy.sh" 2>>"$log"; then
      cp "$old/scripts/cron-deploy.sh" "$app/scripts/cron-deploy.sh.new"
      mv "$app/scripts/cron-deploy.sh.new" "$app/scripts/cron-deploy.sh"
    fi
    "$php_bin" "$old/artisan" optimize >>"$log" 2>&1 || say "warning: artisan optimize failed on $back"
    if [ -f "$old/bootstrap/cache/config.php" ]; then chmod 600 "$old/bootstrap/cache/config.php"; fi
    if "$php_bin" "$old/artisan" up >>"$log" 2>&1; then
      write_failed "$token" "migrate failed before any migration ran; switched back to $back and the site is up"
    else
      write_failed "$token" "migrate failed before any migration ran; switched back to $back, but artisan up failed; site left in maintenance"
    fi
  }

  if older_than_minutes "$queue/request-deploy" "$too_old_minutes"; then
    write_failed "$token" "request too old (cron was not running?)"
    finish_request
    return 0
  fi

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
  # Apache must reach releases/<token>/public, but nobody else needs to list them.
  chmod 711 "$releases"

  if [ -L "$app/current" ]; then
    old=$(readlink -f "$app/current" || true)
  fi

  # 2. Unpack into a temporary folder and rename it into place, so a half
  # unpacked release never exists under its real name.
  if [ -n "$old" ] && [ "$old" = "$rel" ] && [ -f "$rel/artisan" ]; then
    # A run that died after the switch: the release is already live, so finish it.
    say "deploy $token: release is already current, continuing"
  else
    # Only plain files and folders, all inside the release. Links could point
    # anywhere on the server, and so could "../" or absolute names.
    local listing="$releases/.tmp-$token.list"
    if ! tar -tvzf "$archive" >"$listing" 2>>"$log" || ! tar -tzf "$archive" >"$listing.names" 2>>"$log"; then
      rm -f "$listing" "$listing.names"
      write_failed "$token" "could not read the archive; the live site is unchanged"
      finish_request
      return 0
    fi
    bad_types=$(cut -c1 "$listing" | { grep -v '^[-d]$' || true; } | sort -u | tr -d '\n')
    bad_names=$(grep -E '^/|(^|/)\.\.(/|$)' "$listing.names" | head -n 3 | tr '\n' ' ' || true)
    rm -f "$listing" "$listing.names"
    if [ -n "$bad_types" ] || [ -n "$bad_names" ]; then
      write_failed "$token" "unsafe archive (member types '${bad_types}', names '${bad_names% }'); the live site is unchanged"
      finish_request
      return 0
    fi
    rm -rf "$tmp" "$rel"
    mkdir -p "$tmp"
    if ! tar -xzf "$archive" -C "$tmp" --no-same-owner --no-same-permissions >>"$log" 2>&1; then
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
  # the shared storage/, so it stays across the switch. took_down=1 when this
  # deploy put the site into maintenance itself, so it may also bring it back.
  local took_down=0 backed_up=0
  if [ -z "$old" ] || [ ! -f "$old/artisan" ]; then
    say "deploy $token: no current release yet, skipping down and the backup"
  elif [ "$old" = "$rel" ]; then
    # A run that died after the switch: the backup ran before the switch.
    :
  elif "$php_bin" "$old/artisan" down --retry=60 >>"$log" 2>&1; then
    say "deploy $token: site is in maintenance mode"
    took_down=1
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

  # 4b. A fresh backup of the database before anything migrates it, with the
  # live release. If that release cannot boot (it was already down), the new
  # release takes it; it has the same command and has not touched the schema.
  # No backup, no deploy: the site comes back up unchanged.
  if [ -n "$old" ] && [ -f "$old/artisan" ] && [ "$old" != "$rel" ]; then
    if "$php_bin" "$old/artisan" bms:backup >>"$log" 2>&1; then
      backed_up=1
    elif [ "$took_down" = 0 ] && "$php_bin" "$rel/artisan" bms:backup >>"$log" 2>&1; then
      backed_up=1
    fi
    if [ "$backed_up" = 1 ]; then
      say "deploy $token: database backed up before migrating"
    else
      rm -rf "$rel"
      if [ "$took_down" = 0 ]; then
        write_failed "$token" "bms:backup failed, so nothing was migrated; the site was already in maintenance mode and stays so on the old release"
      elif "$php_bin" "$old/artisan" up >>"$log" 2>&1; then
        write_failed "$token" "bms:backup failed, so nothing was migrated; the site is back up, unchanged"
      else
        write_failed "$token" "bms:backup failed, so nothing was migrated, and artisan up failed; site left in maintenance on the old release"
      fi
      finish_request
      return 0
    fi
  fi

  # 5. Switch current atomically: a new link renamed over the old one.
  rm -f "$app/current.tmp"
  ln -s "releases/$token" "$app/current.tmp"
  if ! mv -T "$app/current.tmp" "$app/current" 2>>"$log"; then
    rm -f "$app/current.tmp"
    if [ "$old" != "$rel" ]; then rm -rf "$rel"; fi
    if [ -n "$old" ]; then
      write_failed "$token" "could not switch current to releases/$token; the site is in maintenance on the old release"
    else
      write_failed "$token" "could not switch current to releases/$token"
    fi
    finish_request
    return 0
  fi
  say "deploy $token: current is now releases/$token"

  # 6. Document root, first deploy only: replace cPanel's public/ folder with a link.
  if [ -L "$app/public" ]; then
    :
  elif [ -d "$app/public" ]; then
    stamp=$(date '+%Y%m%d%H%M%S')
    moved="$app/public.pre-release-$stamp"
    mv "$app/public" "$moved"
    ln -s current/public "$app/public"
    say "moved the old public/ folder to public.pre-release-$stamp and linked public to current/public"
    # cPanel's MultiPHP Manager writes the PHP version handler into the
    # document root's .htaccess; the release's own .htaccess replaces it.
    if [ -f "$moved/.htaccess" ] && grep -q '# php -- BEGIN cPanel-generated handler' "$moved/.htaccess"; then
      warnings="$warnings
WARNING: public.pre-release-$stamp/.htaccess has a cPanel PHP handler block that is no longer in use. Check the PHP version in MultiPHP Manager; if the block is needed, add it to public/.htaccess in the repository (see docs/operations.md)."
    fi
    if [ -f "$moved/.user.ini" ]; then
      warnings="$warnings
WARNING: public.pre-release-$stamp/.user.ini is no longer in use. If its PHP settings are needed, add them to the repository's public/ (see docs/operations.md)."
    fi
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

  if [ -n "$warnings" ]; then
    say "${warnings#?}"
  fi

  # 7. Migrate, rebuild the caches, come back up, all with the new release.
  # The cached config holds APP_KEY and the database password, so only we may
  # read it.
  # When this deploy took the site down from a working release, count the
  # migrations that have run first: if migrate then fails before any of them is
  # recorded, the old release still matches the schema and can come back.
  local ok=0 migrated=0 unsafe=0 ran_before="" ran_after="" can_return=0
  rm -f "$rel"/bootstrap/cache/config.php "$rel"/bootstrap/cache/events.php "$rel"/bootstrap/cache/routes-*.php
  if [ "$took_down" = 1 ]; then
    can_return=1
    ran_before=$(count_ran "$rel") || ran_before=""
  fi
  if "$php_bin" "$rel/artisan" migrate --force >>"$log" 2>&1; then
    migrated=1
    # Compiled views are named after the release's path, so each release adds its own
    # set to the shared storage; drop the old ones before optimize compiles the new (#249).
    find "$app/storage/framework/views" -maxdepth 1 -type f -name '*.php' -delete 2>>"$log" || true
    if "$php_bin" "$rel/artisan" optimize >>"$log" 2>&1; then
      if [ -f "$rel/bootstrap/cache/config.php" ]; then chmod 600 "$rel/bootstrap/cache/config.php"; fi
      # An unsafe .env (debug on, APP_ENV not production or staging, ...) keeps
      # the site down; the check lists what to fix in the log.
      if "$php_bin" "$rel/artisan" bms:check-config --no-ansi >>"$log" 2>&1; then
        if "$php_bin" "$rel/artisan" up >>"$log" 2>&1; then ok=1; fi
      else
        unsafe=1
      fi
    fi
  fi
  if [ -f "$rel/bootstrap/cache/config.php" ]; then chmod 600 "$rel/bootstrap/cache/config.php"; fi
  if [ "$ok" = 0 ] && [ "$migrated" = 0 ] && [ "$can_return" = 1 ]; then
    ran_after=$(count_ran "$rel") || ran_after=""
  fi
  if [ "$ok" = 1 ]; then
    say "deploy $token done"
    write_state "done $token$warnings"
  elif [ "$unsafe" = 1 ] && [ -z "$old" ]; then
    write_failed "$token" "bms:check-config found unsafe settings in .env (see the log lines); first deploy, so the site was never in maintenance mode"
  elif [ "$unsafe" = 1 ]; then
    write_failed "$token" "bms:check-config found unsafe settings in .env (see the log lines); fix .env, then artisan optimize and up; site left in maintenance on releases/$token"
  elif [ -z "$old" ]; then
    # First deploy: there was no earlier release, so nothing put the site
    # into maintenance, and it may now be serving errors.
    write_failed "$token" "migrate, optimize or up failed on releases/$token; first deploy, so the site was never in maintenance mode"
  elif [ "$migrated" = 0 ] && [ "$can_return" = 1 ] && [[ "$ran_before" =~ ^[1-9][0-9]*$ ]] && [ "$ran_after" = "$ran_before" ]; then
    # Nothing was migrated: switch back to the old release and bring it up.
    switch_back
  else
    write_failed "$token" "migrate, optimize or up failed; site left in maintenance on releases/$token"
  fi

  # 9. Retention: the newest $keep_releases, plus whatever current points to
  # (after a rollback by hand that may be an older one) and the release that
  # was live before this deploy, to go back to.
  local cur n=0 name
  cur=$(readlink -f "$app/current" || true)
  # A plain loop: cron on the host runs without /dev/fd, so process substitution (< <(...)) fails there.
  # Release names are deploy tokens, which have no spaces, so word splitting is safe.
  for name in $(ls -1t "$releases"); do
    [[ "$name" =~ $token_re ]] || continue
    n=$((n + 1))
    if [ "$n" -gt "$keep_releases" ] && [ "$releases/$name" != "$cur" ] && [ "$releases/$name" != "$old" ]; then
      say "deleting old release $name"
      rm -rf "${releases:?}/$name"
    fi
  done
  for f in "$releases"/.tmp-*; do
    if [ -e "$f" ]; then rm -rf "$f"; fi
  done

  # 10. The request and this token's upload are done with.
  finish_request
}

# Resets the data: migrate:fresh --seed on the current release. Runs inside
# main, so it sees main's locals and helpers. Refuses unless APP_ENV is staging.
seed_staging() {
  local token="$1"
  local cur env_value="" env_line ok=0 seed_ok=0 demo=0 demo_ok=1

  finish_seed() { # only if the request is still ours; a demo request never outlives its reset
    if [ "$(tr -d ' \t\r\n' 2>/dev/null <"$queue/request-seed")" = "$token" ]; then
      rm -f "$queue/request-seed"
    fi
    rm -f "$queue/request-seed-demo"
  }

  if [ -f "$queue/request-seed-demo" ] && [ "$(tr -d ' \t\r\n' 2>/dev/null <"$queue/request-seed-demo")" = "$token" ]; then
    demo=1
  fi

  if older_than_minutes "$queue/request-seed" "$too_old_minutes"; then
    write_failed "$token" "request too old (cron was not running?)"
    finish_seed
    return 0
  fi

  # The last APP_ENV= line wins, as when the file is read; quotes are optional.
  if [ -f "$app/.env" ]; then
    env_line=$(grep -E '^[[:space:]]*APP_ENV[[:space:]]*=' "$app/.env" | tail -n 1 || true)
    env_value=${env_line#*=}
    env_value=$(printf '%s' "$env_value" | tr -d '\r' | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')
    case "$env_value" in
      \"*\") env_value=${env_value#\"}; env_value=${env_value%\"} ;;
      \'*\') env_value=${env_value#\'}; env_value=${env_value%\'} ;;
    esac
  fi
  if [ "$env_value" != "staging" ]; then
    write_failed "$token" "seeding refused: APP_ENV is '$env_value', not staging"
    finish_seed
    return 0
  fi

  cur=""
  if [ -L "$app/current" ]; then
    cur=$(readlink -f "$app/current" || true)
  fi
  if [ -z "$cur" ] || [ ! -f "$cur/artisan" ]; then
    write_failed "$token" "seeding needs a deployed release, and current is not one; deploy first"
    finish_seed
    return 0
  fi

  say "seed $token: resetting the data of $cur"
  if ! "$php_bin" "$cur/artisan" down --retry=60 >>"$log" 2>&1; then
    write_failed "$token" "artisan down failed; the data is unchanged"
    finish_seed
    return 0
  fi

  if "$php_bin" "$cur/artisan" migrate:fresh --seed --force >>"$log" 2>&1; then seed_ok=1; fi
  if [ "$seed_ok" = 1 ] && [ "$demo" = 1 ]; then
    say "seed $token: adding the demo data"
    if ! "$php_bin" "$cur/artisan" db:seed --class=DemoSeeder --force >>"$log" 2>&1; then demo_ok=0; fi
  fi
  # Whatever happened, do not leave staging in maintenance mode.
  if "$php_bin" "$cur/artisan" up >>"$log" 2>&1; then ok=1; fi

  if [ "$seed_ok" = 1 ] && [ "$ok" = 1 ] && [ "$demo_ok" = 0 ]; then
    write_failed "$token" "the data was reset, but DemoSeeder failed; the site is back up without the demo data"
  elif [ "$seed_ok" = 1 ] && [ "$ok" = 1 ]; then
    say "seed $token done"
    write_state "done $token"
  elif [ "$seed_ok" = 1 ]; then
    write_failed "$token" "the data was reset, but artisan up failed; site left in maintenance"
  elif [ "$ok" = 1 ]; then
    write_failed "$token" "migrate:fresh --seed failed; the database may be half built, the site is back up"
  else
    write_failed "$token" "migrate:fresh --seed failed and artisan up failed; site left in maintenance"
  fi
  finish_seed
}

main "$@"; exit
