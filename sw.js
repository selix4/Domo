/* Domo - Service Worker PWA v36 (Release v1.0 — Consolidamento e Allineamento Moduli) */
const DOMO_STATIC_CACHE = 'domo-static-v36';
const DOMO_DATA_CACHE = 'domo-data-v36';
const DOMO_PUSH_META_CACHE = 'domo-push-meta-v1';
const DOMO_PUSH_META_KEY = './__domo_push_meta__';

const STATIC_ASSETS = [
    './assets/css/app.css',
    './assets/css/calendar-view.css',
    './assets/js/app.js',
    './assets/js/ai-helper.js',
    './assets/js/calendar-view.js',
    './assets/js/timers.js',
    './assets/js/avatars.js',
    './assets/js/push.js',
    './assets/js/offline-queue.js',
    './assets/js/barcode-scanner.js',
    './assets/js/product-search.js',
    './assets/js/vendor/barcode-ean-decoder.min.js',
    './assets/icon.svg',
    './assets/icons/favicon.svg',
    './assets/icons/favicon.ico',
    './assets/icons/badge-mono.svg',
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
    const allowed = [DOMO_STATIC_CACHE, DOMO_DATA_CACHE, DOMO_PUSH_META_CACHE];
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

// ----------------------------------------------------------------------------
// Gestione notifiche Web Push Potenziate (Prompt 19: Vibrazione, Badge, Azioni Rapide)
// ----------------------------------------------------------------------------
async function domoApplyAppBadge(count) {
    try {
        if (typeof self.navigator === 'undefined') return;
        const num = Number(count);
        if (!Number.isFinite(num)) return;
        if (num > 0 && typeof self.navigator.setAppBadge === 'function') {
            await self.navigator.setAppBadge(Math.round(num));
        } else if (num <= 0 && typeof self.navigator.clearAppBadge === 'function') {
            await self.navigator.clearAppBadge();
        }
    } catch (e) { }
}

async function domoSavePushMeta(meta) {
    try {
        const cache = await caches.open(DOMO_PUSH_META_CACHE);
        await cache.put(
            DOMO_PUSH_META_KEY,
            new Response(JSON.stringify(meta || {}), { headers: { 'Content-Type': 'application/json' } })
        );
    } catch (e) { }
}

async function domoReadPushMeta() {
    try {
        const cache = await caches.open(DOMO_PUSH_META_CACHE);
        const res = await cache.match(DOMO_PUSH_META_KEY);
        if (!res) return {};
        const parsed = await res.json();
        return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) {
        return {};
    }
}

async function domoShowRichNotification(rawPayload) {
    const defaults = {
        title: 'Domo',
        body: 'Hai un nuovo promemoria per la casa.',
        icon: './assets/icons/icon-192.png',
        badge: './assets/icons/badge-mono.svg',
        vibrate: [200, 100, 200],
        tag: 'domo-reminder',
        renotify: true,
        requireInteraction: false,
        actions: [],
        data: { url: './index.php?page=dashboard' },
    };

    const p = Object.assign({}, defaults, rawPayload || {});
    const data = Object.assign({ url: p.url || './index.php?page=dashboard' }, p.data || {});
    const actions = Array.isArray(p.actions) ? p.actions.slice(0, 2) : [];

    const options = {
        body: p.body || defaults.body,
        icon: p.icon || defaults.icon,
        badge: p.badge || defaults.badge,
        vibrate: Array.isArray(p.vibrate) ? p.vibrate : defaults.vibrate,
        tag: p.tag || defaults.tag,
        renotify: p.renotify !== false,
        requireInteraction: Boolean(p.requireInteraction),
        timestamp: p.timestamp || Date.now(),
        data,
    };

    if (actions.length > 0) {
        options.actions = actions;
    }

    if (data && typeof data.badge_count === 'number') {
        await domoApplyAppBadge(data.badge_count);
    }

    return self.registration.showNotification(p.title || 'Domo', options);
}

self.addEventListener('message', (event) => {
    const msg = event.data || {};
    if (msg.type === 'DOMO_SAVE_SUB_TOKEN') {
        event.waitUntil(domoSavePushMeta({ sub_token: msg.sub_token || '' }));
    } else if (msg.type === 'DOMO_CLEAR_SUB_TOKEN') {
        event.waitUntil(domoSavePushMeta({ sub_token: '' }));
    } else if (msg.type === 'DOMO_SET_BADGE') {
        event.waitUntil(domoApplyAppBadge(msg.badge_count));
    } else if (msg.type === 'DOMO_SHOW_NOTIFICATION' && msg.payload) {
        event.waitUntil(domoShowRichNotification(msg.payload));
    }
});

self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let payload = null;

        if (event.data) {
            try {
                const parsed = event.data.json();
                if (parsed && typeof parsed === 'object') {
                    payload = parsed;
                }
            } catch (e) {
                const txt = event.data.text();
                if (txt) {
                    payload = { title: 'Domo', body: txt };
                }
            }
        }

        // Se arriva un tickle push senza payload cifrato, recupera l'ultimo payload ricco dal server tramite sub_token HMAC
        if (!payload) {
            const meta = await domoReadPushMeta();
            if (meta && meta.sub_token) {
                try {
                    const resp = await fetch(
                        `./api/notification_action.php?action=latest_push&sub_token=${encodeURIComponent(meta.sub_token)}`,
                        { cache: 'no-store' }
                    );
                    if (resp.ok) {
                        const json = await resp.json();
                        if (json && json.ok && json.payload) {
                            payload = json.payload;
                        } else if (json && json.ok && typeof json.badge_count === 'number') {
                            await domoApplyAppBadge(json.badge_count);
                        }
                    }
                } catch (err) { }
            }
        }

        return domoShowRichNotification(payload || {
            title: 'Domo · Promemoria Casa',
            body: 'Hai nuove attivita o scadenze in programma oggi.',
            data: { url: './index.php?page=dashboard' },
        });
    })());
});

async function domoFocusOrOpenUrl(targetUrl) {
    const resolvedUrl = new URL(targetUrl || './index.php?page=dashboard', self.registration.scope).href;
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of clients) {
        if ('focus' in client) {
            try {
                if (typeof client.navigate === 'function') {
                    await client.navigate(resolvedUrl);
                }
            } catch (e) { }
            return client.focus();
        }
    }
    if (self.clients.openWindow) {
        return self.clients.openWindow(resolvedUrl);
    }
    return null;
}

self.addEventListener('notificationclick', (event) => {
    const notif = event.notification;
    const action = event.action || '';
    const data = (notif && notif.data) || {};
    const targetUrl = data.url || './index.php?page=dashboard';

    notif.close();

    // Azioni rapide dalla tendina notifiche (complete / snooze) senza aprire tutta l'app
    if ((action === 'complete' || action === 'snooze') && data.action_token) {
        event.waitUntil((async () => {
            const actionUrl = data.action_url || './api/notification_action.php';
            try {
                const resp = await fetch(actionUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        action,
                        token: data.action_token,
                        minutes: 30,
                    }),
                });
                const json = await resp.json().catch(() => null);

                if (resp.ok && json && json.ok) {
                    if (typeof json.badge_count === 'number') {
                        await domoApplyAppBadge(json.badge_count);
                    }

                    // Notifica eventuali schede PWA gia aperte per aggiornare l'interfaccia
                    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
                    clients.forEach((c) => {
                        try {
                            c.postMessage({
                                type: 'DOMO_PUSH_ACTION_DONE',
                                action,
                                domain: data.domain || '',
                                badge_count: json.badge_count,
                                message: json.message || '',
                            });
                        } catch (e) { }
                    });

                    // Per "Segna fatto / Preso" mostra una breve conferma discreta; per "Rimanda 30 min" chiude semplicemente
                    if (action === 'complete' && json.message) {
                        const doneHeading = data.domain === 'personal_care' ? 'Domo · Preso ✓' : 'Domo · Fatto ✓';
                        await self.registration.showNotification(doneHeading, {
                            body: json.message,
                            icon: './assets/icons/icon-192.png',
                            badge: './assets/icons/badge-mono.svg',
                            tag: 'domo-action-done',
                            silent: true,
                            data: { url: targetUrl },
                        });
                    }
                    return;
                }
            } catch (e) { }

            // Fallback: se la chiamata in background fallisce (es. offline), apre la pagina pertinente
            return domoFocusOrOpenUrl(targetUrl);
        })());
        return;
    }

    // Tocco sul corpo principale della notifica: apre o porta in primo piano la PWA sull'URL specifico
    event.waitUntil(domoFocusOrOpenUrl(targetUrl));
});
