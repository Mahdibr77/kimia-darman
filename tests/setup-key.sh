#!/usr/bin/env bash
set -Eeuo pipefail
script="$PWD/scripts/ensure-setup-key.sh"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
cd "$tmp"
for initial in '' 'ADMIN_SETUP_TOKEN=' 'ADMIN_SETUP_TOKEN=REPLACE_WITH_A_LONG_RANDOM_ONE_TIME_SETUP_KEY'; do
  printf 'DB_NAME=existing\n%s' "$initial" > .env
  bash "$script" >/dev/null
  grep -qx 'DB_NAME=existing' .env
  grep -Eq '^ADMIN_SETUP_TOKEN=[a-f0-9]{64}$' .env
  [[ "$(grep -c '^ADMIN_SETUP_TOKEN=' .env)" == 1 && "$(stat -c %a .env)" == 600 ]]
  cp .env before
  bash "$script" >output
  [[ ! -s output ]]
  cmp before .env
done
echo "Setup key migration and repeat runs passed"
