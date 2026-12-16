#!/usr/bin/env bash
# Backs up a real database with `artisan bms:backup` and the real dump program,
# restores the dump into a second database, and checks the copy there: the same
# tables and rows, no rows in the transient tables, an intact audit trail, and
# the uploaded files in the tar (#233). CI runs it against the MariaDB service.
#
# Usage: DB_HOST=... DB_PORT=... DB_USERNAME=... DB_PASSWORD=... DB_DATABASE=<base> \
#          bash scripts/test-backup-restore.sh
# It creates and drops <base>_bksrc and <base>_bkdst, so the user needs CREATE
# and DROP there. In Sail: DB_DATABASE=testing_<name> (sail may create testing%).
# BACKUP_MYSQLDUMP picks the dump program (default: mariadb-dump, else mysqldump).
set -euo pipefail

cd "$(dirname "$0")/.."

: "${DB_HOST:?set DB_HOST}" "${DB_USERNAME:?set DB_USERNAME}" "${DB_DATABASE:?set DB_DATABASE}"
port="${DB_PORT:-3306}"
src="${DB_DATABASE}_bksrc"
dst="${DB_DATABASE}_bkdst"

if [ -f bootstrap/cache/config.php ]; then
  echo "bootstrap/cache/config.php exists: the settings below would be ignored. Run artisan config:clear first." >&2
  exit 2
fi

client=$(command -v mariadb || command -v mysql || true)
dumper="${BACKUP_MYSQLDUMP:-$(command -v mariadb-dump || command -v mysqldump || true)}"
if [ -z "$client" ] || [ -z "$dumper" ]; then
  echo "needs the MariaDB client (mariadb and mariadb-dump)" >&2
  exit 2
fi

tmp=$(mktemp -d)
marker="storage/app/private/backup-restore-check-$$.txt"
cnf="$tmp/my.cnf"
umask 077
printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\nport=%s\n' "$DB_USERNAME" "${DB_PASSWORD:-}" "$DB_HOST" "$port" >"$cnf"
umask 022

sql() { "$client" --defaults-extra-file="$cnf" "$@"; }
cleanup() {
  sql -e "DROP DATABASE IF EXISTS \`$src\`; DROP DATABASE IF EXISTS \`$dst\`;" || true
  rm -rf "$tmp"
  rm -f "$marker"
}
trap cleanup EXIT

failures=0
check() { # description, command...
  local d="$1"; shift
  if "$@"; then echo "PASS: $d"; else echo "FAIL: $d"; failures=$((failures + 1)); fi
}
same() { [ "$1" = "$2" ]; }

sql -e "DROP DATABASE IF EXISTS \`$src\`; CREATE DATABASE \`$src\`; DROP DATABASE IF EXISTS \`$dst\`; CREATE DATABASE \`$dst\`;"

# Made-up data only: the starter groups, log-ins and policies, each with its audit entries.
export APP_ENV=local DB_CONNECTION=mariadb DB_PORT="$port" SEED_PASSWORD="made-up-backup-check-pw"
DB_DATABASE="$src" php artisan migrate --seed --force --no-interaction >/dev/null
sql "$src" -e "INSERT INTO sessions (id, user_id, ip_address, user_agent, payload, last_activity) VALUES ('backup-check', NULL, NULL, NULL, 'made-up session', 0);
INSERT INTO password_reset_tokens (email, token, created_at) VALUES ('nobody@example.test', 'made-up-token', NOW());"
mkdir -p storage/app/private
echo "made-up upload" >"$marker"

DB_DATABASE="$src" BACKUP_DIR="$tmp/backups" BACKUP_MYSQLDUMP="$dumper" php artisan bms:backup

dump=$(ls "$tmp"/backups/bms-*.sql.gz | grep -v -- '-files' | head -n 1)
files=$(ls "$tmp"/backups/bms-*-files.tar.gz | head -n 1)
gunzip -c "$dump" | sql "$dst"

tables() { sql -N "$1" -e 'SHOW TABLES' | sort | tr '\n' ' '; }
rows() { sql -N "$1" -e "SELECT COUNT(*) FROM \`$2\`"; }
check "the copy has the same tables" same "$(tables "$dst")" "$(tables "$src")"
for t in contacts access_groups policy_versions migrations; do
  check "the copy has the same rows in $t" same "$(rows "$dst" "$t")" "$(rows "$src" "$t")"
done
# The source has one audit entry more: the backup's own, written after the dump.
check "the copy has every audit entry up to the backup" same "$(rows "$dst" audit_entries)" "$(( $(rows "$src" audit_entries) - 1 ))"
check "the copy has the audit entries at all" test "$(rows "$dst" audit_entries)" -gt 0
check "sessions were not copied" same "$(rows "$dst" sessions)" 0
check "password reset tokens were not copied" same "$(rows "$dst" password_reset_tokens)" 0
check "the files tar holds the upload" bash -c 'tar -tzf "$1" | grep -qx "private/$2"' _ "$files" "$(basename "$marker")"
check "the audit trail of the copy is intact" env DB_DATABASE="$dst" php artisan bms:audit-check

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "Backup and restore checks passed"
