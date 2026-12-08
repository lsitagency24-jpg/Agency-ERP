#!/usr/bin/env bash
# Builds the ready-to-run "deploy" branch (code + vendor + built frontend, no secrets, no tests) from the
# committed state of main, and commits it to a local clone of the `deploy` branch.
# It pushes only when you pass --push, because pushing the deploy branch updates the live site
# (Hostinger auto-deploy).   Usage: scripts/build-deploy-branch.sh [--push]
set -euo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
cd "$SRC"
[ -z "$(git status --porcelain)" ] || { echo "Uncommitted changes in main. Commit first (the deploy branch must match a commit)."; exit 1; }
VERSION="$(tr -d '[:space:]' < VERSION)"
SHA="$(git rev-parse --short HEAD)"
URL="$(git remote get-url origin)"
OUT=/tmp/lsit-deploy-build
DEP=/tmp/lsit-deploy-repo

bash scripts/build-release.sh "$VERSION" "$OUT" >/dev/null
TREE="$OUT/app"
# Trim files the running site never needs.
rm -rf "$TREE/vendor/laravel/framework/bin" "$TREE/.gitignore" "$TREE/.gitattributes" "$TREE/.editorconfig" \
       "$TREE/phpunit.xml" "$TREE/package.json" "$TREE/package-lock.json" "$TREE/vite.config.ts" "$TREE/tsconfig.json" \
       "$TREE/.env" "$TREE/.env.example" "$TREE/CLAUDE.md" "$TREE/README.md" "$TREE/.npmrc" "$TREE/.styleci.yml"
# Vendor test fixtures (some look like keys/databases but are inert samples) are never needed at runtime.
find "$TREE/vendor" -type d \( -name test_files -o -path "*/psy/psysh/test" \) -prune -exec rm -rf {} + 2>/dev/null || true
cp deploy/root.htaccess "$TREE/.htaccess"
cp deploy/deploy.gitignore "$TREE/.gitignore"
echo "$VERSION+$SHA" > "$TREE/DEPLOY_VERSION"
for d in bootstrap/cache storage/app storage/framework/cache storage/framework/sessions storage/framework/views storage/logs; do
  mkdir -p "$TREE/$d"; : > "$TREE/$d/.gitkeep"
done

# Safety checks: nothing secret or development-only may ship.
if find "$TREE" \( -name '.env' -o -name '*.sqlite' -o -name '*.pem' -o -name 'id_rsa*' -o -name 'auth.json' \) | grep -q .; then
  echo "ABORT: a secret-looking file is in the build."; exit 1; fi
if grep -rqsE '^APP_KEY=base64:' "$TREE" --include='.env*' ; then echo "ABORT: APP_KEY found."; exit 1; fi
[ -f "$TREE/public/build/manifest.json" ] || [ -d "$TREE/public/build" ] || { echo "ABORT: frontend build missing."; exit 1; }
[ -f "$TREE/vendor/autoload.php" ] || { echo "ABORT: vendor missing."; exit 1; }

rm -rf "$DEP"
if git ls-remote --exit-code --heads origin deploy >/dev/null 2>&1; then
  git clone -q --branch deploy --single-branch "$URL" "$DEP"
else
  git init -q -b deploy "$DEP"; git -C "$DEP" remote add origin "$URL"
fi
rsync -a --delete --exclude .git "$TREE/" "$DEP/"
cd "$DEP"
git add -A
if git diff --cached --quiet; then echo "Nothing changed since the last deploy build."; exit 0; fi
git -c user.name="LSIT Release" -c user.email="noreply@anthropic.com" commit -q -m "Deploy $VERSION ($SHA)

Built from main@$SHA. Ready-to-run tree: code, vendor, compiled frontend. No secrets.

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_013BV3GJvQaLkUiBTgzZ19Ao"
echo "Built deploy commit $(git rev-parse --short HEAD) for $VERSION+$SHA ($(git ls-files | wc -l) files)."
if [ "${1:-}" = "--push" ]; then git push -u origin deploy; echo "Pushed: the live site will update shortly."; else echo "Not pushed (use --push)."; fi
