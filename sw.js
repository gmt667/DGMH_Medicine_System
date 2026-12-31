// Keeps the offline dispensing page available when the network is down.
// Only the empty page and its files are stored here, never patient details.
'use strict';

const CACHE = 'dgmh-offline-1';
const FILES = ['offline.php', 'assets/style.css', 'assets/app.js', 'assets/store.js', 'assets/offline.js'];

self.addEventListener('install', event => {
    event.waitUntil(caches.open(CACHE).then(cache => Promise.all(FILES.map(async file => {
        const response = await fetch(file, { cache: 'reload' });
        if (!response.ok || response.redirected) throw new Error(`Could not store ${file}`);
        await cache.put(file, response);
    }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
    event.waitUntil(caches.keys()
        .then(names => Promise.all(names.filter(n => n !== CACHE).map(n => caches.delete(n))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== location.origin) return;
    const file = FILES.find(name => url.pathname.endsWith('/' + name));
    if (file) {
        event.respondWith(fetch(request).then(async response => {
            if (response.ok && !response.redirected) (await caches.open(CACHE)).put(file, response.clone());
            return response;
        }).catch(() => caches.match(file)));
    } else if (request.mode === 'navigate') {
        // Any other page needs the server, so open the offline page instead.
        event.respondWith(fetch(request).catch(() => Response.redirect(new URL('offline.php', self.registration.scope))));
    }
});
