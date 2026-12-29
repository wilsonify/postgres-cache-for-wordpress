#!/usr/bin/env bash
# Download the version-pinned PHPUnit phar used by tests/run.sh.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TOOLS="$ROOT/tests/tools"
PHAR="$TOOLS/phpunit.phar"
VERSION="10.4.2"
URL="https://phar.phpunit.de/phpunit-${VERSION}.phar"

if [[ -f "$PHAR" ]]; then
  echo "phpunit phar already present at $PHAR"
  exit 0
fi

mkdir -p "$TOOLS"
echo "Downloading PHPUnit ${VERSION}..."
curl --proto '=https' --tlsv1.2 -fsSL "$URL" -o "$PHAR"
chmod +x "$PHAR"
"${PHP:-php}" "$PHAR" --version
