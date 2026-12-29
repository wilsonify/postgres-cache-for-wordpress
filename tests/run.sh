#!/usr/bin/env bash
# Run the unit tests. Uses a local phpunit when present, otherwise the
# tests/tools/phpunit.phar downloaded by scripts/bootstrap.sh.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if command -v php >/dev/null 2>&1; then
  PHP="${PHP:-php}"
elif command -v docker >/dev/null 2>&1; then
  exec docker run --rm -v "$ROOT:/app" -w /app php:8.4-cli php tests/tools/phpunit.phar --configuration phpunit.xml "$@"
else
  echo "php or docker is required to run the unit tests" >&2
  exit 2
fi

if [[ -x vendor/bin/phpunit ]]; then
  exec "$PHP" vendor/bin/phpunit --configuration phpunit.xml "$@"
fi
exec "$PHP" tests/tools/phpunit.phar --configuration phpunit.xml "$@"
