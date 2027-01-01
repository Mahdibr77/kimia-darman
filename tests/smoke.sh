#!/usr/bin/env bash
set -Eeuo pipefail
php -l public/index.php
php -l app/bootstrap.php
docker compose config --quiet
echo "Static smoke checks passed"
