#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "Run with sudo"; exit 1; }

echo "[1/6] Updating Ubuntu package indexes..."
apt-get update
echo "[2/6] Upgrading installed Ubuntu packages..."
DEBIAN_FRONTEND=noninteractive apt-get upgrade -y
echo "[3/6] Installing required system utilities..."
DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl git openssl dnsutils gnupg

if ! docker compose version >/dev/null 2>&1; then
  echo "[4/6] Installing Docker Engine and Compose plugin..."
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
  chmod a+r /etc/apt/keyrings/docker.gpg
  . /etc/os-release
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" >/etc/apt/sources.list.d/docker.list
  apt-get update
  DEBIAN_FRONTEND=noninteractive apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  systemctl enable --now docker
fi

cd "$(dirname "$0")/.."
if [[ ! -f .env ]]; then
  cp .env.example .env
  read -rp "Domain (DNS A record must point to this server): " DOMAIN
  read -rp "ACME email: " ACME_EMAIL
  read -rsp "Admin password (minimum 16 characters): " ADMIN_PASSWORD; echo
  [[ ${#ADMIN_PASSWORD} -ge 16 ]] || { echo "Admin password is too short."; exit 1; }
  DB_PASSWORD="$(openssl rand -hex 32)"
  sed -i "s|shop.example.com|$DOMAIN|;s|admin@example.com|$ACME_EMAIL|;s|REPLACE_WITH_LONG_RANDOM_SECRET|$DB_PASSWORD|;s|REPLACE_WITH_ANOTHER_LONG_RANDOM_SECRET|$ADMIN_PASSWORD|" .env
fi
set -a; source .env; set +a
IP="$(curl -4fsS https://api.ipify.org)"
DNS="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1{print $1}')"
[[ "$IP" == "$DNS" ]] || { echo "DNS mismatch: domain=$DNS server=$IP"; exit 1; }
[[ -n "$ADMIN_PASSWORD" && "$ADMIN_PASSWORD" != *REPLACE* ]] || { echo "Set ADMIN_PASSWORD"; exit 1; }
chmod 600 .env
echo "[5/6] Building and starting Kimia Darman..."
docker compose up -d --build
echo "[6/6] Deployment started. Verify: docker compose ps"
echo "Site: https://$DOMAIN"
if [[ -f /var/run/reboot-required ]]; then
  echo "WARNING: Ubuntu reports that a reboot is required to finish applying updates."
  echo "Schedule a maintenance reboot before opening the store to customers."
fi
