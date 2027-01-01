#!/usr/bin/env bash
# Root timer. No command, path, arguments or URL are read from the web database.
set -Eeuo pipefail
[[ $EUID -eq 0 ]]
cd /opt/kimia-darman
exec 7>/run/lock/kimia-host.lock
flock -n 7 || exit 0
query_db() {
  docker compose exec -T db sh -ec 'psql -X -v ON_ERROR_STOP=1 -At -U "$POSTGRES_USER" "$POSTGRES_DB"'
}
if [[ -f /etc/kimia-darman/daily ]]; then
  today=$(date +%F)
  if [[ ! -f /var/backups/kimia-darman/.last-daily || $(cat /var/backups/kimia-darman/.last-daily) != "$today" ]]; then
    bash scripts/backup.sh
    echo "$today" > /var/backups/kimia-darman/.last-daily
  fi
fi
docker compose exec -T app php /var/www/html/app/worker.php
grep -qx 'KIMIA_HOST_JOBS=1' .env || exit 0
run_pending() {
  local job id kind state result
  job=$(query_db <<'SQL'
UPDATE jobs SET state='failed',detail='Interrupted' WHERE state='running' AND created_at < now()-interval '2 hours';
UPDATE jobs SET state='running',detail='Started' WHERE id=(SELECT id FROM jobs WHERE kind IN ('backup','update','status') AND state='queued' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED) RETURNING id,kind;
SQL
)
  job=$(grep -E '^[0-9]+\|(backup|update|status)$' <<<"$job" || true)
  [[ -n $job ]] || return 0
  IFS='|' read -r id kind <<<"$job"
  [[ $id =~ ^[0-9]+$ ]] || return 1
  state=failed
  result="Check host service logs"
  case "$kind" in
    backup) if bash scripts/backup.sh; then state=done; result="Backup saved"; fi ;;
    update) if bash scripts/update.sh; then state=done; result="Updated and checked"; fi ;;
    status)
      domain=$(sed -n 's/^DOMAIN=//p' .env)
      [[ $domain =~ ^[A-Za-z0-9.-]+$ ]] || exit 1
      cert=$(timeout 10 openssl s_client -connect "$domain:443" -servername "$domain" </dev/null 2>/dev/null | openssl x509 -noout -enddate || echo unavailable)
      sha=$(curl -fsSL --max-time 10 https://api.github.com/repos/Mahdibr77/kimia-darman/commits/main | python3 -c 'import sys,json;print(json.load(sys.stdin)["sha"][:12])' || echo unknown)
      installed=$(head -c12 .installed-commit 2>/dev/null || echo unknown)
      integrity=unknown
      if [[ -s .kimia-files.sha256 ]]; then
        if bash scripts/integrity.sh check; then integrity=ok; else integrity=changed; fi
      fi
      result="Files $integrity Load $(cut -d' ' -f1 /proc/loadavg) RAM $(free -m | awk '/Mem:/{print $3"/"$2}') MB disk $(df -P . | tail -1 | awk '{print $5}') Docker $(docker compose ps --services --status running | paste -sd, -) TLS $cert main $sha local $installed"
      state=done ;;
    *) exit 1 ;;
  esac
  encoded=$(printf %s "$result" | base64 -w0)
  query_db <<<"UPDATE jobs SET state='$state',detail=convert_from(decode('$encoded','base64'),'UTF8'),finished_at=now() WHERE id=$id;"
}
run_pending
