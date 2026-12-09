/**
 * BEYOĞLU MOBİL POS — Service Worker
 * Faz 1: Sadece statik dosyaları cache'liyor.
 * API çağrıları network'e gidiyor (online zorunlu).
 */
const CACHE = 'beyoglu-pos-v1';
const CACHE_LIST = [
    '../assets/vendor/bootstrap/bootstrap.min.css',
    '../assets/vendor/bootstrap/bootstrap.bundle.min.js',
    '../assets/vendor/fontawesome/all.min.css',
    '../assets/vendor/zxing/zxing.min.js',
    './mobil.css',
    './manifest.json'
];

self.addEventListener('install', e => {
    e.waitUntil(
        caches.open(CACHE).then(c => c.addAll(CACHE_LIST).catch(() => {}))
    );
    self.skipWaiting();
});

self.addEventListener('activate', e => {
    e.waitUntil(
        caches.keys().then(keys => Promise.all(
            keys.filter(k => k !== CACHE).map(k => caches.delete(k))
        ))
    );
    self.clients.claim();
});

self.addEventListener('fetch', e => {
    const url = new URL(e.request.url);

    // API çağrıları: her zaman network
    if (url.pathname.includes('api_') || url.search.includes('api_')) {
        return; // varsayılan network fetch
    }

    // Statik dosyalar: cache-first
    if (CACHE_LIST.some(p => url.pathname.endsWith(p.replace('../', '').replace('./', '')))) {
        e.respondWith(
            caches.match(e.request).then(r => r || fetch(e.request))
        );
    }
});
