#!/usr/bin/env bash
# Builds a release APK signed with the private Hyper Ketab key.
# The keystore password is asked here (hidden input) and passed to Gradle only through the
# environment of this process — it is never written to disk or to the repo.
#
#   bash scripts/build-android-release.sh          # APK  (Cafe Bazaar / Myket / direct install)
#   bash scripts/build-android-release.sh --aab    # AAB  (Google Play)
set -euo pipefail
cd "$(dirname "$0")/.."

# Live by default: the app talks to the backend on the host (same as the web build).
# EXPO_PUBLIC_API_BASE= (empty) builds the offline demo instead.
export EXPO_PUBLIC_API_BASE="${EXPO_PUBLIC_API_BASE-https://api.hyperketab.com/api/v1}"
echo "API: ${EXPO_PUBLIC_API_BASE:-(demo mode, no server)}"

export ANDROID_HOME="${ANDROID_HOME:-$HOME/Library/Android/sdk}"
if [ -z "${JAVA_HOME:-}" ] || ! "$JAVA_HOME/bin/java" -version 2>&1 | grep -qE 'version "(17|21)'; then
  for j in /opt/homebrew/opt/openjdk@17/libexec/openjdk.jdk/Contents/Home /opt/homebrew/opt/openjdk@21/libexec/openjdk.jdk/Contents/Home; do
    [ -x "$j/bin/java" ] && export JAVA_HOME="$j" && break
  done
fi

[ -f keystore.properties ] || { echo "keystore.properties not found (see README › خروجی اندروید)"; exit 1; }
STORE=$(sed -n 's/^storeFile=//p' keystore.properties)
[ -f "$STORE" ] || { echo "Keystore not found: $STORE"; exit 1; }

if [ -z "${HK_KEYSTORE_PASSWORD:-}" ]; then
  read -r -s -p "Keystore password: " HK_KEYSTORE_PASSWORD; echo
fi
export HK_KEYSTORE_PASSWORD

npx expo prebuild -p android --no-install >/dev/null
TASK=assembleRelease; OUT=android/app/build/outputs/apk/release/app-release.apk; EXT=apk
if [ "${1:-}" = "--aab" ]; then TASK=bundleRelease; OUT=android/app/build/outputs/bundle/release/app-release.aab; EXT=aab; fi
(cd android && ./gradlew "$TASK" --console=plain -q)

VERSION=$(node -p "require('./app.json').expo.version")
CODE=$(node -p "require('./app.json').expo.android.versionCode")
mkdir -p release
DEST="release/hyperketab-${VERSION}-${CODE}.${EXT}"
cp "$OUT" "$DEST"
echo "Built: $DEST"
if [ "$EXT" = apk ]; then
  BT=$(ls -d "$ANDROID_HOME"/build-tools/* | sort -V | tail -1)
  "$BT/apksigner" verify --print-certs "$DEST" | grep -E 'certificate (DN|SHA-256 digest)'
fi
