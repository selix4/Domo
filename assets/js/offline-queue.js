/**
 * Domo - Coda Locale Offline "Supermercato" e Sincronizzazione Automatica.
 *
 * - Mantiene in localStorage uno snapshot della Lista della Spesa e la coda
 *   delle azioni eseguite senza rete (spunta acquistato, aggiunta rapida, rimozione).
 * - Mostra il badge "Offline — N modifiche in coda" nella topbar e nella Lista Spesa.
 * - Al ritorno della connessione sincronizza automaticamente con api/shopping.php
 *   gestendo ID temporanei e conflitti (es. voci gia rimosse da altri familiari).
 */
(function () {
    'use strict';

    const QUEUE_KEY = 'domo_offline_queue_v1';
    const SNAPSHOT_KEY = 'domo_shopping_snapshot_v1';
    let isSyncing = false;

    function readJson(key, fallback) {
        try {
            const raw = localStorage.getItem(key);
            if (!raw) return fallback;
            const parsed = JSON.parse(raw);
            return parsed != null ? parsed : fallback;
        } catch (e) {
            return fallback;
        }
    }

    function writeJson(key, value) {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch (e) {}
    }

    function getQueue() {
        const q = readJson(QUEUE_KEY, []);
        return Array.isArray(q) ? q : [];
    }

    function setQueue(q) {
        writeJson(QUEUE_KEY, q);
        updateBadges();
    }

    function saveShoppingSnapshot(data) {
        writeJson(SNAPSHOT_KEY, {
            saved_at: new Date().toISOString(),
            pending: Array.isArray(data.pending) ? data.pending : [],
            purchased: Array.isArray(data.purchased) ? data.purchased : [],
        });
    }

    function loadShoppingSnapshot() {
        return readJson(SNAPSHOT_KEY, { saved_at: null, pending: [], purchased: [] });
    }

    function isLikelyNetworkError(err) {
        if (!navigator.onLine) return true;
        const msg = String((err && err.message) || '');
        return (
            err instanceof TypeError ||
            msg.includes('Failed to fetch') ||
            msg.includes('NetworkError') ||
            msg.includes('Load failed') ||
            msg.includes('network')
        );
    }

    function enqueueShoppingAction(op) {
        const queue = getQueue();
        queue.push(
            Object.assign(
                {
                    qid: 'q_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7),
                    queued_at: new Date().toISOString(),
                },
                op
            )
        );
        setQueue(queue);
    }

    function updateBadges() {
        const count = getQueue().length;
        const offline = !navigator.onLine;
        const pill = document.getElementById('domoOfflinePill');
        const pillText = document.getElementById('domoOfflinePillText');
        const banner = document.getElementById('shoppingOfflineBanner');
        const bannerText = document.getElementById('shoppingOfflineBannerText');
        const syncBtn = document.getElementById('btnSyncOfflineNow');

        let label = '';
        if (isSyncing) {
            label = `Sincronizzazione (${count})...`;
        } else if (offline && count > 0) {
            label = `Offline — ${count} ${count === 1 ? 'modifica' : 'modifiche'} in coda`;
        } else if (offline) {
            label = 'Modalita Offline (cache attiva)';
        } else if (count > 0) {
            label = `${count} ${count === 1 ? 'modifica' : 'modifiche'} da sincronizzare`;
        }

        if (pill && pillText) {
            pill.hidden = !label;
            pillText.textContent = label;
        }
        if (banner && bannerText) {
            banner.hidden = !label;
            bannerText.textContent = label;
        }
        if (syncBtn) {
            syncBtn.hidden = offline || count === 0 || isSyncing;
        }
    }

    async function syncQueue(silent = false) {
        if (isSyncing || !navigator.onLine) {
            updateBadges();
            return { synced: 0, remaining: getQueue().length };
        }

        const queue = getQueue();
        if (!queue.length) {
            updateBadges();
            return { synced: 0, remaining: 0 };
        }

        isSyncing = true;
        updateBadges();

        const tempIdMap = {};
        const remaining = [];
        let synced = 0;
        let droppedConflicts = 0;

        for (let i = 0; i < queue.length; i++) {
            const op = queue[i];
            const body = Object.assign({}, op.payload || {});

            // Risolvi eventuale ID temporaneo creato offline
            if (body.id && typeof body.id === 'string' && body.id.startsWith('temp_')) {
                if (tempIdMap[body.id]) {
                    body.id = tempIdMap[body.id];
                } else {
                    droppedConflicts++;
                    continue;
                }
            }

            try {
                const res = await window.Domo.api('api/shopping.php', {
                    method: 'POST',
                    body,
                });
                if (op.temp_id && res && res.id) {
                    tempIdMap[op.temp_id] = res.id;
                }
                synced++;
            } catch (err) {
                if (isLikelyNetworkError(err)) {
                    // Connessione persa di nuovo: conserva questa e tutte le operazioni successive
                    remaining.push(...queue.slice(i));
                    break;
                }
                // Conflitto logico (es. voce gia eliminata da altro familiare = 404): scarta in sicurezza
                droppedConflicts++;
            }
        }

        isSyncing = false;
        setQueue(remaining);

        if (synced > 0) {
            if (!silent && window.Domo) {
                const extra = droppedConflicts > 0 ? ` (${droppedConflicts} conflitti risolti)` : '';
                window.Domo.toast(`Sincronizzate ${synced} modifiche offline${extra}!`, 'success');
            }
            window.dispatchEvent(new CustomEvent('domo:offline-synced', { detail: { synced, droppedConflicts } }));
        }

        return { synced, remaining: remaining.length };
    }

    document.addEventListener('DOMContentLoaded', () => {
        updateBadges();

        const pill = document.getElementById('domoOfflinePill');
        if (pill) {
            pill.addEventListener('click', () => {
                if (navigator.onLine) {
                    syncQueue(false);
                } else if (window.Domo) {
                    window.Domo.toast('Sei offline: le modifiche verranno sincronizzate appena torna la rete.', 'warning');
                }
            });
        }

        window.addEventListener('online', () => {
            updateBadges();
            syncQueue(false);
        });
        window.addEventListener('offline', () => {
            updateBadges();
            if (window.Domo) {
                window.Domo.toast('Modalita Offline attiva: puoi continuare a spuntare e aggiungere voci alla Spesa.', 'warning', 4200);
            }
        });

        // Se siamo tornati online con elementi in coda da una sessione precedente, sincronizza subito
        if (navigator.onLine && getQueue().length > 0) {
            window.setTimeout(() => syncQueue(false), 600);
        }
    });

    window.DomoOffline = {
        getQueue,
        saveShoppingSnapshot,
        loadShoppingSnapshot,
        enqueueShoppingAction,
        isLikelyNetworkError,
        syncQueue,
        updateBadges,
    };
})();
