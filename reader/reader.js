// Hyper Ketab secure reader — one module for the PWA (iframe) and the native app (WebView).
// Native app: licence → non-extractable AES-GCM key → encrypted book → decrypt in memory → pdf.js → canvas + burned-in watermark.
// Web app (licence mode 'pages'): no key and no file — the server sends one page at a time, a vector PDF of its own with the
// reader's account stamped into it, and the pages are shown as a book that turns right-to-left (see «web: page by page»).
import * as pdfjs from './pdf.min.js';

pdfjs.GlobalWorkerOptions.workerSrc = new URL('./pdf.worker.min.js', import.meta.url).href;

const $ = (id) => document.getElementById(id);
const FA = '۰۱۲۳۴۵۶۷۸۹';
const fa = (v) => String(v).replace(/[0-9]/g, (d) => FA[+d]);

/* Params from the host: index.html?book=1&native=1&page=3&sample=1  (legacy form: #book-1-native) */
const QS = new URLSearchParams(location.search);
const HASH = (location.hash || '').slice(1).split('-');
const flag = (k) => /^(1|true|yes)$/i.test(QS.get(k) || '') || HASH.includes(k);
const RAW_BOOK = QS.get('book') || (HASH[0] === 'book' && HASH[1]) || '1';
const BOOK = /^[A-Za-z0-9_]{1,40}$/.test(RAW_BOOK) ? RAW_BOOK : ''; // also used in fetch paths: no "../" tricks
const NATIVE = flag('native') || !!window.ReactNativeWebView;
const SAMPLE = flag('sample');
const SAMPLE_PAGES = 3;
const START_PAGE = Math.max(1, parseInt(QS.get('page') || '', 10) || 1);
// Live app (?src=host): the host app fetches the licence and the encrypted file from the API with the
// user's token and hands them over by message — the reader never sees the token.
const FROM_HOST = QS.get('src') === 'host';

const state = {
  lic: null, key: null, pdf: null, pages: [], count: 0, zoom: 1, fit: 1, hlMode: false,
  hl: loadHl(), sec: {}, blocked: 0, cached: false, current: 0,
};

/* ---------------- helpers ---------------- */
function toast(msg) { const t = $('toast'); t.textContent = msg; t.classList.add('on'); clearTimeout(toast.t); toast.t = setTimeout(() => t.classList.remove('on'), 2200); }
function b64ToBytes(b64) { const s = atob(b64); const u = new Uint8Array(s.length); for (let i = 0; i < s.length; i++) u[i] = s.charCodeAt(i); return u; }
function loadHl() { try { return JSON.parse(localStorage.getItem('hk-hl-' + BOOK) || '[]'); } catch { return []; } }
function saveHl() { try { localStorage.setItem('hk-hl-' + BOOK, JSON.stringify(state.hl)); } catch {} }
/* To the host: same-origin parent window (PWA iframe) or the React Native WebView bridge. */
function post(msg) {
  try { window.parent !== window && window.parent.postMessage(msg, location.origin && location.origin !== 'null' ? location.origin : '*'); } catch {}
  try { window.ReactNativeWebView && window.ReactNativeWebView.postMessage(JSON.stringify(msg)); } catch {}
}
const hasHost = () => window.parent !== window || !!window.ReactNativeWebView;

/* replies from the host app: {type:'hk-licence'|'hk-file'|'hk-page-<n>', payload | error} */
const hostWaiters = {};
function onHostMessage(e) {
  if (window.parent !== window) {
    // PWA iframe: only our own parent window, same origin
    if (e.source !== window.parent || e.origin !== location.origin) return;
  } else if (!window.ReactNativeWebView) return;
  let d = e.data;
  if (typeof d === 'string') { try { d = JSON.parse(d); } catch { return; } }
  if (!d || typeof d.type !== 'string' || !hostWaiters[d.type]) return;
  const w = hostWaiters[d.type];
  delete hostWaiters[d.type];
  if (d.error) w.rej(new Error(String(d.error))); else w.res(d.payload);
}
if (FROM_HOST) {
  window.addEventListener('message', onHostMessage);
  document.addEventListener('message', onHostMessage); // Android WebView delivers host messages on document
}
function askHost(what, page) {
  const key = 'hk-' + (page ? `page-${page}` : what);
  return new Promise((res, rej) => {
    const t = setTimeout(() => { delete hostWaiters[key]; rej(new Error('پاسخی از اپ دریافت نشد. اینترنت را بررسی کنید و دوباره تلاش کنید.')); }, 90000);
    hostWaiters[key] = { res: (v) => { clearTimeout(t); res(v); }, rej: (e) => { clearTimeout(t); rej(e); } };
    post({ type: 'hk-reader-need', what, sample: SAMPLE, ...(page ? { page } : {}) });
  });
}
const getLicence = () => (FROM_HOST ? askHost('licence') : getJson(`../license/${BOOK}.json`, 'مجوز مطالعه'));
const getEnvelope = async () => {
  if (!FROM_HOST) return getJson(`../books/${BOOK}.enc.json`, 'فایل');
  const text = await askHost('file');
  try { return typeof text === 'string' ? JSON.parse(text) : text; } catch { throw new Error('فایل این کتاب معتبر نیست.'); }
};
// Inside the Android app the reader is bundled as an APK asset (file:///android_asset/…), where fetch()
// cannot read file: URLs — use XHR there.
function xhrJson(url, what) {
  return new Promise((res, rej) => {
    const x = new XMLHttpRequest();
    x.open('GET', url);
    x.onload = () => { try { if (x.status && x.status !== 200) throw 0; res(JSON.parse(x.responseText)); } catch { rej(new Error(`${what} این کتاب پیدا نشد.`)); } };
    x.onerror = () => rej(new Error(`${what} این کتاب پیدا نشد.`));
    x.send();
  });
}
// Retries network failures (not HTTP errors) twice — first visits on a slow mobile connection,
// or while the service worker is still installing, can drop a request.
async function fetchRetry(url, tries = 3) {
  for (let i = 0; ; i++) {
    try { return await fetch(url, { cache: 'no-store' }); } catch {
      if (i >= tries - 1) throw new Error('اتصال برقرار نشد. اینترنت را بررسی کنید و دوباره تلاش کنید.');
      await new Promise((r) => setTimeout(r, 600 * (i + 1)));
    }
  }
}
async function getJson(url, what) {
  if (location.protocol === 'file:') return xhrJson(url, what);
  const r = await fetchRetry(url);
  if (!r.ok) throw new Error(r.status === 404 ? `${what} این کتاب پیدا نشد.` : `دریافت ${what} ممکن نشد (HTTP ${r.status}).`);
  return r.json();
}
const nowFa = () => { try { return new Date().toLocaleString('fa-IR', { dateStyle: 'short', timeStyle: 'short' }); } catch { return fa(new Date().toISOString().slice(0, 16).replace('T', ' ')); } };

/* ---------------- offline cache: only ciphertext + a NON-extractable CryptoKey ---------------- */
function idb() {
  return new Promise((res, rej) => {
    try {
      const r = indexedDB.open('hk-reader', 1);
      r.onupgradeneeded = () => r.result.createObjectStore('books');
      r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error);
    } catch (e) { rej(e); }
  });
}
async function cacheGet(id) { try { const db = await idb(); return await new Promise((res) => { const q = db.transaction('books').objectStore('books').get(id); q.onsuccess = () => res(q.result); q.onerror = () => res(null); }); } catch { return null; } }
async function cachePut(id, v) { try { const db = await idb(); await new Promise((res) => { const tx = db.transaction('books', 'readwrite'); tx.objectStore('books').put(v, id); tx.oncomplete = res; tx.onerror = res; }); return true; } catch { return false; } }

/* ---------------- load: licence → key → ciphertext → plaintext (memory only) ---------------- */
async function open() {
  const lt = $('loading-text');
  if (!BOOK) throw new Error('شناسه کتاب نامعتبر است.');
  if (SAMPLE) { document.body.classList.add('sample'); $('btn-close').querySelector('span').textContent = 'بازگشت'; }
  // 1) licence (demo: a static file; live: POST /api/v1/license/{book} by the host app with token + device id).
  //    Live samples come with their own key for a separate short file — never the full book's key.
  lt.textContent = 'بررسی مجوز مطالعه…';
  const lic = await getLicence();
  if (new Date(lic.expiresAt) < new Date()) throw new Error('مجوز آفلاین این کتاب تمام شده؛ یک بار آنلاین شوید.');
  state.lic = lic;
  $('book-title').textContent = lic.title;
  document.title = `${lic.title} · کتاب‌خوان امن هایپر کتاب`;
  if (lic.mode === 'pages') return openPaged(lic);

  // 2) key: imported as NON-extractable → JavaScript can use it but can never read its bytes back
  const cached = SAMPLE ? null : await cacheGet(BOOK); // samples are never stored for offline use
  // fingerprint of the licence key (SHA-256, truncated): a re-issued key / re-encrypted file replaces the offline copy
  const kid = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', b64ToBytes(lic.key))).slice(0, 8)).map((b) => b.toString(16).padStart(2, '0')).join('');
  let key, ct, env;
  if (cached && cached.exp > Date.now() && cached.kid === kid) {
    key = cached.key; ct = cached.ct; env = cached.env; state.cached = true;
  } else {
    key = await crypto.subtle.importKey('raw', b64ToBytes(lic.key), { name: 'AES-GCM' }, false, ['decrypt']);
    lt.textContent = 'دریافت فایل رمزنگاری‌شده…';
    env = await getEnvelope();
    ct = b64ToBytes(env.data).buffer;
    delete env.data;
    state.cached = SAMPLE ? false : await cachePut(BOOK, { key, ct, env, kid, exp: new Date(lic.expiresAt).getTime() });
  }
  lic.key = '[removed after import]';
  state.key = key;
  state.sec.cipherBytes = ct.byteLength;
  state.sec.hex = Array.from(new Uint8Array(ct, 0, 96)).map((b) => b.toString(16).padStart(2, '0')).join(' ');
  state.sec.extractable = key.extractable;

  // 3) decrypt in memory (AES-GCM also authenticates: a tampered file fails here)
  lt.textContent = 'رمزگشایی در حافظه…';
  const t0 = performance.now();
  const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: b64ToBytes(env.iv), additionalData: new TextEncoder().encode(env.aad) }, key, ct);
  state.sec.decryptMs = Math.round(performance.now() - t0);
  state.sec.plainBytes = plain.byteLength;

  // 4) hand bytes to pdf.js (the buffer is transferred to the worker; nothing touches disk or cache)
  lt.textContent = 'آماده‌سازی صفحات…';
  await document.fonts.load('700 14px HK').catch(() => {});
  state.pdf = await pdfjs.getDocument({ data: new Uint8Array(plain), isEvalSupported: false, disableAutoFetch: true, disableFontFace: true, useSystemFonts: false }).promise;
  state.count = SAMPLE ? Math.min(SAMPLE_PAGES, state.pdf.numPages) : state.pdf.numPages;
  $('loading').remove();
  await buildPages();
  document.body.classList.add('ready');
  goTo(Math.min(START_PAGE, state.count));
  updateCurrent();
  post({ type: 'hk-reader-ready', pages: state.count });
}

/* ---------------- pages ---------------- */
async function buildPages() {
  const wrap = $('pages');
  wrap.innerHTML = '';
  state.pages = [];
  const first = await state.pdf.getPage(1);
  const base = first.getViewport({ scale: 1 });
  state.fit = Math.min(2, ($('viewport').clientWidth - 24) / base.width);
  for (let i = 1; i <= state.count; i++) {
    const el = document.createElement('div');
    el.className = 'page' + (state.hlMode ? ' hlmode' : '');
    el.dataset.page = i;
    el.innerHTML = '<canvas aria-hidden="true"></canvas><div class="hl-layer"></div><div class="sel-layer"></div>';
    wrap.appendChild(el);
    state.pages.push({ n: i, el, rendered: 0, vp1: null, text: null, task: null });
    bindSelection(el);
  }
  if (SAMPLE) wrap.appendChild(sampleEnd());
  layoutPages(base);
  observe();
}

/* Sample mode: only the first pages exist at all; a sticky banner leads to the book page to buy it. */
function sampleEnd() {
  const box = document.createElement('div');
  box.className = 'sample-end';
  box.innerHTML = `<span class="se-ic"><svg viewBox="0 0 24 24"><rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/></svg></span>
    <span class="se-text"><b class="se-full">پایان نمونه رایگان</b><b class="se-peek">نمونه رایگان · ${fa(state.count)} صفحه نخست</b><span class="se-sub">برای خواندن ادامه کتاب، نسخه الکترونیک را بخرید.</span></span>
    <button class="se-buy" type="button">خرید کتاب</button>`;
  return box;
}
function buy() {
  post({ type: 'hk-reader-buy' });
  if (!hasHost()) toast('برای خرید، به صفحه کتاب در هایپر کتاب بروید');
}
document.addEventListener('click', (e) => { if (e.target.closest && e.target.closest('.se-buy')) buy(); });

function goTo(n, smooth) {
  if (state.paged) { showPage(n); return; }
  const p = state.pages[n - 1];
  if (!p) return;
  // scroll our own viewport only (scrollIntoView would also scroll the host page around the iframe)
  $('viewport').scrollTo({ top: Math.max(0, p.el.offsetTop - 12), behavior: smooth ? 'smooth' : 'auto' });
}

function layoutPages(base) {
  const sc = state.fit * state.zoom;
  for (const p of state.pages) {
    p.el.style.width = Math.round(base.width * sc) + 'px';
    p.el.style.height = Math.round(base.height * sc) + 'px';
    p.rendered = 0;
  }
  $('z-label').textContent = fa(Math.round(state.zoom * 100)) + '٪';
}

/* lazy rendering: only pages near the viewport get a canvas bitmap */
let io;
function observe() {
  io && io.disconnect();
  io = new IntersectionObserver((ents) => {
    for (const e of ents) if (e.isIntersecting) renderPage(state.pages[+e.target.dataset.page - 1]).catch((err) => console.warn(err));
  }, { root: $('viewport'), rootMargin: '400px 0px', threshold: 0 });
  state.pages.forEach((p) => io.observe(p.el));
}

/* current page = the page under a line 35% down the viewport (works for pages taller than the screen too) */
function updateCurrent() {
  if (!state.pages.length || state.paged) return;
  const vp = $('viewport');
  const probe = vp.scrollTop + vp.clientHeight * 0.35;
  let n = 1;
  for (const p of state.pages) { if (p.el.offsetTop <= probe) n = p.n; else break; }
  if (vp.scrollTop > 0 && vp.scrollTop + vp.clientHeight >= vp.scrollHeight - 2) n = state.pages.length;
  setCurrent(n);
}
let scrollRaf = 0;
$('viewport').addEventListener('scroll', () => {
  if (!scrollRaf) scrollRaf = requestAnimationFrame(() => { scrollRaf = 0; updateCurrent(); });
}, { passive: true });

let progT = 0;
function setCurrent(n) {
  if (n === state.current) return;
  state.current = n;
  $('page-label').textContent = `صفحه ${fa(n)} از ${fa(state.count)}` + (SAMPLE ? ' · نمونه رایگان' : '');
  $('prog').style.width = (n / state.count) * 100 + '%';
  const se = document.querySelector('.sample-end');
  if (se) se.classList.toggle('end', n >= state.count);
  // tell the host (progress sync), debounced so fast scrolling does not flood the bridge
  clearTimeout(progT);
  progT = setTimeout(() => post({ type: 'hk-reader-progress', page: state.current, pages: state.count }), 400);
}

async function renderPage(p) {
  const sc = state.fit * state.zoom;
  if (!p || p.rendered === sc) return;
  p.rendered = sc;
  if (p.task) { try { p.task.cancel(); } catch {} p.task = null; } // a zoom change while drawing: one render per canvas
  const page = await state.pdf.getPage(p.n);
  if (p.rendered !== sc) return;
  p.vp1 = page.getViewport({ scale: 1 });
  const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
  const vp = page.getViewport({ scale: sc * dpr });
  const canvas = p.el.querySelector('canvas');
  canvas.width = Math.floor(vp.width); canvas.height = Math.floor(vp.height);
  const ctx = canvas.getContext('2d');
  const task = (p.task = page.render({ canvasContext: ctx, viewport: vp }));
  try { await task.promise; } catch (e) { if (e && e.name === 'RenderingCancelledException') return; throw e; } finally { if (p.task === task) p.task = null; }
  watermark(ctx, canvas.width, canvas.height, dpr * sc); // every bitmap that was drawn carries the watermark
  if (p.rendered !== sc) return;
  if (!p.text) p.text = await extractLines(page, p.vp1);
  drawHl(p);
}

/* Burned into the pixels: every screenshot or photo of the screen carries the buyer's identity.
   Three times down the page (upper, middle, lower): enough to mark any crop, few enough not to disturb reading. */
function watermark(ctx, w, h, k) {
  const L = state.lic;
  const line = `${L.userId} · ${L.phone} · هایپر کتاب`;
  ctx.save();
  ctx.globalAlpha = 0.08;
  ctx.fillStyle = '#1F1F24';
  ctx.font = `700 ${13 * k}px HK, sans-serif`;
  ctx.textAlign = 'center';
  for (const at of [0.22, 0.5, 0.78]) {
    ctx.save();
    ctx.translate(w / 2, h * at);
    ctx.rotate(-28 * Math.PI / 180);
    ctx.fillText(line, 0, 0);
    ctx.restore();
  }
  ctx.restore();
  ctx.save();
  ctx.globalAlpha = 0.38;
  ctx.fillStyle = '#62646C';
  ctx.font = `400 ${7.5 * k}px HK, sans-serif`;
  ctx.textAlign = 'center';
  ctx.fillText([`نسخه شخصی ${L.userId}`, L.orderId ? `سفارش ${L.orderId}` : null, nowFa()].filter(Boolean).join(' · '), w / 2, h - 10 * k); // a gift from an admin has no order
  ctx.restore();
}

/* Arabic-script presentation forms → [base letter, form, joins both ways]; form 0 isolated, 1 final, 2 initial, 3 medial.
   Built from NFKC: a letter's forms are consecutive code points with the same base, in that order (4 for letters that
   join both ways, 2 for those like ا د ر و that only join the letter before). Many Persian PDFs map their glyphs to
   these forms, and they keep what the base letters lose: where a word stops joining — the half-space (ZWNJ). */
const PRES = new Map(), DUAL = new Set();
for (const [from, to] of [[0xfb50, 0xfbff], [0xfe80, 0xfefc]]) {
  for (let c = from; c <= to;) {
    const base = String.fromCharCode(c).normalize('NFKC');
    let n = 1;
    while (c + n <= to && String.fromCharCode(c + n).normalize('NFKC') === base) n++;
    if ((n === 2 || n === 4) && /^[\u0620-\u06ff]+$/.test(base)) {
      for (let i = 0; i < n; i++) PRES.set(c + i, [base, i, n === 4]);
      if (n === 4 && base.length === 1) DUAL.add(base);
    }
    c += n;
  }
}
const isLetter = (k) => PRES.has(k) || (k >= 0x620 && k <= 0x64a) || (k >= 0x66e && k <= 0x6d3) || (k >= 0x6fa && k <= 0x6ff);
const isMark = (k) => (k >= 0x64b && k <= 0x65f) || k === 0x670 || (k >= 0x6d6 && k <= 0x6ed) || (k >= 0xfe70 && k <= 0xfe7f && k !== 0xfe74);
/* does this letter (code point) visibly join the next one? true / false, or null when the PDF only gave a base letter */
function joinsNext(k) {
  const f = PRES.get(k);
  return f ? f[1] >= 2 : null;
}
/* the last letter of a string, skipping diacritics */
function lastLetter(str) {
  for (let i = str.length - 1; i >= 0; i--) { const k = str.charCodeAt(i); if (isMark(k)) continue; return isLetter(k) ? k : 0; }
  return 0;
}
/* put back the half-spaces. Each letter's shape says whether it joins the letter before (starts = false) and the one
   after (stops = false). A letter that joins both ways but stops, followed by a letter, is a word that stopped joining
   there: a half-space. On pages drawn with presentation forms, a plain letter where nothing joins it from before is its
   isolated shape (that is how Chrome-made PDFs map it). Not between ل and ا: the لا ligature is often mapped as two
   plain letters. */
const ALEFS = '\u0622\u0623\u0625\u0627';
function halfSpaces(str, plainIsIsolated = false) {
  let out = '', prev = null; // prev: { ch, dual, stops }
  for (const ch of str) {
    const k = ch.codePointAt(0);
    if (isMark(k)) { out += ch; continue; }
    if (!isLetter(k)) { out += ch; prev = null; continue; }
    const f = PRES.get(k);
    const dual = f ? f[2] : DUAL.has(ch);
    let starts, stops;
    if (f) { starts = f[1] === 0 || f[1] === 2; stops = f[1] <= 1; }
    else if (plainIsIsolated && (!prev || prev.stops === true)) { starts = true; stops = true; }
    else { starts = null; stops = null; }
    if (!dual) stops = true; // ا د ذ ر ز ژ و … never join the next letter
    if (prev && prev.dual && starts !== false && (prev.stops === true || starts === true)
        && !(prev.ch === '\u0644' && !prev.pres && !f && ALEFS.includes(ch))) out += '\u200c';
    out += ch;
    prev = { ch, dual, stops, pres: !!f };
  }
  return out;
}
/* Right-to-left lines: a PDF draws glyphs in the order they are seen, so the pieces of a line, read right to left, are
   in reading order for Persian but backwards for English words and numbers inside it — those runs are turned back.
   A wide gap parts table cells, which keep their right-to-left order. */
const ARABIC_LETTER = /[\u060c\u061b\u061f\u0620-\u064a\u066e-\u06d3\u06fa-\u06ff\ufb50-\ufdff\ufe80-\ufefc]/; // and ، ؛ ؟
function kind(t) {
  if (t.sp) return 'N';
  if (ARABIC_LETTER.test(t.s)) return 'R';
  if (/[A-Za-z]/.test(t.s)) return 'L';
  if (/^[0-9\u0660-\u0669\u06f0-\u06f9]+$/.test(t.s)) return 'D';
  if (/^[.,/:\u066b\u066c]$/.test(t.s)) return 'S'; // one separator inside a number: ۱۴۰۵/۰۹/۲۱
  return 'N';
}
function toLogical(group) {
  const out = group.map((t) => ({ t, k: kind(t), ltr: false }));
  if (!out.some((r) => r.k === 'R')) { out.forEach((r) => (r.ltr = true)); return out.reverse(); } // no Persian: left to right
  const turn = (i, j) => { const run = out.slice(i, j + 1).reverse(); run.forEach((r) => (r.ltr = true)); out.splice(i, run.length, ...run); };
  for (let i = 0; i < out.length; i++) { // English: from a Latin piece to the last one before Persian comes back
    if (out[i].k !== 'L') continue;
    let end = i;
    for (let j = i + 1; j < out.length && out[j].k !== 'R'; j++) if (out[j].k === 'L') end = j;
    turn(i, end); i = end;
  }
  for (let i = 0; i < out.length; i++) { // numbers drawn digit by digit
    if (out[i].k !== 'D' || out[i].ltr) continue;
    let end = i;
    while (true) {
      if (out[end + 1]?.k === 'D' && !out[end + 1].ltr) end += 1;
      else if (out[end + 1]?.k === 'S' && out[end + 2]?.k === 'D' && !out[end + 2].ltr) end += 2;
      else break;
    }
    if (end > i) turn(i, end);
    i = end;
  }
  return out;
}
/* one line's pieces (right to left) → pieces in reading order. A space where the PDF has a space glyph, or a gap of a
   tenth of the font size — but never right after a letter drawn joined to the next one. */
const GAP = 0.1, CELL = 1.5, SPACE = { sp: true, s: ' ' };
function arrange(items) {
  const groups = [[]];
  let prev = null;
  for (const it of items) {
    const gap = prev && !it.sp && !prev.sp ? prev.x - (it.x + it.w) : 0;
    if (gap > it.h * CELL) groups.push([]);
    else if (gap > it.h * GAP && joinsNext(lastLetter(prev.s)) !== true) groups.at(-1).push(SPACE);
    groups.at(-1).push(it);
    prev = it;
  }
  return groups.flatMap((g, i) => (i ? [{ t: SPACE, k: 'N', ltr: false }] : []).concat(toLogical(g)));
}
/* Brackets: pdf.js does not mirror what it reads right to left, and PDFs differ — some map the glyph drawn at the start
   of «…» or (…) to the opening character, others to the closing one. A page's own pairs tell which: +1 when they come
   out closing-first. */
const PAIRS = ['()', '[]', '{}', '\u00ab\u00bb', '\u2039\u203a'];
const MIRROR = Object.fromEntries(PAIRS.flatMap(([a, b]) => [[a, b], [b, a]]));
function bracketVote(arranged) {
  const txt = arranged.filter((r) => !r.ltr && !r.t.sp).map((r) => r.t.s).join('');
  let vote = 0;
  for (const [a, b] of PAIRS) { const i = txt.indexOf(a), j = txt.indexOf(b); if (i >= 0 && j >= 0) vote += j < i ? 1 : -1; }
  return vote;
}
/* pieces → the line's text: brackets the right way round, half-spaces back, plain letters, no stretching kashida */
function render(arranged, mirror, plainIsIsolated = false) {
  const out = arranged.map((r) => (r.t.sp ? ' ' : mirror && !r.ltr ? r.t.s.replace(/[()[\]{}<>\u00ab\u00bb\u2039\u203a]/g, (c) => MIRROR[c] || c) : r.t.s)).join('');
  return halfSpaces(out, plainIsIsolated).normalize('NFKC')
    .replace(/\u0640/g, '') // kashida only stretched the printed line
    .replace(/\s+/g, ' ')
    .replace(/ ([\u064b-\u065f\u0670])/g, '$1') // a vowel mark sits on the letter before it
    .replace(/ ?\u200c+ ?/g, (m) => (m.includes(' ') ? ' ' : '\u200c'))
    .trim();
}
const joinItems = (items, mirror = false, plainIsIsolated = false) => render(arrange(items), mirror, plainIsIsolated);

/* pdf.js glyph items → RTL lines (used for highlight geometry, quotes and text mode) */
async function extractLines(page, vp) {
  // raw text: pdf.js would turn the presentation forms into plain letters, and the half-spaces with them
  const tc = await page.getTextContent({ disableNormalization: true });
  const items = [];
  for (const it of tc.items) {
    if (!it.str) continue;
    if (state.paged && STAMP_TEXT.test(it.str.normalize('NFKC'))) continue; // the server's stamp is not part of the book's text
    const [, , c, d, e, f] = it.transform;
    const hgt = Math.hypot(c, d);
    const sp = !it.str.trim(); // a space glyph: where the words break (kept as a marker, not as text)
    items.push({ s: it.str, sp, x: e, y: vp.height - f, w: it.width, h: hgt || (sp ? 0 : 1) });
  }
  const lines = [];
  for (const it of items) {
    if (it.sp) continue;
    let L = lines.find((l) => Math.abs(l.y - it.y) < it.h * 0.35);
    if (!L) { L = { y: it.y, h: it.h, items: [] }; lines.push(L); }
    L.items.push(it);
  }
  for (const it of items) { // space glyphs go on the line they sit on, between the words they part
    if (!it.sp) continue;
    const L = lines.find((l) => Math.abs(l.y - it.y) < l.h * 0.35);
    if (L) L.items.push({ ...it, h: L.h });
  }
  lines.sort((a, b) => a.y - b.y);
  for (const L of lines) L.items.sort((a, b) => b.x - a.x || a.sp - b.sp);
  const arranged = lines.map((L) => arrange(L.items));
  const mirror = arranged.reduce((n, a) => n + bracketVote(a), 0) > 0; // decided once for the page
  // presentation forms for a good part of the letters: the plain ones are the isolated shapes
  let pres = 0, plain = 0;
  for (const it of items) for (const ch of it.s) { const k = ch.codePointAt(0); if (PRES.has(k)) pres++; else if (isLetter(k)) plain++; }
  const plainIsIsolated = pres > 0.3 * (pres + plain);
  lines.forEach((L, i) => {
    L.text = render(arranged[i], mirror, plainIsIsolated);
    L.mirror = mirror; L.plainIsIsolated = plainIsIsolated;
    const ink = L.items.filter((it) => !it.sp);
    L.x0 = Math.min(...ink.map((it) => it.x)); L.x1 = Math.max(...ink.map((it) => it.x + it.w));
  });
  return lines;
}

/* ---------------- highlights ---------------- */
function drawHl(p) {
  if (!p) return;
  const layer = p.el.querySelector('.hl-layer');
  layer.innerHTML = '';
  for (const h of state.hl.filter((x) => x.page === p.n)) {
    for (const r of h.rects) {
      const d = document.createElement('div');
      d.className = 'hl' + (h.note ? ' noted' : '');
      Object.assign(d.style, { left: r.x * 100 + '%', top: r.y * 100 + '%', width: r.w * 100 + '%', height: r.h * 100 + '%', background: h.color });
      d.onclick = (e) => { if (state.hlMode) return; e.stopPropagation(); openMenu(e.clientY, { existing: h }); };
      layer.appendChild(d);
    }
  }
}

function bindSelection(el) {
  let start = null, box = null;
  const norm = (e) => { const r = el.getBoundingClientRect(); return { x: (e.clientX - r.left) / r.width, y: (e.clientY - r.top) / r.height, cy: e.clientY }; };
  el.addEventListener('pointerdown', (e) => {
    if (!state.hlMode) return;
    e.preventDefault();
    el.setPointerCapture(e.pointerId);
    start = norm(e);
    box = document.createElement('div'); box.className = 'selbox';
    el.querySelector('.sel-layer').appendChild(box);
  });
  el.addEventListener('pointermove', (e) => {
    if (!start) return;
    const c = norm(e);
    Object.assign(box.style, { left: Math.min(start.x, c.x) * 100 + '%', top: Math.min(start.y, c.y) * 100 + '%', width: Math.abs(c.x - start.x) * 100 + '%', height: Math.abs(c.y - start.y) * 100 + '%' });
  });
  el.addEventListener('pointerup', (e) => {
    if (!start) return;
    const c = norm(e), a = start; start = null;
    const n = +el.dataset.page; // web book view: the same element shows other pages as the book turns
    const p = state.pages[n - 1];
    el.querySelector('.sel-layer').innerHTML = '';
    if (!p.text || !p.vp1) return;
    const W = p.vp1.width, H = p.vp1.height;
    const R = { x0: Math.min(a.x, c.x) * W, x1: Math.max(a.x, c.x) * W, y0: Math.min(a.y, c.y) * H, y1: Math.max(a.y, c.y) * H };
    if (R.y1 - R.y0 < 3) { R.y0 -= 6; R.y1 += 6; }
    const rects = [], quote = [];
    for (const L of p.text) {
      const top = L.y - L.h * 0.85, bot = L.y + L.h * 0.3;
      if (bot < R.y0 || top > R.y1) continue;
      const sel = L.items.filter((i) => i.x + i.w > R.x0 && i.x < R.x1);
      const ink = sel.filter((i) => !i.sp);
      if (!ink.length) continue;
      const x0 = Math.min(...ink.map((i) => i.x)), x1 = Math.max(...ink.map((i) => i.x + i.w));
      rects.push({ x: x0 / W, y: top / H, w: (x1 - x0) / W, h: (bot - top) / H });
      quote.push(joinItems(sel, L.mirror, L.plainIsIsolated));
    }
    if (!rects.length) { toast('روی خطوط متن انگشت بکشید'); return; }
    const sl = el.querySelector('.sel-layer');
    for (const r of rects) { const d = document.createElement('div'); d.className = 'selline'; Object.assign(d.style, { left: r.x * 100 + '%', top: r.y * 100 + '%', width: r.w * 100 + '%', height: r.h * 100 + '%' }); sl.appendChild(d); }
    openMenu(e.clientY, { draft: { id: Date.now().toString(36), page: n, rects, quote: quote.join(' '), color: '#FCE38A', note: '', at: Date.now() } });
  });
}

let menuCtx = null;
function openMenu(y, ctx) {
  menuCtx = ctx;
  const m = $('hl-menu');
  m.hidden = false;
  const h = m.offsetHeight;
  m.style.top = Math.max(70, Math.min(window.innerHeight - h - 130, y - h - 24)) + 'px';
  $('m-del').hidden = !ctx.existing;
  m.querySelectorAll('.sw').forEach((b) => (b.style.borderColor = (ctx.existing && ctx.existing.color === b.dataset.c) ? '#fff' : 'rgba(255,255,255,.3)'));
}
function closeMenu() { $('hl-menu').hidden = true; menuCtx = null; document.querySelectorAll('.sel-layer').forEach((l) => (l.innerHTML = '')); }
function commit(h) {
  const i = state.hl.findIndex((x) => x.id === h.id);
  if (i >= 0) state.hl[i] = h; else state.hl.push(h);
  saveHl(); drawHl(state.pages[h.page - 1]);
}
$('hl-menu').querySelectorAll('.sw').forEach((b) => b.addEventListener('click', () => {
  if (!menuCtx) return;
  const h = menuCtx.existing || menuCtx.draft;
  h.color = b.dataset.c; commit(h); closeMenu(); toast('هایلایت ذخیره شد');
}));
$('m-note').onclick = () => { const h = menuCtx && (menuCtx.existing || menuCtx.draft); if (!h) return; closeMenu(); openNote(h); };
$('m-del').onclick = () => { const h = menuCtx && menuCtx.existing; if (!h) return; state.hl = state.hl.filter((x) => x.id !== h.id); saveHl(); drawHl(state.pages[h.page - 1]); closeMenu(); toast('حذف شد'); };
$('m-copy').onclick = () => { state.blocked++; toast('کپی متن برای این کتاب غیرفعال است'); };
$('m-cancel').onclick = closeMenu;

let noteFor = null;
function openNote(h) { noteFor = h; $('n-quote').textContent = '«' + h.quote + '»'; $('n-text').value = h.note || ''; $('note-sheet').hidden = false; setTimeout(() => $('n-text').focus(), 50); }
$('n-cancel').onclick = () => { $('note-sheet').hidden = true; noteFor = null; };
$('n-save').onclick = () => { if (!noteFor) return; noteFor.note = $('n-text').value.trim(); commit(noteFor); $('note-sheet').hidden = true; noteFor = null; toast('یادداشت ذخیره شد'); };

function renderNotes() {
  const box = $('notes-list');
  box.innerHTML = '';
  const list = state.hl.filter((h) => h.page <= (state.count || Infinity)).sort((a, b) => a.page - b.page);
  if (!list.length) { box.innerHTML = '<div class="empty">هنوز هایلایتی ندارید. ابزار «هایلایت» را بزنید و روی متن انگشت بکشید.</div>'; return; }
  for (const h of list) {
    const b = document.createElement('button');
    b.className = 'note-item';
    b.innerHTML = `<span class="bar-c" style="background:${h.color}"></span><span style="flex:1"><span class="meta">صفحه ${fa(h.page)}</span><br>«${escapeHtml(h.quote)}»${h.note ? `<div class="nt">${escapeHtml(h.note)}</div>` : ''}</span>`;
    b.onclick = () => { $('notes-panel').hidden = true; goTo(h.page, true); };
    box.appendChild(b);
  }
}
const escapeHtml = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

/* ---------------- tools ---------------- */
const ZOOMS = [0.8, 1, 1.25, 1.5, 1.75, 2];
function zoom(dir) {
  if (!state.pdf && !state.paged) return;
  const i = Math.max(0, Math.min(ZOOMS.length - 1, ZOOMS.indexOf(state.zoom) + dir));
  if (ZOOMS[i] === state.zoom) return;
  if (state.paged) { state.zoom = ZOOMS[i]; relayoutBook(); return; }
  const vp = $('viewport'), ratio = vp.scrollTop / Math.max(1, vp.scrollHeight);
  state.zoom = ZOOMS[i];
  state.pdf.getPage(1).then((pg) => { layoutPages(pg.getViewport({ scale: 1 })); vp.scrollTop = ratio * vp.scrollHeight; observe(); });
}
$('z-in').onclick = () => zoom(1);
$('z-out').onclick = () => zoom(-1);
$('t-hl').onclick = () => {
  state.hlMode = !state.hlMode;
  $('t-hl').setAttribute('aria-pressed', String(state.hlMode));
  state.pages.forEach((p) => p.el.classList.toggle('hlmode', state.hlMode));
  $('hint').hidden = !state.hlMode;
};
function openSheet(id) { closeMenu(); document.querySelectorAll('.sheet').forEach((s) => (s.hidden = s.id !== id)); }
$('btn-notes').onclick = () => { renderNotes(); openSheet('notes-panel'); };
document.querySelectorAll('.close-sheet').forEach((b) => (b.onclick = () => (b.closest('.sheet').hidden = true)));
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Escape') return;
  if (!$('hl-menu').hidden) closeMenu();
  else if ([...document.querySelectorAll('.sheet')].some((s) => !s.hidden)) document.querySelectorAll('.sheet').forEach((s) => (s.hidden = true));
  else if (!$('text-mode').hidden) $('text-mode').hidden = true;
});
$('btn-close').onclick = () => { post({ type: 'hk-reader-close' }); if (!hasHost()) history.back(); };

/* text mode: reflowed text with font size + themes */
const TM = { fs: 18, theme: 'light' };
const THEMES = { light: ['#fff', '#1E1E22'], sepia: ['#F7F1E3', '#2B2118'], gray: ['#E4E4E8', '#1E1E22'], dark: ['#141418', '#D9D6CF'] };
async function openText() {
  if (!state.pdf || !state.lic) return;
  if (!state.lic.allowTextMode) { toast('ناشر حالت متنی را برای این کتاب غیرفعال کرده'); return; }
  const body = $('tm-body');
  body.innerHTML = '<div class="empty">در حال بازچینی متن…</div>';
  $('text-mode').hidden = false;
  applyTm();
  for (const p of state.pages) { // state.pages is already limited to the sample pages in sample mode
    if (!p.text) { const pg = await state.pdf.getPage(p.n); p.vp1 = pg.getViewport({ scale: 1 }); p.text = await extractLines(pg, p.vp1); }
  }
  // body text size = the line height carrying most of the text; clearly bigger lines are headings
  const sizes = {};
  for (const p of state.pages) for (const L of p.text) sizes[Math.round(L.h * 2) / 2] = (sizes[Math.round(L.h * 2) / 2] || 0) + L.text.length;
  const bodyH = +Object.keys(sizes).sort((a, b) => sizes[b] - sizes[a])[0] || 12;
  let html = '';
  for (const p of state.pages) {
    if (!p.text.length) continue;
    html += `<div class="pg" id="tm-p${p.n}">صفحه ${fa(p.n)}</div>`;
    let para = '', prevY = null, prevH = 0;
    const flush = () => { if (para.trim()) html += `<p>${escapeHtml(para.trim())}</p>`; para = ''; };
    for (const L of p.text) {
      if (L.h > bodyH * 1.2) { flush(); html += `<h2>${escapeHtml(L.text)}</h2>`; prevY = L.y; prevH = L.h; continue; }
      if (prevY !== null && L.y - prevY > prevH * 2.6) flush();
      para += (para ? ' ' : '') + L.text;
      prevY = L.y; prevH = L.h;
      if (L.x0 > p.vp1.width * 0.45) flush();
    }
    flush();
  }
  if (SAMPLE) html += `<div class="tm-sample"><b>پایان نمونه رایگان</b><span>برای خواندن ادامه کتاب، نسخه الکترونیک را بخرید.</span><button class="se-buy" type="button">خرید کتاب</button></div>`;
  body.innerHTML = html;
  const at = $('tm-p' + state.current);
  body.scrollTop = at && state.current > 1 ? at.offsetTop - body.offsetTop : 0;
}
function applyTm() {
  const t = THEMES[TM.theme], el = $('text-mode');
  el.style.setProperty('--tm-bg', t[0]); el.style.setProperty('--tm-fg', t[1]); el.style.setProperty('--tm-fs', TM.fs + 'px');
  $('tm-bar').style.width = ((TM.fs - 14) / 12) * 100 + '%';
  $('tm-size').textContent = 'اندازه متن: ' + fa(TM.fs);
  document.querySelectorAll('.themes button').forEach((b) => b.classList.toggle('on', b.dataset.t === TM.theme));
}
$('t-text').onclick = openText;
$('tm-close').onclick = () => ($('text-mode').hidden = true);
$('tm-minus').onclick = () => { TM.fs = Math.max(14, TM.fs - 1); applyTm(); };
$('tm-plus').onclick = () => { TM.fs = Math.min(26, TM.fs + 1); applyTm(); };
document.querySelectorAll('.themes button').forEach((b) => (b.onclick = () => { TM.theme = b.dataset.t; applyTm(); }));

/* ---------------- anti-theft guards ---------------- */
function block(why) { state.blocked++; toast(why); }
document.addEventListener('contextmenu', (e) => { if (e.target.tagName === 'TEXTAREA') return; e.preventDefault(); block('منوی کپی و ذخیره غیرفعال است'); });
document.addEventListener('dragstart', (e) => e.preventDefault());
document.addEventListener('copy', (e) => { if (e.target.tagName !== 'TEXTAREA') { e.preventDefault(); block('کپی متن کتاب مجاز نیست'); } });
document.addEventListener('keydown', (e) => {
  const k = (e.key || '').toLowerCase();
  if ((e.ctrlKey || e.metaKey) && ['s', 'p', 'c', 'a', 'u'].includes(k) && e.target.tagName !== 'TEXTAREA') { e.preventDefault(); block('این میانبر برای کتاب غیرفعال است'); }
  if (k === 'printscreen') { shield(true, 'اسکرین‌شات ثبت شد؛ واترمارک کاربر روی تصویر است'); setTimeout(() => shield(false), 1500); }
});
function shield(on, why) { $('shield').hidden = !on; if (why) $('shield-why').textContent = why; }
document.addEventListener('visibilitychange', () => shield(document.visibilityState !== 'visible', 'اپ به پس‌زمینه رفت؛ در پیش‌نمایش برنامه‌ها متنی دیده نمی‌شود'));
window.addEventListener('pagehide', () => shield(true));
window.addEventListener('pageshow', () => shield(false)); // back/forward cache: do not stay covered
window.addEventListener('beforeprint', () => { state.blocked++; shield(true, 'چاپ این کتاب مجاز نیست'); });
window.addEventListener('afterprint', () => shield(false));

/* ---------------- web: page by page, as a book ---------------- */
// The web app never gets a key or the book's file. The host fetches one page at a time from the server
// (GET /pages/{book}/{n}): a vector PDF of its own, stamped with the reader's account id and phone across the page
// and the order along its foot. The pages are shown as a book that turns right-to-left — two pages side by side on
// wide screens (the first page alone, like a cover), one on phones — by swipe, tap on the page edges, the arrow
// buttons or the keyboard. Nothing is kept for offline reading.
const STAMP_TEXT = /HK-\d|hyperketab\.com|Personal copy|Free sample|^\s*09\d{9}\s*$/;
const STD_FONTS = new URL('./standard_fonts/', import.meta.url).href; // the stamp uses Helvetica (not embedded)
const DOCS_MAX = 12, CANVAS_MAX = 8;
const book = { spread: false, idx: -1, shown: [], w: 0, h: 0, ref: null, busy: false, pending: null, docs: new Map(), canv: new Map(), slots: [], worker: null };

async function openPaged(lic) {
  state.paged = true;
  state.count = Math.max(1, lic.pageCount | 0);
  state.pages = Array.from({ length: state.count }, (_, i) => ({ n: i + 1, el: null, rendered: 0, vp1: null, text: null, task: null }));
  state.sec = { fetched: 0, bytes: 0 };
  book.worker = new pdfjs.PDFWorker();
  document.body.classList.add('paged');
  $('t-text').hidden = true; // the text is not sent as text: only the stamped pages
  $('loading-text').textContent = 'دریافت صفحه‌ها…';
  await document.fonts.load('700 14px HK').catch(() => {});

  const start = Math.min(START_PAGE, state.count);
  const first = await (await pageDoc(start)).getPage(1);
  book.ref = first.getViewport({ scale: 1 });
  $('loading').remove();
  buildBook();
  layoutBook();
  await show(spreadOf(start), 0, true);
  document.body.classList.add('ready');
  post({ type: 'hk-reader-ready', pages: state.count });
}

/* the book's spreads: 0 = [1], k = [2k, 2k+1] with two pages side by side; k = [k+1] with one */
const spreadOf = (n) => (book.spread ? Math.floor(n / 2) : n - 1);
const pagesOf = (i) => (!book.spread ? [i + 1] : i === 0 ? [1] : [2 * i, 2 * i + 1].filter((n) => n <= state.count));
const lastSpread = () => spreadOf(state.count);

/* One page as a pdf.js document, from the host; the most recent ones are kept in memory only. */
function pageDoc(n) {
  let p = book.docs.get(n);
  if (p) { book.docs.delete(n); book.docs.set(n, p); return p; }
  p = (async () => {
    const got = await askHost('page', n);
    const data = typeof got === 'string' ? b64ToBytes(got) : new Uint8Array(got); // ArrayBuffer from the PWA; base64 over a text bridge
    if (data.byteLength < 8) throw new Error('صفحه از سرور دریافت نشد.');
    state.sec.fetched++; state.sec.bytes += data.byteLength;
    return pdfjs.getDocument({
      data, worker: book.worker, isEvalSupported: false, disableAutoFetch: true, disableFontFace: true,
      useSystemFonts: false, standardFontDataUrl: STD_FONTS,
    }).promise;
  })();
  p.catch(() => book.docs.get(n) === p && book.docs.delete(n)); // a failed page is asked for again next time
  book.docs.set(n, p);
  for (const [k, old] of book.docs) {
    if (book.docs.size <= DOCS_MAX) break;
    if (k === n || book.shown.includes(k)) continue;
    book.docs.delete(k);
    old.then((d) => d.destroy()).catch(() => {});
  }
  return p;
}

/* Page n drawn for the current size (cached while the size stays the same). */
async function pageCanvas(n) {
  const key = `${book.w}x${book.h}@${state.zoom}`;
  const hit = book.canv.get(n);
  if (hit && hit.key === key) { book.canv.delete(n); book.canv.set(n, hit); return hit.canvas; }
  const page = await (await pageDoc(n)).getPage(1);
  const vp1 = page.getViewport({ scale: 1 });
  const k = Math.min(book.w / vp1.width, book.h / vp1.height) * state.zoom; // another page size: fitted into the same box
  const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
  const vp = page.getViewport({ scale: k * dpr });
  const c = document.createElement('canvas');
  c.width = Math.floor(vp.width); c.height = Math.floor(vp.height);
  c.style.width = vp1.width * k + 'px'; c.style.height = vp1.height * k + 'px';
  c.setAttribute('aria-hidden', 'true');
  await page.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise;
  const p = state.pages[n - 1];
  p.vp1 = vp1;
  if (!p.text) p.text = await extractLines(page, vp1).catch(() => []);
  book.canv.set(n, { key, canvas: c });
  for (const m of book.canv.keys()) {
    if (book.canv.size <= CANVAS_MAX) break;
    if (!book.shown.includes(m)) book.canv.delete(m);
  }
  return c;
}

function buildBook() {
  const wrap = $('pages');
  wrap.innerHTML = '';
  wrap.classList.add('book');
  book.slots = ['r', 'l'].map((side) => {
    const el = document.createElement('div');
    el.className = 'page ' + side;
    el.hidden = true;
    el.innerHTML = '<canvas aria-hidden="true"></canvas><div class="hl-layer"></div><div class="sel-layer"></div>';
    wrap.appendChild(el); // RTL row: the first slot is on the right
    bindSelection(el);
    return el;
  });
  const nav = (cls, label, path, fn) => {
    const b = document.createElement('button');
    b.className = 'nav ' + cls; b.type = 'button'; b.setAttribute('aria-label', label);
    b.innerHTML = `<svg viewBox="0 0 24 24"><path d="${path}"/></svg>`;
    b.onclick = fn;
    $('app').appendChild(b);
    return b;
  };
  book.next = nav('next', 'صفحه بعد', 'M15 6l-6 6 6 6', () => turn(1));
  book.prev = nav('prev', 'صفحه قبل', 'M9 6l6 6-6 6', () => turn(-1));
  if (SAMPLE) { const se = sampleEnd(); se.classList.add('float'); $('app').appendChild(se); }
  bindBookGestures();
}

/* Page size for the viewport: two pages side by side when the screen is wide. */
function layoutBook() {
  const vp = $('viewport');
  const W = Math.max(120, vp.clientWidth - 28), H = Math.max(160, vp.clientHeight - 28);
  book.spread = state.count > 2 && vp.clientWidth >= 760 && vp.clientWidth > vp.clientHeight * 1.1;
  const k = Math.min((book.spread ? W / 2 : W) / book.ref.width, H / book.ref.height);
  book.w = Math.floor(book.ref.width * k); book.h = Math.floor(book.ref.height * k);
  $('pages').classList.toggle('spread', book.spread);
  $('pages').style.touchAction = state.zoom > 1 ? 'pan-x pan-y pinch-zoom' : 'pan-y pinch-zoom';
  $('z-label').textContent = fa(Math.round(state.zoom * 100)) + '٪';
}
function relayoutBook() {
  if (!book.ref) return;
  layoutBook();
  const at = book.shown[0] || state.current || 1;
  book.idx = -1; book.shown = [];
  show(spreadOf(at), 0, true);
}
let resizeT = 0;
window.addEventListener('resize', () => { if (state.paged) { clearTimeout(resizeT); resizeT = setTimeout(relayoutBook, 180); } });

function showPage(n) { show(spreadOf(Math.max(1, Math.min(state.count, n))), 0); }
function turn(dir) {
  const target = (book.pending ? book.pending.i : book.idx) + dir;
  if (target > lastSpread()) { if (SAMPLE) { document.querySelector('.sample-end')?.classList.add('end'); toast('پایان نمونه رایگان'); } else toast('آخرین صفحه کتاب'); return; }
  if (target < 0) { toast('اولین صفحه کتاب'); return; }
  show(target, dir);
}

/* Shows spread i; dir ±1 turns the page (right-to-left book), 0 just puts it there. */
async function show(i, dir, instant) {
  i = Math.max(0, Math.min(lastSpread(), i));
  if (book.busy) { book.pending = { i, dir }; return; }
  if (i === book.idx && !instant) return;
  book.busy = true;
  const wrap = $('pages');
  const slow = setTimeout(() => wrap.classList.add('fetching'), 250);
  try {
    const to = pagesOf(i);
    const canv = await Promise.all(to.map(pageCanvas));
    clearTimeout(slow); wrap.classList.remove('fetching');
    if (instant || !book.shown.length || matchMedia('(prefers-reduced-motion: reduce)').matches) put(to, canv);
    else await animate(dir || (i > book.idx ? 1 : -1), to, canv);
    book.idx = i; book.shown = to;
    setCurrent(to[0]);
    $('page-label').textContent = 'صفحه ' + to.map(fa).join('–') + ` از ${fa(state.count)}` + (SAMPLE ? ' · نمونه رایگان' : '');
    $('prog').style.width = (to[to.length - 1] / state.count) * 100 + '%';
    const se = document.querySelector('.sample-end');
    if (se) se.classList.toggle('end', i >= lastSpread());
    book.next.disabled = i >= lastSpread() && !SAMPLE; book.prev.disabled = i <= 0;
    prefetch(i);
  } catch (e) {
    console.warn(e);
    toast(e && e.message ? e.message : 'دریافت صفحه ممکن نشد');
    if (!book.shown.length) throw e;
  } finally {
    clearTimeout(slow); wrap.classList.remove('fetching');
    book.busy = false;
    if (book.pending) { const q = book.pending; book.pending = null; show(q.i, q.dir); }
  }
}

/* the next spread drawn ahead, the previous one fetched: turning stays instant */
function prefetch(i) {
  clearTimeout(prefetch.t);
  prefetch.t = setTimeout(() => {
    if (i + 1 <= lastSpread()) pagesOf(i + 1).forEach((n) => pageCanvas(n).catch(() => {}));
    if (i - 1 >= 0) pagesOf(i - 1).forEach((n) => pageDoc(n).catch(() => {}));
  }, 120);
}

function put(pages, canv) {
  const [R, L] = book.slots;
  place(R, pages[0], canv[0]);
  if (pages.length > 1) place(L, pages[1], canv[1]); else { L.hidden = true; L.dataset.page = ''; }
  $('pages').classList.toggle('two', pages.length > 1);
}
function place(el, n, canvas) {
  if (canvas.parentNode && canvas.parentNode !== el) canvas = snap(canvas); // still on screen elsewhere
  const old = el.querySelector('canvas');
  if (!old) el.prepend(canvas); else if (old !== canvas) el.replaceChild(canvas, old);
  el.style.width = canvas.style.width; el.style.height = canvas.style.height;
  for (const p of state.pages) if (p.el === el) p.el = null;
  el.dataset.page = n; el.hidden = false;
  state.pages[n - 1].el = el;
  drawHl(state.pages[n - 1]);
}
function snap(canvas) {
  const c = document.createElement('canvas');
  c.width = canvas.width; c.height = canvas.height;
  c.style.width = canvas.style.width; c.style.height = canvas.style.height;
  c.setAttribute('aria-hidden', 'true');
  c.getContext('2d').drawImage(canvas, 0, 0);
  return c;
}

/* The turning leaf: next = the left page swings over the spine to the right, previous = the right page to the left.
   With one page on screen the page itself turns away and the new one is already under it. */
async function animate(dir, to, canv) {
  const [R, L] = book.slots;
  if (book.spread && book.shown.length === 2 && to.length === 2) {
    const from = dir > 0 ? L : R;
    const leaf = makeLeaf(from, snap(from.querySelector('canvas')), snap(dir > 0 ? canv[0] : canv[1]), dir > 0 ? 'right' : 'left');
    if (dir > 0) place(L, to[1], canv[1]); else place(R, to[0], canv[0]);
    await spin(leaf, 0, dir > 0 ? 180 : -180);
    if (dir > 0) place(R, to[0], canv[0]); else place(L, to[1], canv[1]);
    leaf.remove();
    return;
  }
  const from = dir > 0 && book.shown.length === 2 ? L : R;
  const leaf = makeLeaf(from, snap(from.querySelector('canvas')), null, dir > 0 ? 'right' : 'left');
  put(to, canv);
  await spin(leaf, 0, dir > 0 ? 180 : -180);
  leaf.remove();
}
function makeLeaf(el, front, back, hinge) {
  const leaf = document.createElement('div');
  leaf.className = 'leaf';
  Object.assign(leaf.style, { left: el.offsetLeft + 'px', top: el.offsetTop + 'px', width: el.offsetWidth + 'px', height: el.offsetHeight + 'px', transformOrigin: hinge + ' center' });
  for (const [cls, c] of [['front', front], ['back', back]]) {
    if (!c) continue;
    const face = document.createElement('div');
    face.className = 'face ' + cls;
    face.append(c, Object.assign(document.createElement('i'), { className: 'shade' }));
    leaf.appendChild(face);
  }
  $('pages').appendChild(leaf);
  return leaf;
}
function spin(leaf, a, b) {
  const t = { duration: 560, easing: 'cubic-bezier(.45,.05,.3,1)', fill: 'forwards' };
  const shades = leaf.querySelectorAll('.shade');
  shades[0]?.animate([{ opacity: 0 }, { opacity: 0.35 }], t);
  shades[1]?.animate([{ opacity: 0.35 }, { opacity: 0 }], t);
  return leaf.animate([{ transform: `rotateY(${a}deg)` }, { transform: `rotateY(${b}deg)` }], t).finished.catch(() => {});
}

/* swipe (finger to the right = next page, as in a Persian book), tap near an edge, keyboard */
function bindBookGestures() {
  const vp = $('viewport');
  let down = null;
  vp.addEventListener('pointerdown', (e) => {
    if (state.hlMode || e.button > 0 || (e.target.closest && e.target.closest('.hl, button'))) return;
    down = { x: e.clientX, y: e.clientY, t: Date.now() };
  });
  vp.addEventListener('pointercancel', () => { down = null; });
  vp.addEventListener('pointerup', (e) => {
    if (!down) return;
    const d = down; down = null;
    const dx = e.clientX - d.x, dy = e.clientY - d.y;
    if (state.zoom === 1 && Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.3) { turn(dx > 0 ? 1 : -1); return; }
    if (Math.abs(dx) < 10 && Math.abs(dy) < 10 && Date.now() - d.t < 500) {
      const r = vp.getBoundingClientRect(), fx = (e.clientX - r.left) / r.width;
      if (fx < 0.28) turn(1); else if (fx > 0.72) turn(-1);
    }
  });
  document.addEventListener('keydown', (e) => {
    if (e.target.tagName === 'TEXTAREA' || e.ctrlKey || e.metaKey || e.altKey) return;
    if ([...document.querySelectorAll('.sheet')].some((s) => !s.hidden)) return;
    const k = e.key;
    if (k === 'ArrowLeft' || k === 'PageDown' || k === ' ') { e.preventDefault(); turn(1); }
    else if (k === 'ArrowRight' || k === 'PageUp') { e.preventDefault(); turn(-1); }
    else if (k === 'Home') show(0, -1);
    else if (k === 'End') show(lastSpread(), 1);
  });
}

if (!hasHost()) {
  // Opened directly (not inside the app): never load the licence or the book.
  const l = $('loading');
  if (l) l.innerHTML = '<b>این صفحه فقط داخل اپ هایپر کتاب باز می‌شود</b><span class="small">هایپر کتاب را از صفحه اصلی گوشی باز کنید و کتاب را از کتابخانه انتخاب کنید.</span>';
} else open().catch((e) => {
  post({ type: 'hk-reader-error', message: e && e.message ? e.message : String(e) });
  const l = $('loading');
  if (l) {
    l.innerHTML = `<b>باز کردن کتاب ممکن نشد</b><span class="small">${escapeHtml(e.message || String(e))}</span><button class="outline" id="retry">تلاش دوباره</button>`;
    $('retry').onclick = () => location.reload();
  }
  console.error(e);
});
