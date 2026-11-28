const CACHE_NAME = 'bodega-shell-v1';
const APP_ROOT = new URL('./', self.registration.scope);
const OFFLINE_URL = new URL('offline.html', APP_ROOT);
const CACHEABLE_PATHS = new Set([
    new URL('assets/css/app.css', APP_ROOT).pathname,
    new URL('assets/js/app.js', APP_ROOT).pathname,
    new URL('favicon.svg', APP_ROOT).pathname,
    new URL('manifest.webmanifest', APP_ROOT).pathname,
    new URL('pwa-icon.svg', APP_ROOT).pathname,
    OFFLINE_URL.pathname,
]);
const APP_SHELL = [
    APP_ROOT.href,
    ...[...CACHEABLE_PATHS].map((path) => new URL(path, self.location.origin).href),
];
const API_PATH = new URL('api.php', APP_ROOT).pathname;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(APP_SHELL))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys
                .filter((key) => key.startsWith('bodega-shell-') && key !== CACHE_NAME)
                .map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const requestUrl = new URL(request.url);
    if (requestUrl.origin !== self.location.origin || !requestUrl.href.startsWith(APP_ROOT.href)) return;
    if (requestUrl.pathname === API_PATH) return;

    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                const response = await fetch(request);
                if (response.ok) {
                    const cache = await caches.open(CACHE_NAME);
                    try { await cache.put(APP_ROOT.href, response.clone()); } catch {}
                    return response;
                }
            } catch {}

            return await caches.match(APP_ROOT.href) || await caches.match(OFFLINE_URL.href);
        })());
        return;
    }

    if (!CACHEABLE_PATHS.has(requestUrl.pathname)) return;

    event.respondWith((async () => {
        const cacheKey = new URL(requestUrl.pathname, requestUrl.origin).href;
        try {
            const response = await fetch(request);
            if (response.ok) {
                const cache = await caches.open(CACHE_NAME);
                try { await cache.put(cacheKey, response.clone()); } catch {}
            }
            return response;
        } catch {
            return await caches.match(cacheKey) || Response.error();
        }
    })());
});