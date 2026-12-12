// The only thing the web app gets from the desktop app: `window.hkDesktop` (see src/web/install.ts).
const { contextBridge, ipcRenderer } = require('electron');

const arg = (name) => (process.argv.find((a) => a.startsWith(`--${name}=`)) || '').split('=')[1] || '';

contextBridge.exposeInMainWorld('hkDesktop', {
  platform: process.platform,
  version: arg('hk-version'),
  // true while the reader is open: the window is hidden from screenshots and screen recording
  secure: (on) => ipcRenderer.send('hk:secure', !!on),
  retry: () => ipcRenderer.send('hk:retry'),
});
