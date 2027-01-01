#!/usr/bin/env bash
# Run only on a disposable GitHub runner against its Compose test database.
set -Eeuo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ! -e /opt/kimia-darman ]]
sudo install -d -m 0700 /opt/kimia-darman
sudo cp .env docker-compose.yml Caddyfile /opt/kimia-darman/
sudo bash scripts/backup.sh
dump=$(sudo find /var/backups/kimia-darman -name 'db-*.sql' -print -quit)
archive=$(sudo find /var/backups/kimia-darman -name 'config-*.tar.gz' -print -quit)
sudo tar -tzf "$archive" | grep -x '.env'
docker compose exec -T db sh -ec 'createdb -U "$POSTGRES_USER" restore_check'
sudo cat "$dump" | docker compose exec -T db sh -ec 'psql -Xq -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" restore_check' >/dev/null
compare_data() {
  docker compose exec -T db sh -ec 'psql -XAt -U "$POSTGRES_USER" "${1:-$POSTGRES_DB}"' sh "$1" <<'SQL'
SELECT count(*),sum(total) FROM orders;
SELECT count(*),sum(amount) FROM ledger;
SELECT id,stock,available FROM catalog ORDER BY id;
SELECT count(*) FROM admin_users;
SQL
}
original=$(compare_data '')
restored=$(compare_data restore_check)
[[ -n $original && $original == "$restored" ]]
echo 'Database backup and isolated restore passed'
