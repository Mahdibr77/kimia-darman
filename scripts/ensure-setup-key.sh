#!/usr/bin/env bash
# Run from the application directory after preserving .env on an upgrade.
set -Eeuo pipefail
[[ -f .env ]] || { echo "Missing .env" >&2; exit 1; }
chmod 0600 .env
if grep -Eq '^[[:space:]]*ADMIN_SETUP_TOKEN[[:space:]]*=' .env; then
  # Preserve custom keys. Replace only blank or template values.
  if ! grep -Eq '^[[:space:]]*ADMIN_SETUP_TOKEN[[:space:]]*=[[:space:]]*(REPLACE_WITH_A_LONG_RANDOM_ONE_TIME_SETUP_KEY)?[[:space:]]*$' .env; then
    exit 0
  fi
  sed -i '/^[[:space:]]*ADMIN_SETUP_TOKEN[[:space:]]*=/d' .env
fi
key="$(openssl rand -hex 32)"
printf '\nADMIN_SETUP_TOKEN=%s\n' "$key" >> .env
printf 'If no administrator exists, save this one-time setup key securely: %s\n' "$key"
