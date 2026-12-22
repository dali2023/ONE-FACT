#!/bin/sh
# Sauvegarde : base PostgreSQL (pg_dump compressé). Boucle quotidienne si BACKUP_LOOP=1.
set -eu
dir=${BACKUP_DIR:-/backups}
keep=${BACKUP_KEEP_DAYS:-14}
mkdir -p "$dir"
run() {
    f="$dir/onefact-$(date +%Y%m%d-%H%M%S).sql.gz"
    pg_dump --no-owner | gzip > "$f.tmp" && mv "$f.tmp" "$f" && echo "sauvegarde créée : $f ($(du -h "$f" | cut -f1))"
    find "$dir" -name 'onefact-*.sql.gz' -mtime +"$keep" -delete
}
run
while [ "${BACKUP_LOOP:-0}" = "1" ]; do sleep 86400; run; done
