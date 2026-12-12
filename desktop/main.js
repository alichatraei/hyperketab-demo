// Hyper Ketab for Windows: a window around the web app (app.hyperketab.com), so it updates with every PWA release.
// The web app sees `window.hkDesktop` (preload.js), counts as installed, and asks for screen-capture protection
// while the reader is open. Book content stays exactly as protected as in the PWA (stamped pages only).
const { app, BrowserWindow, Menu, ipcMain, nativeTheme, screen, session, shell } = require('electron');
const fs = require('node:fs');
const path = require('node:path');

const SITE = 'https://app.hyperketab.com/';
// Development only (`npm start`): HK_URL points the window at a local build of the web app.
const START = (!app.isPackaged && process.env.HK_URL) || SITE;
const HOME = new URL(START);
// Hosts the window may show itself. Anything else opens in the user's browser, except the bank's pages during a
// payment: the web app sends the window to Zibal (window.location), the bank returns it to our callback.
const OWN = new Set([HOME.host, 'app.hyperketab.com', 'api.hyperketab.com']);
const BG = { light: '#FFFFFF', dark: '#0F0E0D' }; // colors.bg in src/theme.ts

// The installed app never runs with a debugger attached (developer tools are off too).
if (app.isPackaged && process.argv.some((a) => /^--(remote-debugging|inspect)/.test(a))) app.exit(0);
app.setAppUserModelId('com.hyperketab.desktop');
if (!app.requestSingleInstanceLock()) app.quit();

let win = null;
let offline = false;

/* ---------- window size and place, kept between runs ---------- */
const stateFile = () => path.join(app.getPath('userData'), 'window.json');
function savedBounds() {
  try {
    const b = JSON.parse(fs.readFileSync(stateFile(), 'utf8'));
    const area = screen.getDisplayMatching(b).workArea;
    const visible = b.x < area.x + area.width - 80 && b.x + b.width > area.x + 80 && b.y >= area.y - 10 && b.y < area.y + area.height - 80;
    return visible ? b : null;
  } catch { return null; }
}
function saveBounds() {
  if (!win || win.isDestroyed()) return;
  try { fs.writeFileSync(stateFile(), JSON.stringify({ ...win.getNormalBounds(), maximized: win.isMaximized() })); } catch {}
}

/* ---------- links ---------- */
const isOwn = (url) => { try { const u = new URL(url); return u.protocol === 'https:' && OWN.has(u.host) || u.href.startsWith(HOME.origin + '/'); } catch { return false; } };
function openOutside(url) {
  try {
    const u = new URL(url);
    if (['https:', 'http:', 'mailto:', 'tel:'].includes(u.protocol)) shell.openExternal(u.href);
  } catch {}
}

function showOffline() {
  offline = true;
  win.loadFile(path.join(__dirname, 'offline.html'));
}

function createWindow() {
  const saved = savedBounds();
  win = new BrowserWindow({
    width: saved?.width ?? 520,
    height: saved?.height ?? Math.min(900, screen.getPrimaryDisplay().workAreaSize.height - 40),
    x: saved?.x, y: saved?.y,
    minWidth: 380, minHeight: 600,
    title: 'هایپر کتاب',
    backgroundColor: nativeTheme.shouldUseDarkColors ? BG.dark : BG.light,
    autoHideMenuBar: true,
    show: false,
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      additionalArguments: [`--hk-version=${app.getVersion()}`],
      contextIsolation: true,
      sandbox: true,
      nodeIntegration: false,
      webviewTag: false,
      spellcheck: false,
      devTools: !app.isPackaged,
    },
  });
  if (saved?.maximized) win.maximize();
  win.once('ready-to-show', () => win.show());
  win.on('page-title-updated', (e) => e.preventDefault());
  win.on('close', saveBounds);

  const wc = win.webContents;
  // New windows (target=_blank, window.open): the user's browser, never a second app window.
  wc.setWindowOpenHandler(({ url }) => { openOutside(url); return { action: 'deny' }; });
  // Same window: our pages, and https pages the web app itself sends the window to (the payment gateway and bank).
  wc.on('will-navigate', (e, url) => {
    if (url.startsWith('https:') || isOwn(url) || url.startsWith('file:') && offline) return;
    e.preventDefault();
    if (url.startsWith('hyperketab://pay/result')) wc.loadURL(SITE + '?pay=result&' + (url.split('?')[1] || ''));
    else openOutside(url);
  });
  wc.on('will-redirect', (e, url) => {
    if (url.startsWith('hyperketab://pay/result')) { e.preventDefault(); wc.loadURL(SITE + '?pay=result&' + (url.split('?')[1] || '')); }
    else if (!url.startsWith('https:') && !isOwn(url)) e.preventDefault();
  });
  wc.on('did-fail-load', (_e, code, _desc, url, isMainFrame) => {
    // -3 = a navigation replaced by another one, not a failure
    if (isMainFrame && code !== -3 && isOwn(url)) showOffline();
  });
  wc.on('did-navigate', (_e, url) => { if (isOwn(url)) offline = false; });
  wc.on('render-process-gone', () => { if (!win.isDestroyed()) wc.loadURL(START); });

  wc.loadURL(START);
}

/* ---------- menu: hidden (Alt shows it); keyboard shortcuts, no developer tools ---------- */
function buildMenu() {
  const go = (fn) => () => { if (win && !win.isDestroyed()) fn(win.webContents); };
  Menu.setApplicationMenu(Menu.buildFromTemplate([
    {
      label: 'هایپر کتاب',
      submenu: [
        { label: 'صفحه اصلی', accelerator: 'Alt+Home', click: go((wc) => wc.loadURL(START)) },
        { label: 'بازگشت', accelerator: 'Alt+Left', click: go((wc) => wc.navigationHistory.canGoBack() && wc.navigationHistory.goBack()) },
        { label: 'بارگذاری دوباره', accelerator: 'F5', click: go((wc) => (offline ? wc.loadURL(START) : wc.reload())) },
        { type: 'separator' },
        { label: 'بزرگ‌نمایی', accelerator: 'CmdOrCtrl+=', role: 'zoomIn' },
        { label: 'کوچک‌نمایی', accelerator: 'CmdOrCtrl+-', role: 'zoomOut' },
        { label: 'اندازه عادی', accelerator: 'CmdOrCtrl+0', role: 'resetZoom' },
        { label: 'تمام‌صفحه', accelerator: 'F11', role: 'togglefullscreen' },
        { type: 'separator' },
        { label: 'خروج', role: 'quit' },
      ],
    },
  ]));
}

/* ---------- messages from the page (preload.js) ---------- */
const fromOurPage = (e) => e.sender === win?.webContents && (isOwn(e.senderFrame?.url ?? '') || offline);
// The reader is open: hide the window from screenshots, screen recording and screen sharing (Windows 10 2004+).
ipcMain.on('hk:secure', (e, on) => {
  if (!fromOurPage(e)) return;
  win.setContentProtection(!!on);
  if (!app.isPackaged) console.log('[hk] content protection', !!on);
});
ipcMain.on('hk:retry', (e) => { if (fromOurPage(e)) win.webContents.loadURL(START); });

app.on('second-instance', () => {
  if (!win) return;
  if (win.isMinimized()) win.restore();
  win.focus();
});

app.whenReady().then(() => {
  // The web app needs no camera, microphone, location or notifications here (push has no service in this engine).
  const allowed = new Set(['clipboard-sanitized-write', 'fullscreen']);
  session.defaultSession.setPermissionRequestHandler((_wc, perm, cb) => cb(allowed.has(perm)));
  session.defaultSession.setPermissionCheckHandler((_wc, perm) => allowed.has(perm));
  buildMenu();
  createWindow();
});

app.on('window-all-closed', () => app.quit());
