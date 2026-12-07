/* Domo - Service Worker PWA v20 (Asset 100% locali + Calendario Interattivo Drag&Drop + Orari & Attivita Casa + Timer + Dashboard Bento + 5 Temi + Avatar + Web Push) */
const DOMO_STATIC_CACHE = 'domo-static-v20';
const DOMO_DATA_CACHE = 'domo-data-v20';

const STATIC_ASSETS = [
    './assets/css/app.css',
    './assets/css/calendar-view.css',
    './assets/js/app.js',
    './assets/js/calendar-view.js',
    './assets/js/timers.js',
    './assets/js/avatars.js',
    './assets/js/offline-queue.js',
    './assets/js/barcode-scanner.js',
    './assets/js/product-search.js',
    './assets/js/vendor/barcode-ean-decoder.min.js',
    './assets/icon.svg',
    './assets/icons/favicon.svg',
    './assets/icons/favicon.ico',
    './assets/icons/icon-192.png',
    './assets/icons/icon-512.png',
    './assets/icons/apple-touch-icon.png',
    './manifest.json',
    './themes/mint-breeze/theme.css',
    './themes/nordic-light/theme.css',
    './themes/deep-marine/theme.css',
    './themes/forest-botanical/theme.css',
    './themes/warm-terracotta/theme.css'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(DOMO_STATIC_CACHE)
            .then((cache) => Promise.allSettled(STATIC_ASSETS.map((u) => cache.add(u))))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    const allowed = [DOMO_STATIC_CACHE, DOMO_DATA_CACHE];
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => !allowed.includes(k)).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

function isCacheableOfflinePage(url) {
    if (!url.pathname.endsWith('/index.php') && !url.pathname.endsWith('/')) {
        return false;
    }
    const page = url.searchParams.get('page') || 'dashboard';
    return page === 'dashboard' || page === 'shopping' || page === 'cleaning' || page === 'pantry';
}

function isCacheableOfflineApi(url) {
    return url.pathname.endsWith('/api/shopping.php')
        || url.pathname.endsWith('/api/cleaning.php')
        || url.pathname.endsWith('/api/calendar_move.php');
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return;
    }

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    // Non intercettare mai le pagine di autenticazione o installazione
    if (
        url.pathname.endsWith('/login.php')
        || url.pathname.endsWith('/logout.php')
        || url.pathname.endsWith('/install.php')
    ) {
        return;
    }

    // 1. Asset statici e fogli stile temi: network-first con fallback immediato alla cache offline
    // (evita che lo smartphone resti bloccato su vecchi CSS/JS dopo un aggiornamento)
    if (url.pathname.includes('/assets/') || url.pathname.includes('/themes/') || url.pathname.endsWith('/manifest.json')) {
        event.respondWith(
            fetch(req)
                .then((res) => {
                    if (res && res.status === 200) {
                        const copy = res.clone();
                        caches.open(DOMO_STATIC_CACHE).then((cache) => cache.put(req, copy));
                    }
                    return res;
                })
                .catch(() => caches.match(req, { ignoreSearch: true }))
        );
        return;
    }

    // 2. Ultima versione Lista Spesa & Attivita di Oggi (network-first con fallback offline)
    if (isCacheableOfflineApi(url) || isCacheableOfflinePage(url)) {
        event.respondWith(
            fetch(req)
                .then((res) => {
                    if (res && res.status === 200) {
                        const copy = res.clone();
                        caches.open(DOMO_DATA_CACHE).then((cache) => cache.put(req, copy));
                    }
                    return res;
                })
                .catch(() => caches.match(req))
        );
        return;
    }

    // Altre chiamate API non cacheabili
    if (url.pathname.includes('/api/')) {
        return;
    }

    event.respondWith(
        fetch(req).catch(() => caches.match(req))
    );
});

// Gestione notifiche Web Push (Modulo H)
self.addEventListener('push', (event) => {
    let payload = {
        title: 'Domo',
        body: 'Hai un nuovo promemoria per la casa.',
        url: './index.php'
    };

    if (event.data) {
        try {
            const parsed = event.data.json();
            payload = Object.assign(payload, parsed);
        } catch (e) {
            payload.body = event.data.text() || payload.body;
        }
    }

    event.waitUntil(
        self.registration.showNotification(payload.title, {
            body: payload.body,
            icon: './assets/icons/icon-192.png',
            badge: './assets/icons/icon-192.png',
            data: { url: payload.url || './index.php' }
        })
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) || './index.php';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            for (const client of clients) {
                if ('focus' in client) {
                    client.navigate(targetUrl);
                    return client.focus();
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});
