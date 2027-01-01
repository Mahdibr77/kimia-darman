#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
echo "This stops and removes containers but preserves database volumes."
read -rp "Continue? type YES: " ok
[[ "$ok" == YES ]] || exit 1
docker compose down
read -rp "Permanently delete database and Caddy certificate volumes? type DELETE: " del
if [[ "$del" == DELETE ]]; then docker compose down -v; fi
