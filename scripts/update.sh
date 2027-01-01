#!/usr/bin/env bash
set -Eeuo pipefail
# Copy only application files. Keep the database, certificates and local settings.
update_kimia() {
  [[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }
  cd /opt/kimia-darman
  [[ -s .env ]]
  exec 9>/run/lock/kimia-update.lock
  flock -n 9 || { echo 'An update is in progress'; exit 1; }
  tmp=$(mktemp -d)
  trap 'rm -rf "$tmp"' EXIT
  local api=https://api.github.com/repos/Mahdibr77/kimia-darman
  local sha
  sha=$(curl -fsSL --retry 3 "$api/commits/main" | python3 -c 'import sys,json;print(json.load(sys.stdin)["sha"])')
  [[ "$sha" =~ ^[0-9a-f]{64}$ ]]
  curl -fsSL --retry 3 "$api/tarball/$sha" -o "$tmp/source.tar.gz"
  mkdir "$tmp/new" "$tmp/old"
  tar -xzf "$tmp/source.tar.gz" --strip-components=1 -C "$tmp/new"
  for f in docker-compose.yml Dockerfile Caddyfile .env.example public/index.php app/bootstrap.php database/init.sql database/commerce.sql scripts/ensure-setup-key.sh; do
    [[ -f "$tmp/new/$f" ]] || { echo "Missing $f"; exit 1; }
  done
  echo 'Creating pre-update backup'
  bash scripts/backup.sh
  local files=(app public database docker scripts tests docs Caddyfile Dockerfile docker-compose.yml README.md .env.example .dockerignore)
  cp -a .env "${files[@]}" "$tmp/old/"
  apply_source() {
    local source=$1
    for item in "${files[@]}"; do
      cp -a "$source/$item" ./ || return 1
    done
    bash scripts/ensure-setup-key.sh || return 1
    docker compose config --quiet || return 1
    docker compose up -d --build --wait --wait-timeout 180 || return 1
    docker compose exec -T app php -r 'exit(@file_get_contents("http://127.0.0.1/")===false ? 1 : 0);'
  }
  if ! apply_source "$tmp/new"; then
    echo 'Update failed. Restoring previous application and settings.'
    cp -a "$tmp/old/.env" .env
    apply_source "$tmp/old" || { echo 'Restore failed. Check service logs and the backup.'; exit 1; }
    echo 'Previous application restored. Database volume preserved.'
    exit 1
  fi
  bash scripts/integrity.sh record
  printf '%s\n' "$sha" > .installed-commit
  echo "Updated $sha"
}
update_kimia
