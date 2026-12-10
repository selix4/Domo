/**
 * Domo - Motore Globale Timer Smart Countdown & Cronometro Attivita (Pulizie, Manutenzioni, Giardino).
 *
 * - Persistenza ibrida server (active_timers via api/timers.php) + localStorage.
 * - Smart Countdown automatico quando esiste storico cronometrato (commutabile 1 clic tra Ultimo tempo e Media storica).
 * - Gestione Overtime trasparente: al raggiungimento di 00:00 non blocca nulla e prosegue in ambra (+00:01, +00:02...).
 * - Avviso acustico locale opzionale (Web Audio API, zero file esterni, CSP 'self') + vibrazione smartphone allo scadere.
 */
(function () {
    'use strict';

    const LS_KEY = 'domo_active_timer_v2';
    let activeTimer = null;
    let syncedAtClientMs = Date.now();
    let tickHandle = null;
    let zeroAlertFiredKey = '';
    let sharedAudioCtx = null;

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

    function formatCompactClock(totalSec) {
        const s = Math.max(0, Math.floor(Number(totalSec || 0)));
        const hh = Math.floor(s / 3600);
        const mm = Math.floor((s % 3600) / 60);
        const ss = s % 60;
        const pad = (n) => String(n).padStart(2, '0');
        return hh > 0 ? `${hh}:${pad(mm)}:${pad(ss)}` : `${pad(mm)}:${pad(ss)}`;
    }

    function formatMinutes(mins) {
        const m = Math.max(0, Math.round(Number(mins || 0)));
        if (m < 60) return `${m} min`;
        const h = Math.floor(m / 60);
        const rem = m % 60;
        return rem > 0 ? `${h}h ${rem}m` : `${h}h`;
    }

    // Sblocca AudioContext su gesto utente (mobile Safari / Chrome PWA)
    function unlockAudio() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return null;
            if (!sharedAudioCtx) {
                sharedAudioCtx = new Ctx();
            }
            if (sharedAudioCtx.state === 'suspended') {
                sharedAudioCtx.resume().catch(() => {});
            }
            return sharedAudioCtx;
        } catch (e) {
            return null;
        }
    }

    // Breve segnale acustico piacevole sintetizzato localmente via Web Audio API (CSP 'self')
    function playZeroAlertSound() {
        try {
            const ctx = unlockAudio();
            if (!ctx) return;
            const now = ctx.currentTime;
            const notes = [659.25, 880.0, 1046.5]; // Mi5 -> La5 -> Do6
            notes.forEach((freq, idx) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(freq, now + idx * 0.14);
                gain.gain.setValueAtTime(0.001, now + idx * 0.14);
                gain.gain.exponentialRampToValueAtTime(0.16, now + idx * 0.14 + 0.03);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + idx * 0.14 + 0.34);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + idx * 0.14);
                osc.stop(now + idx * 0.14 + 0.36);
            });
        } catch (e) {}

        try {
            if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                navigator.vibrate([180, 90, 220]);
            }
        } catch (e) {}
    }

    function computeLiveSeconds(timer) {
        if (!timer) return 0;
        const base = Math.max(0, Number(timer.current_elapsed_seconds || 0));
        if (timer.status !== 'running') return base;
        const delta = Math.max(0, Math.floor((Date.now() - syncedAtClientMs) / 1000));
        return base + delta;
    }

    function computeDisplayState(timer) {
        const liveSec = computeLiveSeconds(timer);
        const targetSec = Number(timer && timer.target_seconds ? timer.target_seconds : 0);
        const isCountdown = Boolean(
            timer
            && targetSec > 0
            && (timer.countdown_mode === 'last' || timer.countdown_mode === 'avg')
        );

        if (!isCountdown) {
            return {
                mode: 'stopwatch',
                liveSec,
                targetSec: 0,
                isOvertime: false,
                progressPct: 0,
                clockText: formatHMS(liveSec),
            };
        }

        const remaining = targetSec - liveSec;
        if (remaining >= 0) {
            const pct = Math.min(100, Math.max(0, Math.round((liveSec / targetSec) * 100)));
            return {
                mode: 'countdown',
                liveSec,
                targetSec,
                remaining,
                isOvertime: false,
                progressPct: pct,
                clockText: formatCompactClock(remaining),
            };
        }

        const overtimeSec = Math.abs(remaining);
        return {
            mode: 'overtime',
            liveSec,
            targetSec,
            overtimeSec,
            isOvertime: true,
            progressPct: 100,
            clockText: '+' + formatCompactClock(overtimeSec),
        };
    }

    function timerInstanceKey(timer) {
        if (!timer) return '';
        return `${timer.id || 0}:${timer.domain || ''}:${timer.task_id || 0}:${timer.target_seconds || 0}`;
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
        } catch (e) {}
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
        const prevKey = timerInstanceKey(activeTimer);
        activeTimer = timer || null;
        syncedAtClientMs = Date.now();
        const nextKey = timerInstanceKey(activeTimer);
        if (nextKey !== prevKey) {
            // Se il timer riparte gia oltre la soglia (es. reload pagina), evita suoni ritardati indesiderati
            const st = computeDisplayState(activeTimer);
            zeroAlertFiredKey = st.isOvertime ? nextKey : '';
        }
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
                        <small class="muted">Precompilata dal tempo reale misurato: puoi correggerla se hai dimenticato di fermarlo subito.</small>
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
        const st = computeDisplayState(activeTimer);
        const measuredMins = Math.max(1, Math.round(st.liveSec / 60));
        const extraNote = st.isOvertime ? ` · Tempo extra: +${formatCompactClock(st.overtimeSec)}` : '';
        bd.querySelector('#domoTimerCompleteSummary').innerHTML = `
            <div>
                <strong>${esc(activeTimer.task_title)}</strong><br>
                <small>${esc(activeTimer.domain_label || activeTimer.domain)}${activeTimer.room_or_zone ? ' · ' + esc(activeTimer.room_or_zone) : ''} · Tempo reale: <strong>${formatHMS(st.liveSec)}</strong>${extraNote}</small>
            </div>
        `;
        bd.querySelector('#domoTimerConfirmMins').value = String(measuredMins);
        bd.querySelector('#domoTimerConfirmNotes').value = '';
        bd.hidden = false;
        bd.querySelector('#domoTimerConfirmMins').focus();
    }

    function updateClockLive() {
        if (!activeTimer) return;
        const st = computeDisplayState(activeTimer);
        const bar = document.getElementById('domoActiveTimerBar');
        const clockEl = document.getElementById('domoTimerClockDisplay');
        const fillEl = document.getElementById('domoTimerProgressFill');
        const badgeEl = document.getElementById('domoTimerModeBadge');

        if (clockEl) {
            clockEl.textContent = st.clockText;
        }
        if (fillEl) {
            fillEl.style.width = `${st.progressPct}%`;
        }
        if (bar) {
            bar.classList.toggle('is-overtime', st.isOvertime);
        }
        if (badgeEl) {
            if (st.isOvertime) {
                badgeEl.textContent = 'Tempo extra';
                badgeEl.className = 'domo-timer-badge is-overtime';
                badgeEl.hidden = false;
            } else if (st.mode === 'countdown') {
                badgeEl.textContent = 'Countdown';
                badgeEl.className = 'domo-timer-badge';
                badgeEl.hidden = false;
            } else {
                badgeEl.hidden = true;
            }
        }

        // Scatta una sola volta al raggiungimento dello 00:00
        const key = timerInstanceKey(activeTimer);
        if (
            activeTimer.status === 'running'
            && st.targetSec > 0
            && st.liveSec >= st.targetSec
            && zeroAlertFiredKey !== key
        ) {
            zeroAlertFiredKey = key;
            if (activeTimer.alert_on_zero) {
                playZeroAlertSound();
            }
            if (window.Domo && typeof window.Domo.toast === 'function') {
                window.Domo.toast('Tempo stimato raggiunto — conteggio in tempo extra (+00:00).', 'warning', 4500);
            }
        }
    }

    function ensureTicker() {
        if (tickHandle) {
            window.clearInterval(tickHandle);
            tickHandle = null;
        }
        if (activeTimer && activeTimer.status === 'running') {
            tickHandle = window.setInterval(updateClockLive, 1000);
        }
    }

    function buildReferenceLine(timer) {
        const hs = timer && timer.history_stats ? timer.history_stats : null;
        if (!hs || !hs.runs_count) {
            return '';
        }
        const lastMin = Number(hs.last_minutes || Math.max(1, Math.round((hs.last_seconds || 60) / 60)));
        const avgMin = Number(hs.avg_minutes || Math.max(1, Math.round((hs.avg_seconds || 60) / 60)));
        if (timer.countdown_mode === 'avg') {
            return `Riferimento: ${avgMin} min (media) &bull; Ultima: ${lastMin} min`;
        }
        if (timer.countdown_mode === 'last') {
            return `Riferimento: ${lastMin} min (ultima volta) &bull; Media: ${avgMin} min`;
        }
        return `Storico: ultima ${lastMin} min &bull; media ${avgMin} min`;
    }

    function renderBar() {
        const bar = ensureBarElement();
        if (!activeTimer) {
            bar.hidden = true;
            bar.innerHTML = '';
            bar.classList.remove('is-overtime');
            document.body.classList.remove('has-active-timer');
            ensureTicker();
            return;
        }

        const isPaused = activeTimer.status === 'paused';
        const st = computeDisplayState(activeTimer);
        const hs = activeTimer.history_stats || null;
        const hasHistory = Boolean(hs && Number(hs.runs_count || 0) > 0);
        const refLine = buildReferenceLine(activeTimer);
        const alertOn = Boolean(activeTimer.alert_on_zero);

        bar.classList.toggle('is-overtime', st.isOvertime);

        bar.innerHTML = `
            <div class="domo-timer-top">
                <div class="domo-timer-info">
                    <span class="domo-timer-dot${isPaused ? ' is-paused' : ''}${st.isOvertime ? ' is-overtime' : ''}" aria-hidden="true"></span>
                    <div class="domo-timer-meta">
                        <div class="domo-timer-title-row">
                            <strong class="domo-timer-title">${esc(activeTimer.task_title)}</strong>
                            <span class="domo-timer-badge${st.isOvertime ? ' is-overtime' : ''}" id="domoTimerModeBadge"${st.mode === 'stopwatch' ? ' hidden' : ''}>
                                ${st.isOvertime ? 'Tempo extra' : 'Countdown'}
                            </span>
                        </div>
                        <small class="muted">${esc(activeTimer.domain_label || activeTimer.domain)}${activeTimer.room_or_zone ? ' · ' + esc(activeTimer.room_or_zone) : ''}${isPaused ? ' · In pausa' : ''}</small>
                        ${refLine ? `<small class="domo-timer-ref">${refLine}</small>` : ''}
                    </div>
                    <span class="domo-timer-clock" id="domoTimerClockDisplay">${esc(st.clockText)}</span>
                </div>

                <div class="domo-timer-actions">
                    ${hasHistory ? `
                        <div class="domo-timer-ref-switch" role="group" aria-label="Modalita riferimento">
                            <button type="button" class="domo-ref-chip${activeTimer.countdown_mode === 'last' ? ' is-active' : ''}" data-cd-mode="last" title="Usa ultimo tempo registrato">Ultima</button>
                            <button type="button" class="domo-ref-chip${activeTimer.countdown_mode === 'avg' ? ' is-active' : ''}" data-cd-mode="avg" title="Usa media storica">Media</button>
                        </div>
                        <button type="button"
                                class="btn btn-ghost btn-sm domo-timer-alert-btn${alertOn ? ' is-on' : ''}"
                                id="domoTimerAlertBtn"
                                aria-pressed="${alertOn ? 'true' : 'false'}"
                                title="Avvisa con suono e vibrazione allo scadere">
                            ${alertOn ? '&#128276; Avvisa allo scadere' : '&#128277; Avviso off'}
                        </button>
                    ` : ''}
                    <button type="button" class="btn btn-soft btn-sm" id="domoTimerPauseBtn">
                        ${isPaused ? '&#9654; Riprendi' : '&#10074;&#10074; Pausa'}
                    </button>
                    <button type="button" class="btn btn-primary btn-sm" id="domoTimerCompleteBtn">
                        &#10003; Completa e salva
                    </button>
                    <button type="button" class="btn btn-ghost btn-sm" id="domoTimerCancelBtn" title="Annulla timer">&times;</button>
                </div>
            </div>
            ${st.targetSec > 0 ? `
                <div class="domo-timer-progress-track" aria-hidden="true">
                    <div class="domo-timer-progress-fill" id="domoTimerProgressFill" style="width:${st.progressPct}%;"></div>
                </div>
            ` : ''}
        `;

        bar.hidden = false;
        document.body.classList.add('has-active-timer');

        // Switch 1-clic Ultima / Media
        bar.querySelectorAll('[data-cd-mode]').forEach((chip) => {
            chip.addEventListener('click', async () => {
                const nextMode = chip.getAttribute('data-cd-mode');
                if (!nextMode || nextMode === activeTimer.countdown_mode) return;
                unlockAudio();
                try {
                    const res = await Domo.api('api/timers.php', {
                        method: 'POST',
                        body: { action: 'update_prefs', countdown_mode: nextMode },
                    });
                    setActiveTimer(res.active_timer);
                } catch (err) {
                    Domo.toast(err.message, 'danger');
                }
            });
        });

        // Toggle Avvisa allo scadere (suono locale Web Audio + vibrazione)
        const alertBtn = bar.querySelector('#domoTimerAlertBtn');
        if (alertBtn) {
            alertBtn.addEventListener('click', async () => {
                const nextVal = activeTimer.alert_on_zero ? 0 : 1;
                if (nextVal === 1) unlockAudio();
                try {
                    const res = await Domo.api('api/timers.php', {
                        method: 'POST',
                        body: { action: 'update_prefs', alert_on_zero: nextVal },
                    });
                    setActiveTimer(res.active_timer);
                    Domo.toast(nextVal === 1 ? 'Avviso sonoro allo scadere attivo.' : 'Avviso sonoro disattivato.', 'info');
                } catch (err) {
                    Domo.toast(err.message, 'danger');
                }
            });
        }

        bar.querySelector('#domoTimerPauseBtn').addEventListener('click', async () => {
            const action = activeTimer && activeTimer.status === 'paused' ? 'resume' : 'pause';
            if (action === 'resume') unlockAudio();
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
        } catch (e) {}
    }

    async function start(domain, taskId, taskTitle = '') {
        unlockAudio();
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
            const t = res.active_timer;
            const modeMsg = (t && t.target_seconds > 0)
                ? `Smart Countdown avviato (${Math.round(t.target_seconds / 60)} min): ${t.task_title}`
                : `Cronometro avviato: ${t ? t.task_title : taskTitle}`;
            Domo.toast(modeMsg, 'info');
            return t;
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
        return `<button type="button" class="btn btn-soft btn-sm timer-play-btn" data-timer-start="${esc(domain)}" data-timer-id="${Number(taskId)}" data-timer-title="${esc(taskTitle)}" title="Avvia cronometro / smart countdown">&#9654; Inizia</button>`;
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
        if (document.body && document.body.classList.contains('app-body')) {
            syncFromServer();
        }
    });

    window.DomoTimer = {
        start,
        syncFromServer,
        openCompleteModal,
        isRunningFor,
        renderStartButton,
        renderStatsPill,
        formatHMS,
        formatCompactClock,
        formatMinutes,
        getActive: () => activeTimer,
    };
})();
