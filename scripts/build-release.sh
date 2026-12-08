#!/usr/bin/env bash
# Builds a production release zip (no .env, no secrets, no tests, no dev dependencies).
# Usage: scripts/build-release.sh 0.2.0 /output/dir
set -euo pipefail
VERSION="${1:?version, e.g. 0.2.0}"
OUT="${2:-/tmp/lsit-release}"
SRC="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
rm -rf "$OUT" && mkdir -p "$OUT/app"
( cd "$SRC" && npm run build >/dev/null )
rsync -a --exclude node_modules --exclude vendor --exclude .git --exclude .env --exclude tests \
  --exclude 'database/*.sqlite' --exclude 'storage/logs/*' --exclude 'storage/app/private/*' \
  --exclude 'storage/framework/sessions/*' --exclude 'storage/framework/cache/*' --exclude 'storage/framework/views/*' \
  --exclude 'bootstrap/cache/*.php' --exclude resources/js --exclude release --exclude .claude --exclude docs --exclude scripts --exclude deploy --exclude .phpunit.result.cache \
  "$SRC/" "$OUT/app/"
( cd "$OUT/app" && composer install --no-dev --optimize-autoloader --no-scripts --no-interaction --prefer-dist -q )
find "$OUT/app/vendor" \( -name .git -o -name tests -o -name Tests -o -name docs \) -type d -prune -exec rm -rf {} + 2>/dev/null || true
echo "$VERSION" > "$OUT/app/VERSION"
mkdir -p "$OUT/app/storage/framework/"{cache/data,sessions,views} "$OUT/app/storage/logs" "$OUT/app/storage/app/private" "$OUT/app/bootstrap/cache"
( cd "$OUT/app" && zip -qr "../lsit-business-os-$VERSION.zip" . )
( cd "$OUT" && sha256sum "lsit-business-os-$VERSION.zip" > "lsit-business-os-$VERSION.zip.sha256" )
echo "Built $OUT/lsit-business-os-$VERSION.zip"; cat "$OUT/lsit-business-os-$VERSION.zip.sha256"
