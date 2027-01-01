#!/usr/bin/env bash
set -Eeuo pipefail
APP_DIR="/opt/kimia-darman"
REPO="https://api.github.com/repos/Mahdibr77/kimia-darman/tarball/main"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
[[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }
[[ -f "$APP_DIR/.env" ]] || { echo "Installation not found at $APP_DIR"; exit 1; }
cd "$APP_DIR"
echo "[1/5] Creating pre-update backup..."
bash scripts/backup.sh
echo "[2/5] Downloading main branch archive..."
curl -fL --retry 4 "$REPO" -o "$TMP/source.tar.gz"
mkdir "$TMP/source"
tar -xzf "$TMP/source.tar.gz" --strip-components=1 -C "$TMP/source"
for f in docker-compose.yml Dockerfile Caddyfile .env.example public/index.php app/bootstrap.php database/init.sql scripts/ensure-setup-key.sh; do
  [[ -f "$TMP/source/$f" ]] || { echo "Update archive missing $f"; exit 1; }
done
echo "[3/5] Preserving environment and replacing application source..."
cp .env "$TMP/env.backup"
find . -mindepth 1 -maxdepth 1 ! -name '.env' ! -name 'db-data' ! -name 'caddy-data' -exec rm -rf {} +
cp -a "$TMP/source/." "$APP_DIR/"
cp "$TMP/env.backup" "$APP_DIR/.env"
bash scripts/ensure-setup-key.sh
echo "[4/5] Validating compose and rebuilding services..."
docker compose config --quiet
docker compose up -d --build --wait --wait-timeout 180
echo "[5/5] Update finished. Services are ready."
docker compose ps
