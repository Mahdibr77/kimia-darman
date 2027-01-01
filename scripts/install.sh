#!/usr/bin/env bash
# One-command installer for Kimia Darman on Ubuntu 22.04.
set -Eeuo pipefail
[[ "${EUID}" -eq 0 ]] || { echo "Run with sudo: curl ... | sudo bash"; exit 1; }
APP_DIR="/opt/kimia-darman"
REPO="https://api.github.com/repos/Mahdibr77/kimia-darman/tarball/main"
TMP_DIR="$(mktemp -d)"
cleanup() { rm -rf "$TMP_DIR"; }
on_error() { local line="$1"; echo "INSTALL FAILED at line $line. Review the error above; no destructive cleanup was performed." >&2; }
trap cleanup EXIT
trap 'on_error "$LINENO"' ERR
[[ -r /dev/tty ]] || { echo "An interactive terminal is required; run from an SSH terminal." >&2; exit 1; }
exec 3</dev/tty

echo "[1/8] Updating Ubuntu and upgrading installed packages..."
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get upgrade -y
apt-get install -y ca-certificates curl openssl dnsutils gnupg tar

echo "[2/8] Installing Docker Engine and Compose..."
if ! docker compose version >/dev/null 2>&1; then
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
  chmod 0644 /etc/apt/keyrings/docker.gpg
  . /etc/os-release
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" > /etc/apt/sources.list.d/docker.list
  apt-get update
  apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
systemctl enable --now docker

echo "[3/8] Downloading the latest main branch source..."
curl -fL --retry 4 --retry-delay 2 "$REPO" -o "$TMP_DIR/source.tar.gz"
mkdir "$TMP_DIR/source"
tar -xzf "$TMP_DIR/source.tar.gz" --strip-components=1 -C "$TMP_DIR/source"
for required in docker-compose.yml Dockerfile Caddyfile .env.example public/index.php app/bootstrap.php database/init.sql; do
  [[ -f "$TMP_DIR/source/$required" ]] || { echo "Missing required project file: $required"; exit 1; }
done

if [[ -d "$APP_DIR" ]]; then
  echo "Existing installation found at $APP_DIR."
  read -rp "Replace application files? Existing .env and Docker volumes will be preserved. Type REPLACE: " confirm <&3
  [[ "$confirm" == "REPLACE" ]] || { echo "Cancelled."; exit 1; }
  cp -a "$APP_DIR/.env" "$TMP_DIR/existing.env" 2>/dev/null || true
else
  mkdir -p "$APP_DIR"
fi
cp -a "$TMP_DIR/source/." "$APP_DIR/"
cd "$APP_DIR"

echo "[4/8] Collecting domain and certificate email..."
read -rp "Domain (e.g. shop.example.com): " DOMAIN <&3
[[ "$DOMAIN" =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$ ]] || { echo "Invalid domain."; exit 1; }
read -rp "Email for HTTPS certificate renewal: " ACME_EMAIL <&3
[[ "$ACME_EMAIL" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || { echo "Invalid email."; exit 1; }

echo "[5/8] Checking DNS and public web ports..."
SERVER_IP="$(curl -4fsS https://api.ipify.org)"
DOMAIN_IP="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1{print $1}')"
[[ -n "$DOMAIN_IP" && "$DOMAIN_IP" == "$SERVER_IP" ]] || {
  echo "DNS A record must point to this server. Server IP: $SERVER_IP; domain IP: ${DOMAIN_IP:-not resolved}"
  exit 1
}
echo "Ensure inbound TCP ports 80 and 443 are allowed by your provider firewall/security group."

if [[ -f "$TMP_DIR/existing.env" ]]; then
  cp "$TMP_DIR/existing.env" .env
  echo "Preserved existing .env configuration."
else
  DB_PASSWORD="$(openssl rand -hex 32)"
  ADMIN_SETUP_TOKEN="$(openssl rand -hex 32)"
  cat > .env <<EOF
DOMAIN=$DOMAIN
ACME_EMAIL=$ACME_EMAIL
DB_NAME=kimia
DB_USER=kimia
DB_PASSWORD=$DB_PASSWORD
ADMIN_SETUP_TOKEN=$ADMIN_SETUP_TOKEN
INSTAGRAM_URL=
WHATSAPP_URL=
TELEGRAM_URL=
EITAA_URL=
RUBIKA_URL=
BALE_URL=
EOF
  echo
  echo "IMPORTANT — save this one-time management setup key securely:"
  echo "Setup key: $ADMIN_SETUP_TOKEN"
  echo "Open https://$DOMAIN/management to create your own admin username and password."
  echo
fi

# Refresh domain/email if this is an existing installation too.
sed -i "s|^DOMAIN=.*|DOMAIN=$DOMAIN|; s|^ACME_EMAIL=.*|ACME_EMAIL=$ACME_EMAIL|" .env
chmod 0600 .env

echo "[6/8] Applying safe ownership and permissions..."
chown -R root:root "$APP_DIR"
find "$APP_DIR/scripts" -type f -name '*.sh' -exec chmod 0755 {} \;
chmod 0644 "$APP_DIR/Caddyfile" "$APP_DIR/docker-compose.yml" "$APP_DIR/Dockerfile"
chmod 0644 "$APP_DIR/public/index.php" "$APP_DIR/app/bootstrap.php"
install -d -o root -g root -m 0750 /var/backups/kimia-darman

echo "[7/8] Validating Compose configuration and starting services..."
docker compose config --quiet
docker compose up -d --build
sleep 8
docker compose ps

echo "[8/8] Installation command completed."
echo "Website URL: https://$DOMAIN"
echo "Check logs: cd $APP_DIR && docker compose logs --tail=100"
echo "Check status: cd $APP_DIR && docker compose ps"
if [[ -f /var/run/reboot-required ]]; then
  echo "NOTICE: Ubuntu recommends a reboot to finish applying updates. Reboot during a maintenance window."
fi
echo "Note: Caddy obtains the HTTPS certificate automatically after DNS and ports 80/443 are reachable."
