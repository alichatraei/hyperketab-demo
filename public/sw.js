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
