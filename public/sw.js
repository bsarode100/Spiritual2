// Lightweight service worker enabling PWA standalone app install without
// caching HTML pages, authenticated responses, or dynamic search results.
const CACHE_NAME = 'ss-static-v1';
const LOGO_PATH = '/assets/images/logo.png';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.add(LOGO_PATH)).catch(() => {})
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
        ).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin === self.location.origin && url.pathname === LOGO_PATH) {
        event.respondWith(
            caches.match(req).then((cached) => cached || fetch(req))
        );
    }
});
