/**
 * Domo - Gestione sottoscrizione Web Push, azioni rapide SW e App Badge (Modulo H / Prompt 19).
 */
(function () {
    'use strict';

    const PUSH_META_CACHE = 'domo-push-meta-v1';
    const PUSH_META_KEY = './__domo_push_meta__';

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = window.atob(base64);
        const output = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) {
            output[i] = raw.charCodeAt(i);
        }
        return output;
    }

    async function persistSubToken(subToken) {
        try {
            if ('caches' in window) {
                const cache = await caches.open(PUSH_META_CACHE);
                await cache.put(
                    PUSH_META_KEY,
                    new Response(JSON.stringify({ sub_token: subToken || '' }), {
                        headers: { 'Content-Type': 'application/json' },
                    })
                );
            }
        } catch (e) {}

        try {
            if ('serviceWorker' in navigator) {
                const reg = await navigator.serviceWorker.ready;
                const worker = reg.active || navigator.serviceWorker.controller;
                if (worker) {
                    worker.postMessage({
                        type: subToken ? 'DOMO_SAVE_SUB_TOKEN' : 'DOMO_CLEAR_SUB_TOKEN',
                        sub_token: subToken || '',
                    });
                }
            }
        } catch (e) {}
    }

    async function applyAppBadge(count) {
        try {
            const num = Number(count);
            if (!Number.isFinite(num)) return;
            if (num > 0 && typeof navigator.setAppBadge === 'function') {
                await navigator.setAppBadge(Math.round(num));
            } else if (num <= 0 && typeof navigator.clearAppBadge === 'function') {
                await navigator.clearAppBadge();
            }
        } catch (e) {}
    }

    async function showLocalRichNotification(payload) {
        if (!('serviceWorker' in navigator) || !('Notification' in window)) {
            return false;
        }
        if (Notification.permission !== 'granted') {
            return false;
        }
        try {
            const reg = await navigator.serviceWorker.ready;
            const worker = reg.active || navigator.serviceWorker.controller;
            if (worker) {
                worker.postMessage({ type: 'DOMO_SHOW_NOTIFICATION', payload });
                return true;
            }
            await reg.showNotification(payload.title || 'Domo', {
                body: payload.body || '',
                icon: payload.icon || './assets/icons/icon-192.png',
                badge: payload.badge || './assets/icons/badge-mono.svg',
                vibrate: payload.vibrate || [200, 100, 200],
                tag: payload.tag || 'domo-test',
                renotify: true,
                requireInteraction: Boolean(payload.requireInteraction),
                actions: Array.isArray(payload.actions) ? payload.actions.slice(0, 2) : [],
                data: payload.data || { url: './index.php' },
            });
            return true;
        } catch (e) {
            return false;
        }
    }

    async function subscribe(vapidPublicKey) {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            throw new Error('Questo browser non supporta le notifiche Web Push.');
        }
        if (!vapidPublicKey) {
            throw new Error('Chiavi VAPID non ancora configurate. L\'amministratore puo generarle con 1 clic in Impostazioni -> Alert & Notifiche -> Web Push.');
        }

        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            throw new Error('Permesso notifiche negato dal browser.');
        }

        const reg = await navigator.serviceWorker.ready;
        let sub = await reg.pushManager.getSubscription();
        if (!sub) {
            sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(vapidPublicKey),
            });
        }

        const res = await window.Domo.api('api/notifications.php', {
            method: 'POST',
            body: {
                action: 'save_webpush',
                enabled: 1,
                subscription: sub.toJSON(),
            },
        });

        if (res && res.webpush_sub_token) {
            await persistSubToken(res.webpush_sub_token);
        }
        if (res && typeof res.badge_count === 'number') {
            await applyAppBadge(res.badge_count);
        }

        return sub;
    }

    async function unsubscribe() {
        if ('serviceWorker' in navigator) {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.getSubscription();
            if (sub) {
                await sub.unsubscribe();
            }
        }
        await persistSubToken('');
        await window.Domo.api('api/notifications.php', {
            method: 'POST',
            body: {
                action: 'save_webpush',
                enabled: 0,
                subscription: null,
            },
        });
    }

    window.DomoPush = {
        subscribe,
        unsubscribe,
        persistSubToken,
        applyAppBadge,
        showLocalRichNotification,
    };
})();
