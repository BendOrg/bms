#!/usr/bin/env bash
# Imports the old BMS from its CSV files (docs/operations.md, "Importing the old BMS"; design:
# docs/superpowers/specs/2026-12-20-old-bms-import-design.md). Runs on the developer's machine only.
#
#   scripts/import-old-bms.sh local <csv-folder> [--fresh] [--access-group <key>]
#   scripts/import-old-bms.sh staging <csv-folder> [--access-group <key>]
#   scripts/import-old-bms.sh production <csv-folder> --as <email> [--access-group <key>]
#
# All run the check first (bms:import --check), and write only after a check with no problems and a
# "y" to the question. A local run copies the CSVs to storage/app/private/import/ (git-ignored) and runs
# as IMPORT_ADMIN_EMAIL from .env; with --fresh it first rebuilds the local database and runs
# ImportPreparationSeeder. A production run first checks the server's PHP and that its .env says
# APP_ENV=production, then copies the CSVs over SSH into a new private folder under the shared
# storage/ and removes it again whatever happens. It needs BMS_PRODUCTION_SSH (the SSH
# target); BMS_PRODUCTION_PHP (default /usr/local/bin/php) and BMS_PRODUCTION_ROOT (default
# ~/bms-production.bend.org.au) override the server's PHP and app root.
#
# A staging run is for a review with the real data only (#430). It goes ahead only when the server's .env
# says APP_ENV=staging and holds the safeguards (bms:import --ready): the reviewers it may mail and real
# Turnstile keys. After a "y" it closes the site, deletes everything in staging's database, prepares it as
# --fresh does locally and imports as IMPORT_ADMIN_EMAIL from the server's .env; the CSVs
# go whatever happens, and the site comes back up unless the run was cut off while the server was working. It needs BMS_STAGING_SSH; BMS_STAGING_PHP and BMS_STAGING_ROOT (default
# ~/bms-staging.bend.org.au) work as for production.
#
# Every run refuses a CSV folder inside the repository unless git ignores its files, so real personal data
# cannot slip into a commit.
set -euo pipefail

FILES=(people lots lot_owners households occupants work_categories work_periods work_entries)

usage() {
  echo "Usage: scripts/import-old-bms.sh local <csv-folder> [--fresh] [--access-group <key>]" >&2
  echo "       scripts/import-old-bms.sh staging <csv-folder> [--access-group <key>]" >&2
  echo "       scripts/import-old-bms.sh production <csv-folder> --as <email> [--access-group <key>]" >&2
}

fail() {
  echo "$1" >&2
  exit 1
}

target="${1:-}"
case "$target" in
  local | staging | production) ;;
  *)
    usage
    exit 1
    ;;
esac

if [ $# -lt 2 ]; then
  usage
  exit 1
fi
folder="$2"
shift 2

fresh=0
group=""
as=""
while [ $# -gt 0 ]; do
  case "$1" in
    --fresh) fresh=1 ;;
    --access-group)
      [ $# -ge 2 ] || { usage; exit 1; }
      group="$2"
      shift
      ;;
    --access-group=*) group="${1#--access-group=}" ;;
    --as)
      [ $# -ge 2 ] || { usage; exit 1; }
      as="$2"
      shift
      ;;
    --as=*) as="${1#--as=}" ;;
    *)
      usage
      fail "Unknown option: $1"
      ;;
  esac
  shift
done

if [ "$target" = local ] && [ -n "$as" ]; then
  usage
  fail "A local run imports as IMPORT_ADMIN_EMAIL from .env; --as is for production."
fi
if [ "$target" = staging ] && [ -n "$as" ]; then
  usage
  fail "A staging run imports as IMPORT_ADMIN_EMAIL from the server's .env; --as is for production."
fi
if [ "$target" = staging ] && [ "$fresh" -eq 1 ]; then
  usage
  fail "A staging run always rebuilds the database, so it takes no --fresh."
fi
if [ "$target" = production ] && [ "$fresh" -eq 1 ]; then
  usage
  fail "--fresh is for a local run only; production's database is never rebuilt by this script."
fi
if [ "$target" = production ] && [ -z "$as" ]; then
  usage
  fail "A production run needs --as <email>, the email of the system admin running the import."
fi

# The folder must hold all eight files before anything else happens.
[ -d "$folder" ] || fail "There is no folder $folder."
folder=$(cd "$folder" && pwd -P)
missing=0
for name in "${FILES[@]}"; do
  if [ ! -f "$folder/$name.csv" ]; then
    echo "The folder $folder has no $name.csv." >&2
    missing=1
  fi
done
[ "$missing" -eq 0 ] || fail "The import needs all eight CSV files: ${FILES[*]/%/.csv}."

repo=$(cd "$(dirname "$0")/.." && pwd -P)

# A local run empties storage/app/private/import/ before it copies, so the CSV folder must not be
# that folder or inside it: the files would be deleted before they were copied.
if [ "$target" = local ]; then
  storage="$repo/storage/app/private/import"
  if [ -d "$storage" ]; then
    storage=$(cd "$storage" && pwd -P)
  fi
  case "$folder/" in
    "$storage"/*) fail "The CSV folder $folder is in storage/app/private/import/, which a local run empties before it copies the files there. Keep the CSV files in a folder outside the repository and give that folder." ;;
  esac
fi

# The CSVs hold real personal data, so they must never end up in a commit: a folder inside the
# repository is refused unless git ignores every one of the eight files (and none is tracked).
case "$folder/" in
  "$repo"/*)
    for name in "${FILES[@]}"; do
      git -C "$repo" check-ignore -q -- "$folder/$name.csv" 2>/dev/null \
        || fail "The CSV folder $folder is inside the repository, and git does not ignore $name.csv there, so the files could be committed. Keep the CSV files in a folder outside the repository and give that folder."
    done
    ;;
esac

if [ "$target" = staging ] && [ -z "${BMS_STAGING_SSH:-}" ]; then
  fail "BMS_STAGING_SSH is not set. Set it to the SSH target of the staging host (user@host, or a Host from ~/.ssh/config)."
fi
if [ "$target" = production ] && [ -z "${BMS_PRODUCTION_SSH:-}" ]; then
  fail "BMS_PRODUCTION_SSH is not set. Set it to the SSH target of the production host (user@host, or a Host from ~/.ssh/config)."
fi

# The value of KEY in a .env read from stdin, as Laravel reads it: the last KEY= line wins, "export" and
# spaces around = are allowed, quotes are optional, and an unquoted value ends at " #" (a comment).
env_value() {
  local line value
  line=$(grep -E "^[[:space:]]*(export[[:space:]]+)?$1[[:space:]]*=" | tail -n 1 || true)
  value=${line#*=}
  value=$(printf '%s' "$value" | tr -d '\r' | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')
  case "$value" in
    \"*) value=${value#\"}; value=${value%%\"*} ;;
    \'*) value=${value#\'}; value=${value%%\'*} ;;
    *) value=$(printf '%s' "${value%%[[:space:]]#*}" | sed -e 's/[[:space:]]*$//') ;;
  esac
  printf '%s' "$value"
}

ask_group() {
  if [ -z "$group" ]; then
    read -r -p "Key of the access group the imported log-ins join (residents is the one meant): " group || true
  fi
  [ -n "$group" ] || fail "No access group given, so nothing was imported."
}

ask_write() {
  local answer=""
  read -r -p "Write the import now? [y/N] " answer || true
  case "$answer" in
    y | Y) return 0 ;;
    *) return 1 ;;
  esac
}

run_local() {
  local admin
  cd "$repo"

  [ -x ./vendor/bin/sail ] || fail "There is no ./vendor/bin/sail in $repo."
  [ -f .env ] || fail "There is no .env in $repo."

  admin=$(env_value IMPORT_ADMIN_EMAIL <.env)
  [ -n "$admin" ] || fail "IMPORT_ADMIN_EMAIL is empty in .env. Set it (and IMPORT_ADMIN_FIRST_NAME, IMPORT_ADMIN_LAST_NAME) to the system admin who runs the import."

  ask_group

  # Empty the import folder and copy the eight files in.
  mkdir -p storage/app/private
  rm -rf -- storage/app/private/import
  mkdir -m 700 storage/app/private/import
  for name in "${FILES[@]}"; do
    cp -- "$folder/$name.csv" "storage/app/private/import/$name.csv"
  done
  echo "The CSV files are in storage/app/private/import/."

  if [ "$fresh" -eq 1 ]; then
    echo "Rebuilding the local database (migrate:fresh) and preparing it for the import ..."
    ./vendor/bin/sail artisan migrate:fresh --force
    ./vendor/bin/sail artisan db:seed --class='Modules\WorkHours\Seeders\ImportPreparationSeeder' --force
  fi

  local args=(storage/app/private/import "--as=$admin" "--access-group=$group")
  if ! ./vendor/bin/sail artisan bms:import "${args[@]}" --check; then
    fail "The check did not pass, so nothing was written. Fix the CSV files (or the local database) and run this again."
  fi
  if ! ask_write; then
    echo "Nothing was written."
    exit 0
  fi
  if ! ./vendor/bin/sail artisan bms:import "${args[@]}"; then
    fail "The import stopped. Run this again with --fresh to start from a rebuilt local database."
  fi
  echo "The import finished. Log in as $admin with SEED_PASSWORD from .env and look through it."
}

remote_ssh=""
remote_php=""
remote_root=""
remote_folder=""
site_down=0
server_busy=0

# One command on the server, from the app root. It gets -n, so it never reads the answers meant for the
# questions below.
remote() {
  ssh -n "$remote_ssh" "cd $remote_root && $1"
}

artisan() {
  remote "$remote_php current/artisan $1"
}

# An artisan command that changes staging's database. Ctrl-C or a lost connection (ssh's exit code 255)
# ends the local ssh, but the command may go on running on the server, so the site must stay closed.
rebuild() {
  local rc=0
  server_busy=1
  artisan "$1" || rc=$?
  [ "$rc" -eq 255 ] || server_busy=0
  return "$rc"
}

clean_up_server() {
  # Neither another Ctrl-C, a closed terminal nor a failing step may cut the clean-up short and leave
  # personal data on the server unremarked.
  set +e
  trap '' INT TERM HUP PIPE
  if [ -n "$remote_folder" ]; then
    echo "Removing the CSV files from the server ..."
    if remote "rm -rf -- $(printf '%q' "$remote_folder")"; then
      echo "Removed the CSV files from the server."
    else
      echo "Could not remove $remote_root/$remote_folder from the server. Remove it by hand: it holds personal data." >&2
    fi
  fi
  if [ "$server_busy" -eq 1 ]; then
    echo "The run was cut off, and the server may still be working on staging's database, so the site stays closed. Wait a few minutes and run this again: it starts from an empty database." >&2
  elif [ "$site_down" -eq 1 ]; then
    artisan up || echo "Could not bring the site back up. On the server, in $remote_root, run: $remote_php current/artisan up" >&2
  fi
}

# Takes the server's settings from <prefix>_SSH, _PHP and _ROOT, and stops unless its PHP is 8.5 and its
# .env names the environment we mean.
connect() { # prefix, default app root, environment
  local name php root version app_env
  name="$1_SSH"
  remote_ssh="${!name}"
  name="$1_PHP"
  php="${!name:-/usr/local/bin/php}"
  remote_php=$(printf '%q' "$php")
  name="$1_ROOT"
  root="${!name:-$2}"
  # An SSH command starts in the account's home folder, so ~/ is dropped and the path used from there.
  root="${root#\~/}"
  remote_root=$(printf '%q' "$root")

  version=$(ssh -n "$remote_ssh" "$remote_php -r 'echo PHP_MAJOR_VERSION.\".\".PHP_MINOR_VERSION;'" | tr -d '\r') || version=""
  [ "$version" = "8.5" ] || fail "$php on the server reports PHP '${version}', not 8.5. Set $1_PHP to the server's PHP 8.5."

  # Real personal data never goes to another site than the one meant, not even for a moment.
  app_env=$(remote_env APP_ENV) || app_env=""
  [ "$app_env" = "$3" ] || fail "The .env in $root on the server says APP_ENV is '${app_env}', not $3, so nothing was copied there. Check $1_SSH and $1_ROOT."
}

remote_env() { # the value of a key in the server's .env
  ssh -n "$remote_ssh" "grep -E '^[[:space:]]*(export[[:space:]]+)?$1[[:space:]]*=' $remote_root/.env" | env_value "$1"
}

copy_files() { # folder under the app root
  local folder_q
  remote_folder="$1"
  folder_q=$(printf '%q' "$remote_folder")
  # From here on the folder is removed whatever happens, an interrupted run included.
  trap clean_up_server EXIT
  trap 'exit 130' INT TERM HUP
  remote "mkdir -p storage/app/private && mkdir -m 700 $folder_q"
  # Each file goes through ssh's stdin rather than scp, so every path is quoted once, for the remote
  # shell: scp quotes a remote path one way in its SFTP mode and another in its legacy mode.
  for name in "${FILES[@]}"; do
    ssh "$remote_ssh" "cd $remote_root && umask 077 && cat > $folder_q/$name.csv" <"$folder/$name.csv"
  done
  echo "The CSV files are on the server in $remote_root/$remote_folder/."
}

run_staging() {
  local admin answer="" import
  # The preparation seeder looks for work_periods.csv in this folder, as it does locally.
  local import_folder="storage/app/private/import"

  ask_group
  connect BMS_STAGING '~/bms-staging.bend.org.au' staging
  admin=$(remote_env IMPORT_ADMIN_EMAIL) || admin=""

  # The app reads its settings from a cache, so a change to .env counts only once the cache is rebuilt.
  # The cache holds the database password and APP_KEY, so only the account may read it.
  remote "umask 077 && $remote_php current/artisan config:cache" || fail "Could not read the server's .env into the settings. Nothing was changed on staging."
  artisan "bms:import $import_folder --ready" \
    || fail "Staging is not ready for real data, so nothing was copied or deleted. Fix the .env on the server and run this again."

  echo "This deletes everything in staging's database and puts the real data of the old BMS there."
  read -r -p "Delete staging's data and go on? [y/N] " answer || true
  case "$answer" in
    y | Y) ;;
    *)
      echo "Nothing was changed on staging."
      exit 0
      ;;
  esac

  remote "[ ! -e $import_folder ]" \
    || fail "There is already a folder $remote_root/$import_folder on the server, perhaps from a run that was cut off. Look at it and remove it, then run this again."
  copy_files "$import_folder"
  site_down=1
  artisan "down --retry=60" || fail "Could not close the site, so its data is unchanged."
  if ! rebuild "migrate:fresh --force" \
    || ! rebuild "db:seed --class=$(printf '%q' 'Modules\WorkHours\Seeders\ImportPreparationSeeder') --force"; then
    fail "Staging's database could not be prepared; it may be half built. Run this again, or run the \"reset staging data\" workflow for the made-up data."
  fi

  import="bms:import $import_folder --as=$(printf '%q' "$admin") --access-group=$(printf '%q' "$group")"
  if ! artisan "$import --check"; then
    fail "The check did not pass, so nothing was imported. Staging is empty now: fix the CSV files and run this again, or run the \"reset staging data\" workflow for the made-up data."
  fi
  if ! ask_write; then
    echo "Nothing was imported. Staging is empty now: run this again, or run the \"reset staging data\" workflow for the made-up data."
    exit 0
  fi
  if ! rebuild "$import"; then
    fail "The import on staging stopped. Run this again: it starts from an empty database."
  fi
  echo "The import on staging finished. Log in as $admin with SEED_PASSWORD from the server's .env."
  echo "When the review ends, wipe the data and its backups (docs/operations.md, \"Real data on staging for a review\")."
}

run_production() {
  local import
  ask_group
  connect BMS_PRODUCTION '~/bms-production.bend.org.au' production
  copy_files "storage/app/private/import-$(date -u +%Y%m%dT%H%M%SZ)"

  import="bms:import $(printf '%q' "$remote_folder") --as=$(printf '%q' "$as") --access-group=$(printf '%q' "$group")"
  if ! artisan "$import --check"; then
    fail "The check did not pass, so nothing was written to production."
  fi
  if ! ask_write; then
    echo "Nothing was written."
    exit 0
  fi
  # No -t: Ctrl-C here ends the local ssh, but the import may go on running on the server
  # (docs/operations.md, "If the write stops part way").
  if ! artisan "$import"; then
    fail "The import on production stopped. If it says it stopped part way, production's database holds part of the import and must be rebuilt before trying again (docs/operations.md, \"Importing the old BMS\")."
  fi
  echo "The import on production finished."
}

case "$target" in
  local) run_local ;;
  staging) run_staging ;;
  production) run_production ;;
esac
