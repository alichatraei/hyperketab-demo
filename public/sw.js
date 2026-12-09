// Hyper Ketab PWA service worker.
// - Pages and unhashed files (index.html, manifest, reader/…): network first, cache only as the offline fallback —
//   so an installed app always starts the newest version after a deploy.
// - Content-hashed build files (static/…, assets/…): cache first (their URL changes whenever they change).
// - Pictures from other hosts (covers on the website, banners in the API's storage): cache first, see cachedImage().
// - Books: only the ENCRYPTED payload is ever cached (by the reader, in IndexedDB). Licence/key requests are never cached.
const SHELL = 'hk-shell-v3';
// One picture cache per week ('hk-img-<week>'): every picture is fetched again once a week, so a cached error page
// never sticks; last week's copy still shows while offline. At most MAX_IMAGES pictures per cache, oldest out first.
// The picture hosts send no CORS headers, so their responses are opaque and browsers count each one as several MB of
// the storage quota (shared with the reader's books): keep the cap small.
const IMAGES = 'hk-img-';
const MAX_IMAGES = 100;
const WEEK = 7 * 24 * 3600 * 1000;
const imageCache = (weeksAgo) => IMAGES + (Math.floor(Date.now() / WEEK) - weeksAgo);

self.addEventListener('install', () => { self.skipWaiting(); });

self.addEventListener('activate', (e) => e.waitUntil((async () => {
  // drop the caches of older versions (v1 served a stale index.html first); this week's and last week's pictures stay
  const keep = [SHELL, imageCache(0), imageCache(1)];
  const old = (await caches.keys()).filter((k) => !keep.includes(k));
  for (const k of old) await caches.delete(k);
  await self.clients.claim();
  // an update (not a first install): pages the old worker opened reload once onto the new version.
  // Not awaited: a reload's request waits until this worker is activated, so awaiting it here never finished.
  if (!old.some((k) => !k.startsWith(IMAGES))) return;
  const wins = await self.clients.matchAll({ type: 'window' });
  for (const w of wins) if ('navigate' in w) w.navigate(w.url).catch(() => {});
})()));

const hashed = (p) => /\/(static|assets)\//.test(p);

// A picture's URL changes when the picture does (WordPress uploads, the panels' uploads), so a cached copy is served
// without asking the network. Signed links (a ticket's attachment) are new on every load: never cached.
async function cachedImage(e) {
  const now = imageCache(0);
  const c = await caches.open(now);
  const hit = await c.match(e.request);
  if (hit) return hit;
  let r;
  try {
    r = await fetch(e.request);
  } catch (err) {
    const old = await caches.match(e.request, { cacheName: imageCache(1) }); // offline: last week's copy
    if (old) return old;
    throw err;
  }
  if (r.ok || r.type === 'opaque') {
    e.waitUntil((async () => {
      try {
        await c.put(e.request, r.clone());
        const keys = await c.keys();
        for (const k of keys.slice(0, Math.max(0, keys.length - MAX_IMAGES))) await c.delete(k);
        for (const k of await caches.keys()) if (k.startsWith(IMAGES) && k !== now && k !== imageCache(1)) await caches.delete(k);
      } catch (err) { /* storage full: the picture still shows, it just isn't kept */ }
    })());
  }
  return r;
}

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET') return;
  if (url.origin !== location.origin) {
    if (e.request.destination === 'image' && url.protocol === 'https:' && !url.searchParams.has('signature')) e.respondWith(cachedImage(e));
    return;
  }
  if (url.pathname.includes('/license/') || url.pathname.includes('/books/')) return; // network only

  if (hashed(url.pathname)) {
    e.respondWith(caches.open(SHELL).then(async (c) => {
      const hit = await c.match(e.request);
      if (hit) return hit;
      const r = await fetch(e.request);
      if (r.ok) c.put(e.request, r.clone());
      return r;
    }));
    return;
  }

  e.respondWith(caches.open(SHELL).then(async (c) => {
    try {
      const r = await fetch(e.request, { cache: 'no-cache' });
      if (r.ok) c.put(e.request, r.clone());
      return r;
    } catch (err) {
      const hit = await c.match(e.request, { ignoreSearch: e.request.mode === 'navigate' });
      if (hit) return hit;
      throw err;
    }
  }));
});

// «پیام‌های گروهی» from the admin panel (backend: Services/Push/PushSender.php): {title, body, data: {cid, link, id, cat}}.
// Every push is shown (browsers require it); open windows are told too, so the bell updates without a reload.
self.addEventListener('push', (e) => {
  let p = {};
  try { p = e.data ? e.data.json() : {}; } catch (err) { p = { body: e.data ? e.data.text() : '' }; }
  const title = p.title || 'هایپر کتاب';
  const body = p.body || '';
  const data = p.data && typeof p.data === 'object' ? p.data : {};
  e.waitUntil((async () => {
    await self.registration.showNotification(title, {
      body, data, dir: 'rtl', lang: 'fa',
      icon: 'app-icons/icon-192.png', badge: 'app-icons/badge-96.png',
      tag: data.cid ? `hk-c${data.cid}` : undefined,
    });
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of wins) w.postMessage({ type: 'hk-push', kind: 'received', title, body, data });
  })());
});

// A tap: bring the app forward and let it open the book/category, or start it on …/?push=<campaign>&link=…
self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const data = e.notification.data || {};
  e.waitUntil((async () => {
    const msg = { type: 'hk-push', kind: 'opened', title: e.notification.title, body: e.notification.body, data };
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const win = wins.find((w) => w.url.startsWith(self.registration.scope));
    if (win) {
      try { await win.focus(); } catch (err) {}
      win.postMessage(msg);
      return;
    }
    const q = new URLSearchParams({ push: data.cid ? String(data.cid) : '' });
    for (const k of ['link', 'id', 'cat']) if (data[k]) q.set(k, String(data[k]));
    await self.clients.openWindow(`${self.registration.scope}?${q}`);
  })());
});
