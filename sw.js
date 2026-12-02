/* AGAP Offline-Resilient App Shell & Static Cache Service Worker */
const STATIC_CACHE = 'agap-static-v2';
const PAGE_CACHE = 'agap-pages-v2';

const CORE_PRECACHE_PATHS = [
  'frontend/assets/css/app.css',
  'frontend/assets/css/connectivity.css',
  'frontend/assets/css/offline-sync.css',
  'frontend/assets/css/dashboard.css',
  'frontend/assets/css/forms.css',
  'frontend/assets/css/notifications.css',
  'frontend/assets/js/connectivity.js',
  'frontend/assets/js/request-guard.js',
  'frontend/assets/js/offline-sync.js',
  'frontend/assets/js/app.js',
  'frontend/assets/js/block-options.js',
  'frontend/assets/vendor/leaflet/leaflet.css',
  'frontend/assets/vendor/leaflet/leaflet.js',
  'frontend/assets/vendor/flatpickr/flatpickr.min.css',
  'frontend/assets/vendor/flatpickr/flatpickr.min.js',
  'frontend/assets/images/tumana_logo.jpg'
];

const getBaseScopePath = () => {
  try {
    const u = new URL(self.registration.scope);
    return u.pathname.endsWith('/') ? u.pathname : `${u.pathname}/`;
  } catch (_) {
    return '/';
  }
};

const isStaticAsset = (url) => {
  if (url.origin !== self.location.origin) return false;
  if (url.pathname.includes('/backend/api/')) return false;
  return /\.(?:css|js|png|jpe?g|svg|webp|woff2?|ico|json|webmanifest)$/i.test(url.pathname);
};

const isCacheablePage = (url, request) => {
  if (url.origin !== self.location.origin) return false;
  if (request.mode !== 'navigate') return false;
  if (url.pathname.includes('/backend/')) return false;
  if (/\/(login|logout|register|verify-email|reset-password|forgot-password|google-sign-in)\.php$/i.test(url.pathname)) {
    return false;
  }
  return url.pathname.includes('/frontend/pages/');
};

self.addEventListener('install', (event) => {
  const base = getBaseScopePath();
  event.waitUntil(
    caches.open(STATIC_CACHE).then((cache) =>
      Promise.allSettled(CORE_PRECACHE_PATHS.map((p) => cache.add(base + p)))
    ).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  const valid = new Set([STATIC_CACHE, PAGE_CACHE]);
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => !valid.has(k)).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('message', (event) => {
  const data = event.data || {};
  if (data.type === 'CLEAR_PAGE_CACHE') {
    event.waitUntil(caches.delete(PAGE_CACHE));
    return;
  }
  if (data.type === 'PRECACHE_URLS' && Array.isArray(data.urls)) {
    event.waitUntil(
      caches.open(PAGE_CACHE).then((cache) =>
        Promise.allSettled(
          data.urls.map((u) =>
            fetch(u, { credentials: 'same-origin' }).then((res) => {
              if (res && res.ok && res.type === 'basic') {
                return cache.put(u, res.clone());
              }
              return null;
            })
          )
        )
      )
    );
  }
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);

  if (isStaticAsset(url)) {
    event.respondWith(
      caches.match(request).then((cached) => {
        const net = fetch(request)
          .then((res) => {
            if (res && res.ok) {
              const copy = res.clone();
              caches.open(STATIC_CACHE).then((c) => c.put(request, copy));
            }
            return res;
          })
          .catch(() => cached);
        return cached || net;
      })
    );
    return;
  }

  if (isCacheablePage(url, request)) {
    event.respondWith(
      fetch(request)
        .then((res) => {
          if (res && res.ok && res.type === 'basic' && !res.redirected) {
            const copy = res.clone();
            caches.open(PAGE_CACHE).then((c) => c.put(request, copy));
          }
          return res;
        })
        .catch(() => caches.match(request))
    );
  }
});
