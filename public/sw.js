/* Laleen Ops PWA Service Worker — Safe Network-First for Dynamic CRM Routes */
const STATIC_CACHE = 'laleen-ops-static-v1';
const STATIC_PRECACHE = [
  '/manifest.webmanifest',
  '/icons/icon-192.png',
  '/icons/icon-512.png',
  '/icons/apple-touch-icon.png',
];

const OFFLINE_HTML = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="theme-color" content="#140E0E" />
  <title>Offline — Laleen Ops</title>
  <style>
    body {
      margin: 0;
      min-height: 100dvh;
      display: grid;
      place-items: center;
      background: #140E0E;
      color: #f8efe6;
      font-family: -apple-system, BlinkMacSystemFont, 'Poppins', system-ui, sans-serif;
      padding: 24px;
      text-align: center;
    }
    .card {
      max-width: 360px;
      padding: 28px 24px;
      border-radius: 18px;
      background: rgba(34, 22, 27, 0.92);
      border: 1px solid rgba(229, 184, 168, 0.18);
    }
    h1 {
      margin: 0 0 8px;
      font-size: 20px;
      color: #e79a91;
    }
    p {
      margin: 0 0 20px;
      font-size: 14px;
      line-height: 1.55;
      color: #c9a39a;
    }
    button {
      border: 0;
      border-radius: 999px;
      padding: 11px 22px;
      font-size: 14px;
      font-weight: 600;
      background: #d98f83;
      color: #241a16;
      cursor: pointer;
    }
  </style>
</head>
<body>
  <div class="card">
    <h1>Laleen Ops is Offline</h1>
    <p>Reconnect to the internet to load live CRM schedules, leads, and updates.</p>
    <button type="button" onclick="window.location.reload()">Try Again</button>
  </div>
</body>
</html>`;

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(STATIC_CACHE)
      .then((cache) => cache.addAll(STATIC_PRECACHE))
      .catch(() => undefined)
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys
          .filter((key) => key !== STATIC_CACHE)
          .map((key) => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

function isSafeImmutableStaticAsset(url) {
  return (
    url.pathname === '/manifest.webmanifest' ||
    url.pathname.startsWith('/icons/') ||
    url.pathname.startsWith('/build/assets/')
  );
}

self.addEventListener('fetch', (event) => {
  const { request } = event;

  // Never intercept non-GET mutations (POST/PUT/PATCH/DELETE) or cross-origin requests
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  // Strictly network-only for authenticated CRM HTML navigations (zero stale CRM caching)
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => new Response(OFFLINE_HTML, {
        status: 503,
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
      }))
    );
    return;
  }

  // Only cache immutable PWA icons, manifest, and content-hashed Vite bundles
  if (isSafeImmutableStaticAsset(url)) {
    event.respondWith(
      caches.match(request).then((cached) => {
        const networkFetch = fetch(request)
          .then((response) => {
            if (response && response.ok && response.type === 'basic') {
              const copy = response.clone();
              caches.open(STATIC_CACHE).then((cache) => cache.put(request, copy)).catch(() => undefined);
            }
            return response;
          })
          .catch(() => cached);

        return cached || networkFetch;
      })
    );
  }
  // All other dynamic CRM API/JSON/CSS requests bypass cache completely (default network fetch)
});
