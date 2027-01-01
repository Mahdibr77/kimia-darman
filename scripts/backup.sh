#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }
cd /opt/kimia-darman
dest=/var/backups/kimia-darman
umask 077
install -d -o root -g root -m 0700 "$dest"
exec 8>/run/lock/kimia-backup.lock
flock -n 8 || { echo 'Backup already running'; exit 1; }
tmp=$(mktemp -d "$dest/.partial.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
stamp=$(date -u +%Y%m%d-%H%M%S-%N)
docker compose exec -T db sh -ec 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' > "$tmp/db-$stamp.sql"
test -s "$tmp/db-$stamp.sql"
tar -czf "$tmp/config-$stamp.tar.gz" .env docker-compose.yml Caddyfile
if [[ -f /etc/kimia-darman/recipient ]]; then
  command -v age >/dev/null
  out="$dest/kimia-$stamp.tar.age"
  tar -C "$tmp" -cf - "db-$stamp.sql" "config-$stamp.tar.gz" | age -R /etc/kimia-darman/recipient > "$tmp/bundle"
  mv "$tmp/bundle" "$out"
  if [[ -s /etc/kimia-darman/remote ]]; then
    remote=$(cat /etc/kimia-darman/remote)
    [[ $remote =~ ^[a-zA-Z0-9_.-]+@[a-zA-Z0-9.-]+:/[a-zA-Z0-9_./-]+$ ]] || exit 1
    scp -o BatchMode=yes -o StrictHostKeyChecking=yes "$out" "$remote/"
  fi
else
  [[ ! -s /etc/kimia-darman/remote ]] || { echo 'Configure age before remote transfer'; exit 1; }
  mv "$tmp/db-$stamp.sql" "$tmp/config-$stamp.tar.gz" "$dest/"
fi
echo "Backup completed: $dest ($stamp)"
