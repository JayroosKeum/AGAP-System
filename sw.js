/* AGAP Offline-Resilient App Shell & Static Cache Service Worker */
const STATIC_CACHE = 'agap-static-v4';
const PAGE_CACHE = 'agap-pages-v4';

const CORE_PRECACHE_PATHS = [
  'frontend/manifest.webmanifest',
  'frontend/pages/landing/closure-verify.php',
  'frontend/pages/landing/anonymous-concern.php',
  'frontend/assets/css/app.css',
  'frontend/assets/css/connectivity.css',
  'frontend/assets/css/offline-sync.css',
  'frontend/assets/css/dashboard.css',
  'frontend/assets/css/forms.css',
  'frontend/assets/css/notifications.css',
  'frontend/assets/css/agap-list-layout.css',
  'frontend/assets/css/complaints.css',
  'frontend/assets/css/cases.css',
  'frontend/assets/css/hearings.css',
  'frontend/assets/css/paanyaya-preparation.css',
  'frontend/assets/css/pangkat.css',
  'frontend/assets/css/documents.css',
  'frontend/assets/css/residents.css',
  'frontend/assets/css/settings.css',
  'frontend/assets/css/users.css',
  'frontend/assets/css/reports.css',
  'frontend/assets/css/official-reports.css',
  'frontend/assets/css/admin-dashboard-light.css',
  'frontend/assets/css/lupon-dashboard.css',
  'frontend/assets/css/server-dashboard.css',
  'frontend/assets/css/resident-dashboard.css',
  'frontend/assets/css/case-details-modern.css',
  'frontend/assets/css/gps.css',
  'frontend/assets/css/search.css',
  'frontend/assets/css/login.css',
  'frontend/assets/css/landing.css',
  'frontend/assets/css/resident-auth.css',
  'frontend/assets/js/connectivity.js',
  'frontend/assets/js/request-guard.js',
  'frontend/assets/js/offline-sync.js',
  'frontend/assets/js/app.js',
  'frontend/assets/js/notifications.js',
  'frontend/assets/js/i18n.js',
  'frontend/assets/js/draft-manager.js',
  'frontend/assets/js/draft-autosave.js',
  'frontend/assets/js/field-validator.js',
  'frontend/assets/js/forms.js',
  'frontend/assets/js/category-picker.js',
  'frontend/assets/js/narrative-checklist.js',
  'frontend/assets/js/block-options.js',
  'frontend/assets/js/news-widget.js',
  'frontend/assets/vendor/leaflet/leaflet.css',
  'frontend/assets/vendor/leaflet/leaflet.js',
  'frontend/assets/vendor/leaflet/images/marker-icon.png',
  'frontend/assets/vendor/leaflet/images/marker-icon-2x.png',
  'frontend/assets/vendor/leaflet/images/marker-shadow.png',
  'frontend/assets/vendor/flatpickr/flatpickr.min.css',
  'frontend/assets/vendor/flatpickr/flatpickr.min.js',
  'frontend/assets/images/tumana_logo.jpg',
  'frontend/assets/images/bagong_pilipinas_logo.png',
  'frontend/assets/images/marikina_logo.jpg'
];

const getBaseScopePath = () => {
  try {
    const u = new URL(self.registration.scope);
    return u.pathname.endsWith('/') ? u.pathname : `${u.pathname}/`;
  } catch (_) {
    return '/';
  }
};

const stripQueryUrl = (rawUrl) => {
  const u = new URL(rawUrl, self.location.origin);
  return `${u.origin}${u.pathname}`;
};

const storeStaticAsset = async (cache, reqUrl, res) => {
  if (!res || !res.ok) return;
  await cache.put(reqUrl, res.clone());
  const parsed = new URL(reqUrl, self.location.origin);
  if (parsed.search) {
    await cache.put(stripQueryUrl(reqUrl), res.clone());
  }
};

const extractStaticAssetsFromHtml = (html, pageUrl) => {
  const found = new Set();
  const attrRe = /(?:href|src)=["']([^"'#\s>]+)["']/gi;
  let match;
  while ((match = attrRe.exec(html)) !== null) {
    try {
      const resolved = new URL(match[1], pageUrl);
      if (isStaticAsset(resolved)) {
        found.add(resolved.href);
      }
    } catch (_) {}
  }
  return Array.from(found);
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
    event.waitUntil((async () => {
      const pageCache = await caches.open(PAGE_CACHE);
      const staticCache = await caches.open(STATIC_CACHE);
      const discoveredAssets = new Set();

      await Promise.allSettled(
        data.urls.map(async (u) => {
          try {
            const res = await fetch(u, { credentials: 'same-origin' });
            if (res && res.ok && res.type === 'basic') {
              const html = await res.clone().text();
              await pageCache.put(u, res);
              for (const assetUrl of extractStaticAssetsFromHtml(html, u)) {
                discoveredAssets.add(assetUrl);
              }
            }
          } catch (_) {}
        })
      );

      await Promise.allSettled(
        Array.from(discoveredAssets).map(async (assetUrl) => {
          try {
            const existing = await staticCache.match(assetUrl);
            if (existing) return;
            const res = await fetch(assetUrl, { credentials: 'same-origin' });
            await storeStaticAsset(staticCache, assetUrl, res);
          } catch (_) {}
        })
      );
    })());
  }
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  const isOffline = typeof self.navigator !== 'undefined' && self.navigator.onLine === false;

  if (isStaticAsset(url)) {
    event.respondWith((async () => {
      const cache = await caches.open(STATIC_CACHE);
      const exact = await cache.match(request);
      const hasVersion = url.searchParams.has('v');

      if (exact && (hasVersion || isOffline)) {
        return exact;
      }

      if (exact) {
        event.waitUntil(
          fetch(request)
            .then((res) => (res && res.ok ? storeStaticAsset(cache, request.url, res) : null))
            .catch(() => null)
        );
        return exact;
      }

      const cachedFallback = (await cache.match(stripQueryUrl(request.url)))
        || (await cache.match(request, { ignoreSearch: true }));

      if (isOffline && cachedFallback) {
        return cachedFallback;
      }

      if (!isOffline) {
        try {
          const netRes = await fetch(request);
          if (netRes && netRes.ok) {
            await storeStaticAsset(cache, request.url, netRes.clone());
            return netRes;
          }
        } catch (_) {}
      }

      return cachedFallback || Response.error();
    })());
    return;
  }

  if (isCacheablePage(url, request)) {
    event.respondWith((async () => {
      const pageCache = await caches.open(PAGE_CACHE);
      if (isOffline) {
        const offlineHit = await pageCache.match(request);
        if (offlineHit) return offlineHit;
      }
      try {
        const netRes = await fetch(request);
        if (netRes && netRes.ok && netRes.type === 'basic' && !netRes.redirected) {
          await pageCache.put(request, netRes.clone());
        }
        return netRes;
      } catch (_) {
        const cachedPage = await pageCache.match(request);
        return cachedPage || Response.error();
      }
    })());
  }
});
