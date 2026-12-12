/**
 * Domo - Core JS (Tema chiaro/scuro, API CSRF helper, Drawer mobile, Modali, Toast, PWA).
 */
(function () {
    'use strict';

    const metaCsrf = document.querySelector('meta[name="csrf-token"]');
    const metaBase = document.querySelector('meta[name="domo-base"]');
    const baseUrl = metaBase ? metaBase.getAttribute('content') || '' : '';

    function url(path) {
        const clean = String(path || '').replace(/^\/+/, '');
        return baseUrl ? `${baseUrl}/${clean}` : `./${clean}`;
    }

    function csrfToken() {
        return metaCsrf ? metaCsrf.getAttribute('content') || '' : '';
    }

    function toast(message, type = 'info', duration = 3200) {
        const stack = document.getElementById('toastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.textContent = message;
        stack.appendChild(el);
        window.setTimeout(() => {
            el.style.opacity = '0';
            el.style.transition = 'opacity 0.2s ease';
            window.setTimeout(() => el.remove(), 220);
        }, duration);
    }

    async function api(path, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const headers = Object.assign(
            {
                Accept: 'application/json',
            },
            options.headers || {}
        );

        let body = options.body;
        if (method !== 'GET' && method !== 'HEAD') {
            headers['X-CSRF-Token'] = csrfToken();
            if (body && !(body instanceof FormData) && typeof body === 'object') {
                headers['Content-Type'] = 'application/json';
                body = JSON.stringify(body);
            }
        }

        const res = await fetch(url(path), {
            method,
            headers,
            body,
            credentials: 'same-origin',
        });

        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = { ok: false, error: `Risposta non valida dal server (HTTP ${res.status})` };
        }

        if (!res.ok || !data || data.ok === false) {
            const msg = (data && data.error) || `Errore operazione (HTTP ${res.status})`;
            throw new Error(msg);
        }

        return data;
    }

    // ------------------------------------------------------------------------
    // Gestione Temi Modulari (switch rapido chiaro/scuro + cambio live tema)
    // ------------------------------------------------------------------------
    function applyThemeLink(slug, variant) {
        const link = document.getElementById('domoThemeCss');
        if (link) {
            link.setAttribute('href', url(`themes/${slug}/theme.css?v=${Date.now()}`));
        }
        document.documentElement.setAttribute('data-theme-slug', slug);
        if (variant) {
            document.documentElement.setAttribute('data-theme', variant);
        }
    }

    function applyTheme(theme) {
        const currentSlug = document.documentElement.getAttribute('data-theme-slug') || 'nordic-light';
        const resolved =
            theme === 'system'
                ? window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches
                    ? 'dark'
                    : 'light'
                : theme;
        document.documentElement.setAttribute('data-theme', resolved);
        const targetSlug = resolved === 'dark'
            ? (localStorage.getItem('domo_last_dark_theme') || 'deep-marine')
            : (localStorage.getItem('domo_last_light_theme') || 'nordic-light');
        if (targetSlug !== currentSlug) {
            applyThemeLink(targetSlug, resolved);
        }
    }

    async function toggleTheme() {
        const currentVariant = document.documentElement.getAttribute('data-theme') || 'light';
        const currentSlug = document.documentElement.getAttribute('data-theme-slug') || 'nordic-light';
        if (currentVariant === 'dark') {
            localStorage.setItem('domo_last_dark_theme', currentSlug);
        } else {
            localStorage.setItem('domo_last_light_theme', currentSlug);
        }

        const nextVariant = currentVariant === 'dark' ? 'light' : 'dark';
        const nextSlug = nextVariant === 'dark'
            ? (localStorage.getItem('domo_last_dark_theme') || 'deep-marine')
            : (localStorage.getItem('domo_last_light_theme') || 'nordic-light');

        applyThemeLink(nextSlug, nextVariant);
        try {
            await api('api/themes.php', {
                method: 'POST',
                body: { action: 'activate', slug: nextSlug, keep_overrides: 0 },
            });
            const customLink = document.getElementById('domoCustomCss');
            if (customLink) {
                customLink.setAttribute('href', url(`api/themes.php?action=custom_css&v=${Date.now()}`));
            }
        } catch (e) {}
    }

    // ------------------------------------------------------------------------
    // Drawer Mobile
    // ------------------------------------------------------------------------
    function initSidebar() {
        const sidebar = document.getElementById('domoSidebar');
        const backdrop = document.getElementById('sidebarBackdrop');
        const openBtn = document.getElementById('openSidebarBtn');
        const closeBtn = document.getElementById('closeSidebarBtn');
        const bottomMoreBtn = document.getElementById('bottomMoreBtn');

        if (!sidebar) return;

        const open = () => {
            sidebar.classList.add('is-open');
            if (backdrop) backdrop.hidden = false;
        };

        const close = () => {
            sidebar.classList.remove('is-open');
            if (backdrop) backdrop.hidden = true;
        };

        if (openBtn) openBtn.addEventListener('click', open);
        if (bottomMoreBtn) bottomMoreBtn.addEventListener('click', open);
        if (closeBtn) closeBtn.addEventListener('click', close);
        if (backdrop) backdrop.addEventListener('click', close);
    }

    // ------------------------------------------------------------------------
    // Modali riutilizzabili (data-modal-open="id" / data-modal-close)
    // ------------------------------------------------------------------------
    function openModal(id) {
        const el = document.getElementById(id);
        if (el) el.hidden = false;
    }

    function closeModal(id) {
        const el = id ? document.getElementById(id) : null;
        if (el) {
            el.hidden = true;
            return;
        }
        document.querySelectorAll('.modal-backdrop').forEach((m) => {
            m.hidden = true;
        });
    }

    function initModals() {
        document.addEventListener('click', (ev) => {
            const openTrigger = ev.target.closest('[data-modal-open]');
            if (openTrigger) {
                ev.preventDefault();
                openModal(openTrigger.getAttribute('data-modal-open'));
                return;
            }

            const closeTrigger = ev.target.closest('[data-modal-close]');
            if (closeTrigger) {
                ev.preventDefault();
                const backdrop = closeTrigger.closest('.modal-backdrop');
                if (backdrop) backdrop.hidden = true;
                return;
            }

            if (ev.target.classList && ev.target.classList.contains('modal-backdrop')) {
                ev.target.hidden = true;
            }
        });

        document.addEventListener('keydown', (ev) => {
            if (ev.key === 'Escape') closeModal();
        });
    }

    // ------------------------------------------------------------------------
    // Filtro rapido client-side per tabelle / liste
    // ------------------------------------------------------------------------
    function initQuickFilters() {
        document.querySelectorAll('[data-filter-target]').forEach((input) => {
            const targetSelector = input.getAttribute('data-filter-target');
            input.addEventListener('input', () => {
                const q = input.value.trim().toLowerCase();
                document.querySelectorAll(targetSelector).forEach((row) => {
                    const text = (row.textContent || '').toLowerCase();
                    row.hidden = q !== '' && !text.includes(q);
                });
            });
        });
    }

    // ------------------------------------------------------------------------
    // PWA Service Worker + Prompt Installazione
    // ------------------------------------------------------------------------
    function initPwa() {
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                const hadController = Boolean(navigator.serviceWorker.controller);
                navigator.serviceWorker.register(url('sw.js'), { updateViaCache: 'none' })
                    .then((reg) => {
                        reg.update().catch(() => {});
                    })
                    .catch(() => {});

                let reloadedOnSw = false;
                navigator.serviceWorker.addEventListener('controllerchange', () => {
                    if (hadController && !reloadedOnSw) {
                        reloadedOnSw = true;
                        window.location.reload();
                    }
                });
            });
        }

        let deferredPrompt = null;
        const installBtn = document.getElementById('pwaInstallBtn');

        window.addEventListener('beforeinstallprompt', (ev) => {
            ev.preventDefault();
            deferredPrompt = ev;
            if (installBtn) installBtn.hidden = false;
        });

        if (installBtn) {
            installBtn.addEventListener('click', async () => {
                if (!deferredPrompt) return;
                deferredPrompt.prompt();
                await deferredPrompt.userChoice;
                deferredPrompt = null;
                installBtn.hidden = true;
            });
        }
    }

    // ------------------------------------------------------------------------
    // Creazione rapida al volo di una voce lookup ("+" accanto alle tendine)
    // ------------------------------------------------------------------------
    const lookupDomainLabels = {
        shopping_category: { title: 'Nuovo reparto / categoria spesa', placeholder: 'es. Biologico, Surgelati, Macelleria...' },
        pantry_location: { title: 'Nuova ubicazione dispensa', placeholder: 'es. Cantina, Garage, Dispensa alta...' },
        house_room: { title: 'Nuova stanza / zona casa', placeholder: 'es. Camera 3, Studio, Veranda...' },
        pet_care_type: { title: 'Nuovo tipo cura / attivita animali', placeholder: 'es. Toelettatura, Pesatura, Fisioterapia...' },
    };

    function ensureQuickLookupModal() {
        let backdrop = document.getElementById('domoQuickLookupModal');
        if (backdrop) return backdrop;

        backdrop = document.createElement('div');
        backdrop.id = 'domoQuickLookupModal';
        backdrop.className = 'modal-backdrop';
        backdrop.hidden = true;
        backdrop.innerHTML = `
            <div class="modal" style="max-width:440px;" role="dialog" aria-modal="true" aria-labelledby="quickLookupTitle">
                <div class="modal-header">
                    <h3 id="quickLookupTitle">Aggiungi voce</h3>
                    <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
                </div>
                <form id="domoQuickLookupForm" class="stack-md">
                    <div class="field">
                        <label for="ql_label">Nome *</label>
                        <input type="text" id="ql_label" required maxlength="100" autocomplete="off">
                    </div>
                    <div class="field">
                        <label for="ql_color">Colore badge (opzionale)</label>
                        <input type="color" id="ql_color" value="#0f766e" style="height:42px;padding:0.2rem;">
                    </div>
                    <div class="toolbar" style="justify-content:flex-end;">
                        <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                        <button type="submit" class="btn btn-primary">Aggiungi e seleziona</button>
                    </div>
                </form>
            </div>
        `;
        document.body.appendChild(backdrop);
        return backdrop;
    }

    function openQuickLookup(domain, targetSelect, syncSelectors = [], onCreated = null) {
        const meta = lookupDomainLabels[domain] || { title: 'Nuova voce', placeholder: 'Nome...' };
        const backdrop = ensureQuickLookupModal();
        const form = backdrop.querySelector('#domoQuickLookupForm');
        const labelInp = backdrop.querySelector('#ql_label');
        const colorInp = backdrop.querySelector('#ql_color');

        backdrop.querySelector('#quickLookupTitle').textContent = meta.title;
        labelInp.placeholder = meta.placeholder;
        labelInp.value = '';
        colorInp.value = '#0f766e';
        backdrop.hidden = false;
        window.setTimeout(() => labelInp.focus(), 40);

        form.onsubmit = async (ev) => {
            ev.preventDefault();
            const label = labelInp.value.trim();
            if (!label) return;
            try {
                const res = await api('api/lookups.php', {
                    method: 'POST',
                    body: {
                        action: 'create',
                        domain,
                        label,
                        icon_or_color: colorInp.value || '#0f766e',
                    },
                });
                const created = res.item || { label };
                const addOptionTo = (sel, selectIt) => {
                    if (!sel || sel.tagName !== 'SELECT') return;
                    let opt = Array.from(sel.options).find((o) => o.value === created.label);
                    if (!opt) {
                        opt = document.createElement('option');
                        opt.value = created.label;
                        opt.textContent = created.label;
                        sel.appendChild(opt);
                    }
                    if (selectIt) {
                        sel.value = created.label;
                        sel.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                };

                addOptionTo(targetSelect, true);
                syncSelectors.forEach((selector) => {
                    document.querySelectorAll(selector).forEach((el) => {
                        if (el !== targetSelect) addOptionTo(el, false);
                    });
                });

                backdrop.hidden = true;
                toast(`"${created.label}" aggiunta e selezionata.`, 'success');
                if (typeof onCreated === 'function') onCreated(created);
            } catch (err) {
                toast(err.message, 'danger');
            }
        };
    }

    function initQuickLookupButtons() {
        document.addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-quick-lookup]');
            if (!btn) return;
            ev.preventDefault();
            const domain = btn.getAttribute('data-quick-lookup');
            const targetSel = document.querySelector(btn.getAttribute('data-target-select') || '');
            const syncRaw = btn.getAttribute('data-sync-selects') || '';
            const syncList = syncRaw ? syncRaw.split(',').map((s) => s.trim()).filter(Boolean) : [];
            openQuickLookup(domain, targetSel, syncList);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        initSidebar();
        initModals();
        initQuickFilters();
        initQuickLookupButtons();
        initPwa();

        const btnSide = document.getElementById('themeToggleBtn');
        const btnTop = document.getElementById('themeToggleTopBtn');
        if (btnSide) btnSide.addEventListener('click', toggleTheme);
        if (btnTop) btnTop.addEventListener('click', toggleTheme);
    });

    // ------------------------------------------------------------------------
    // Gestore modale Allegati Protetti (Manutenzioni e Animali -> api/download.php)
    // ------------------------------------------------------------------------
    function openAttachmentsModal(entityType, entityId, title, canOperate) {
        let backdrop = document.getElementById('domoAttachmentsModal');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'domoAttachmentsModal';
            backdrop.className = 'modal-backdrop';
            backdrop.hidden = true;
            backdrop.innerHTML = `
                <div class="modal" style="max-width:600px;" role="dialog" aria-modal="true" aria-labelledby="attModalTitle">
                    <div class="modal-header">
                        <h3 id="attModalTitle">Allegati</h3>
                        <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
                    </div>
                    <div id="attModalBody" class="stack-md"></div>
                </div>
            `;
            document.body.appendChild(backdrop);
        }

        const escHtml = (s) => {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML;
        };
        const fmtSize = (b) => {
            const n = Number(b || 0);
            if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
            return Math.max(1, Math.round(n / 1024)) + ' KB';
        };

        backdrop.querySelector('#attModalTitle').textContent = 'Allegati — ' + title;
        const body = backdrop.querySelector('#attModalBody');
        backdrop.hidden = false;

        async function refreshList() {
            const listEl = body.querySelector('#attListContainer');
            if (!listEl) return;
            listEl.innerHTML = '<p class="muted">Caricamento allegati...</p>';
            try {
                const res = await api(`api/download.php?entity_type=${encodeURIComponent(entityType)}&entity_id=${encodeURIComponent(entityId)}`);
                const items = res.items || [];
                if (!items.length) {
                    listEl.innerHTML = '<div class="empty-inline">Nessun allegato caricato per questa scheda.</div>';
                    return;
                }
                listEl.innerHTML = items.map((a) => `
                    <div class="pantry-row">
                        <div class="item-main">
                            <strong>${escHtml(a.original_name)}</strong>
                            <small class="muted">
                                ${fmtSize(a.file_size)} · ${escHtml(a.uploaded_by_name || 'Utente')} · ${escHtml((a.created_at || '').slice(0, 16))}
                                ${a.notes ? ' · ' + escHtml(a.notes) : ''}
                            </small>
                        </div>
                        <div class="toolbar-group">
                            <a class="btn btn-soft btn-sm" href="${escHtml(url('api/download.php?id=' + a.id))}" target="_blank" rel="noopener">Apri</a>
                            <a class="btn btn-ghost btn-sm" href="${escHtml(url('api/download.php?id=' + a.id + '&download=1'))}">Scarica</a>
                            ${canOperate ? `<button type="button" class="btn btn-danger btn-sm" data-att-del="${a.id}">Elimina</button>` : ''}
                        </div>
                    </div>
                `).join('');

                listEl.querySelectorAll('[data-att-del]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        if (!window.confirm('Eliminare definitivamente questo allegato?')) return;
                        try {
                            await api('api/upload.php', {
                                method: 'POST',
                                body: { action: 'delete', id: Number(btn.getAttribute('data-att-del')) },
                            });
                            toast('Allegato eliminato.', 'success');
                            refreshList();
                        } catch (err) {
                            toast(err.message, 'danger');
                        }
                    });
                });
            } catch (err) {
                listEl.innerHTML = `<div class="alert alert-danger">${escHtml(err.message)}</div>`;
            }
        }

        body.innerHTML = `
            ${canOperate ? `
                <form id="attUploadForm" class="stack-sm" style="padding:0.85rem;border:1px solid var(--border);border-radius:8px;background:var(--bg-subtle);">
                    <div class="field">
                        <label for="attFileInput">Carica foto o documento (JPG, PNG, WEBP, PDF · max 5 MB)</label>
                        <input type="file" id="attFileInput" name="file" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" required>
                    </div>
                    <div class="toolbar-group">
                        <input type="text" id="attNotesInput" name="notes" class="input-inline" style="flex:1;" placeholder="Descrizione (es. Libretto caldaia 2026, Fattura, Referto vet)" maxlength="255">
                        <button type="submit" class="btn btn-primary btn-sm" id="attUploadBtn">Carica allegato</button>
                    </div>
                </form>
            ` : ''}
            <div id="attListContainer" class="stack-sm"></div>
        `;

        const upForm = body.querySelector('#attUploadForm');
        if (upForm) {
            upForm.addEventListener('submit', async (ev) => {
                ev.preventDefault();
                const fileInp = body.querySelector('#attFileInput');
                if (!fileInp.files || !fileInp.files[0]) return;
                const upBtn = body.querySelector('#attUploadBtn');
                upBtn.disabled = true;
                upBtn.textContent = 'Caricamento...';

                const fd = new FormData();
                fd.append('action', 'upload');
                fd.append('entity_type', entityType);
                fd.append('entity_id', String(entityId));
                fd.append('notes', body.querySelector('#attNotesInput').value.trim());
                fd.append('file', fileInp.files[0]);

                try {
                    await api('api/upload.php', { method: 'POST', body: fd });
                    upForm.reset();
                    toast('Allegato salvato in modo protetto!', 'success');
                    refreshList();
                } catch (err) {
                    toast(err.message, 'danger');
                } finally {
                    upBtn.disabled = false;
                    upBtn.textContent = 'Carica allegato';
                }
            });
        }

        refreshList();
    }

    // ------------------------------------------------------------------------
    // Tabelle responsive -> Card verticali su smartphone (auto-assegna data-label)
    // ------------------------------------------------------------------------
    function annotateResponsiveTable(table) {
        if (!table || !table.classList || !table.classList.contains('data-table')) return;
        const headers = Array.from(table.querySelectorAll('thead th')).map((th) => (th.textContent || '').trim());
        if (!headers.length) return;
        table.querySelectorAll('tbody tr').forEach((tr) => {
            const cells = Array.from(tr.children).filter((el) => el.tagName === 'TD');
            cells.forEach((td, idx) => {
                if (td.hasAttribute('colspan') || td.hasAttribute('data-label')) return;
                if (headers[idx]) {
                    td.setAttribute('data-label', headers[idx]);
                }
            });
        });
    }

    function initResponsiveTables() {
        document.querySelectorAll('table.data-table').forEach(annotateResponsiveTable);
        const root = document.querySelector('.content-wrap') || document.body;
        if (!root || typeof MutationObserver === 'undefined') return;
        const obs = new MutationObserver((mutations) => {
            const touched = new Set();
            for (const m of mutations) {
                const tbl = m.target && m.target.closest ? m.target.closest('table.data-table') : null;
                if (tbl) {
                    touched.add(tbl);
                } else if (m.addedNodes && m.addedNodes.length) {
                    m.addedNodes.forEach((n) => {
                        if (n.nodeType !== 1) return;
                        if (n.matches && n.matches('table.data-table')) touched.add(n);
                        if (n.querySelectorAll) {
                            n.querySelectorAll('table.data-table').forEach((t) => touched.add(t));
                        }
                    });
                }
            }
            touched.forEach(annotateResponsiveTable);
        });
        obs.observe(root, { childList: true, subtree: true });
    }

    // ------------------------------------------------------------------------
    // Aggiornamento automatico App Badge (icona schermata Home PWA Android/iOS)
    // ------------------------------------------------------------------------
    async function syncAppBadge() {
        if (typeof navigator.setAppBadge !== 'function' && typeof navigator.clearAppBadge !== 'function') {
            return;
        }
        try {
            const res = await api('api/notification_action.php?action=badge_count');
            const n = Number((res && res.badge_count) || 0);
            if (n > 0 && typeof navigator.setAppBadge === 'function') {
                await navigator.setAppBadge(Math.round(n));
            } else if (typeof navigator.clearAppBadge === 'function') {
                await navigator.clearAppBadge();
            }
        } catch (e) {}
    }

    function initAppBadgeSync() {
        if (document.body && document.body.classList.contains('app-body')) {
            syncAppBadge();
            window.addEventListener('domo:timer-completed', syncAppBadge);
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.addEventListener('message', (ev) => {
                    const msg = ev.data || {};
                    if (msg.type === 'DOMO_PUSH_ACTION_DONE') {
                        if (msg.message) {
                            toast(msg.message, 'success');
                        }
                        syncAppBadge();
                    }
                });
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            initResponsiveTables();
            initAppBadgeSync();
        });
    } else {
        initResponsiveTables();
        initAppBadgeSync();
    }

    // ------------------------------------------------------------------------
    // Dialogo condiviso Eliminazione Granulare Ricorrenze (stile Google Calendar)
    // Usato sia in Pulizie & Attivita Casa sia nel popover del Calendario.
    // ------------------------------------------------------------------------
    function confirmRecurrenceDelete(opts = {}) {
        const title = String(opts.title || 'questa attivita');
        const dateLabel = String(opts.dateLabel || '');
        const isRecurring = Boolean(opts.isRecurring);

        if (!isRecurring) {
            const ok = window.confirm(`Eliminare "${title}"?`);
            return Promise.resolve(ok ? 'all' : null);
        }

        let backdrop = document.getElementById('domoRecDeleteBackdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.className = 'modal-backdrop';
            backdrop.id = 'domoRecDeleteBackdrop';
            backdrop.hidden = true;
            backdrop.innerHTML = `
                <div class="modal" style="max-width:450px;" role="dialog" aria-modal="true" aria-labelledby="domoRecDelTitle">
                    <div class="modal-header">
                        <h3 id="domoRecDelTitle">Elimina attivita ricorrente</h3>
                        <button type="button" class="icon-btn" id="domoRecDelCloseBtn" aria-label="Chiudi">&times;</button>
                    </div>
                    <p class="muted" id="domoRecDelSub" style="font-size:0.86rem;margin:0 0 0.75rem;"></p>
                    <form id="domoRecDelForm" class="stack-sm">
                        <label class="domo-rec-opt">
                            <input type="radio" name="domo_del_scope" value="single" checked>
                            <div>
                                <strong>Solo questa occorrenza</strong>
                                <small class="muted">Elimina solo questa data, lasciando intatte le altre ripetizioni future e lo storico passato.</small>
                            </div>
                        </label>
                        <label class="domo-rec-opt">
                            <input type="radio" name="domo_del_scope" value="following">
                            <div>
                                <strong>Questa e le successive</strong>
                                <small class="muted">Chiude la serie a partire da questa data eliminando tutte le future programmate (conserva lo storico passato).</small>
                            </div>
                        </label>
                        <label class="domo-rec-opt is-danger">
                            <input type="radio" name="domo_del_scope" value="all">
                            <div>
                                <strong>Tutta la serie</strong>
                                <small class="muted">Elimina definitivamente l'intera serie ricorrente e tutte le relative occorrenze programmate.</small>
                            </div>
                        </label>
                        <div class="toolbar" style="justify-content:flex-end;margin-top:0.5rem;">
                            <button type="button" class="btn btn-ghost" id="domoRecDelCancelBtn">Annulla</button>
                            <button type="submit" class="btn btn-danger">Elimina</button>
                        </div>
                    </form>
                </div>
            `;
            document.body.appendChild(backdrop);
        }

        const subEl = backdrop.querySelector('#domoRecDelSub');
        const formEl = backdrop.querySelector('#domoRecDelForm');
        const closeBtn = backdrop.querySelector('#domoRecDelCloseBtn');
        const cancelBtn = backdrop.querySelector('#domoRecDelCancelBtn');

        subEl.textContent = dateLabel ? `"${title}" · ${dateLabel}` : `"${title}"`;
        const firstRadio = formEl.querySelector('input[value="single"]');
        if (firstRadio) firstRadio.checked = true;
        backdrop.hidden = false;

        return new Promise((resolve) => {
            function finish(val) {
                backdrop.hidden = true;
                formEl.removeEventListener('submit', onSubmit);
                closeBtn.removeEventListener('click', onCancel);
                cancelBtn.removeEventListener('click', onCancel);
                backdrop.removeEventListener('click', onBackdrop);
                document.removeEventListener('keydown', onEsc);
                resolve(val);
            }
            function onSubmit(e) {
                e.preventDefault();
                const checked = formEl.querySelector('input[name="domo_del_scope"]:checked');
                finish(checked ? checked.value : 'single');
            }
            function onCancel() {
                finish(null);
            }
            function onBackdrop(e) {
                if (e.target === backdrop) finish(null);
            }
            function onEsc(e) {
                if (e.key === 'Escape') finish(null);
            }
            formEl.addEventListener('submit', onSubmit);
            closeBtn.addEventListener('click', onCancel);
            cancelBtn.addEventListener('click', onCancel);
            backdrop.addEventListener('click', onBackdrop);
            document.addEventListener('keydown', onEsc);
        });
    }

    window.Domo = {
        url,
        csrfToken,
        api,
        toast,
        applyTheme,
        toggleTheme,
        openModal,
        closeModal,
        openQuickLookup,
        openAttachmentsModal,
        annotateResponsiveTable,
        syncAppBadge,
        confirmRecurrenceDelete,
    };
})();
