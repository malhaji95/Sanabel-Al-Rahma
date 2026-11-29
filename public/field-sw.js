/*
 | Caches the field app shell so a delegate can open the form with no network.
 | Visit data itself lives in IndexedDB, not here.
 */
// T-116 — bumped with the new identity: the shell below is cached by
// URL, and the logo files changed underneath the same URLs, so an
// installed field app would keep drawing the old one until the key moves.
// T-329 — bumped again: /field now carries the install card, and the
// cached copy would hide it from exactly the delegates it is for.
const CACHE = 'sanabel-field-v4'
const SHELL = [
    '/field',
    '/field/manifest.webmanifest',
    // The identity assets the shell needs with no network.
    '/brand/logo-symbol.png',
    '/brand/icon-192.png',
    '/fonts/ibm-plex-sans-arabic-arabic-400.woff2',
    '/fonts/ibm-plex-sans-arabic-arabic-600.woff2',
    '/fonts/ibm-plex-sans-arabic-arabic-700.woff2',
]

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    )
})

self.addEventListener('fetch', (event) => {
    const { request } = event

    // Sync posts must never be served from cache.
    if (request.method !== 'GET') {
        return
    }

    event.respondWith(
        fetch(request)
            .then((response) => {
                const copy = response.clone()
                caches.open(CACHE).then((cache) => cache.put(request, copy))

                return response
            })
            .catch(() => caches.match(request).then((hit) => hit || caches.match('/field')))
    )
})
