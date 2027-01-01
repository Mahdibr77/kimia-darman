#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }
apt-get update
apt-get install -y ca-certificates curl git openssl dnsutils
if ! docker compose version >/dev/null 2>&1; then
 install -m 0755 -d /etc/apt/keyrings
 curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
 chmod a+r /etc/apt/keyrings/docker.gpg
 . /etc/os-release
 echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" >/etc/apt/sources.list.d/docker.list
 apt-get update
 apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
cd "$(dirname "$0")/.."
if [[ ! -f .env ]]; then
 cp .env.example .env
 read -rp "Domain (DNS A record must point to this server): " DOMAIN
 read -rp "ACME email: " ACME_EMAIL
 read -rp "Admin password: " ADMIN_PASSWORD
 DB_PASSWORD="$(openssl rand -hex 32)"
 sed -i "s|shop.example.com|$DOMAIN|;s|admin@example.com|$ACME_EMAIL|;s|REPLACE_WITH_LONG_RANDOM_SECRET|$DB_PASSWORD|;s|REPLACE_WITH_ANOTHER_LONG_RANDOM_SECRET|$ADMIN_PASSWORD|" .env
fi
set -a; source .env; set +a
IP="$(curl -4fsS https://api.ipify.org)"
DNS="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1{print $1}')"
[[ "$IP" == "$DNS" ]] || { echo "DNS mismatch: domain=$DNS server=$IP"; exit 1; }
[[ -n "$ADMIN_PASSWORD" && "$ADMIN_PASSWORD" != *REPLACE* ]] || { echo "Set ADMIN_PASSWORD"; exit 1; }
chmod 600 .env
docker compose up -d --build
echo "Check https://$DOMAIN and docker compose ps"
