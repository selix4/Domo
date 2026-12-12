<?php
declare(strict_types=1);

/**
 * Domo - Modulo C: Pulizie & Attivita Casa (design unificato 2 fasce, stats collassabili, righe sottili).
 */

$canOperate = domo_can_operate('cleaning', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$usersList = domo_db()->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$houseRooms = domo_house_rooms();
$defaultRoom = domo_lookup_default_label('house_room', 'Generale');
$taskTypes = domo_get_lookups('household_task_type', true);
$defaultTaskType = domo_lookup_default_label('household_task_type', 'Pulizia stanza');
?>

<!-- Fascia 1 (Header Modulo) + Fascia 2 (Barra Filtri Unificata a 1 riga) -->
<section class="card mod-shell-card clean-shell-card">
    <div class="mod-header clean-header">
        <div class="mod-header-title clean-header-title">
            <span class="ops-card-icon mod-cleaning"><?= domo_icon('sparkles') ?></span>
            <h2>Pulizie &amp; Attivita Casa</h2>
        </div>
        <div class="mod-header-actions clean-header-actions">
            <a class="btn btn-ghost btn-sm clean-cal-link" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">
                <?= domo_icon('calendar') ?> Apri Calendario &rarr;
            </a>
            <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm clean-act-btn" id="btnAiTimeOpt">
                    <span class="m-lbl-full">&#10024; Ho N minuti</span><span class="m-lbl-short" aria-hidden="true">&#10024; N min</span>
                </button>
                <?php if ($canOperate): ?>
                    <button type="button" class="btn btn-ai btn-sm clean-act-btn" id="btnAiCleanPlan">
                        <span class="m-lbl-full">&#10024; Genera piano AI</span><span class="m-lbl-short" aria-hidden="true">&#10024; Piano AI</span>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm clean-act-btn" id="btnNewCleaning">
                    <?= domo_icon('plus') ?> <span class="m-lbl-full">Nuova attivita</span><span class="m-lbl-short" aria-hidden="true">Nuova</span>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="mod-filterbar clean-filterbar">
        <div class="clean-filter-top">
            <div class="mod-filter-left pill-bar clean-status-pills" id="cleanFilterPills">
                <button type="button" class="pill is-active" data-filter="all">Tutte</button>
                <button type="button" class="pill" data-filter="due_today">
                    <span class="m-lbl-full">Oggi e arretrate</span><span class="m-lbl-short" aria-hidden="true">Oggi</span>
                </button>
                <button type="button" class="pill" data-filter="next_7">
                    <span class="m-lbl-full">Prossimi 7 gg</span><span class="m-lbl-short" aria-hidden="true">7 giorni</span>
                </button>
            </div>
            <button type="button" class="clean-filters-toggle" id="btnCleanFiltersToggle" aria-expanded="false" aria-controls="cleanFilterDrawer">
                Filtri <span class="clean-filters-badge" id="cleanFiltersBadge" hidden>0</span> &#9662;
            </button>
        </div>

        <div class="clean-filter-drawer" id="cleanFilterDrawer">
            <div class="mod-filter-center">
                <select id="cleanTypeFilter" class="select-inline" aria-label="Filtra per categoria">
                    <option value="">Tutte le categorie</option>
                    <?php foreach ($taskTypes as $tt): ?>
                        <option value="<?= domo_e($tt['label']) ?>"><?= domo_e($tt['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="cleanRoomFilter" class="select-inline" aria-label="Filtra per stanza">
                    <option value="">Tutte le stanze</option>
                    <?php foreach ($houseRooms as $r): ?>
                        <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="cleanUserFilter" class="select-inline" aria-label="Filtra per assegnatario">
                    <option value="0">Tutti gli assegnatari</option>
                    <?php foreach ($usersList as $u): ?>
                        <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="mod-filter-right">
                <label class="mod-filter-search">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                    </svg>
                    <input type="search" id="cleanSearchInput" placeholder="Cerca..." aria-label="Cerca attivita">
                </label>
            </div>
        </div>
    </div>

    <!-- Striscia Statistiche Collassabile (1 riga sottile) -->
    <details class="mod-stats-strip" id="cleaningStatsStrip" hidden>
        <summary>
            <span id="cleaningStatsSummaryText"></span>
            <span class="mod-stats-toggle-lbl">Mostra dettaglio &#9662;</span>
        </summary>
        <div class="mod-stats-detail" id="cleaningStatsDetail"></div>
    </details>
</section>

<!-- Elenco compatto su singola linea -->
<section class="card" style="padding:0.8rem 0.9rem;">
    <div id="cleaningList" class="mod-compact-list">
        <p class="muted">Caricamento attivita...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="cleaningModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="cleaningModalTitle">
        <div class="modal-header">
            <h3 id="cleaningModalTitle">Attivita casa</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="cleaningForm" class="stack-md">
            <input type="hidden" id="cf_id" name="id" value="0">

            <div class="field">
                <label for="cf_title">Attivita *</label>
                <input type="text" id="cf_title" name="title" placeholder="es. Lavare pavimenti, Lavatrice colorati, Stendere bucato, Differenziata" required maxlength="191">
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="cf_task_type">Categoria attivita</label>
                    <div class="select-with-add">
                        <select id="cf_task_type" name="task_type">
                            <?php foreach ($taskTypes as $tt): ?>
                                <option value="<?= domo_e($tt['label']) ?>"><?= domo_e($tt['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="household_task_type" data-target-select="#cf_task_type" data-sync-selects="#cleanTypeFilter" title="Nuova categoria casa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="field">
                    <label for="cf_room">Stanza / Zona (opzionale)</label>
                    <div class="select-with-add">
                        <select id="cf_room" name="room">
                            <option value="">— Nessuna stanza specifica —</option>
                            <?php foreach ($houseRooms as $r): ?>
                                <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="house_room" data-target-select="#cf_room" data-sync-selects="#cleanRoomFilter" title="Nuova stanza in La Mia Casa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="cf_freq">Ricorrenza</label>
                    <select id="cf_freq" name="frequency_type">
                        <option value="daily">Giornaliera</option>
                        <option value="weekly" selected>Settimanale</option>
                        <option value="monthly">Mensile</option>
                        <option value="seasonal">Stagionale (3 mesi)</option>
                        <option value="custom_days">Personalizzata (ogni N giorni)</option>
                    </select>
                </div>
                <div class="field" id="cf_days_wrap" hidden>
                    <label for="cf_days">Ogni quanti giorni</label>
                    <input type="number" id="cf_days" name="interval_days" min="1" max="365" value="7">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="cf_end_mode">Fine ricorrenza</label>
                    <select id="cf_end_mode" name="recurrence_end_mode">
                        <option value="never">Nessuna fine (finestra 90 gg)</option>
                        <option value="after_count">Dopo N occorrenze</option>
                        <option value="until_date">Fino a una data</option>
                    </select>
                </div>
                <div class="field" id="cf_end_count_wrap" hidden>
                    <label for="cf_end_count">Numero occorrenze</label>
                    <input type="number" id="cf_end_count" name="end_after_count" min="1" max="365" value="8">
                </div>
                <div class="field" id="cf_end_date_wrap" hidden>
                    <label for="cf_end_date">Fino al (incluso)</label>
                    <input type="date" id="cf_end_date" name="end_until_date">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="cf_next_due">Prossima scadenza *</label>
                    <input type="date" id="cf_next_due" name="next_due_at" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="cf_due_time">Orario (opzionale)</label>
                    <input type="time" id="cf_due_time" name="due_time">
                </div>
                <div class="field">
                    <label for="cf_est_min">Durata stimata (minuti)</label>
                    <input type="number" id="cf_est_min" name="estimated_minutes" min="1" max="360" placeholder="es. 20, 30, 45">
                </div>
                <div class="field">
                    <label for="cf_assigned">Assegnata a (opzionale)</label>
                    <select id="cf_assigned" name="assigned_user_id">
                        <option value="">— Chiunque in casa —</option>
                        <?php foreach ($usersList as $u): ?>
                            <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="cf_remind">Avviso anticipo (giorni)</label>
                    <input type="number" id="cf_remind" name="remind_days_before" min="0" max="30" value="0">
                </div>
            </div>

            <div class="est-timer-sync-box">
                <div class="est-timer-hint" id="cf_timer_hint" hidden>
                    <span id="cf_timer_hint_text"></span>
                    <div class="est-timer-hint-btns">
                        <button type="button" class="btn btn-soft btn-sm" id="cf_btn_use_avg">Usa media timer</button>
                        <button type="button" class="btn btn-ghost btn-sm" id="cf_btn_use_last">Usa ultimo</button>
                    </div>
                </div>
                <label class="checkbox-row" style="font-size:0.84rem;">
                    <input type="checkbox" id="cf_auto_est" name="auto_estimate_from_timer" value="1" checked>
                    <span>Aggiorna automaticamente la stima in base alla media dei timer</span>
                </label>
            </div>

            <div class="field">
                <label for="cf_desc">Note / dettagli</label>
                <textarea id="cf_desc" name="description" placeholder="Prodotti da usare, dettagli..."></textarea>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva attivita</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const defaultRoom = <?= json_encode($defaultRoom, JSON_UNESCAPED_UNICODE) ?>;
    const defaultTaskType = <?= json_encode($defaultTaskType, JSON_UNESCAPED_UNICODE) ?>;
    const taskTypeColors = {};
    <?= json_encode($taskTypes, JSON_UNESCAPED_UNICODE) ?>.forEach((t) => {
        taskTypeColors[t.label] = t.icon_or_color || '#d97706';
    });

    const listEl = document.getElementById('cleaningList');
    const typeSel = document.getElementById('cleanTypeFilter');
    const roomSel = document.getElementById('cleanRoomFilter');
    const userSel = document.getElementById('cleanUserFilter');
    const searchInp = document.getElementById('cleanSearchInput');
    let currentFilter = 'all';
    let cache = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function freqLabel(type, days) {
        const map = {
            daily: 'Giornaliera',
            weekly: 'Settimanale',
            monthly: 'Mensile',
            seasonal: 'Stagionale',
            custom_days: `Ogni ${days} gg`,
        };
        return map[type] || `Ogni ${days} gg`;
    }

    function dueInfo(dateStr) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const t = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((t - today) / 86400000);
        const it = dateStr.split('-').reverse().join('/');
        if (diff < 0) return { urgent: true, html: `<span class="badge badge-danger">Arretrata</span>` };
        if (diff === 0) return { urgent: false, html: `<span class="badge badge-warning">Oggi</span>` };
        if (diff === 1) return { urgent: false, html: `<span class="badge badge-warning">Domani</span>` };
        if (diff <= 7) return { urgent: false, html: `<span class="badge badge-info">Tra ${diff} gg</span>` };
        return { urgent: false, html: `<span class="badge badge-neutral">${it}</span>` };
    }

    async function load() {
        const params = new URLSearchParams();
        if (currentFilter !== 'all') params.set('filter', currentFilter);
        if (typeSel && typeSel.value) params.set('task_type', typeSel.value);
        if (roomSel && roomSel.value) params.set('room', roomSel.value);
        if (userSel && userSel.value !== '0') params.set('assigned_user_id', userSel.value);

        try {
            const res = await Domo.api('api/cleaning.php?' + params.toString());
            cache = res.items || [];
            renderStatsStrip(res.cleaning_stats || null);
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderStatsStrip(st) {
        const strip = document.getElementById('cleaningStatsStrip');
        const sumEl = document.getElementById('cleaningStatsSummaryText');
        const detEl = document.getElementById('cleaningStatsDetail');
        if (!strip || !sumEl || !detEl) return;

        const mRuns = Number((st && st.month_runs) || 0);
        if (!st || (mRuns === 0 && (!st.by_room || !st.by_room.length))) {
            strip.hidden = true;
            return;
        }
        const fmtM = (m) => window.DomoTimer ? window.DomoTimer.formatMinutes(m) : `${m} min`;
        sumEl.innerHTML = `&#128202; Statistiche: Ultimi 7 gg: <strong>${esc(fmtM(st.week_minutes || 0))}</strong> &bull; Ultimi 30 gg: <strong>${esc(fmtM(st.month_minutes || 0))}</strong> &bull; ${mRuns} ${mRuns === 1 ? 'attivita cronometrata' : 'attivita cronometrate'}`;

        detEl.innerHTML = (st.by_room && st.by_room.length)
            ? `<small class="muted" style="font-weight:700;">Media per stanza:</small>` +
              st.by_room.map((r) => `<span class="timer-stats-pill">${esc(r.room)}: ~${esc(r.avg_minutes)} min (${r.runs})</span>`).join('')
            : '<small class="muted">Nessun dettaglio per stanza disponibile.</small>';

        strip.hidden = false;
    }

    function render() {
        const q = (searchInp ? searchInp.value.trim().toLowerCase() : '');
        const items = q
            ? cache.filter((it) => `${it.title || ''} ${it.task_type || ''} ${it.room || ''} ${it.assigned_name || ''} ${it.description || ''}`.toLowerCase().includes(q))
            : cache;

        if (!items.length) {
            listEl.innerHTML = '<div class="empty-inline">Nessuna attivita trovata per i filtri selezionati.</div>';
            return;
        }

        listEl.innerHTML = items.map((it) => {
            const tType = it.task_type || 'Pulizia stanza';
            const tColor = taskTypeColors[tType] || '#d97706';
            const catLabel = it.room ? it.room : (tType !== 'Pulizia stanza' ? tType : 'Casa');
            const due = dueInfo(it.next_due_at);
            const timerBtn = (canOperate && window.DomoTimer) ? window.DomoTimer.renderStartButton('cleaning', it.id, it.title) : '';
            const autoEst = Number(it.auto_estimate_from_timer ?? 1) === 1;
            const histAvg = it.time_stats && it.time_stats.avg_minutes ? Number(it.time_stats.avg_minutes) : 0;
            const estVal = Number(it.estimated_minutes || 0);
            const shownMin = (!autoEst && estVal > 0) ? estVal : (histAvg > 0 ? histAvg : estVal);
            const avgMin = shownMin > 0 ? ` (~${shownMin}m)` : '';

            return `
            <div class="mod-row${due.urgent ? ' is-urgent' : ''}">
                <div class="mod-row-main">
                    <span class="badge" style="background:${esc(tColor)}1f;color:${esc(tColor)};border-color:${esc(tColor)}44;">${esc(catLabel)}</span>
                    ${it.due_time ? `<span class="ops-time-pill">${esc(it.due_time)}</span>` : ''}
                    <span class="mod-row-title" title="${esc(it.title)}${it.description ? ' · ' + esc(it.description) : ''}">${esc(it.title)}</span>
                    <div class="mod-row-meta">
                        <span class="badge badge-neutral">${esc(freqLabel(it.frequency_type, it.interval_days))}${esc(avgMin)}</span>
                        ${due.html}
                    </div>
                </div>
                ${canOperate ? `
                    <div class="mod-row-actions">
                        ${timerBtn}
                        <button type="button" class="btn btn-primary btn-sm" data-complete="${it.id}">&#10003; Fatto</button>
                        <button type="button" class="mod-icon-act" data-edit="${it.id}" title="Modifica">Modifica</button>
                        <button type="button" class="mod-icon-act is-danger" data-del="${it.id}" title="Elimina">&times;</button>
                    </div>
                ` : ''}
            </div>
            `;
        }).join('');
    }

    function syncFreqVisibility() {
        const freq = document.getElementById('cf_freq');
        const wrap = document.getElementById('cf_days_wrap');
        if (freq && wrap) wrap.hidden = freq.value !== 'custom_days';

        const endMode = document.getElementById('cf_end_mode');
        const cWrap = document.getElementById('cf_end_count_wrap');
        const dWrap = document.getElementById('cf_end_date_wrap');
        if (endMode && cWrap && dWrap) {
            cWrap.hidden = endMode.value !== 'after_count';
            dWrap.hidden = endMode.value !== 'until_date';
        }
    }

    function openForm(item = null) {
        if (!canOperate) return;
        document.getElementById('cleaningModalTitle').textContent = item ? 'Modifica attivita casa' : 'Nuova attivita casa';
        document.getElementById('cf_id').value = item ? item.id : 0;
        document.getElementById('cf_title').value = item ? item.title : '';

        const typeSelect = document.getElementById('cf_task_type');
        const typeVal = item && item.task_type ? item.task_type : defaultTaskType;
        if (typeSelect && typeVal && !Array.from(typeSelect.options).some((o) => o.value === typeVal)) {
            const opt = document.createElement('option');
            opt.value = typeVal;
            opt.textContent = typeVal;
            typeSelect.appendChild(opt);
        }
        if (typeSelect) typeSelect.value = typeVal;

        const roomVal = item ? (item.room || '') : (typeVal === 'Pulizia stanza' ? defaultRoom : '');
        const roomSelect = document.getElementById('cf_room');
        if (roomSelect && roomVal && !Array.from(roomSelect.options).some((o) => o.value === roomVal)) {
            const opt = document.createElement('option');
            opt.value = roomVal;
            opt.textContent = roomVal;
            roomSelect.appendChild(opt);
        }
        if (roomSelect) roomSelect.value = roomVal;

        document.getElementById('cf_freq').value = item ? item.frequency_type : 'weekly';
        document.getElementById('cf_days').value = item ? item.interval_days : 7;
        document.getElementById('cf_next_due').value = item ? item.next_due_at : new Date().toISOString().slice(0, 10);
        document.getElementById('cf_due_time').value = item && item.due_time ? item.due_time : '';

        const estInp = document.getElementById('cf_est_min');
        const autoChk = document.getElementById('cf_auto_est');
        const hintBox = document.getElementById('cf_timer_hint');
        const hintTxt = document.getElementById('cf_timer_hint_text');
        const btnAvg = document.getElementById('cf_btn_use_avg');
        const btnLast = document.getElementById('cf_btn_use_last');
        const ts = item && item.time_stats && Number(item.time_stats.runs_count || 0) > 0 ? item.time_stats : null;
        if (estInp) {
            const prefillMin = item && item.estimated_minutes
                ? Number(item.estimated_minutes)
                : (ts && ts.avg_minutes ? Number(ts.avg_minutes) : '');
            estInp.value = prefillMin !== '' ? String(prefillMin) : '';
        }
        if (autoChk) {
            autoChk.checked = item ? Number(item.auto_estimate_from_timer ?? 1) === 1 : true;
        }
        if (hintBox && hintTxt) {
            if (ts) {
                hintTxt.textContent = `Storico timer: ultima ${ts.last_minutes} min • media ${ts.avg_minutes} min (${ts.runs_count} esec.)`;
                hintBox.hidden = false;
                if (btnAvg) btnAvg.onclick = () => { if (estInp) estInp.value = String(ts.avg_minutes); };
                if (btnLast) btnLast.onclick = () => { if (estInp) estInp.value = String(ts.last_minutes); };
            } else {
                hintBox.hidden = true;
            }
        }

        document.getElementById('cf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('cf_remind').value = item ? item.remind_days_before : 0;
        document.getElementById('cf_end_mode').value = item && item.recurrence_end_mode ? item.recurrence_end_mode : 'never';
        document.getElementById('cf_end_count').value = item && item.end_after_count ? item.end_after_count : 8;
        document.getElementById('cf_end_date').value = item && item.end_until_date ? item.end_until_date : '';
        document.getElementById('cf_desc').value = item ? (item.description || '') : '';
        syncFreqVisibility();
        Domo.openModal('cleaningModal');
    }

    document.getElementById('cleanFilterPills')?.addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-filter]');
        if (!pill) return;
        currentFilter = pill.getAttribute('data-filter');
        document.querySelectorAll('#cleanFilterPills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        load();
    });

    const cleanFiltersToggle = document.getElementById('btnCleanFiltersToggle');
    const cleanFilterDrawer = document.getElementById('cleanFilterDrawer');
    const cleanFiltersBadge = document.getElementById('cleanFiltersBadge');

    function syncCleanFiltersBadge() {
        if (!cleanFiltersBadge) return;
        let cnt = 0;
        if (typeSel && typeSel.value) cnt++;
        if (roomSel && roomSel.value) cnt++;
        if (userSel && Number(userSel.value || 0) > 0) cnt++;
        if (searchInp && searchInp.value.trim()) cnt++;
        cleanFiltersBadge.textContent = String(cnt);
        cleanFiltersBadge.hidden = cnt === 0;
    }

    if (cleanFiltersToggle && cleanFilterDrawer) {
        cleanFiltersToggle.addEventListener('click', () => {
            const isOpen = cleanFilterDrawer.classList.toggle('is-open');
            cleanFiltersToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
    }

    typeSel?.addEventListener('change', () => { syncCleanFiltersBadge(); load(); });
    roomSel?.addEventListener('change', () => { syncCleanFiltersBadge(); load(); });
    userSel?.addEventListener('change', () => { syncCleanFiltersBadge(); load(); });
    searchInp?.addEventListener('input', () => { syncCleanFiltersBadge(); render(); });

    document.getElementById('btnNewCleaning')?.addEventListener('click', () => openForm());
    document.getElementById('cf_freq')?.addEventListener('change', syncFreqVisibility);
    document.getElementById('cf_end_mode')?.addEventListener('change', syncFreqVisibility);

    document.getElementById('cleaningForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save';
        payload.auto_estimate_from_timer = document.getElementById('cf_auto_est')?.checked ? 1 : 0;
        try {
            await Domo.api('api/cleaning.php', { method: 'POST', body: payload });
            Domo.closeModal('cleaningModal');
            Domo.toast('Attivita salvata.', 'success');
            load();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    listEl.addEventListener('click', async (ev) => {
        const btnDone = ev.target.closest('[data-complete]');
        if (btnDone) {
            const id = Number(btnDone.getAttribute('data-complete'));
            try {
                const res = await Domo.api('api/cleaning.php', { method: 'POST', body: { action: 'complete', id } });
                Domo.toast(`Completata! Prossima: ${res.next_due_at.split('-').reverse().join('/')}`, 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }
        const btnEd = ev.target.closest('[data-edit]');
        if (btnEd) {
            const it = cache.find((x) => Number(x.id) === Number(btnEd.getAttribute('data-edit')));
            if (it) openForm(it);
            return;
        }
        const btnDel = ev.target.closest('[data-del]');
        if (btnDel) {
            const id = Number(btnDel.getAttribute('data-del'));
            const item = cache.find((x) => Number(x.id) === id);
            const dateLbl = item && item.next_due_at
                ? item.next_due_at.split('-').reverse().join('/') + (item.due_time ? ' · ore ' + item.due_time : '')
                : '';
            const scope = await Domo.confirmRecurrenceDelete({
                title: item ? item.title : 'questa attivita casa',
                dateLabel: dateLbl,
                isRecurring: item ? (item.is_recurring !== false) : true,
            });
            if (!scope) return;
            try {
                const res = await Domo.api('api/recurrence.php', {
                    method: 'POST',
                    body: {
                        action: 'delete',
                        domain: 'cleaning',
                        series_id: id,
                        due_date: item ? item.next_due_at : '',
                        scope,
                    },
                });
                Domo.toast(res.message || 'Attivita eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    document.getElementById('btnAiCleanPlan')?.addEventListener('click', () => {
        if (window.DomoAI) window.DomoAI.openCleaningPlanGenerator(() => load());
    });
    document.getElementById('btnAiTimeOpt')?.addEventListener('click', () => {
        if (window.DomoAI) window.DomoAI.openCleaningTimeOptimizer(() => load());
    });

    window.addEventListener('domo:timer-updated', () => render());
    window.addEventListener('domo:timer-completed', (ev) => {
        if (!ev.detail || ev.detail.domain === 'cleaning') load();
    });

    load();
});
</script>
