#!/usr/bin/env bash
set -Eeuo pipefail
APP_DIR="/opt/kimia-darman"
DEST="/var/backups/kimia-darman"
[[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }
cd "$APP_DIR"
set -a; source .env; set +a
install -d -o root -g root -m 0700 "$DEST"
STAMP="$(date +%Y%m%d-%H%M%S)"
umask 077
docker compose exec -T db pg_dump -U "$DB_USER" "$DB_NAME" > "$DEST/db-$STAMP.sql"
tar -czf "$DEST/config-$STAMP.tar.gz" .env docker-compose.yml Caddyfile
echo "Backup completed: $DEST ($STAMP)"
