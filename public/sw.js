// Hyper Ketab PWA service worker.
// - Pages and unhashed files (index.html, manifest, reader/…): network first, cache only as the offline fallback —
//   so an installed app always starts the newest version after a deploy.
// - Content-hashed build files (static/…, assets/…): cache first (their URL changes whenever they change).
// - Books: only the ENCRYPTED payload is ever cached (by the reader, in IndexedDB). Licence/key requests are never cached.
const SHELL = 'hk-shell-v2';

self.addEventListener('install', () => { self.skipWaiting(); });

self.addEventListener('activate', (e) => e.waitUntil((async () => {
  // drop the caches of older versions (v1 served a stale index.html first)
  const old = (await caches.keys()).filter((k) => k !== SHELL);
  for (const k of old) await caches.delete(k);
  await self.clients.claim();
  // an update (not a first install): pages the old worker opened reload once onto the new version
  if (!old.length) return;
  const wins = await self.clients.matchAll({ type: 'window' });
  for (const w of wins) { try { if ('navigate' in w) await w.navigate(w.url); } catch (err) {} }
})()));

const hashed = (p) => /\/(static|assets)\//.test(p);

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin) return;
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
