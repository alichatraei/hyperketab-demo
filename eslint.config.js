// https://docs.expo.dev/guides/using-eslint/
const { defineConfig } = require('eslint/config');
const expoConfig = require('eslint-config-expo/flat');
const globals = require('globals');

module.exports = defineConfig([
  expoConfig,
  {
    // build output and vendored pdf.js bundles
    ignores: ['dist/*', 'android/*', 'ios/*', 'backend/**', 'release/**', 'desktop/node_modules/**', 'desktop/release/**', 'public/reader/pdf.min.js', 'public/reader/pdf.worker.min.js'],
  },
  {
    files: ['scripts/**/*.{js,mjs}', 'desktop/*.js', 'desktop/test/*.mjs'],
    languageOptions: { globals: { ...globals.node } },
  },
  {
    files: ['public/**/*.js'],
    languageOptions: { globals: { ...globals.browser, ...globals.serviceworker } },
  },
]);
