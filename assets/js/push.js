/**
 * Domo - Gestione sottoscrizione Web Push (Service Worker + VAPID keys, Modulo H).
 */
(function () {
    'use strict';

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

        await window.Domo.api('api/notifications.php', {
            method: 'POST',
            body: {
                action: 'save_webpush',
                enabled: 1,
                subscription: sub.toJSON(),
            },
        });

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
    };
})();
