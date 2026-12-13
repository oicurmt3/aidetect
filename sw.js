/* Service worker: offline shell + installability for the PWA. */
const CACHE = 'aidetect-v1';
const ASSETS = [
  './',
  'manifest.json',
  'assets/style.css',
  'assets/app.js',
  'assets/favicon.svg',
  'assets/icon-192.png',
  'assets/icon-512.png'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll(ASSETS))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  // Dynamic pages (a shared text, a sample, a POST-redirected result) must
  // always hit the network, never an old cached response.
  if (url.searchParams.has('text') || url.searchParams.has('sample') || url.searchParams.has('action')) {
    return;
  }

  const scope = self.registration.scope || './';
  const path = url.pathname;

  // Static assets: cache-first, then populate the cache in the background.
  if (path.startsWith(scope + 'assets/') || path.endsWith('/manifest.json')) {
    event.respondWith(
      caches.match(request).then((cached) => {
        if (cached) {
          return cached;
        }
        return fetch(request).then((response) => {
          const copy = response.clone();
          caches.open(CACHE).then((cache) => cache.put(request, copy));
          return response;
        });
      })
    );
    return;
  }

  // Navigation: network-first with the cached shell as a fallback.
  event.respondWith(
    fetch(request).catch(() => caches.match('./'))
  );
});
