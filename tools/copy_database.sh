#!/usr/bin/env bash
# Copies the ORIGINAL CitiSense MySQL database into a NEW, separate database
# for citisense-frelean.
#
# The original database is only READ (mysqldump --single-transaction takes a
# consistent snapshot without locking tables or changing anything).
# All writes go to the TARGET database only.
#
# Usage: fill in the variables (or export them) and run:
#   SRC_HOST=... SRC_PORT=... SRC_USER=... SRC_PASSWORD=... SRC_DB=... \
#   DST_HOST=... DST_PORT=... DST_USER=... DST_PASSWORD=... DST_DB=... \
#   bash tools/copy_database.sh
set -euo pipefail

: "${SRC_HOST:?}" "${SRC_PORT:=3306}" "${SRC_USER:?}" "${SRC_PASSWORD:?}" "${SRC_DB:?}"
: "${DST_HOST:?}" "${DST_PORT:=3306}" "${DST_USER:?}" "${DST_PASSWORD:?}" "${DST_DB:?}"

# Safety: never write into the original database.
if [[ "$SRC_HOST:$SRC_PORT/$SRC_DB" == "$DST_HOST:$DST_PORT/$DST_DB" ]]; then
  echo "Refusing: target is the same database as the source." >&2
  exit 1
fi
if [[ "$SRC_HOST:$SRC_PORT" == "$DST_HOST:$DST_PORT" ]]; then
  echo "Note: source and target are on the same server; only '$DST_DB' will be written."
fi

DUMP="citisense_copy_$(date +%Y%m%d_%H%M%S).sql"

echo "Reading original database '$SRC_DB' (read-only)..."
MYSQL_PWD="$SRC_PASSWORD" mysqldump \
  -h "$SRC_HOST" -P "$SRC_PORT" -u "$SRC_USER" \
  --single-transaction --skip-lock-tables --routines --triggers --events \
  --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 \
  "$SRC_DB" > "$DUMP" 2>/dev/null || \
MYSQL_PWD="$SRC_PASSWORD" mysqldump \
  -h "$SRC_HOST" -P "$SRC_PORT" -u "$SRC_USER" \
  --single-transaction --skip-lock-tables --routines --triggers \
  --no-tablespaces --default-character-set=utf8mb4 \
  "$SRC_DB" > "$DUMP"

echo "Creating target database '$DST_DB' if needed..."
MYSQL_PWD="$DST_PASSWORD" mysql -h "$DST_HOST" -P "$DST_PORT" -u "$DST_USER" \
  -e "CREATE DATABASE IF NOT EXISTS \`$DST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "Loading copy into '$DST_DB'..."
MYSQL_PWD="$DST_PASSWORD" mysql -h "$DST_HOST" -P "$DST_PORT" -u "$DST_USER" \
  --default-character-set=utf8mb4 "$DST_DB" < "$DUMP"

echo "Done. Dump kept at $DUMP (contains user data: do not commit it)."
