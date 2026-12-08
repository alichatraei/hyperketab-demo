#!/usr/bin/env bash
# Rebuilds the web app (PWA) and publishes it to GitHub Pages (connected to the live API by default):
#   https://alichatraei.github.io/hyperketab-demo/
# The live web app is https://app.hyperketab.com/ (DirectAdmin): copy the changed dist/ files there (backend/DEPLOY.md).
# Only the built dist/ goes to that repo — never the source code.
#
#   bash scripts/deploy-pages.sh
set -euo pipefail
cd "$(dirname "$0")/.."

REPO="alichatraei/hyperketab-demo"
# Live by default: the app talks to the backend on the host. EXPO_PUBLIC_API_BASE= (empty) builds the offline demo.
export EXPO_PUBLIC_API_BASE="${EXPO_PUBLIC_API_BASE-https://api.hyperketab.com/api/v1}"
echo "API: ${EXPO_PUBLIC_API_BASE:-(demo mode, no server)}"
npm run export:web

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
gh repo clone "$REPO" "$WORK" -- --depth 1 -q
find "$WORK" -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -R dist/. "$WORK"/
touch "$WORK/.nojekyll"   # GitHub Pages must not run Jekyll over the build

cd "$WORK"
git add -A
if git diff --cached --quiet; then echo "Nothing changed — demo is already up to date."; exit 0; fi
git commit -q -m "Update demo build ($(date '+%Y-%m-%d %H:%M'))"
git push -q
echo "Pushed. GitHub Pages updates in ~1 minute: https://${REPO%%/*}.github.io/${REPO##*/}/"
