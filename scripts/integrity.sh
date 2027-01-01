#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
manifest=.kimia-files.sha256
case "${1:-check}" in
  record)
    find app public database scripts docker Dockerfile docker-compose.yml Caddyfile -type f -print0 |
      sort -z | xargs -0 sha256sum > "$manifest.tmp"
    mv "$manifest.tmp" "$manifest"
    ;;
  check)
    test -s "$manifest"
    sha256sum --quiet -c "$manifest"
    diff -u <(cut -c67- "$manifest") <(find app public database scripts docker Dockerfile docker-compose.yml Caddyfile -type f | sort)
    ;;
  *) exit 2 ;;
esac
