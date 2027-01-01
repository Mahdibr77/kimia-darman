#!/usr/bin/env bash
# One-command installer for Kimia Darman on Ubuntu 22.04.
set -Eeuo pipefail
[[ "${EUID}" -eq 0 ]] || { echo "Run with sudo: curl ... | sudo bash"; exit 1; }
APP_DIR="/opt/kimia-darman"
REPO="https://api.github.com/repos/Mahdibr77/kimia-darman"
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
apt-get install -y ca-certificates curl openssl dnsutils gnupg tar python3

echo "[2/8] Installing Docker Engine and Compose..."
if ! docker compose version >/dev/null 2>&1; then
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --batch --yes --dearmor -o /etc/apt/keyrings/docker.gpg
  chmod 0644 /etc/apt/keyrings/docker.gpg
  . /etc/os-release
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" > /etc/apt/sources.list.d/docker.list
  apt-get update
  apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
systemctl enable --now docker

echo "[3/8] Downloading the latest main branch source..."
revision=$(curl -fsSL --retry 3 "$REPO/commits/main" | python3 -c 'import sys,json;print(json.load(sys.stdin)["sha"])')
[[ $revision =~ ^[0-9a-f]{64}$ ]]
curl -fL --retry 4 --retry-delay 2 "$REPO/tarball/$revision" -o "$TMP_DIR/source.tar.gz"
mkdir "$TMP_DIR/source"
tar -xzf "$TMP_DIR/source.tar.gz" --strip-components=1 -C "$TMP_DIR/source"
for required in docker-compose.yml Dockerfile Caddyfile .env.example public/index.php app/bootstrap.php database/init.sql database/commerce.sql scripts/ensure-setup-key.sh; do
  [[ -f "$TMP_DIR/source/$required" ]] || { echo "Missing required project file: $required"; exit 1; }
done

if [[ -d "$APP_DIR" ]]; then
  echo "Existing installation found at $APP_DIR."
  read -rp "Replace application files? Existing .env and Docker volumes will be preserved. Type REPLACE: " confirm <&3
  [[ "$confirm" == "REPLACE" ]] || { echo "Cancelled."; exit 1; }
  if [[ -f "$APP_DIR/.env" ]]; then cp -a "$APP_DIR/.env" "$TMP_DIR/existing.env"; fi
else
  mkdir -p "$APP_DIR"
fi
cp -a "$TMP_DIR/source/." "$APP_DIR/"
cd "$APP_DIR"

echo "[4/8] Collecting domain and certificate email..."
read -rp "Domain (e.g. shop.example.com): " DOMAIN <&3
[[ "$DOMAIN" =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$ ]] || { echo "Invalid domain."; exit 1; }
read -rp "Email for HTTPS certificate renewal: " ACME_EMAIL <&3
[[ "$ACME_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || { echo "Invalid email."; exit 1; }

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
  install -m 0600 /dev/null .env
  cat > .env <<EOF
DOMAIN=$DOMAIN
ACME_EMAIL=$ACME_EMAIL
DB_NAME=kimia
DB_USER=kimia
DB_PASSWORD=$DB_PASSWORD
INSTAGRAM_URL=
WHATSAPP_URL=
TELEGRAM_URL=
EITAA_URL=
RUBIKA_URL=
BALE_URL=
EOF
fi

# Generate ADMIN_SETUP_TOKEN on new and legacy installs only.
bash scripts/ensure-setup-key.sh
echo "Open https://$DOMAIN/management after installation to manage your account."

# Refresh domain/email if this is an existing installation too.
sed -i "s|^DOMAIN=.*|DOMAIN=$DOMAIN|; s|^ACME_EMAIL=.*|ACME_EMAIL=$ACME_EMAIL|" .env
chmod 0600 .env

echo "[6/8] Applying safe ownership and permissions..."
chown -R root:root "$APP_DIR"
find "$APP_DIR/scripts" -type f -name '*.sh' -exec chmod 0755 {} \;
chmod 0644 "$APP_DIR/Caddyfile" "$APP_DIR/docker-compose.yml" "$APP_DIR/Dockerfile"
chmod 0644 "$APP_DIR/public/index.php" "$APP_DIR/app/bootstrap.php"
install -d -o root -g root -m 0700 /var/backups/kimia-darman

echo "[7/8] Validating Compose configuration and starting services..."
docker compose config --quiet
docker compose up -d --build --wait --wait-timeout 180
docker compose exec -T app php -r 'exit(@file_get_contents("http://127.0.0.1/")===false ? 1 : 0);'
bash scripts/integrity.sh record
echo "$revision" > .installed-commit
docker compose ps

echo "[8/8] Installation command completed."
echo "Website URL: https://$DOMAIN"
echo "Check logs: cd $APP_DIR && docker compose logs --tail=100"
echo "Check status: cd $APP_DIR && docker compose ps"
if [[ -f /var/run/reboot-required ]]; then
  echo "NOTICE: Ubuntu recommends a reboot to finish applying updates. Reboot during a maintenance window."
fi
echo "Note: Caddy obtains the HTTPS certificate automatically after DNS and ports 80/443 are reachable."
