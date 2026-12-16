#!/usr/bin/env bash
# Upgrades a database made by the previous release to this commit (#242). The
# previous release's code migrates and seeds an empty database with made-up data
# (the starter seeders and DemoSeeder); then this commit's `artisan migrate` runs
# on it, as the deploy would on production, and the result is checked: no
# migration left pending, and an intact audit trail. CI runs it against the
# MariaDB service.
#
# Usage: DB_HOST=... DB_PORT=... DB_USERNAME=... DB_PASSWORD=... DB_DATABASE=<db> \
#          bash scripts/test-upgrade.sh <previous release: a git ref, or a directory holding its files>
# <db> must exist and be empty: the script refuses a database that has a migrations table.
# It needs .env (scripts/dev-env.sh, then artisan key:generate); the previous release gets a copy.
set -euo pipefail

cd "$(dirname "$0")/.."
here=$(pwd)

: "${DB_HOST:?set DB_HOST}" "${DB_USERNAME:?set DB_USERNAME}" "${DB_DATABASE:?set DB_DATABASE}"
previous="${1:?give the previous release: a git ref or a directory}"

if [ ! -f .env ]; then
  echo ".env is missing: run scripts/dev-env.sh and artisan key:generate first." >&2
  exit 2
fi
if [ -f bootstrap/cache/config.php ]; then
  echo "bootstrap/cache/config.php exists: the settings below would be ignored. Run artisan config:clear first." >&2
  exit 2
fi

# Made-up data only, never production's settings.
export APP_ENV=local DB_CONNECTION=mariadb MAIL_MAILER=log SEED_PASSWORD="${SEED_PASSWORD:-made-up-upgrade-check-pw}"

if php artisan migrate:status --no-interaction >/dev/null 2>&1; then
  echo "Database ${DB_DATABASE} has a migrations table already; give an empty one." >&2
  exit 2
fi

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
if [ -d "$previous" ]; then
  old=$(cd "$previous" && pwd)
else
  old="$tmp/previous"
  mkdir -p "$old"
  git archive "$previous" | tar -x -C "$old"
  echo "Previous release: $(git rev-parse --short "$previous")"
fi
cp .env "$old/.env"

echo "== The previous release builds and seeds the database"
(
  cd "$old"
  composer install --no-interaction --prefer-dist --no-progress --quiet
  php artisan migrate --seed --force --no-interaction
  if [ -f database/seeders/DemoSeeder.php ]; then
    php artisan db:seed --class=DemoSeeder --force --no-interaction
  fi
)

echo "== This commit migrates it"
cd "$here"
php artisan migrate --force --no-interaction

echo "== Checks"
# --pending fails when a migration is still pending.
php artisan migrate:status --pending=1 --no-interaction
php artisan bms:audit-check --no-interaction
echo "PASS: the previous release's database upgrades to this commit"
