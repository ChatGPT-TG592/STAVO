const STAVO_CACHE = 'stavo-shell-v1';
const STAVO_SHELL = [
  '/offline.php',
  '/assets/style.css',
  '/assets/emergency.css',
  '/assets/security-ui.js',
  '/assets/pwa.js',
  '/assets/STAVO Logo.png',
  '/assets/STAVO Banner.png',
  '/assets/STAVO Hintergrund.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(STAVO_CACHE).then((cache) => cache.addAll(STAVO_SHELL)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== STAVO_CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(async () => {
        const cached = await caches.match(request);
        if (cached) return cached;
        return caches.match('/offline.php');
      })
    );
    return;
  }

  if (STAVO_SHELL.includes(url.pathname) || url.pathname.startsWith('/assets/')) {
    event.respondWith(
      caches.match(request).then((cached) => cached || fetch(request).then((response) => {
        if (response.ok) {
          const copy = response.clone();
          caches.open(STAVO_CACHE).then((cache) => cache.put(request, copy));
        }
        return response;
      }).catch(() => cached))
    );
  }
});
