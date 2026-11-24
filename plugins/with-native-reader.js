// Expo config plugin (runs during `expo prebuild`):
// 1. Ships the secure reader (public/reader) and the encrypted sample books + mock licences
//    (public/books, public/license) inside the native apps, so books open without any server:
//    Android → APK assets (file:///android_asset/hk/…), iOS → an `hk` folder in the app bundle
//    (copied by a build phase). A configured `extra.readerUrl` still wins.
// 2. Builds only the ARM ABIs real phones use (smaller APK); x86 emulators can be re-added here.
const fs = require('fs');
const path = require('path');
const { withAppBuildGradle, withDangerousMod, withGradleProperties, withXcodeProject } = require('expo/config-plugins');

const DIRS = ['reader', 'books', 'license'];

function copyDir(src, dst) {
  fs.mkdirSync(dst, { recursive: true });
  for (const name of fs.readdirSync(src)) {
    const s = path.join(src, name), d = path.join(dst, name);
    if (fs.statSync(s).isDirectory()) copyDir(s, d);
    else fs.copyFileSync(s, d);
  }
}

const withReaderAssets = (config) =>
  withDangerousMod(config, ['android', async (cfg) => {
    const root = cfg.modRequest.projectRoot;
    const out = path.join(cfg.modRequest.platformProjectRoot, 'app/src/main/assets/hk');
    fs.rmSync(out, { recursive: true, force: true });
    for (const dir of DIRS) copyDir(path.join(root, 'public', dir), path.join(out, dir));
    return cfg;
  }]);

const withArmOnly = (config) =>
  withGradleProperties(config, (cfg) => {
    const key = 'reactNativeArchitectures';
    cfg.modResults = cfg.modResults.filter((p) => !(p.type === 'property' && p.key === key));
    cfg.modResults.push({ type: 'property', key, value: 'armeabi-v7a,arm64-v8a' });
    return cfg;
  });

// 3. Release signing with the private keystore described in <project>/keystore.properties
//    (storeFile, keyAlias). The password is never stored in the repo: it comes from the
//    HK_KEYSTORE_PASSWORD environment variable (scripts/build-android-release.sh asks for it),
//    or an optional storePassword= line the owner adds to keystore.properties themselves.
//    Without them the release build falls back to the debug key, with a warning.
const MARK = '// [hk-release-signing]';
const withReleaseSigning = (config) =>
  withAppBuildGradle(config, (cfg) => {
    let g = cfg.modResults.contents;
    if (g.includes(MARK)) return cfg;
    g = g.replace(/\nandroid \{/, `
${MARK}
def hkKs = new Properties()
def hkKsFile = rootProject.file('../keystore.properties')
if (hkKsFile.exists()) { hkKsFile.withInputStream { hkKs.load(it) } }
def hkKsPass = System.getenv('HK_KEYSTORE_PASSWORD') ?: hkKs['storePassword']
def hkCanSign = hkKs['storeFile'] && hkKs['keyAlias'] && hkKsPass && file(hkKs['storeFile']).exists()
if (!hkCanSign) { logger.warn('hyperketab: keystore.properties / HK_KEYSTORE_PASSWORD not set — release APK will use the DEBUG key') }

android {`);
    g = g.replace(/signingConfigs \{\n(\s*)debug \{/, (m, ind) => `signingConfigs {
${ind}release {
${ind}    if (hkCanSign) {
${ind}        storeFile file(hkKs['storeFile'])
${ind}        storePassword hkKsPass
${ind}        keyAlias hkKs['keyAlias']
${ind}        keyPassword System.getenv('HK_KEY_PASSWORD') ?: hkKs['keyPassword'] ?: hkKsPass
${ind}    }
${ind}}
${ind}debug {`);
    g = g.replace(/(release \{[^}]*?)signingConfig signingConfigs\.debug/, '$1signingConfig hkCanSign ? signingConfigs.release : signingConfigs.debug');
    cfg.modResults.contents = g;
    return cfg;
  });

// iOS: a "Run Script" build phase copies public/{reader,books,license} into <App>.app/hk on every build,
// so edits to the reader are picked up without touching the Xcode project.
const IOS_PHASE = '[HK] Copy secure reader';
const withIosReaderAssets = (config) =>
  withXcodeProject(config, (cfg) => {
    const project = cfg.modResults;
    const phases = project.hash.project.objects.PBXShellScriptBuildPhase || {};
    if (Object.values(phases).some((p) => p && typeof p === 'object' && String(p.name || '').includes('[HK]'))) return cfg;
    const target = project.getFirstTarget().uuid;
    project.addBuildPhase([], 'PBXShellScriptBuildPhase', IOS_PHASE, target, {
      shellPath: '/bin/sh',
      shellScript: [
        'set -e',
        'DEST="$TARGET_BUILD_DIR/$UNLOCALIZED_RESOURCES_FOLDER_PATH/hk"',
        'rm -rf "$DEST" && mkdir -p "$DEST"',
        'for d in reader books license; do cp -R "$PROJECT_DIR/../public/$d" "$DEST/"; done',
      ].join('\n'),
    });
    return cfg;
  });

module.exports = (config) => withIosReaderAssets(withReleaseSigning(withArmOnly(withReaderAssets(config))));
