const CACHE_VERSION = 'annur-employee-shell-v1';
const OFFLINE_URL = '/pegawai/offline.html';
const PUBLIC_SHELL_ASSETS = [
    OFFLINE_URL,
    '/pegawai/manifest.webmanifest',
    '/pegawai/icons/icon-192.png',
    '/pegawai/icons/icon-512.png',
    '/pegawai/icons/icon-maskable-512.png',
    '/pegawai/icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_VERSION)
            .then((cache) => cache.addAll(PUBLIC_SHELL_ASSETS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((cacheNames) => Promise.all(
                cacheNames
                    .filter((cacheName) => cacheName.startsWith('annur-employee-shell-') && cacheName !== CACHE_VERSION)
                    .map((cacheName) => caches.delete(cacheName)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (url.pathname.startsWith('/livewire') || request.headers.has('X-Livewire')) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE_URL)),
        );

        return;
    }

    if (!PUBLIC_SHELL_ASSETS.includes(url.pathname)) {
        return;
    }

    event.respondWith(
        caches.match(request).then((cachedResponse) => cachedResponse || fetch(request)),
    );
});
