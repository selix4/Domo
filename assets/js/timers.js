/**
 * Domo - Motore Globale Cronometro Attivita (Pulizie, Manutenzioni, Giardino).
 *
 * - Persistenza ibrida server (active_timers via api/timers.php) + localStorage
 *   per resistere a cambi pagina, ricaricamenti e blocco schermo smartphone.
 * - Barra live fluttuante con 00:00:00, Pausa/Riprendi, Annulla e Completa (con durata modificabile).
 * - Espone window.DomoTimer per integrazione uniforme nei moduli e nella Dashboard.
 */
(function () {
    'use strict';

    const LS_KEY = 'domo_active_timer_v1';
    let activeTimer = null;
    let syncedAtClientMs = Date.now();
    let tickHandle = null;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function formatHMS(totalSec) {
        const s = Math.max(0, Math.floor(Number(totalSec || 0)));
        const hh = Math.floor(s / 3600);
        const mm = Math.floor((s % 3600) / 60);
        const ss = s % 60;
        const pad = (n) => String(n).padStart(2, '0');
        return `${pad(hh)}:${pad(mm)}:${pad(ss)}`;
    }

    function formatMinutes(mins) {
        const m = Math.max(0, Math.round(Number(mins || 0)));
        if (m < 60) return `${m} min`;
        const h = Math.floor(m / 60);
        const rem = m % 60;
        return rem > 0 ? `${h}h ${rem}m` : `${h}h`;
    }

    function computeLiveSeconds(timer) {
        if (!timer) return 0;
        const base = Math.max(0, Number(timer.current_elapsed_seconds || 0));
        if (timer.status !== 'running') return base;
        const delta = Math.max(0, Math.floor((Date.now() - syncedAtClientMs) / 1000));
        return base + delta;
    }

    function saveLocal(timer) {
        try {
            if (!timer) {
                localStorage.removeItem(LS_KEY);
            } else {
                localStorage.setItem(LS_KEY, JSON.stringify({
                    timer,
                    savedAtMs: Date.now(),
                }));
            }
        } catch (e) { /* ignore */ }
    }

    function loadLocal() {
        try {
            const raw = localStorage.getItem(LS_KEY);
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (!parsed || !parsed.timer) return null;
            const t = parsed.timer;
            const savedAt = Number(parsed.savedAtMs || Date.now());
            if (t.status === 'running') {
                const extra = Math.max(0, Math.floor((Date.now() - savedAt) / 1000));
                t.current_elapsed_seconds = Number(t.current_elapsed_seconds || 0) + extra;
            }
            return t;
        } catch (e) {
            return null;
        }
    }

    function setActiveTimer(timer, emit = true) {
        activeTimer = timer || null;
        syncedAtClientMs = Date.now();
        saveLocal(activeTimer);
        renderBar();
        if (emit) {
            window.dispatchEvent(new CustomEvent('domo:timer-updated', { detail: activeTimer }));
        }
    }

    function ensureBarElement() {
        let bar = document.getElementById('domoActiveTimerBar');
        if (bar) return bar;
        bar = document.createElement('aside');
        bar.id = 'domoActiveTimerBar';
        bar.className = 'domo-timer-bar';
        bar.hidden = true;
        bar.setAttribute('aria-live', 'polite');
        document.body.appendChild(bar);
        return bar;
    }

    function ensureCompleteModal() {
        let bd = document.getElementById('domoTimerCompleteModal');
        if (bd) return bd;
        bd = document.createElement('div');
        bd.id = 'domoTimerCompleteModal';
        bd.className = 'modal-backdrop';
        bd.hidden = true;
        bd.innerHTML = `
            <div class="modal" style="max-width:460px;" role="dialog" aria-modal="true" aria-labelledby="domoTimerCompleteTitle">
                <div class="modal-header">
                    <h3 id="domoTimerCompleteTitle">Completa e salva tempo</h3>
                    <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
                </div>
                <form id="domoTimerCompleteForm" class="stack-md">
                    <div id="domoTimerCompleteSummary" class="alert alert-info" style="font-size:0.88rem;"></div>
                    <div class="field">
                        <label for="domoTimerConfirmMins">Durata effettiva (minuti)</label>
                        <input type="number" id="domoTimerConfirmMins" min="1" max="720" required>
                        <small class="muted">Precompilata dal cronometro: puoi correggerla se hai dimenticato di fermarlo subito.</small>
                    </div>
                    <div class="field">
                        <label for="domoTimerConfirmNotes">Note esecuzione (opzionale)</label>
                        <input type="text" id="domoTimerConfirmNotes" maxlength="255" placeholder="es. usati prodotti nuovi, tutto ok...">
                    </div>
                    <div class="toolbar" style="justify-content:flex-end;">
                        <button type="button" class="btn btn-ghost" data-modal-close>Continua timer</button>
                        <button type="submit" class="btn btn-primary" id="domoTimerConfirmSubmit">&#10003; Completa e salva</button>
                    </div>
                </form>
            </div>
        `;
        document.body.appendChild(bd);

        bd.querySelector('#domoTimerCompleteForm').addEventListener('submit', async (ev) => {
            ev.preventDefault();
            if (!activeTimer) return;
            const btn = bd.querySelector('#domoTimerConfirmSubmit');
            const mins = Number(bd.querySelector('#domoTimerConfirmMins').value || 1);
            const notes = bd.querySelector('#domoTimerConfirmNotes').value.trim();
            btn.disabled = true;
            try {
                const res = await Domo.api('api/timers.php', {
                    method: 'POST',
                    body: {
                        action: 'complete',
                        duration_minutes: Math.max(1, mins),
                        notes,
                    },
                });
                bd.hidden = true;
                setActiveTimer(null, true);
                Domo.toast(res.message || `Completata (${mins} min)!`, 'success', 4500);
                window.dispatchEvent(new CustomEvent('domo:timer-completed', { detail: res }));
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });

        return bd;
    }

    function openCompleteModal() {
        if (!activeTimer) return;
        const bd = ensureCompleteModal();
        const liveSec = computeLiveSeconds(activeTimer);
        const measuredMins = Math.max(1, Math.round(liveSec / 60));
        bd.querySelector('#domoTimerCompleteSummary').innerHTML = `
            <div>
                <strong>${esc(activeTimer.task_title)}</strong><br>
                <small>${esc(activeTimer.domain_label || activeTimer.domain)}${activeTimer.room_or_zone ? ' · ' + esc(activeTimer.room_or_zone) : ''} · Cronometrato: <strong>${formatHMS(liveSec)}</strong></small>
            </div>
        `;
        bd.querySelector('#domoTimerConfirmMins').value = String(measuredMins);
        bd.querySelector('#domoTimerConfirmNotes').value = '';
        bd.hidden = false;
        bd.querySelector('#domoTimerConfirmMins').focus();
    }

    function updateClockText() {
        if (!activeTimer) return;
        const el = document.getElementById('domoTimerClockDisplay');
        if (el) {
            el.textContent = formatHMS(computeLiveSeconds(activeTimer));
        }
    }

    function ensureTicker() {
        if (tickHandle) {
            window.clearInterval(tickHandle);
            tickHandle = null;
        }
        if (activeTimer && activeTimer.status === 'running') {
            tickHandle = window.setInterval(updateClockText, 1000);
        }
    }

    function renderBar() {
        const bar = ensureBarElement();
        if (!activeTimer) {
            bar.hidden = true;
            bar.innerHTML = '';
            document.body.classList.remove('has-active-timer');
            ensureTicker();
            return;
        }

        const isPaused = activeTimer.status === 'paused';
        const liveSec = computeLiveSeconds(activeTimer);

        bar.innerHTML = `
            <div class="domo-timer-info">
                <span class="domo-timer-dot${isPaused ? ' is-paused' : ''}" aria-hidden="true"></span>
                <div class="domo-timer-meta">
                    <strong class="domo-timer-title">${esc(activeTimer.task_title)}</strong>
                    <small class="muted">${esc(activeTimer.domain_label || activeTimer.domain)}${activeTimer.room_or_zone ? ' · ' + esc(activeTimer.room_or_zone) : ''}${isPaused ? ' · In pausa' : ''}</small>
                </div>
                <span class="domo-timer-clock" id="domoTimerClockDisplay">${formatHMS(liveSec)}</span>
            </div>
            <div class="domo-timer-actions">
                <button type="button" class="btn btn-soft btn-sm" id="domoTimerPauseBtn">
                    ${isPaused ? '&#9654; Riprendi' : '&#10074;&#10074; Pausa'}
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="domoTimerCompleteBtn">
                    &#10003; Completa e salva
                </button>
                <button type="button" class="btn btn-ghost btn-sm" id="domoTimerCancelBtn" title="Annulla timer">&times;</button>
            </div>
        `;
        bar.hidden = false;
        document.body.classList.add('has-active-timer');

        bar.querySelector('#domoTimerPauseBtn').addEventListener('click', async () => {
            const action = activeTimer && activeTimer.status === 'paused' ? 'resume' : 'pause';
            try {
                const res = await Domo.api('api/timers.php', { method: 'POST', body: { action } });
                setActiveTimer(res.active_timer);
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });

        bar.querySelector('#domoTimerCompleteBtn').addEventListener('click', openCompleteModal);

        bar.querySelector('#domoTimerCancelBtn').addEventListener('click', async () => {
            if (!window.confirm('Annullare il cronometro attivo senza salvare il tempo?')) return;
            try {
                await Domo.api('api/timers.php', { method: 'POST', body: { action: 'cancel' } });
                setActiveTimer(null);
                Domo.toast('Timer annullato.', 'info');
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });

        ensureTicker();
    }

    async function syncFromServer() {
        if (typeof window.Domo === 'undefined' || !window.Domo.api) return;
        try {
            const res = await Domo.api('api/timers.php');
            setActiveTimer(res.active_timer || null, true);
        } catch (e) {
            // In offline o pagina login ignora silenziosamente
        }
    }

    async function start(domain, taskId, taskTitle = '') {
        if (activeTimer && (activeTimer.domain !== domain || Number(activeTimer.task_id) !== Number(taskId))) {
            const ok = window.confirm(
                `Hai gia un timer attivo su "${activeTimer.task_title}". Vuoi sostituirlo e avviare "${taskTitle || 'questa attivita'}"?`
            );
            if (!ok) return null;
        }
        try {
            const res = await Domo.api('api/timers.php', {
                method: 'POST',
                body: { action: 'start', domain, task_id: Number(taskId) },
            });
            setActiveTimer(res.active_timer || null, true);
            Domo.toast(`Cronometro avviato: ${res.active_timer ? res.active_timer.task_title : taskTitle}`, 'info');
            return res.active_timer;
        } catch (err) {
            Domo.toast(err.message, 'danger');
            return null;
        }
    }

    function isRunningFor(domain, taskId) {
        return Boolean(
            activeTimer
            && activeTimer.domain === domain
            && Number(activeTimer.task_id) === Number(taskId)
        );
    }

    function renderStartButton(domain, taskId, taskTitle = '') {
        if (isRunningFor(domain, taskId)) {
            const label = activeTimer.status === 'paused' ? 'In pausa' : 'In corso';
            return `<button type="button" class="btn btn-soft btn-sm timer-active-pill" data-timer-open-complete="1" title="Completa il timer attivo">&#9201; ${label}</button>`;
        }
        return `<button type="button" class="btn btn-soft btn-sm timer-play-btn" data-timer-start="${esc(domain)}" data-timer-id="${Number(taskId)}" data-timer-title="${esc(taskTitle)}" title="Avvia cronometro attivita">&#9654; Inizia</button>`;
    }

    function renderStatsPill(stats) {
        if (!stats || !stats.runs_count) return '';
        const avg = Number(stats.avg_minutes || 0);
        const last = Number(stats.last_minutes || 0);
        const runs = Number(stats.runs_count || 0);
        if (runs === 1) {
            return `<span class="timer-stats-pill" title="1 esecuzione cronometrata">&#9201; Ultima: ${last} min</span>`;
        }
        return `<span class="timer-stats-pill" title="Basato su ${runs} esecuzioni cronometrate">&#9201; Media: ~${avg} min &bull; Ultima: ${last} min</span>`;
    }

    // Delegazione click globale per qualsiasi pulsante [data-timer-start] o [data-timer-open-complete]
    document.addEventListener('click', (ev) => {
        const startBtn = ev.target.closest('[data-timer-start]');
        if (startBtn) {
            ev.preventDefault();
            ev.stopPropagation();
            const dom = startBtn.getAttribute('data-timer-start');
            const id = Number(startBtn.getAttribute('data-timer-id') || 0);
            const title = startBtn.getAttribute('data-timer-title') || '';
            if (dom && id > 0) {
                start(dom, id, title);
            }
            return;
        }
        const compBtn = ev.target.closest('[data-timer-open-complete]');
        if (compBtn) {
            ev.preventDefault();
            ev.stopPropagation();
            openCompleteModal();
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && activeTimer) {
            syncFromServer();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        const cached = loadLocal();
        if (cached) {
            setActiveTimer(cached, false);
        }
        syncFromServer();
    });

    window.DomoTimer = {
        start,
        sync: syncFromServer,
        openCompleteModal,
        getActive: () => activeTimer,
        isRunningFor,
        renderStartButton,
        renderStatsPill,
        formatHMS,
        formatMinutes,
    };
})();
