// Service Worker for LaserTag Pro PWA / Android APK
const CACHE_NAME = 'lasertag-pro-v3.43';
const ASSETS_TO_CACHE = [
  './',
  './index.php',
  './assets/css/app.css',
  './assets/js/app.js',
  './assets/js/workspace.js',
  './assets/js/field-work.js',
  './assets/js/planning.js',
  './assets/js/choices.js',
  './assets/js/pdf-lib.min.js',
  './assets/js/share.js',
  './manifest.json'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS_TO_CACHE).catch(() => {
        // Cache failures on external CDN scripts are non-fatal
      });
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.filter((key) => key.startsWith('lasertag-pro-v') && key !== CACHE_NAME).map((key) => caches.delete(key))
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  // Network first, falling back to cache
  if (event.request.method !== 'GET' || event.request.url.includes('/api/')) {
    return;
  }

  event.respondWith(
    fetch(event.request)
      .then((response) => {
        if (response && response.status === 200) {
          const responseToCache = response.clone();
          caches.open(CACHE_NAME).then((cache) => {
            cache.put(event.request, responseToCache);
          });
        }
        return response;
      })
      .catch(() => {
        return caches.match(event.request);
      })
  );
});
