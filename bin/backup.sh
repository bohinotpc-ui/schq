#!/usr/bin/env bash
set -euo pipefail
umask 077

: "${SCHQ_BACKUP_DIR:?Directory outside web root}"
: "${SCHQ_MYSQL_CNF:?Private MySQL client option file required}"
: "${SCHQ_BACKUP_DB:?Database name required}"
: "${SCHQ_AGE_RECIPIENT:?Public age recipient required}"
[[ "$SCHQ_BACKUP_DB" =~ ^[A-Za-z0-9_]+$ ]]
[[ -f "$SCHQ_MYSQL_CNF" && "$(stat -c %a "$SCHQ_MYSQL_CNF")" == 600 ]]

mkdir -p -- "$SCHQ_BACKUP_DIR"
exec 9>"$SCHQ_BACKUP_DIR/.lock"
flock -n 9
timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
tmp="$(mktemp "$SCHQ_BACKUP_DIR/.backup.XXXXXX")"
trap 'rm -f -- "$tmp"' EXIT
mysqldump --defaults-extra-file="$SCHQ_MYSQL_CNF" --single-transaction --no-tablespaces --set-gtid-purged=OFF \
    --default-character-set=utf8mb4 "$SCHQ_BACKUP_DB" |
    gzip -c | age -r "$SCHQ_AGE_RECIPIENT" > "$tmp"
test -s "$tmp"
mv -- "$tmp" "$SCHQ_BACKUP_DIR/schq-$timestamp.sql.gz.age"
