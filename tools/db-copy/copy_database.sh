#!/usr/bin/env bash
# =====================================================================
# CitiSense (frelean copy) — one-time database copy
# ---------------------------------------------------------------------
# Copies the ORIGINAL CitiSense MySQL database into the NEW, separate
# database of this copy: every table, column, index, foreign key, view,
# trigger, stored routine, event and row.
#
# The original database is only READ:
#   * mysqldump --single-transaction reads one consistent snapshot. It
#     does not lock tables and does not write anything.
#   * The checks afterwards only run SELECT COUNT(*) and read
#     information_schema.
# Everything is written to the TARGET (new) database only.
#
# Safety checks — the copy stops before writing anything when:
#   * the target is the same MySQL server as the source (compared by
#     the servers' unique @@server_uuid, so two different addresses of
#     the same server are caught too);
#   * the target database already has tables (so an existing copy, or
#     the original by mistake, is never overwritten). Set
#     ALLOW_NONEMPTY_TARGET=1 only to load the copy again on purpose.
#
# After loading, it compares every table's row count and the number of
# views, triggers, routines, events, foreign keys and indexes between
# the two databases, and exits with an error if anything differs.
#
# Then, in the COPY only, it empties tables that would link the copy to
# the original app's real users:
#   user_device_tokens  — phones of residents using the ORIGINAL app.
#                         Both apps use the same Firebase project, so
#                         keeping them would let the copy send push
#                         notifications to real residents.
#   user_sessions, password_reset_otps, registration_email_otps,
#   email_change_otps   — login sessions and one-time codes.
# Set KEEP_DEVICE_TOKENS=1 to keep them (not recommended).
#
# Settings (environment variables):
#   SOURCE_DATABASE_URL  original database, mysql://user:password@host:port/db
#                        (Railway: the ORIGINAL MySQL service's MYSQL_PUBLIC_URL)
#   TARGET_DATABASE_URL  new database, same format
#                        (Railway: ${{MySQL.MYSQL_URL}} of the NEW project)
# or, instead of the URLs:
#   SRC_HOST SRC_PORT SRC_USER SRC_PASSWORD SRC_DB
#   DST_HOST DST_PORT DST_USER DST_PASSWORD DST_DB
# =====================================================================
set -euo pipefail

log()  { printf '[db-copy] %s\n' "$*"; }
fail() { printf '[db-copy] ERROR: %s\n' "$*" >&2; exit 1; }

urldecode() { local s="${1//+/ }"; printf '%b' "${s//%/\\x}"; }

# parse_url PREFIX URL  ->  sets PREFIX_HOST, PREFIX_PORT, PREFIX_USER, PREFIX_PASSWORD, PREFIX_DB
parse_url() {
  local prefix="$1" url="$2" rest creds hostport
  [[ "$url" =~ ^mysql:// ]] || fail "$prefix URL must start with mysql://"
  rest="${url#mysql://}"
  [[ "$rest" == *@* ]] || fail "$prefix URL has no user name and password."
  creds="${rest%@*}"
  rest="${rest##*@}"
  hostport="${rest%%/*}"
  local db="${rest#*/}"
  [[ "$rest" == */* && -n "$db" ]] || fail "$prefix URL has no database name (…/railway)."
  db="${db%%\?*}"
  printf -v "${prefix}_USER" '%s' "$(urldecode "${creds%%:*}")"
  printf -v "${prefix}_PASSWORD" '%s' "$(urldecode "${creds#*:}")"
  printf -v "${prefix}_HOST" '%s' "${hostport%%:*}"
  if [[ "$hostport" == *:* ]]; then
    printf -v "${prefix}_PORT" '%s' "${hostport##*:}"
  else
    printf -v "${prefix}_PORT" '%s' 3306
  fi
  printf -v "${prefix}_DB" '%s' "$(urldecode "$db")"
}

if [[ -n "${SOURCE_DATABASE_URL:-}" ]]; then parse_url SRC "$SOURCE_DATABASE_URL"; fi
if [[ -n "${TARGET_DATABASE_URL:-}" ]]; then parse_url DST "$TARGET_DATABASE_URL"; fi

: "${SRC_HOST:?Set SOURCE_DATABASE_URL (the ORIGINAL database)}"
: "${SRC_PORT:=3306}" "${SRC_USER:?}" "${SRC_PASSWORD:?}" "${SRC_DB:?}"
: "${DST_HOST:?Set TARGET_DATABASE_URL (the NEW database)}"
: "${DST_PORT:=3306}" "${DST_USER:?}" "${DST_PASSWORD:?}" "${DST_DB:?}"

[[ "$DST_DB" =~ ^[A-Za-z0-9_]+$ ]] || fail "Target database name may only contain letters, digits and _."

# A *.railway.internal address only works inside the Railway project this
# tool runs in. Both addresses private means both point into the SAME
# project, so one of them is not the database it is meant to be.
# (Running inside the ORIGINAL project: SOURCE private, TARGET = the new
# database's public *.proxy.rlwy.net address.)
if [[ "$SRC_HOST" == *.railway.internal && "$DST_HOST" == *.railway.internal ]]; then
  fail "Both addresses are private (*.railway.internal), so both point into the project this runs in. Run this service in the ORIGINAL project with SOURCE_DATABASE_URL = the original's MYSQL_URL and TARGET_DATABASE_URL = the NEW database's public address (host ends in .proxy.rlwy.net). See RAILWAY_SETUP.md step 3."
fi
if [[ "$SRC_HOST:$SRC_PORT" == "$DST_HOST:$DST_PORT" ]]; then
  fail "SOURCE_DATABASE_URL and TARGET_DATABASE_URL point to the same server ($SRC_HOST:$SRC_PORT). SOURCE must be the ORIGINAL database's MYSQL_PUBLIC_URL."
fi

WORK="${WORK_DIR:-$(mktemp -d)}"
DUMP="$WORK/citisense_copy.sql"
trap 'rm -f "$DUMP" "$DUMP.tmp"' EXIT

# Passwords go through MYSQL_PWD, never on the command line.
src()  { MYSQL_PWD="$SRC_PASSWORD" mysql -h "$SRC_HOST" -P "$SRC_PORT" -u "$SRC_USER" --protocol=TCP --connect-timeout=20 --default-character-set=utf8mb4 "$@"; }
dst()  { MYSQL_PWD="$DST_PASSWORD" mysql -h "$DST_HOST" -P "$DST_PORT" -u "$DST_USER" --protocol=TCP --connect-timeout=20 --default-character-set=utf8mb4 "$@"; }
srcq() { src -N -B -e "$1" "$SRC_DB"; }
dstq() { dst -N -B -e "$1" "$DST_DB"; }

log "Source (original, read only): $SRC_HOST:$SRC_PORT/$SRC_DB"
log "Target (new copy):            $DST_HOST:$DST_PORT/$DST_DB"

# ---------------------------------------------------------------------
# 1. Safety checks (nothing is written before these pass)
# ---------------------------------------------------------------------
SRC_UUID="$(src -N -B -e 'SELECT @@server_uuid')" || fail "Cannot connect to the ORIGINAL database. Check SOURCE_DATABASE_URL."
DST_UUID="$(dst -N -B -e 'SELECT @@server_uuid')" || fail "Cannot connect to the NEW database. Check TARGET_DATABASE_URL."
log "Source server: $(src -N -B -e 'SELECT VERSION()')  id $SRC_UUID"
log "Target server: $(dst -N -B -e 'SELECT VERSION()')  id $DST_UUID"

if [[ "$SRC_UUID" == "$DST_UUID" ]]; then
  fail "The target is the SAME MySQL server as the original. Refusing, so the original server is never written to. TARGET_DATABASE_URL must be the NEW project's MySQL."
fi

SRC_TABLES="$(srcq "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")"
[[ "$SRC_TABLES" -gt 0 ]] || fail "The source database '$SRC_DB' has no tables. Check SOURCE_DATABASE_URL."

dst -e "CREATE DATABASE IF NOT EXISTS \`$DST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>/dev/null || true
DST_TABLES="$(dstq "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")"
if [[ "$DST_TABLES" -gt 0 && "${ALLOW_NONEMPTY_TARGET:-0}" != "1" ]]; then
  fail "The target database already has $DST_TABLES tables. Refusing to overwrite it. To load the copy again on purpose, set ALLOW_NONEMPTY_TARGET=1."
fi

# ---------------------------------------------------------------------
# 2. Read the original (one consistent snapshot, no locks, no writes)
# ---------------------------------------------------------------------
log "Reading the original database ($SRC_TABLES tables and views)…"
DUMP_OPTS=(--protocol=TCP --single-transaction --skip-lock-tables --quick --hex-blob
           --routines --triggers --no-tablespaces --set-gtid-purged=OFF
           --default-character-set=utf8mb4)
if ! MYSQL_PWD="$SRC_PASSWORD" mysqldump -h "$SRC_HOST" -P "$SRC_PORT" -u "$SRC_USER" \
       "${DUMP_OPTS[@]}" --events "$SRC_DB" > "$DUMP.tmp" 2> "$WORK/dump.err"; then
  log "Dump with events failed ($(tail -1 "$WORK/dump.err")); retrying without events…"
  MYSQL_PWD="$SRC_PASSWORD" mysqldump -h "$SRC_HOST" -P "$SRC_PORT" -u "$SRC_USER" \
    "${DUMP_OPTS[@]}" "$SRC_DB" > "$DUMP.tmp" || fail "Could not read the original database."
fi
# Views, triggers and routines keep the original server's user as DEFINER;
# remove it so they belong to the new database's user.
sed -E 's/DEFINER=`[^`]*`@`[^`]*`//g' "$DUMP.tmp" > "$DUMP"
rm -f "$DUMP.tmp"
log "Read $(du -h "$DUMP" | cut -f1) from the original."

# ---------------------------------------------------------------------
# 3. Load into the NEW database
# ---------------------------------------------------------------------
log "Loading into the new database '$DST_DB'…"
dst "$DST_DB" < "$DUMP" || fail "Loading into the new database failed."

# ---------------------------------------------------------------------
# 4. Verify: row counts and schema objects must match exactly
# ---------------------------------------------------------------------
log "Verifying…"
problems=0
compare() { # label query
  local a b
  a="$(srcq "$2")"; b="$(dstq "$2")"
  if [[ "$a" == "$b" ]]; then log "  ok   $1: $a"; else log "  DIFF $1: original $a, copy $b"; problems=$((problems + 1)); fi
}
compare "tables"       "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
compare "views"        "SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()"
compare "columns"      "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
compare "indexes"      "SELECT COUNT(DISTINCT TABLE_NAME, INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()"
compare "foreign keys" "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()"
compare "triggers"     "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()"
compare "routines"     "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()"
compare "events"       "SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()"

total_rows=0
while IFS= read -r table; do
  [[ -z "$table" ]] && continue
  a="$(srcq "SELECT COUNT(*) FROM \`$table\`")"
  b="$(dstq "SELECT COUNT(*) FROM \`$table\`")"
  total_rows=$((total_rows + a))
  if [[ "$a" == "$b" ]]; then log "  ok   $table: $a rows"; else log "  DIFF $table: original $a rows, copy $b rows"; problems=$((problems + 1)); fi
done < <(srcq "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")

if [[ "$problems" -gt 0 ]]; then
  fail "$problems difference(s) between the original and the copy. The copy is NOT complete; see the lines marked DIFF. (The original was not changed.)"
fi
log "All $total_rows rows and every table, index, key, view, trigger and routine match."

# ---------------------------------------------------------------------
# 5. Unlink the copy from the original app's real users (COPY ONLY)
# ---------------------------------------------------------------------
if [[ "${KEEP_DEVICE_TOKENS:-0}" != "1" ]]; then
  for table in user_device_tokens user_sessions password_reset_otps registration_email_otps email_change_otps; do
    exists="$(dstq "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'")"
    if [[ "$exists" == "1" ]]; then
      n="$(dstq "SELECT COUNT(*) FROM \`$table\`")"
      dstq "DELETE FROM \`$table\`"
      log "  copy: emptied $table ($n rows) so the copy cannot reach the original app's phones/sessions"
    fi
  done
fi

log "DONE. The new database is a complete, separate copy. The original was only read."
log "If this ran as a Railway service: delete this db-copy service now (it also removes SOURCE_DATABASE_URL)."
