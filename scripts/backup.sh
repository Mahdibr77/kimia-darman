#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
set -a; source .env; set +a
DEST="${BACKUP_DIR:-/var/backups/kimia-darman}"
mkdir -p "$DEST"; chmod 700 "$DEST"
STAMP="$(date +%Y%m%d-%H%M%S)"
docker compose exec -T db pg_dump -U "$DB_USER" "$DB_NAME" >"$DEST/db-$STAMP.sql"
tar -czf "$DEST/config-$STAMP.tar.gz" .env Caddyfile docker-compose.yml
echo "Backup saved in $DEST"
