/* Porikkhar Hall service worker — offline app shell only.
 * Bump VERSION on any shell change; old caches are purged on activate.
 * Rules:
 *  - /api/* is NEVER cached (auth, exam autosave/submit, answers stay live).
 *  - Navigations: network-first, cached shell only as offline fallback.
 *  - Same-origin static assets (hashed /assets, fonts, images, icons):
 *    cache-first with runtime fill (hashed names are immutable).
 *  - No automatic skipWaiting: a new worker waits until the user taps
 *    "Update" in the UI (message SKIP_WAITING), so a deploy never reloads
 *    a student mid-exam. */
const VERSION = 'ph-shell-v1';
const SHELL = ['/', '/index.html', '/manifest.webmanifest', '/favicon-192.png', '/favicon-512.png'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(VERSION)
      .then((cache) => cache.addAll(SHELL))
      .catch(() => undefined), // shell precache is best-effort
  );
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.startsWith('/api/')) return; // never cache API

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((res) => {
          const copy = res.clone();
          caches.open(VERSION).then((c) => c.put('/index.html', copy)).catch(() => undefined);
          return res;
        })
        .catch(() => caches.match('/index.html')),
    );
    return;
  }

  const isStatic = url.pathname.startsWith('/assets/')
    || url.pathname.startsWith('/fonts/')
    || url.pathname.startsWith('/images/')
    || /\.(?:png|jpg|webp|svg|ico|woff2|webmanifest)$/.test(url.pathname);
  if (!isStatic) return;
  event.respondWith(
    caches.match(request).then((hit) => hit || fetch(request).then((res) => {
      if (res.ok) {
        const copy = res.clone();
        caches.open(VERSION).then((c) => c.put(request, copy)).catch(() => undefined);
      }
      return res;
    })),
  );
});
