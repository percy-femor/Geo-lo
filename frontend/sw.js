// Geo-Lo service worker.
//
// The app shell (HTML, scripts, icons) is cached so the console and the
// check-in page stay crisp on repeat visits and degrade gracefully offline.
// Anything under /api/ is deliberately left untouched: attendance, face and
// session data must always be live, never served from a cache.
const VERSION = 'geolo-v2';
const SHELL_CACHE = VERSION + '-shell';
const RUNTIME_CACHE = VERSION + '-runtime';
const OFFLINE_URL = 'offline.html';

// Relative to this file, so the same list works at /app/ and /Geo-lo/frontend/.
const SHELL = [
    'session.js',
    'pwa.js',
    'worker-app.js',
    'face.js',
    'admin-dashboard.js',
    'login.html',
    'admin-login.html',
    'offline.html',
    'manifest.php?app=worker',
    'manifest.php?app=admin',
    'icons/icon-192.png',
    'icons/icon-512.png',
    'icons/icon-maskable-192.png',
    'icons/icon-maskable-512.png',
    'icons/apple-touch-icon.png'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(SHELL_CACHE)
            .then((cache) => cache.addAll(SHELL))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(
            keys
                .filter((key) => key !== SHELL_CACHE && key !== RUNTIME_CACHE)
                .map((key) => caches.delete(key))
        )).then(() => self.clients.claim())
    );
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') self.skipWaiting();
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return; // POST/PATCH etc. always hit the network.

    const url = new URL(request.url);

    // Live data (auth, attendance, face) — never cached.
    if (url.pathname.indexOf('/api/') !== -1) return;

    // Cross-origin assets (Google Fonts, Leaflet CDN): cache-first, best effort.
    if (url.origin !== self.location.origin) {
        event.respondWith(staleWhileRevalidate(request, RUNTIME_CACHE));
        return;
    }

    // Same-origin navigations: always try the network, fall back to a cached
    // page then the offline notice.
    if (request.mode === 'navigate') {
        event.respondWith(networkFirstNavigate(request));
        return;
    }

    // Same-origin static assets: cache-first for instant repeat loads.
    event.respondWith(cacheFirst(request));
});

async function cacheFirst(request) {
    const cache = await caches.open(SHELL_CACHE);
    const cached = await cache.match(request);
    if (cached) return cached;
    try {
        const response = await fetch(request);
        if (response && response.ok) cache.put(request, response.clone());
        return response;
    } catch (e) {
        return new Response('', { status: 504, statusText: 'Offline' });
    }
}

async function staleWhileRevalidate(request, cacheName) {
    const cache = await caches.open(cacheName);
    const cached = await cache.match(request);
    const network = fetch(request).then((response) => {
        if (response && (response.ok || response.type === 'opaque')) {
            cache.put(request, response.clone());
        }
        return response;
    }).catch(() => null);
    return cached || network || new Response('', { status: 504, statusText: 'Offline' });
}

async function networkFirstNavigate(request) {
    try {
        return await fetch(request);
    } catch (e) {
        const cache = await caches.open(SHELL_CACHE);
        const cached = await cache.match(request);
        if (cached) return cached;
        const offline = await cache.match(OFFLINE_URL);
        if (offline) return offline;
        return new Response('You are offline.', {
            status: 503,
            headers: { 'Content-Type': 'text/plain; charset=utf-8' }
        });
    }
}
