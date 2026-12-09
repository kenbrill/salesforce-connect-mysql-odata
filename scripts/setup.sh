#!/usr/bin/env bash
# Creates the sample database, loads sample rows, creates a SELECT-only MySQL user,
# and writes service/.env with generated passwords. Run from anywhere.
#
#   DB_NAME, DB_USER   override the database and user names
#   ODATA_ENV_FILE     write the settings somewhere other than service/.env
#   MYSQL_CMD          how to run the mysql client (default: mysql)
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"
DB_NAME="${DB_NAME:-sf_odata_sample}"
DB_USER="${DB_USER:-sf_odata_ro}"
ENV_FILE="${ODATA_ENV_FILE:-$HERE/service/.env}"
MYSQL_CMD="${MYSQL_CMD:-mysql}"

if [ -e "$ENV_FILE" ]; then echo "$ENV_FILE already exists; remove it first." >&2; exit 1; fi
DB_PASS="$(openssl rand -hex 18)"
ODATA_PASS="$(openssl rand -hex 18)"

# Both names are interpolated into SQL, so allow only plain identifiers.
[[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$DB_USER" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Bad name" >&2; exit 1; }

sed "s/sf_odata_sample/$DB_NAME/g" "$HERE/sql/setup.sql" "$HERE/sql/seed.sql" | $MYSQL_CMD
$MYSQL_CMD <<SQL
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT SELECT ON $DB_NAME.colors TO '$DB_USER'@'localhost';
SQL

umask 077
printf 'DB_NAME=%s\nDB_USER=%s\nDB_PASS=%s\nODATA_USER=salesforce\nODATA_PASS=%s\n' \
  "$DB_NAME" "$DB_USER" "$DB_PASS" "$ODATA_PASS" > "$ENV_FILE"
echo "Done. Settings written to $ENV_FILE"
