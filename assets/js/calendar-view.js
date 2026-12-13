/**
 * Domo - Motore Calendario Interattivo (stile Google Calendar)
 * 5 viste: Giorno, 3 Giorni, Settimana, Settimana Feriale, Mese.
 * Drag & Drop unificato (mouse + touch long-press PWA), resize durata, Undo toast.
 * Zero dipendenze esterne, CSP 'self'.
 */
(function () {
    'use strict';

    const START_HOUR = 6;   // 06:00
    const END_HOUR = 23;    // 23:00
    const TOTAL_HOURS = END_HOUR - START_HOUR; // 17 ore
    const SNAP_MINUTES = 15;
    const STORAGE_VIEW_KEY = 'domo_cal_view_v1';
    const STORAGE_DOMAINS_KEY = 'domo_cal_domains_v1';

    const VALID_VIEWS = ['day', '3days', 'week', 'workweek', 'month'];
    const VIEW_LABELS = {
        day: 'Giorno',
        '3days': '3 Giorni',
        week: 'Settimana',
        workweek: 'Feriale',
        month: 'Mese',
    };

    const DOMAIN_META = {
        cleaning: {
            label: 'Pulizie & Casa',
            icon: '🧹',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.9 4.6L18.5 9.5l-4.6 1.9L12 16l-1.9-4.6L5.5 9.5l4.6-1.9L12 3z"/><path d="M5 19l1-2.5L8.5 15.5 6 14.5 5 12l-1 2.5-2.5 1 2.5 1L5 19z"/><path d="M19 20l.8-2 2-.8-2-.8-.8-2-.8 2-2 .8 2 .8.8 2z"/></svg>',
            color: '#d97706',
        },
        maintenance: {
            label: 'Manut. & Scadenze',
            icon: '🔧',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4l-6 6a2 2 0 1 0 2.8 2.8l6-6a4 4 0 0 0 5.4-5.4l-2.2 2.2-2.8-2.8 2.2-2.2z"/></svg>',
            color: '#0f766e',
        },
        garden: {
            label: 'Giardino',
            icon: '🌿',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>',
            color: '#15803d',
        },
        pets: {
            label: 'Animali',
            icon: '🐾',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="4" r="2"/><circle cx="18" cy="8" r="2"/><circle cx="20" cy="16" r="2"/><path d="M9 10a5 5 0 0 1 5 5v3.5a3.5 3.5 0 0 1-6.84 1.045Q6.52 17.48 4.46 16.84A3.5 3.5 0 0 1 5.5 10Z"/></svg>',
            color: '#7e22ce',
        },
        personal_care: {
            label: 'Cura Persona',
            icon: '❤️',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>',
            color: '#e11d48',
        },
        recipes: {
            label: 'Pasti',
            icon: '🍽️',
            svg: '<svg class="dcal-dom-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg>',
            color: '#d9480f',
        },
    };

    const DAYS_SHORT = ['Dom', 'Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab'];
    const DAYS_INITIAL = ['D', 'L', 'M', 'M', 'G', 'V', 'S'];
    const DAYS_LONG = ['Domenica', 'Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato'];
    const MONTHS_LONG = [
        'Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno',
        'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre',
    ];
    const MONTHS_SHORT = ['Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic'];

    // ------------------------------------------------------------------------
    // Utilità date/ore
    // ------------------------------------------------------------------------
    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function toIsoDate(d) {
        return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
    }

    function parseIsoDate(str) {
        const parts = String(str || '').split('-').map(Number);
        if (parts.length !== 3 || !parts[0] || !parts[1] || !parts[2]) {
            const now = new Date();
            return new Date(now.getFullYear(), now.getMonth(), now.getDate());
        }
        return new Date(parts[0], parts[1] - 1, parts[2]);
    }

    function addDays(d, delta) {
        const next = new Date(d.getFullYear(), d.getMonth(), d.getDate());
        next.setDate(next.getDate() + delta);
        return next;
    }

    function startOfWeekMonday(d) {
        const dow = d.getDay(); // 0=Dom..6=Sab
        const diff = dow === 0 ? -6 : 1 - dow;
        return addDays(d, diff);
    }

    function timeToMinutes(hhmm) {
        const m = /^(\d{2}):(\d{2})$/.exec(String(hhmm || ''));
        if (!m) return null;
        return parseInt(m[1], 10) * 60 + parseInt(m[2], 10);
    }

    function minutesToTime(totalMin) {
        const clamped = Math.max(0, Math.min(23 * 60 + 45, Math.round(totalMin)));
        const h = Math.floor(clamped / 60);
        const m = clamped % 60;
        return `${pad2(h)}:${pad2(m)}`;
    }

    function formatShortDate(iso) {
        const d = parseIsoDate(iso);
        return `${DAYS_SHORT[d.getDay()]} ${d.getDate()} ${MONTHS_SHORT[d.getMonth()]}`;
    }

    function formatLongDate(iso) {
        const d = parseIsoDate(iso);
        return `${DAYS_LONG[d.getDay()]} ${d.getDate()} ${MONTHS_LONG[d.getMonth()]} ${d.getFullYear()}`;
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function safeColor(color, fallback) {
        return /^#[0-9a-fA-F]{6}$/.test(String(color || '')) ? color : (fallback || '#0b6e7c');
    }

    function getHourHeight(shellEl) {
        if (!shellEl) return 56;
        const val = parseFloat(getComputedStyle(shellEl).getPropertyValue('--dcal-hour-height'));
        return Number.isFinite(val) && val > 20 ? val : 56;
    }

    // ------------------------------------------------------------------------
    // Toast globale con pulsante Annulla (Undo)
    // ------------------------------------------------------------------------
    let activeUndoBar = null;
    let activeUndoTimer = null;

    function clearUndoBar() {
        if (activeUndoTimer) {
            window.clearTimeout(activeUndoTimer);
            activeUndoTimer = null;
        }
        if (activeUndoBar) {
            activeUndoBar.remove();
            activeUndoBar = null;
        }
    }

    function showUndoToast(message, onUndo) {
        clearUndoBar();
        const bar = document.createElement('div');
        bar.className = 'dcal-undo-bar';
        bar.setAttribute('role', 'status');
        bar.innerHTML = `
            <span>${escapeHtml(message)}</span>
            ${onUndo ? '<button type="button" class="dcal-undo-btn">Annulla</button>' : ''}
        `;
        document.body.appendChild(bar);
        activeUndoBar = bar;

        if (onUndo) {
            const btn = bar.querySelector('.dcal-undo-btn');
            if (btn) {
                btn.addEventListener('click', async () => {
                    btn.disabled = true;
                    btn.textContent = 'Ripristino…';
                    try {
                        await onUndo();
                    } finally {
                        clearUndoBar();
                    }
                });
            }
        }

        activeUndoTimer = window.setTimeout(clearUndoBar, 6500);
    }

    // ------------------------------------------------------------------------
    // Modali condivise (Dettaglio evento & Overflow giorno vista Mese)
    // ------------------------------------------------------------------------
    function ensureSharedModals() {
        let detailBackdrop = document.getElementById('dcalDetailBackdrop');
        if (!detailBackdrop) {
            detailBackdrop = document.createElement('div');
            detailBackdrop.className = 'modal-backdrop';
            detailBackdrop.id = 'dcalDetailBackdrop';
            detailBackdrop.hidden = true;
            detailBackdrop.innerHTML = `
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="dcalDetailTitle">
                    <div class="modal-header">
                        <div style="display:flex;flex-direction:column;gap:4px;">
                            <span class="dcal-detail-badge" id="dcalDetailBadge"></span>
                            <h3 class="modal-title" id="dcalDetailTitle" style="margin:0;">Dettaglio attività</h3>
                        </div>
                        <button type="button" class="icon-btn" id="dcalDetailCloseBtn" aria-label="Chiudi">✕</button>
                    </div>
                    <div id="dcalDetailBody"></div>
                    <div class="dcal-detail-actions" id="dcalDetailActions"></div>
                </div>
            `;
            document.body.appendChild(detailBackdrop);
            detailBackdrop.addEventListener('click', (e) => {
                if (e.target === detailBackdrop) detailBackdrop.hidden = true;
            });
            detailBackdrop.querySelector('#dcalDetailCloseBtn').addEventListener('click', () => {
                detailBackdrop.hidden = true;
            });
        }

        let overflowBackdrop = document.getElementById('dcalOverflowBackdrop');
        if (!overflowBackdrop) {
            overflowBackdrop = document.createElement('div');
            overflowBackdrop.className = 'modal-backdrop';
            overflowBackdrop.id = 'dcalOverflowBackdrop';
            overflowBackdrop.hidden = true;
            overflowBackdrop.innerHTML = `
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="dcalOverflowTitle">
                    <div class="modal-header">
                        <h3 class="modal-title" id="dcalOverflowTitle">Attività del giorno</h3>
                        <button type="button" class="icon-btn" id="dcalOverflowCloseBtn" aria-label="Chiudi">✕</button>
                    </div>
                    <div class="dcal-overflow-list" id="dcalOverflowList"></div>
                    <div class="modal-footer" style="margin-top:12px;">
                        <button type="button" class="btn btn-primary" id="dcalOverflowAddBtn">+ Nuova attività</button>
                        <button type="button" class="btn btn-secondary" id="dcalOverflowDoneBtn">Chiudi</button>
                    </div>
                </div>
            `;
            document.body.appendChild(overflowBackdrop);
            overflowBackdrop.addEventListener('click', (e) => {
                if (e.target === overflowBackdrop) overflowBackdrop.hidden = true;
            });
            overflowBackdrop.querySelector('#dcalOverflowCloseBtn').addEventListener('click', () => {
                overflowBackdrop.hidden = true;
            });
            overflowBackdrop.querySelector('#dcalOverflowDoneBtn').addEventListener('click', () => {
                overflowBackdrop.hidden = true;
            });
        }

        let scopeBackdrop = document.getElementById('dcalScopeBackdrop');
        if (!scopeBackdrop) {
            scopeBackdrop = document.createElement('div');
            scopeBackdrop.className = 'modal-backdrop';
            scopeBackdrop.id = 'dcalScopeBackdrop';
            scopeBackdrop.hidden = true;
            scopeBackdrop.innerHTML = `
                <div class="modal" style="max-width:440px;" role="dialog" aria-modal="true" aria-labelledby="dcalScopeTitle">
                    <div class="modal-header">
                        <h3 class="modal-title" id="dcalScopeTitle">Sposta attivita ricorrente</h3>
                        <button type="button" class="icon-btn" id="dcalScopeCloseBtn" aria-label="Chiudi">✕</button>
                    </div>
                    <p class="muted" id="dcalScopeSub" style="font-size:0.86rem;margin-bottom:0.75rem;"></p>
                    <form id="dcalScopeForm" class="stack-sm">
                        <label class="dcal-scope-opt">
                            <input type="radio" name="dcal_scope" value="single" checked>
                            <div>
                                <strong>Solo questa occorrenza</strong>
                                <small class="muted">Modifica solo questa data/ora come eccezione, lasciando invariate le altre.</small>
                            </div>
                        </label>
                        <label class="dcal-scope-opt">
                            <input type="radio" name="dcal_scope" value="following">
                            <div>
                                <strong>Questa e le successive</strong>
                                <small class="muted">Aggiorna questa data/ora e ricalcola tutte le future non ancora completate.</small>
                            </div>
                        </label>
                        <label class="dcal-scope-opt">
                            <input type="radio" name="dcal_scope" value="all">
                            <div>
                                <strong>Tutta la serie</strong>
                                <small class="muted">Applica il nuovo giorno/orario a tutte le occorrenze attive della serie.</small>
                            </div>
                        </label>
                        <div class="dcal-detail-actions" style="margin-top:0.4rem;">
                            <button type="button" class="btn btn-ghost" id="dcalScopeCancelBtn">Annulla</button>
                            <button type="submit" class="btn btn-primary">Conferma spostamento</button>
                        </div>
                    </form>
                </div>
            `;
            document.body.appendChild(scopeBackdrop);
        }

        return { detailBackdrop, overflowBackdrop, scopeBackdrop };
    }

    function askRecurrenceScope(ev, target) {
        const { scopeBackdrop } = ensureSharedModals();
        const subEl = scopeBackdrop.querySelector('#dcalScopeSub');
        const formEl = scopeBackdrop.querySelector('#dcalScopeForm');
        const closeBtn = scopeBackdrop.querySelector('#dcalScopeCloseBtn');
        const cancelBtn = scopeBackdrop.querySelector('#dcalScopeCancelBtn');

        const destTime = target.preserveTime
            ? (ev.time ? `ore ${ev.time}` : 'Tutto il giorno')
            : (target.allDay ? 'Tutto il giorno' : `ore ${target.time}`);
        subEl.textContent = `"${ev.title}" → ${formatShortDate(target.date)} · ${destTime}`;

        const singleRadio = formEl.querySelector('input[value="single"]');
        if (singleRadio) singleRadio.checked = true;
        scopeBackdrop.hidden = false;

        return new Promise((resolve) => {
            function finish(val) {
                scopeBackdrop.hidden = true;
                formEl.removeEventListener('submit', onSubmit);
                closeBtn.removeEventListener('click', onCancel);
                cancelBtn.removeEventListener('click', onCancel);
                scopeBackdrop.removeEventListener('click', onBackdrop);
                resolve(val);
            }
            function onSubmit(e) {
                e.preventDefault();
                const checked = formEl.querySelector('input[name="dcal_scope"]:checked');
                finish(checked ? checked.value : 'single');
            }
            function onCancel() {
                finish(null);
            }
            function onBackdrop(e) {
                if (e.target === scopeBackdrop) finish(null);
            }
            formEl.addEventListener('submit', onSubmit);
            closeBtn.addEventListener('click', onCancel);
            cancelBtn.addEventListener('click', onCancel);
            scopeBackdrop.addEventListener('click', onBackdrop);
        });
    }

    // ------------------------------------------------------------------------
    // Calcolo overlap colonne per eventi orari nello stesso giorno
    // ------------------------------------------------------------------------
    function layoutDayTimedEvents(dayEvents) {
        const items = dayEvents.map((ev) => {
            const rawStart = timeToMinutes(ev.time);
            const startMin = rawStart !== null ? rawStart : START_HOUR * 60;
            const dur = Math.max(15, Math.min(360, Number(ev.duration_minutes) || 30));
            const endMin = startMin + dur;
            return { ev, startMin, endMin, dur, col: 0, totalCols: 1 };
        });

        items.sort((a, b) => (a.startMin - b.startMin) || (b.dur - a.dur));

        // Raggruppa in cluster sovrapposti
        let cluster = [];
        let clusterEnd = -1;

        function finalizeCluster(group) {
            if (!group.length) return;
            const colEnds = [];
            group.forEach((it) => {
                let assigned = -1;
                for (let c = 0; c < colEnds.length; c++) {
                    if (colEnds[c] <= it.startMin) {
                        assigned = c;
                        break;
                    }
                }
                if (assigned === -1) {
                    assigned = colEnds.length;
                    colEnds.push(it.endMin);
                } else {
                    colEnds[assigned] = it.endMin;
                }
                it.col = assigned;
            });
            const total = Math.max(1, colEnds.length);
            group.forEach((it) => {
                it.totalCols = total;
            });
        }

        items.forEach((it) => {
            if (!cluster.length) {
                cluster.push(it);
                clusterEnd = it.endMin;
            } else if (it.startMin < clusterEnd) {
                cluster.push(it);
                clusterEnd = Math.max(clusterEnd, it.endMin);
            } else {
                finalizeCluster(cluster);
                cluster = [it];
                clusterEnd = it.endMin;
            }
        });
        finalizeCluster(cluster);

        return items;
    }

    // ------------------------------------------------------------------------
    // Istanza Calendario montabile
    // ------------------------------------------------------------------------
    function mount(containerEl, options = {}) {
        if (!containerEl) return null;

        const today = new Date();
        const todayIso = toIsoDate(today);

        // Vista iniziale: localStorage oppure 3days su smartphone / week su desktop
        let initialView = options.initialView || '';
        if (!VALID_VIEWS.includes(initialView)) {
            const savedView = localStorage.getItem(STORAGE_VIEW_KEY);
            if (savedView && VALID_VIEWS.includes(savedView)) {
                initialView = savedView;
            } else {
                initialView = window.innerWidth < 768 ? '3days' : 'week';
            }
        }

        // Domini iniziali: query ?domains=all, altrimenti localStorage, altrimenti defaultDomains
        const urlParams = new URLSearchParams(window.location.search);
        const queryDomains = urlParams.get('domains');
        let initialDomains = Array.isArray(options.defaultDomains) && options.defaultDomains.length
            ? options.defaultDomains.slice()
            : ['cleaning'];

        if (queryDomains === 'all') {
            initialDomains = ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care', 'recipes'];
        } else if (queryDomains) {
            initialDomains = queryDomains.split(',').map((s) => s.trim()).filter((s) => DOMAIN_META[s]);
        } else {
            try {
                const savedDom = JSON.parse(localStorage.getItem(STORAGE_DOMAINS_KEY) || 'null');
                if (Array.isArray(savedDom) && savedDom.length) {
                    initialDomains = savedDom.filter((d) => DOMAIN_META[d]);
                }
            } catch (e) {}
        }
        if (!initialDomains.length) initialDomains = ['cleaning'];

        const state = {
            view: initialView,
            anchor: new Date(today.getFullYear(), today.getMonth(), today.getDate()),
            activeDomains: new Set(initialDomains),
            allowedDomains: ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care', 'recipes'],
            events: [],
            eventsByUid: new Map(),
            loading: false,
            hasAutoScrolled: false,
            nowTimerId: null,
        };

        const canCreate = options.canCreate !== false && typeof options.onCreateSlot === 'function';
        const cleaningListUrl = typeof options.cleaningListUrl === 'string' && options.cleaningListUrl ? options.cleaningListUrl : '';

        // Struttura base DOM:
        // - Testata mobile 1 riga stile Google Calendar (Mese Anno | Oggi, +, ⋮)
        // - Barra desktop (Oggi, < >, periodo, 5 viste)
        // - Barra filtri dominio (pillole desktop / 4 cerchietti solo icona mobile)
        // - Griglia calendario + swipe touch
        containerEl.innerHTML = `
            <div class="dcal-shell">
                <div class="dcal-mobile-bar">
                    <h3 class="dcal-mobile-month" data-cal-mobile-month></h3>
                    <div class="dcal-mobile-actions">
                        <button type="button" class="dcal-m-today-btn" data-cal-action="today">Oggi</button>
                        ${canCreate ? '<button type="button" class="dcal-m-circle-btn is-add" data-cal-action="new" aria-label="Nuova attività" title="Nuova attività"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>' : ''}
                        <div class="dcal-m-menu-wrap">
                            <button type="button" class="dcal-m-circle-btn" data-cal-menu-toggle aria-label="Opzioni vista calendario" aria-haspopup="menu" aria-expanded="false" title="Cambia vista">
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>
                            </button>
                            <div class="dcal-mobile-menu" role="menu" data-cal-mobile-menu hidden></div>
                        </div>
                    </div>
                </div>
                <div class="dcal-toolbar">
                    <div class="dcal-nav-group">
                        <button type="button" class="dcal-nav-btn" data-cal-action="today">Oggi</button>
                        <button type="button" class="dcal-nav-btn is-icon" data-cal-action="prev" aria-label="Periodo precedente">‹</button>
                        <button type="button" class="dcal-nav-btn is-icon" data-cal-action="next" aria-label="Periodo successivo">›</button>
                        <h3 class="dcal-period-title" data-cal-period></h3>
                    </div>
                    <div class="dcal-view-pills" role="tablist" aria-label="Modalità vista calendario" data-cal-views></div>
                </div>
                <div class="dcal-filterbar">
                    <div class="dcal-domain-chips" data-cal-domains></div>
                </div>
                <div class="dcal-stage" data-cal-stage></div>
                <div class="dcal-footer-hint">Trascina un'attività per cambiare giorno o ora (con scelta Solo questa / Successive / Serie) · Clicca uno spazio vuoto per crearne una nuova</div>
            </div>
        `;

        const shellEl = containerEl.querySelector('.dcal-shell');
        const periodEl = containerEl.querySelector('[data-cal-period]');
        const mobileMonthEl = containerEl.querySelector('[data-cal-mobile-month]');
        const mobileMenuBtn = containerEl.querySelector('[data-cal-menu-toggle]');
        const mobileMenuEl = containerEl.querySelector('[data-cal-mobile-menu]');
        const viewsEl = containerEl.querySelector('[data-cal-views]');
        const domainsEl = containerEl.querySelector('[data-cal-domains]');
        const stageEl = containerEl.querySelector('[data-cal-stage]');

        function closeMobileMenu() {
            if (mobileMenuEl) mobileMenuEl.hidden = true;
            if (mobileMenuBtn) mobileMenuBtn.setAttribute('aria-expanded', 'false');
        }

        // Calcolo range date per la vista corrente
        function getRangeInfo() {
            const a = state.anchor;
            if (state.view === 'day') {
                return {
                    days: [a],
                    start: toIsoDate(a),
                    end: toIsoDate(a),
                    title: `${DAYS_LONG[a.getDay()]} ${a.getDate()} ${MONTHS_LONG[a.getMonth()]} ${a.getFullYear()}`,
                };
            }
            if (state.view === '3days') {
                const days = [a, addDays(a, 1), addDays(a, 2)];
                const first = days[0];
                const last = days[2];
                const title = first.getMonth() === last.getMonth()
                    ? `${first.getDate()} – ${last.getDate()} ${MONTHS_LONG[first.getMonth()]} ${first.getFullYear()}`
                    : `${first.getDate()} ${MONTHS_SHORT[first.getMonth()]} – ${last.getDate()} ${MONTHS_SHORT[last.getMonth()]} ${last.getFullYear()}`;
                return { days, start: toIsoDate(first), end: toIsoDate(last), title };
            }
            if (state.view === 'week' || state.view === 'workweek') {
                const mon = startOfWeekMonday(a);
                const count = state.view === 'workweek' ? 5 : 7;
                const days = [];
                for (let i = 0; i < count; i++) days.push(addDays(mon, i));
                const first = days[0];
                const last = days[days.length - 1];
                const title = first.getMonth() === last.getMonth()
                    ? `${first.getDate()} – ${last.getDate()} ${MONTHS_LONG[first.getMonth()]} ${first.getFullYear()}`
                    : `${first.getDate()} ${MONTHS_SHORT[first.getMonth()]} – ${last.getDate()} ${MONTHS_SHORT[last.getMonth()]} ${last.getFullYear()}`;
                return { days, start: toIsoDate(first), end: toIsoDate(last), title };
            }
            // month
            const firstOfMonth = new Date(a.getFullYear(), a.getMonth(), 1);
            const lastOfMonth = new Date(a.getFullYear(), a.getMonth() + 1, 0);
            const gridStart = startOfWeekMonday(firstOfMonth);
            const endDow = lastOfMonth.getDay();
            const trailing = endDow === 0 ? 0 : 7 - endDow;
            const gridEnd = addDays(lastOfMonth, trailing);
            const days = [];
            let cur = gridStart;
            while (cur <= gridEnd) {
                days.push(cur);
                cur = addDays(cur, 1);
            }
            return {
                days,
                start: toIsoDate(gridStart),
                end: toIsoDate(gridEnd),
                monthIndex: a.getMonth(),
                title: `${MONTHS_LONG[a.getMonth()]} ${a.getFullYear()}`,
            };
        }

        function renderToolbar() {
            const info = getRangeInfo();
            periodEl.textContent = info.title;
            if (mobileMonthEl) {
                const refDate = state.view === 'month' ? state.anchor : (info.days[0] || state.anchor);
                mobileMonthEl.textContent = `${MONTHS_LONG[refDate.getMonth()]} ${refDate.getFullYear()}`;
            }

            viewsEl.innerHTML = VALID_VIEWS.map((v) => `
                <button type="button"
                        class="dcal-view-pill ${state.view === v ? 'is-active' : ''}"
                        role="tab"
                        aria-selected="${state.view === v ? 'true' : 'false'}"
                        data-view="${v}">
                    ${escapeHtml(VIEW_LABELS[v])}
                </button>
            `).join('');

            if (mobileMenuEl) {
                const viewItems = VALID_VIEWS.map((v) => `
                    <button type="button"
                            class="dcal-m-menu-item ${state.view === v ? 'is-active' : ''}"
                            role="menuitemradio"
                            aria-checked="${state.view === v ? 'true' : 'false'}"
                            data-view="${v}">
                        <span>${escapeHtml(VIEW_LABELS[v])}</span>
                        <span class="dcal-m-menu-check" aria-hidden="true">${state.view === v ? '✓' : ''}</span>
                    </button>
                `).join('');
                const listLink = cleaningListUrl
                    ? `<div class="dcal-m-menu-sep"></div><a class="dcal-m-menu-item is-link" role="menuitem" href="${escapeHtml(cleaningListUrl)}"><span>Vista Elenco Pulizie</span><span aria-hidden="true">→</span></a>`
                    : '';
                mobileMenuEl.innerHTML = `<div class="dcal-m-menu-head">Intervallo vista</div>${viewItems}${listLink}`;
            }

            domainsEl.innerHTML = state.allowedDomains.map((dom) => {
                const meta = DOMAIN_META[dom];
                if (!meta) return '';
                const active = state.activeDomains.has(dom);
                return `
                    <button type="button"
                            class="dcal-domain-chip ${active ? 'is-active' : ''}"
                            data-domain="${dom}"
                            aria-pressed="${active ? 'true' : 'false'}"
                            aria-label="${escapeHtml(meta.label)}"
                            title="${escapeHtml(meta.label)}">
                        <span class="dcal-chip-dot"></span>
                        <span class="dcal-chip-icon">${meta.svg || meta.icon}</span>
                        <span class="dcal-chip-label">${escapeHtml(meta.label)}</span>
                    </button>
                `;
            }).join('');
        }

        // Caricamento eventi dal backend
        async function loadEvents() {
            const info = getRangeInfo();
            const activeList = state.allowedDomains.filter((d) => state.activeDomains.has(d));
            renderToolbar();

            if (!activeList.length) {
                state.events = [];
                state.eventsByUid.clear();
                renderStage();
                return;
            }

            state.loading = true;
            stageEl.classList.add('is-loading');

            try {
                const qs = new URLSearchParams({
                    start: info.start,
                    end: info.end,
                    domains: activeList.join(','),
                });
                const res = await Domo.api(`api/calendar_move.php?${qs.toString()}`);
                if (Array.isArray(res.allowed_domains) && res.allowed_domains.length) {
                    state.allowedDomains = res.allowed_domains;
                    // Assicura che i domini attivi siano sottoinsieme di quelli permessi
                    const filtered = new Set([...state.activeDomains].filter((d) => state.allowedDomains.includes(d)));
                    if (!filtered.size && state.allowedDomains.length) {
                        filtered.add(state.allowedDomains[0]);
                    }
                    state.activeDomains = filtered;
                }
                state.events = Array.isArray(res.events) ? res.events : [];
                state.eventsByUid.clear();
                state.events.forEach((ev) => state.eventsByUid.set(ev.uid, ev));
                renderToolbar();
                renderStage();
            } catch (err) {
                renderStage();
                Domo.toast(err.message || 'Errore caricamento calendario', 'error');
            } finally {
                state.loading = false;
                stageEl.classList.remove('is-loading');
            }
        }

        // --------------------------------------------------------------------
        // Rendering vista attiva
        // --------------------------------------------------------------------
        function renderStage() {
            if (state.view === 'month') {
                renderMonthView();
            } else {
                renderTimeGridView();
            }
        }

        function renderTimeGridView() {
            const info = getRangeInfo();
            const cols = info.days.length;
            const hourH = getHourHeight(shellEl);
            const totalHeight = TOTAL_HOURS * hourH;

            // Raggruppa eventi per giorno (all-day vs timed)
            const allDayByDate = {};
            const timedByDate = {};
            info.days.forEach((d) => {
                const iso = toIsoDate(d);
                allDayByDate[iso] = [];
                timedByDate[iso] = [];
            });

            state.events.forEach((ev) => {
                if (!ev.date || !(ev.date in allDayByDate)) return;
                if (ev.all_day || !ev.time) {
                    allDayByDate[ev.date].push(ev);
                } else {
                    timedByDate[ev.date].push(ev);
                }
            });

            const headerHtml = info.days.map((d) => {
                const iso = toIsoDate(d);
                const isToday = iso === todayIso;
                return `
                    <div class="dcal-day-head ${isToday ? 'is-today' : ''}" data-jump-day="${iso}" title="Apri vista Giorno">
                        <span class="dcal-day-dow dcal-day-dow-full">${DAYS_SHORT[d.getDay()]}</span>
                        <span class="dcal-day-dow dcal-day-dow-short" aria-hidden="true">${DAYS_INITIAL[d.getDay()]}</span>
                        <span class="dcal-day-num">${d.getDate()}</span>
                    </div>
                `;
            }).join('');

            const allDayCellsHtml = info.days.map((d) => {
                const iso = toIsoDate(d);
                const isToday = iso === todayIso;
                const pills = allDayByDate[iso].map((ev) => {
                    const col = safeColor(ev.color, DOMAIN_META[ev.domain]?.color);
                    return `
                        <div class="dcal-pill"
                             data-ev-uid="${escapeHtml(ev.uid)}"
                             style="--ev-color:${col};"
                             title="${escapeHtml(ev.title)}${ev.subtitle ? ' · ' + escapeHtml(ev.subtitle) : ''}">
                            <span class="dcal-pill-title">${escapeHtml(ev.title)}</span>
                        </div>
                    `;
                }).join('');
                return `
                    <div class="dcal-allday-cell ${isToday ? 'is-today' : ''}" data-allday-date="${iso}">
                        ${pills}
                    </div>
                `;
            }).join('');

            const hoursLabelsHtml = [];
            for (let h = START_HOUR; h < END_HOUR; h++) {
                hoursLabelsHtml.push(`<div class="dcal-hour-label"><span><span class="dcal-hh">${pad2(h)}</span><span class="dcal-mm">:00</span></span></div>`);
            }

            const dayColsHtml = info.days.map((d) => {
                const iso = toIsoDate(d);
                const isToday = iso === todayIso;
                const laidOut = layoutDayTimedEvents(timedByDate[iso]);

                const evBlocks = laidOut.map((item) => {
                    const ev = item.ev;
                    const col = safeColor(ev.color, DOMAIN_META[ev.domain]?.color);
                    const startOffsetMin = Math.max(0, Math.min(TOTAL_HOURS * 60 - 15, item.startMin - START_HOUR * 60));
                    const maxAvailable = TOTAL_HOURS * 60 - startOffsetMin;
                    const visibleDur = Math.max(18, Math.min(maxAvailable, item.dur));
                    const topPx = (startOffsetMin / 60) * hourH;
                    const heightPx = Math.max(22, (visibleDur / 60) * hourH - 2);
                    const widthPct = 100 / item.totalCols;
                    const leftPct = item.col * widthPct;
                    const isShort = heightPx < 36;
                    const endStr = minutesToTime(item.startMin + item.dur);

                    return `
                        <div class="dcal-event ${isShort ? 'is-short' : ''}"
                             data-ev-uid="${escapeHtml(ev.uid)}"
                             style="--ev-color:${col}; top:${topPx.toFixed(1)}px; height:${heightPx.toFixed(1)}px; left:calc(${leftPct.toFixed(2)}% + 2px); width:calc(${widthPct.toFixed(2)}% - 4px);"
                             title="${escapeHtml(ev.time)}–${endStr} · ${escapeHtml(ev.title)}">
                            <div class="dcal-ev-time">${escapeHtml(ev.time)}${!isShort ? ` – ${endStr}` : ''}</div>
                            <div class="dcal-ev-title">${escapeHtml(ev.title)}</div>
                            ${!isShort && heightPx >= 50 && ev.subtitle ? `<div class="dcal-ev-sub">${escapeHtml(ev.subtitle)}</div>` : ''}
                            ${ev.can_resize ? '<div class="dcal-resize-handle" data-resize-handle="1" title="Trascina per cambiare durata"></div>' : ''}
                        </div>
                    `;
                }).join('');

                return `
                    <div class="dcal-day-col ${isToday ? 'is-today' : ''}"
                         data-col-date="${iso}"
                         style="height:${totalHeight}px;">
                        ${evBlocks}
                    </div>
                `;
            }).join('');

            stageEl.innerHTML = `
                <div class="dcal-time-wrap" data-cal-scroll>
                    <div class="dcal-time-inner" data-cols="${cols}" style="--dcal-cols:${cols};">
                        <div class="dcal-sticky-top">
                            <div class="dcal-day-headers">
                                <div class="dcal-corner-cell">Ora</div>
                                ${headerHtml}
                            </div>
                            <div class="dcal-allday-row">
                                <div class="dcal-allday-label">Tutto<br>il giorno</div>
                                ${allDayCellsHtml}
                            </div>
                        </div>
                        <div class="dcal-time-body">
                            <div class="dcal-time-gutter">${hoursLabelsHtml.join('')}</div>
                            ${dayColsHtml}
                        </div>
                    </div>
                </div>
            `;

            updateNowLine();

            if (!state.hasAutoScrolled) {
                const wrap = stageEl.querySelector('[data-cal-scroll]');
                if (wrap) {
                    const now = new Date();
                    const focusHour = Math.max(START_HOUR, Math.min(END_HOUR - 4, now.getHours() - 1));
                    wrap.scrollTop = Math.max(0, (focusHour - START_HOUR) * hourH);
                    state.hasAutoScrolled = true;
                }
            }
        }

        function updateNowLine() {
            stageEl.querySelectorAll('.dcal-now-line').forEach((el) => el.remove());
            const todayCol = stageEl.querySelector(`.dcal-day-col[data-col-date="${todayIso}"]`);
            if (!todayCol) return;
            const now = new Date();
            const mins = now.getHours() * 60 + now.getMinutes();
            if (mins < START_HOUR * 60 || mins > END_HOUR * 60) return;
            const hourH = getHourHeight(shellEl);
            const topPx = ((mins - START_HOUR * 60) / 60) * hourH;
            const line = document.createElement('div');
            line.className = 'dcal-now-line';
            line.style.top = `${topPx.toFixed(1)}px`;
            todayCol.appendChild(line);
        }

        function renderMonthView() {
            const info = getRangeInfo();
            const byDate = {};
            state.events.forEach((ev) => {
                if (!ev.date) return;
                if (!byDate[ev.date]) byDate[ev.date] = [];
                byDate[ev.date].push(ev);
            });

            // Ordina eventi del giorno: orari crescenti poi tutto il giorno
            Object.keys(byDate).forEach((d) => {
                byDate[d].sort((a, b) => {
                    if (a.time && !b.time) return -1;
                    if (!a.time && b.time) return 1;
                    if (a.time && b.time && a.time !== b.time) return a.time.localeCompare(b.time);
                    return String(a.title).localeCompare(String(b.title));
                });
            });

            const maxVisible = window.innerWidth <= 768 ? 2 : 3;
            const weekdays = [
                { full: 'Lun', short: 'L' },
                { full: 'Mar', short: 'M' },
                { full: 'Mer', short: 'M' },
                { full: 'Gio', short: 'G' },
                { full: 'Ven', short: 'V' },
                { full: 'Sab', short: 'S' },
                { full: 'Dom', short: 'D' },
            ];

            const cellsHtml = info.days.map((d) => {
                const iso = toIsoDate(d);
                const isToday = iso === todayIso;
                const isOutside = d.getMonth() !== info.monthIndex;
                const list = byDate[iso] || [];
                const shown = list.slice(0, maxVisible);
                const hiddenCount = list.length - shown.length;

                const pillsHtml = shown.map((ev) => {
                    const col = safeColor(ev.color, DOMAIN_META[ev.domain]?.color);
                    return `
                        <div class="dcal-pill"
                             data-ev-uid="${escapeHtml(ev.uid)}"
                             style="--ev-color:${col};"
                             title="${ev.time ? escapeHtml(ev.time) + ' · ' : ''}${escapeHtml(ev.title)}">
                            ${ev.time ? `<span class="dcal-pill-time">${escapeHtml(ev.time)}</span>` : ''}
                            <span class="dcal-pill-title">${escapeHtml(ev.title)}</span>
                        </div>
                    `;
                }).join('');

                return `
                    <div class="dcal-month-cell ${isToday ? 'is-today' : ''} ${isOutside ? 'is-outside' : ''}"
                         data-month-date="${iso}">
                        <div class="dcal-month-daytop">
                            <span class="dcal-month-daynum">${d.getDate()}</span>
                        </div>
                        <div class="dcal-month-events">
                            ${pillsHtml}
                            ${hiddenCount > 0 ? `<button type="button" class="dcal-more-btn" data-more-date="${iso}">+${hiddenCount} altr${hiddenCount === 1 ? 'a' : 'e'}</button>` : ''}
                        </div>
                    </div>
                `;
            }).join('');

            stageEl.innerHTML = `
                <div class="dcal-month-weekdays">
                    ${weekdays.map((w) => `<div class="dcal-month-wd"><span class="dcal-wd-full">${w.full}</span><span class="dcal-wd-short" aria-hidden="true">${w.short}</span></div>`).join('')}
                </div>
                <div class="dcal-month-grid">
                    ${cellsHtml}
                </div>
            `;
        }

        // --------------------------------------------------------------------
        // Persistenza spostamento / ridimensionamento + Dialogo Ricorrenze + Undo
        // --------------------------------------------------------------------
        async function commitMove(ev, target) {
            let scope = 'single';
            const useRecurrenceApi = Number(ev.occurrence_id || 0) > 0;

            if (useRecurrenceApi && ev.is_recurring) {
                const chosen = await askRecurrenceScope(ev, target);
                if (!chosen) {
                    renderStage();
                    return;
                }
                scope = chosen;
            }

            const endpoint = useRecurrenceApi ? 'api/recurrence.php' : 'api/calendar_move.php';
            const payload = {
                action: 'move',
                domain: ev.domain,
                id: ev.id,
                series_id: ev.series_id || ev.id,
                occurrence_id: ev.occurrence_id || 0,
                scope,
                due_date: target.date,
                due_time: target.preserveTime ? null : (target.allDay ? null : target.time),
                preserve_time: !!target.preserveTime,
            };

            try {
                const res = await Domo.api(endpoint, {
                    method: 'POST',
                    body: payload,
                });
                await loadEvents();
                if (typeof options.onDataChanged === 'function') {
                    options.onDataChanged();
                }

                const prev = res.previous || {};
                showUndoToast(res.message || 'Attività spostata.', async () => {
                    await Domo.api(endpoint, {
                        method: 'POST',
                        body: {
                            action: 'move',
                            domain: ev.domain,
                            id: ev.id,
                            series_id: ev.series_id || ev.id,
                            occurrence_id: res.occurrence_id || ev.occurrence_id || 0,
                            scope,
                            due_date: prev.due_date || ev.date,
                            due_time: prev.due_time !== undefined ? prev.due_time : (ev.time || null),
                            preserve_time: false,
                        },
                    });
                    Domo.toast('Spostamento annullato.', 'info');
                    await loadEvents();
                    if (typeof options.onDataChanged === 'function') {
                        options.onDataChanged();
                    }
                });
            } catch (err) {
                Domo.toast(err.message || 'Impossibile spostare attività', 'error');
                await loadEvents();
            }
        }

        async function commitResize(ev, newDurationMinutes) {
            try {
                const res = await Domo.api('api/calendar_move.php', {
                    method: 'POST',
                    body: {
                        action: 'resize',
                        domain: ev.domain,
                        id: ev.id,
                        duration_minutes: newDurationMinutes,
                    },
                });
                await loadEvents();
                if (typeof options.onDataChanged === 'function') {
                    options.onDataChanged();
                }

                const prevDur = res.previous_duration_minutes;
                showUndoToast(res.message || `Durata aggiornata a ${newDurationMinutes} min.`, async () => {
                    await Domo.api('api/calendar_move.php', {
                        method: 'POST',
                        body: {
                            action: 'resize',
                            domain: ev.domain,
                            id: ev.id,
                            duration_minutes: prevDur || 30,
                        },
                    });
                    Domo.toast('Durata ripristinata.', 'info');
                    await loadEvents();
                    if (typeof options.onDataChanged === 'function') {
                        options.onDataChanged();
                    }
                });
            } catch (err) {
                Domo.toast(err.message || 'Impossibile modificare durata', 'error');
                await loadEvents();
            }
        }

        // --------------------------------------------------------------------
        // Modale dettaglio rapido + Modale "+N altre"
        // --------------------------------------------------------------------
        function openEventDetail(ev) {
            const { detailBackdrop } = ensureSharedModals();
            const badge = detailBackdrop.querySelector('#dcalDetailBadge');
            const titleEl = detailBackdrop.querySelector('#dcalDetailTitle');
            const bodyEl = detailBackdrop.querySelector('#dcalDetailBody');
            const actionsEl = detailBackdrop.querySelector('#dcalDetailActions');

            const col = safeColor(ev.color, DOMAIN_META[ev.domain]?.color);
            const meta = DOMAIN_META[ev.domain] || { icon: '📅', label: ev.domain_label || 'Attività' };

            badge.style.setProperty('--ev-color', col);
            badge.textContent = `${meta.icon} ${ev.domain_label || meta.label}${ev.task_type ? ' · ' + ev.task_type : ''}`;
            titleEl.textContent = ev.title || 'Attività';

            const whenStr = ev.time
                ? `${formatLongDate(ev.date)} · ore ${ev.time}`
                : `${formatLongDate(ev.date)} · Tutto il giorno`;

            const stats = ev.time_stats || null;
            const statsRuns = stats ? (Number(stats.runs_count || stats.count || 0)) : 0;
            const durLabel = stats && statsRuns > 0
                ? `${ev.duration_minutes} min (media reale: ${stats.avg_minutes} min su ${statsRuns} esec.)`
                : `${ev.duration_minutes} min`;

            const recInfo = ev.is_recurring
                ? (ev.is_exception ? 'Serie ricorrente (eccezione spostata)' : 'Serie ricorrente')
                : 'Occorrenza singola';

            bodyEl.innerHTML = `
                <div class="dcal-detail-meta">
                    <div><strong>Quando</strong>${escapeHtml(whenStr)}</div>
                    <div><strong>Durata</strong>${escapeHtml(durLabel)}</div>
                    <div><strong>Pianificazione</strong>${escapeHtml(recInfo)}${ev.end_until_date ? ' · fino al ' + escapeHtml(formatShortDate(ev.end_until_date)) : (ev.end_after_count ? ' · ' + escapeHtml(ev.end_after_count) + ' volte' : '')}</div>
                    ${ev.room ? `<div><strong>Stanza / Zona</strong>${escapeHtml(ev.room)}</div>` : ''}
                    ${ev.assigned_name ? `<div><strong>Assegnata a</strong>${escapeHtml(ev.assigned_name)}</div>` : ''}
                </div>
                ${ev.description ? `<p class="dcal-detail-desc">${escapeHtml(ev.description)}</p>` : ''}
            `;

            const btns = [];
            if (ev.can_timer && window.DomoTimer && typeof window.DomoTimer.start === 'function') {
                btns.push(`<button type="button" class="btn btn-secondary" data-ev-act="timer">▶ Inizia timer</button>`);
            }
            if (ev.can_operate) {
                const doneLabel = ev.domain === 'personal_care'
                    ? '✓ Preso / Fatto'
                    : (ev.domain === 'recipes' ? '✓ Segna cucinato' : '✓ Segna completata');
                btns.push(`<button type="button" class="btn btn-primary" data-ev-act="complete">${doneLabel}</button>`);
                if (ev.is_recurring && Number(ev.occurrence_id || 0) > 0) {
                    btns.push(`<button type="button" class="btn btn-ghost" data-ev-act="skip">Salta questa volta</button>`);
                }
                btns.push(`<button type="button" class="btn btn-secondary" data-ev-act="edit">Modifica</button>`);
                btns.push(`<button type="button" class="btn btn-danger" data-ev-act="delete">Elimina</button>`);
            }
            if (ev.page_url && ev.domain !== 'cleaning') {
                btns.push(`<a class="btn btn-ghost" href="${escapeHtml(ev.page_url)}">Apri sezione →</a>`);
            }
            actionsEl.innerHTML = btns.join('');

            const timerBtn = actionsEl.querySelector('[data-ev-act="timer"]');
            if (timerBtn) {
                timerBtn.addEventListener('click', () => {
                    detailBackdrop.hidden = true;
                    window.DomoTimer.start(ev.domain, ev.id, ev.title);
                });
            }

            const completeBtn = actionsEl.querySelector('[data-ev-act="complete"]');
            if (completeBtn) {
                completeBtn.addEventListener('click', async () => {
                    completeBtn.disabled = true;
                    try {
                        if (Number(ev.occurrence_id || 0) > 0) {
                            const res = await Domo.api('api/recurrence.php', {
                                method: 'POST',
                                body: {
                                    action: 'complete_occurrence',
                                    domain: ev.domain,
                                    series_id: ev.series_id || ev.id,
                                    occurrence_id: ev.occurrence_id,
                                },
                            });
                            detailBackdrop.hidden = true;
                            Domo.toast(res.message || 'Attività completata!', 'success');
                        } else {
                            let endpoint = 'api/cleaning.php';
                            let actionName = 'complete';
                            if (ev.domain === 'maintenance') endpoint = 'api/maintenance.php';
                            else if (ev.domain === 'garden') endpoint = 'api/garden.php';
                            else if (ev.domain === 'pets') {
                                endpoint = 'api/pets.php';
                                actionName = 'complete_care';
                            } else if (ev.domain === 'personal_care') {
                                endpoint = 'api/personal_care.php';
                                actionName = 'complete';
                            } else if (ev.domain === 'recipes') {
                                endpoint = 'api/recipes.php';
                                actionName = 'toggle_meal_cooked';
                            }
                            await Domo.api(endpoint, {
                                method: 'POST',
                                body: { action: actionName, id: ev.id },
                            });
                            detailBackdrop.hidden = true;
                            Domo.toast('Attività completata!', 'success');
                        }
                        await loadEvents();
                        if (typeof options.onDataChanged === 'function') {
                            options.onDataChanged();
                        }
                    } catch (err) {
                        completeBtn.disabled = false;
                        Domo.toast(err.message || 'Errore completamento', 'error');
                    }
                });
            }

            const skipBtn = actionsEl.querySelector('[data-ev-act="skip"]');
            if (skipBtn) {
                skipBtn.addEventListener('click', async () => {
                    skipBtn.disabled = true;
                    try {
                        const res = await Domo.api('api/recurrence.php', {
                            method: 'POST',
                            body: {
                                action: 'skip_occurrence',
                                domain: ev.domain,
                                series_id: ev.series_id || ev.id,
                                occurrence_id: ev.occurrence_id,
                            },
                        });
                        detailBackdrop.hidden = true;
                        Domo.toast(res.message || 'Occorrenza saltata.', 'info');
                        await loadEvents();
                        if (typeof options.onDataChanged === 'function') {
                            options.onDataChanged();
                        }
                    } catch (err) {
                        skipBtn.disabled = false;
                        Domo.toast(err.message || 'Impossibile saltare occorrenza', 'error');
                    }
                });
            }

            const editBtn = actionsEl.querySelector('[data-ev-act="edit"]');
            if (editBtn) {
                editBtn.addEventListener('click', () => {
                    detailBackdrop.hidden = true;
                    if (typeof options.onEditEvent === 'function') {
                        options.onEditEvent(ev);
                    } else if (ev.page_url) {
                        window.location.href = ev.page_url;
                    }
                });
            }

            const deleteBtn = actionsEl.querySelector('[data-ev-act="delete"]');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', async () => {
                    detailBackdrop.hidden = true;
                    const dateLbl = formatShortDate(ev.date) + (ev.time ? ` · ore ${ev.time}` : ' · Tutto il giorno');
                    const scope = window.Domo && typeof window.Domo.confirmRecurrenceDelete === 'function'
                        ? await window.Domo.confirmRecurrenceDelete({
                            title: ev.title,
                            dateLabel: dateLbl,
                            isRecurring: Boolean(ev.is_recurring),
                        })
                        : (window.confirm(`Eliminare "${ev.title}"?`) ? 'all' : null);
                    if (!scope) return;

                    try {
                        let res;
                        if (ev.domain === 'recipes') {
                            res = await Domo.api('api/recipes.php', {
                                method: 'POST',
                                body: { action: 'delete_meal_plan', id: ev.id },
                            });
                        } else {
                            res = await Domo.api('api/recurrence.php', {
                                method: 'POST',
                                body: {
                                    action: 'delete',
                                    domain: ev.domain,
                                    series_id: ev.series_id || ev.id,
                                    occurrence_id: ev.occurrence_id || 0,
                                    due_date: ev.date,
                                    scope,
                                },
                            });
                        }
                        Domo.toast(res.message || 'Attivita eliminata.', 'success');
                        await loadEvents();
                        if (typeof options.onDataChanged === 'function') {
                            options.onDataChanged();
                        }
                    } catch (err) {
                        Domo.toast(err.message || 'Impossibile eliminare attivita', 'danger');
                    }
                });
            }

            detailBackdrop.hidden = false;
        }

        function openDayOverflow(isoDate) {
            const { overflowBackdrop } = ensureSharedModals();
            const titleEl = overflowBackdrop.querySelector('#dcalOverflowTitle');
            const listEl = overflowBackdrop.querySelector('#dcalOverflowList');
            const addBtn = overflowBackdrop.querySelector('#dcalOverflowAddBtn');

            titleEl.textContent = formatLongDate(isoDate);
            const dayEvents = state.events
                .filter((ev) => ev.date === isoDate)
                .sort((a, b) => {
                    if (a.time && !b.time) return -1;
                    if (!a.time && b.time) return 1;
                    return String(a.time || '').localeCompare(String(b.time || ''));
                });

            listEl.innerHTML = dayEvents.map((ev) => {
                const col = safeColor(ev.color, DOMAIN_META[ev.domain]?.color);
                return `
                    <div class="dcal-pill" data-overflow-uid="${escapeHtml(ev.uid)}" style="--ev-color:${col}; cursor:pointer; padding:8px 10px;">
                        ${ev.time ? `<span class="dcal-pill-time">${escapeHtml(ev.time)}</span>` : '<span class="dcal-pill-time">Giorno</span>'}
                        <span class="dcal-pill-title">${escapeHtml(ev.title)}${ev.subtitle ? ' · ' + escapeHtml(ev.subtitle) : ''}</span>
                    </div>
                `;
            }).join('');

            listEl.querySelectorAll('[data-overflow-uid]').forEach((row) => {
                row.addEventListener('click', () => {
                    const ev = state.eventsByUid.get(row.dataset.overflowUid);
                    overflowBackdrop.hidden = true;
                    if (ev) openEventDetail(ev);
                });
            });

            addBtn.onclick = () => {
                overflowBackdrop.hidden = true;
                if (typeof options.onCreateSlot === 'function') {
                    options.onCreateSlot({ date: isoDate, time: '', allDay: true });
                }
            };

            overflowBackdrop.hidden = false;
        }

        // --------------------------------------------------------------------
        // Drag & Drop (Mouse + Touch long-press) & Resize durata
        // --------------------------------------------------------------------
        let dragSession = null;
        let suppressClickUntil = 0;

        function snapMinutesFromCol(colEl, clientY) {
            const rect = colEl.getBoundingClientRect();
            const hourH = getHourHeight(shellEl);
            const relY = Math.max(0, Math.min(rect.height - 2, clientY - rect.top));
            const rawMin = START_HOUR * 60 + (relY / hourH) * 60;
            const snapped = Math.round(rawMin / SNAP_MINUTES) * SNAP_MINUTES;
            return Math.max(START_HOUR * 60, Math.min(END_HOUR * 60 - SNAP_MINUTES, snapped));
        }

        function clearDropVisuals() {
            stageEl.querySelectorAll('.dcal-drop-ghost').forEach((el) => el.remove());
            stageEl.querySelectorAll('.is-drop-target').forEach((el) => el.classList.remove('is-drop-target'));
            stageEl.querySelectorAll('.is-drop-active').forEach((el) => el.classList.remove('is-drop-active'));
        }

        function cleanupDrag() {
            if (!dragSession) return;
            if (dragSession.longPressTimer) {
                window.clearTimeout(dragSession.longPressTimer);
            }
            if (dragSession.cloneEl) {
                dragSession.cloneEl.remove();
            }
            if (dragSession.sourceEl) {
                dragSession.sourceEl.classList.remove('is-dragging');
            }
            clearDropVisuals();
            document.body.classList.remove('dcal-is-dragging', 'dcal-is-resizing');
            window.removeEventListener('pointermove', onPointerMove);
            window.removeEventListener('pointerup', onPointerUp);
            window.removeEventListener('pointercancel', onPointerCancel);
            dragSession = null;
        }

        function activateDrag(clientX, clientY) {
            if (!dragSession || dragSession.active) return;
            dragSession.active = true;

            if (dragSession.mode === 'resize') {
                document.body.classList.add('dcal-is-resizing');
                return;
            }

            if (dragSession.isTouch && navigator.vibrate) {
                try { navigator.vibrate(18); } catch (e) {}
            }

            document.body.classList.add('dcal-is-dragging');
            dragSession.sourceEl.classList.add('is-dragging');

            const col = safeColor(dragSession.ev.color, DOMAIN_META[dragSession.ev.domain]?.color);
            const clone = document.createElement('div');
            clone.className = 'dcal-drag-clone';
            clone.style.setProperty('--ev-color', col);
            clone.innerHTML = `
                <div>${escapeHtml(dragSession.ev.title)}</div>
                <div class="dcal-drag-clone-sub" data-clone-sub>Trascina su un giorno o un orario…</div>
            `;
            clone.style.left = `${clientX}px`;
            clone.style.top = `${clientY}px`;
            document.body.appendChild(clone);
            dragSession.cloneEl = clone;
            updateDragTarget(clientX, clientY);
        }

        function updateDragTarget(clientX, clientY) {
            if (!dragSession || !dragSession.active) return;

            if (dragSession.cloneEl) {
                dragSession.cloneEl.style.left = `${clientX}px`;
                dragSession.cloneEl.style.top = `${clientY}px`;
            }

            clearDropVisuals();
            dragSession.target = null;

            const hits = document.elementsFromPoint(clientX, clientY);
            const allDayEl = hits.find((el) => el.classList && el.classList.contains('dcal-allday-cell'));
            const colEl = hits.find((el) => el.classList && el.classList.contains('dcal-day-col'));
            const monthEl = hits.find((el) => el.classList && el.classList.contains('dcal-month-cell'));
            const subEl = dragSession.cloneEl ? dragSession.cloneEl.querySelector('[data-clone-sub]') : null;

            if (allDayEl) {
                const date = allDayEl.dataset.alldayDate;
                allDayEl.classList.add('is-drop-target');
                dragSession.target = { date, time: null, allDay: true, preserveTime: false };
                if (subEl) subEl.textContent = `${formatShortDate(date)} · Tutto il giorno`;
                return;
            }

            if (colEl) {
                const date = colEl.dataset.colDate;
                const snappedMin = snapMinutesFromCol(colEl, clientY);
                const timeStr = minutesToTime(snappedMin);
                const dur = Math.max(15, Math.min(360, Number(dragSession.ev.duration_minutes) || 30));
                const hourH = getHourHeight(shellEl);
                const topPx = ((snappedMin - START_HOUR * 60) / 60) * hourH;
                const heightPx = Math.max(22, (dur / 60) * hourH - 2);

                colEl.classList.add('is-drop-active');
                const ghost = document.createElement('div');
                ghost.className = 'dcal-drop-ghost';
                ghost.style.top = `${topPx.toFixed(1)}px`;
                ghost.style.height = `${heightPx.toFixed(1)}px`;
                ghost.innerHTML = `<span>${timeStr} – ${minutesToTime(snappedMin + dur)}</span>`;
                colEl.appendChild(ghost);

                dragSession.target = { date, time: timeStr, allDay: false, preserveTime: false };
                if (subEl) subEl.textContent = `${formatShortDate(date)} · ore ${timeStr}`;
                return;
            }

            if (monthEl) {
                const date = monthEl.dataset.monthDate;
                monthEl.classList.add('is-drop-target');
                dragSession.target = { date, time: null, allDay: false, preserveTime: true };
                const timeNote = dragSession.ev.time ? `ore ${dragSession.ev.time}` : 'Tutto il giorno';
                if (subEl) subEl.textContent = `${formatShortDate(date)} · ${timeNote}`;
            }
        }

        function onPointerMove(e) {
            if (!dragSession || e.pointerId !== dragSession.pointerId) return;
            const dx = e.clientX - dragSession.startX;
            const dy = e.clientY - dragSession.startY;
            const dist = Math.hypot(dx, dy);

            if (!dragSession.active) {
                if (dragSession.mode === 'resize') {
                    if (Math.abs(dy) >= 4) {
                        activateDrag(e.clientX, e.clientY);
                    }
                    return;
                }
                if (dragSession.isTouch) {
                    // Se l'utente sta scorrendo prima del long-press, annulla il drag
                    if (dist > 10) {
                        cleanupDrag();
                    }
                    return;
                }
                if (dist > 6) {
                    activateDrag(e.clientX, e.clientY);
                }
                return;
            }

            e.preventDefault();

            if (dragSession.mode === 'resize') {
                const hourH = getHourHeight(shellEl);
                const deltaMin = (dy / hourH) * 60;
                const snapped = Math.max(
                    15,
                    Math.min(360, Math.round((dragSession.initialDuration + deltaMin) / SNAP_MINUTES) * SNAP_MINUTES)
                );
                dragSession.newDuration = snapped;
                const nextH = Math.max(22, (snapped / 60) * hourH - 2);
                dragSession.sourceEl.style.height = `${nextH.toFixed(1)}px`;
                const timeEl = dragSession.sourceEl.querySelector('.dcal-ev-time');
                const startMin = timeToMinutes(dragSession.ev.time);
                if (timeEl && startMin !== null) {
                    timeEl.textContent = `${dragSession.ev.time} – ${minutesToTime(startMin + snapped)} (${snapped} min)`;
                }
                return;
            }

            // Auto-scroll del contenitore orario vicino ai bordi
            const scrollWrap = stageEl.querySelector('[data-cal-scroll]');
            if (scrollWrap) {
                const rect = scrollWrap.getBoundingClientRect();
                if (e.clientY < rect.top + 48) {
                    scrollWrap.scrollTop -= 14;
                } else if (e.clientY > rect.bottom - 48) {
                    scrollWrap.scrollTop += 14;
                }
            }

            updateDragTarget(e.clientX, e.clientY);
        }

        function onPointerUp(e) {
            if (!dragSession || e.pointerId !== dragSession.pointerId) return;
            const session = dragSession;
            cleanupDrag();

            if (!session.active) {
                return;
            }

            suppressClickUntil = Date.now() + 300;

            if (session.mode === 'resize') {
                if (session.newDuration && session.newDuration !== session.initialDuration) {
                    commitResize(session.ev, session.newDuration);
                } else {
                    renderStage();
                }
                return;
            }

            const target = session.target;
            if (!target || !target.date) return;

            const sameDate = target.date === session.ev.date;
            const sameTime = target.preserveTime
                ? true
                : (target.allDay ? !session.ev.time : target.time === session.ev.time);

            if (sameDate && sameTime) return;
            commitMove(session.ev, target);
        }

        function onPointerCancel() {
            if (dragSession && dragSession.active) {
                renderStage();
            }
            cleanupDrag();
        }

        stageEl.addEventListener('pointerdown', (e) => {
            if (e.button !== 0 && e.pointerType === 'mouse') return;

            const resizeHandle = e.target.closest('[data-resize-handle]');
            const evEl = e.target.closest('[data-ev-uid]');
            if (!evEl) return;

            const ev = state.eventsByUid.get(evEl.dataset.evUid);
            if (!ev || !ev.can_operate) return;

            const isResize = !!resizeHandle && ev.can_resize;
            const isTouch = e.pointerType !== 'mouse';

            dragSession = {
                mode: isResize ? 'resize' : 'move',
                ev,
                sourceEl: evEl,
                pointerId: e.pointerId,
                startX: e.clientX,
                startY: e.clientY,
                isTouch,
                active: false,
                cloneEl: null,
                target: null,
                initialDuration: Math.max(15, Number(ev.duration_minutes) || 30),
                newDuration: null,
                longPressTimer: null,
            };

            if (isResize) {
                e.preventDefault();
            } else if (isTouch) {
                dragSession.longPressTimer = window.setTimeout(() => {
                    if (dragSession && !dragSession.active) {
                        activateDrag(dragSession.startX, dragSession.startY);
                    }
                }, 280);
            }

            window.addEventListener('pointermove', onPointerMove, { passive: false });
            window.addEventListener('pointerup', onPointerUp);
            window.addEventListener('pointercancel', onPointerCancel);
        });

        // --------------------------------------------------------------------
        // Click su eventi, "+N altre", intestazione giorno e slot vuoti
        // --------------------------------------------------------------------
        stageEl.addEventListener('click', (e) => {
            if (Date.now() < suppressClickUntil) return;

            const moreBtn = e.target.closest('[data-more-date]');
            if (moreBtn) {
                e.stopPropagation();
                openDayOverflow(moreBtn.dataset.moreDate);
                return;
            }

            const jumpDay = e.target.closest('[data-jump-day]');
            if (jumpDay) {
                state.anchor = parseIsoDate(jumpDay.dataset.jumpDay);
                if (state.view !== 'day') {
                    state.view = 'day';
                    localStorage.setItem(STORAGE_VIEW_KEY, state.view);
                }
                loadEvents();
                return;
            }

            const evEl = e.target.closest('[data-ev-uid]');
            if (evEl) {
                const ev = state.eventsByUid.get(evEl.dataset.evUid);
                if (ev) openEventDetail(ev);
                return;
            }

            // Click su slot vuoto -> creazione nuova attività precompilata
            if (typeof options.onCreateSlot !== 'function') return;

            const allDayCell = e.target.closest('[data-allday-date]');
            if (allDayCell) {
                options.onCreateSlot({ date: allDayCell.dataset.alldayDate, time: '', allDay: true });
                return;
            }

            const colEl = e.target.closest('[data-col-date]');
            if (colEl) {
                const snappedMin = snapMinutesFromCol(colEl, e.clientY);
                options.onCreateSlot({
                    date: colEl.dataset.colDate,
                    time: minutesToTime(snappedMin),
                    allDay: false,
                });
                return;
            }

            const monthCell = e.target.closest('[data-month-date]');
            if (monthCell) {
                options.onCreateSlot({ date: monthCell.dataset.monthDate, time: '', allDay: true });
            }
        });

        // --------------------------------------------------------------------
        // Navigazione periodo (comune a bottoni + swipe touch sinistra/destra)
        // --------------------------------------------------------------------
        function shiftPeriod(dir) {
            if (state.view === 'day') state.anchor = addDays(state.anchor, dir);
            else if (state.view === '3days') state.anchor = addDays(state.anchor, dir * 3);
            else if (state.view === 'week' || state.view === 'workweek') state.anchor = addDays(state.anchor, dir * 7);
            else if (state.view === 'month') {
                state.anchor = new Date(state.anchor.getFullYear(), state.anchor.getMonth() + dir, 1);
            }
            loadEvents();
        }

        // Gesto swipe orizzontale su smartphone/tablet sull'area griglia calendario
        let swipeTrack = null;
        stageEl.addEventListener('touchstart', (e) => {
            if (e.touches.length !== 1) {
                swipeTrack = null;
                return;
            }
            if (dragSession && dragSession.active) {
                swipeTrack = null;
                return;
            }
            const t = e.touches[0];
            swipeTrack = {
                x: t.clientX,
                y: t.clientY,
                time: Date.now(),
            };
        }, { passive: true });

        stageEl.addEventListener('touchcancel', () => {
            swipeTrack = null;
        }, { passive: true });

        stageEl.addEventListener('touchend', (e) => {
            if (!swipeTrack) return;
            const tr = swipeTrack;
            swipeTrack = null;
            if (dragSession && dragSession.active) return;
            if (!e.changedTouches || !e.changedTouches.length) return;
            const t = e.changedTouches[0];
            const dx = t.clientX - tr.x;
            const dy = t.clientY - tr.y;
            const dt = Date.now() - tr.time;
            if (dt < 650 && Math.abs(dx) >= 52 && Math.abs(dx) > Math.abs(dy) * 1.45) {
                suppressClickUntil = Date.now() + 260;
                shiftPeriod(dx < 0 ? 1 : -1);
            }
        }, { passive: true });

        // Chiusura menu ⋮ al clic fuori o Escape
        const onDocClickCloseMenu = (e) => {
            if (!mobileMenuEl || mobileMenuEl.hidden) return;
            if (!e.target.closest('.dcal-m-menu-wrap')) {
                closeMobileMenu();
            }
        };
        const onKeyCloseMenu = (e) => {
            if (e.key === 'Escape') closeMobileMenu();
        };
        document.addEventListener('click', onDocClickCloseMenu);
        document.addEventListener('keydown', onKeyCloseMenu);

        // --------------------------------------------------------------------
        // Eventi barra controlli (Oggi, <, >, +, menu ⋮, cambio vista, filtri domini)
        // --------------------------------------------------------------------
        containerEl.addEventListener('click', (e) => {
            const menuToggle = e.target.closest('[data-cal-menu-toggle]');
            if (menuToggle && mobileMenuEl) {
                e.stopPropagation();
                const willOpen = mobileMenuEl.hidden;
                mobileMenuEl.hidden = !willOpen;
                menuToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                return;
            }

            const navBtn = e.target.closest('[data-cal-action]');
            if (navBtn) {
                const act = navBtn.dataset.calAction;
                closeMobileMenu();
                if (act === 'new') {
                    if (typeof options.onCreateSlot === 'function') {
                        options.onCreateSlot({ date: toIsoDate(state.anchor), time: '', allDay: false });
                    }
                    return;
                }
                if (act === 'today') {
                    const now = new Date();
                    state.anchor = new Date(now.getFullYear(), now.getMonth(), now.getDate());
                    loadEvents();
                } else {
                    shiftPeriod(act === 'prev' ? -1 : 1);
                }
                return;
            }

            const viewBtn = e.target.closest('[data-view]');
            if (viewBtn) {
                const nextView = viewBtn.dataset.view;
                closeMobileMenu();
                if (VALID_VIEWS.includes(nextView) && nextView !== state.view) {
                    state.view = nextView;
                    localStorage.setItem(STORAGE_VIEW_KEY, nextView);
                    loadEvents();
                }
                return;
            }

            const chipBtn = e.target.closest('[data-domain]');
            if (chipBtn) {
                const dom = chipBtn.dataset.domain;
                if (!dom) return;
                if (state.activeDomains.has(dom)) {
                    // Mantieni almeno 1 dominio attivo
                    if (state.activeDomains.size > 1) {
                        state.activeDomains.delete(dom);
                    }
                } else {
                    state.activeDomains.add(dom);
                }
                try {
                    localStorage.setItem(STORAGE_DOMAINS_KEY, JSON.stringify([...state.activeDomains]));
                } catch (err) {}
                loadEvents();
            }
        });

        // Aggiornamento automatico al completamento di un timer
        const onTimerDone = () => {
            if (!containerEl.closest('[hidden]')) {
                loadEvents();
            }
        };
        window.addEventListener('domo:timer-completed', onTimerDone);

        // Aggiorna linea ora corrente ogni 60 secondi
        state.nowTimerId = window.setInterval(() => {
            if (state.view !== 'month' && !containerEl.closest('[hidden]')) {
                updateNowLine();
            }
        }, 60000);

        // Primo render immediato griglia + caricamento eventi
        renderToolbar();
        renderStage();
        loadEvents();

        return {
            reload: loadEvents,
            setView(v) {
                if (VALID_VIEWS.includes(v)) {
                    state.view = v;
                    localStorage.setItem(STORAGE_VIEW_KEY, v);
                    loadEvents();
                }
            },
            setDomains(list) {
                if (Array.isArray(list) && list.length) {
                    state.activeDomains = new Set(list.filter((d) => DOMAIN_META[d]));
                    loadEvents();
                }
            },
            destroy() {
                window.removeEventListener('domo:timer-completed', onTimerDone);
                document.removeEventListener('click', onDocClickCloseMenu);
                document.removeEventListener('keydown', onKeyCloseMenu);
                if (state.nowTimerId) window.clearInterval(state.nowTimerId);
                cleanupDrag();
            },
        };
    }

    window.DomoCalendar = { mount };
})();
