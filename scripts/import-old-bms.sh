#!/usr/bin/env bash
# Imports the old BMS from its CSV files (docs/operations.md, "Importing the old BMS"; design:
# docs/superpowers/specs/2026-12-20-old-bms-import-design.md). Runs on the developer's machine only.
#
#   scripts/import-old-bms.sh local <csv-folder> [--fresh] [--access-group <key>]
#   scripts/import-old-bms.sh production <csv-folder> --as <email> [--access-group <key>]
#
# Both run the check first (bms:import --check), and write only after a check with no problems and a
# "y" to the question. A local run copies the CSVs to storage/app/private/import/ (git-ignored) and runs
# as IMPORT_ADMIN_EMAIL from .env; with --fresh it first rebuilds the local database and runs
# ImportPreparationSeeder. A production run first checks the server's PHP and that its .env says
# APP_ENV=production, then copies the CSVs over SSH into a new private folder under the shared
# storage/ and removes it again whatever happens. It needs BMS_PRODUCTION_SSH (the SSH
# target); BMS_PRODUCTION_PHP (default /usr/local/bin/php) and BMS_PRODUCTION_ROOT (default
# ~/bms-production.bend.org.au) override the server's PHP and app root. Staging holds made-up data
# only, so the import never runs there. Both refuse a CSV folder inside the repository unless git
# ignores its files, so real personal data cannot slip into a commit.
set -euo pipefail

FILES=(people lots lot_owners households occupants work_categories work_periods work_entries)

usage() {
  echo "Usage: scripts/import-old-bms.sh local <csv-folder> [--fresh] [--access-group <key>]" >&2
  echo "       scripts/import-old-bms.sh production <csv-folder> --as <email> [--access-group <key>]" >&2
}

fail() {
  echo "$1" >&2
  exit 1
}

target="${1:-}"
case "$target" in
  local | production) ;;
  staging)
    usage
    fail "Staging holds made-up data only; the import never runs there."
    ;;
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

remote_folder=""
remote_root=""

remove_remote_folder() {
  # Another Ctrl-C must not cut the clean-up short and leave personal data on the server unremarked.
  trap '' INT TERM HUP
  if [ -n "$remote_folder" ]; then
    echo "Removing the CSV files from the server ..."
    if ssh -n "$BMS_PRODUCTION_SSH" "cd $remote_root && rm -rf -- $(printf '%q' "$remote_folder")"; then
      echo "Removed the CSV files from the server."
    else
      echo "Could not remove $remote_root/$remote_folder from the server. Remove it by hand: it holds personal data." >&2
    fi
  fi
}

run_production() {
  local php root version app_env stamp php_q folder_q
  php="${BMS_PRODUCTION_PHP:-/usr/local/bin/php}"
  root="${BMS_PRODUCTION_ROOT:-~/bms-production.bend.org.au}"
  # An SSH command starts in the account's home folder, so ~/ is dropped and the path used from there.
  root="${root#\~/}"
  remote_root=$(printf '%q' "$root")
  php_q=$(printf '%q' "$php")

  ask_group

  # Every ssh call but the copies gets -n, so it never reads the answers meant for the questions below.
  version=$(ssh -n "$BMS_PRODUCTION_SSH" "$php_q -r 'echo PHP_MAJOR_VERSION.\".\".PHP_MINOR_VERSION;'" | tr -d '\r') || version=""
  [ "$version" = "8.3" ] || fail "$php on the server reports PHP '${version}', not 8.3. Set BMS_PRODUCTION_PHP to the server's PHP 8.3."

  # Real personal data never goes to a server that is not production, not even for a moment.
  app_env=$(ssh -n "$BMS_PRODUCTION_SSH" "grep -E '^[[:space:]]*(export[[:space:]]+)?APP_ENV[[:space:]]*=' $remote_root/.env" | env_value APP_ENV) || app_env=""
  [ "$app_env" = "production" ] || fail "The .env in $root on the server says APP_ENV is '${app_env}', not production, so nothing was copied there. Check BMS_PRODUCTION_SSH and BMS_PRODUCTION_ROOT."

  stamp=$(date -u +%Y%m%dT%H%M%SZ)
  remote_folder="storage/app/private/import-$stamp"
  folder_q=$(printf '%q' "$remote_folder")
  # From here on the folder is removed whatever happens, an interrupted run included.
  trap remove_remote_folder EXIT
  trap 'exit 130' INT TERM HUP
  ssh -n "$BMS_PRODUCTION_SSH" "cd $remote_root && mkdir -p storage/app/private && mkdir -m 700 $folder_q"
  # Each file goes through ssh's stdin rather than scp, so every path is quoted once, for the remote
  # shell: scp quotes a remote path one way in its SFTP mode and another in its legacy mode.
  for name in "${FILES[@]}"; do
    ssh "$BMS_PRODUCTION_SSH" "cd $remote_root && umask 077 && cat > $folder_q/$name.csv" <"$folder/$name.csv"
  done
  echo "The CSV files are on the server in $root/$remote_folder/."

  local import
  import="cd $remote_root && $php_q current/artisan bms:import $folder_q --as=$(printf '%q' "$as") --access-group=$(printf '%q' "$group")"
  if ! ssh -n "$BMS_PRODUCTION_SSH" "$import --check"; then
    fail "The check did not pass, so nothing was written to production."
  fi
  if ! ask_write; then
    echo "Nothing was written."
    exit 0
  fi
  # No -t: Ctrl-C here ends the local ssh, but the import may go on running on the server
  # (docs/operations.md, "If the write stops part way").
  if ! ssh -n "$BMS_PRODUCTION_SSH" "$import"; then
    fail "The import on production stopped. If it says it stopped part way, production's database holds part of the import and must be rebuilt before trying again (docs/operations.md, \"Importing the old BMS\")."
  fi
  echo "The import on production finished."
}

if [ "$target" = local ]; then
  run_local
else
  run_production
fi
