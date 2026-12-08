// app.json holds the config; this file only adds what depends on files outside git.
//
// Push notifications on Android (the admin's «پیام‌های گروهی») need the Firebase project's google-services.json:
// Firebase console → Project settings → Your apps → Android app «com.hyperketab.app» → download it to the project
// root (or point GOOGLE_SERVICES_JSON at it). Without the file the app still builds and runs, only without push.
const fs = require('fs');
const path = require('path');

module.exports = ({ config }) => {
  const file = process.env.GOOGLE_SERVICES_JSON || './google-services.json';
  if (fs.existsSync(path.resolve(__dirname, file))) {
    config.android = { ...config.android, googleServicesFile: file };
  }
  return config;
};
