<?php
declare(strict_types=1);

/**
 * Domo - Modulo C: Pulizie e Turni Ricorrenti.
 */

$canOperate = domo_can_operate('cleaning', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$usersList = domo_db()->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$houseRooms = domo_house_rooms();
$defaultRoom = domo_lookup_default_label('house_room', 'Generale');
$taskTypes = domo_get_lookups('household_task_type', true);
$defaultTaskType = domo_lookup_default_label('household_task_type', 'Pulizia stanza');

// Riepilogo automatico del contesto reale della casa (stanze, animali, aree esterne) per l'AI
$aiContextPreview = '';
if ($aiEnabled && $canOperate) {
    $pdoCtx = domo_db();
    $roomCount = count($houseRooms);
    $ctxParts = [$roomCount === 1 ? '1 stanza configurata' : "{$roomCount} stanze configurate"];

    $petRows = $pdoCtx->query('SELECT species FROM pets WHERE is_active = 1')->fetchAll();
    if (!empty($petRows)) {
        $spCounts = [];
        foreach ($petRows as $pr) {
            $sp = mb_strtolower(trim((string) ($pr['species'] ?? 'animale')));
            if ($sp === '') {
                $sp = 'animale';
            }
            $spCounts[$sp] = ($spCounts[$sp] ?? 0) + 1;
        }
        $plMap = [
            'cane' => 'cani', 'gatto' => 'gatti', 'gatta' => 'gatte', 'coniglio' => 'conigli',
            'criceto' => 'criceti', 'pappagallo' => 'pappagalli', 'canarino' => 'canarini',
            'tartaruga' => 'tartarughe', 'pesce' => 'pesci', 'furetto' => 'furetti', 'cavia' => 'cavie',
        ];
        $petLabels = [];
        foreach ($spCounts as $sp => $cnt) {
            if ($cnt === 1) {
                $petLabels[] = "1 {$sp}";
            } elseif (isset($plMap[$sp])) {
                $petLabels[] = "{$cnt} {$plMap[$sp]}";
            } elseif (str_ends_with($sp, 'o') || str_ends_with($sp, 'e')) {
                $petLabels[] = "{$cnt} " . mb_substr($sp, 0, -1) . 'i';
            } elseif (str_ends_with($sp, 'a')) {
                $petLabels[] = "{$cnt} " . mb_substr($sp, 0, -1) . 'e';
            } else {
                $petLabels[] = "{$cnt} {$sp}";
            }
        }
        $lastPet = array_pop($petLabels);
        $ctxParts[] = empty($petLabels) ? $lastPet : (implode(', ', $petLabels) . ' e ' . $lastPet);
    }

    $gardenZonesCount = (int) $pdoCtx->query('SELECT COUNT(DISTINCT zone_or_plant) FROM garden_tasks WHERE is_active = 1')->fetchColumn();
    $aiContextPreview = 'Rilevate ' . implode(', ', $ctxParts);
    if ($gardenZonesCount > 0) {
        $aiContextPreview .= $gardenZonesCount === 1 ? ' · 1 area giardino' : " · {$gardenZonesCount} aree giardino";
    }
}
?>

<section class="card">
    <div class="toolbar" style="margin-bottom:0.75rem;padding-bottom:0.65rem;border-bottom:1px solid var(--domo-border-color);">
        <div class="dcal-mode-switch" id="cleanViewToggle" role="tablist" aria-label="Modalita visualizzazione attivita">
            <button type="button" class="dcal-mode-btn is-active" data-mode="list" role="tab" aria-selected="true">&#9776; Vista Elenco</button>
            <button type="button" class="dcal-mode-btn" data-mode="calendar" role="tab" aria-selected="false">&#128197; Vista Calendario</button>
        </div>
        <div class="toolbar-group">
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewCleaning">
                    <?= domo_icon('plus') ?> Nuova attivita
                </button>
            <?php endif; ?>
            <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm" id="btnAiTimeOpt">&#10024; Ho N minuti</button>
                <?php if ($canOperate): ?>
                    <button type="button" class="btn btn-ai btn-sm" id="btnAiCleanPlan">&#10024; Genera piano pulizie con AI</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="toolbar" id="cleaningListFilters">
        <div class="pill-bar" id="cleanFilterPills">
            <button type="button" class="pill is-active" data-filter="all">Tutte</button>
            <button type="button" class="pill" data-filter="due_today">Oggi / Arretrate</button>
            <button type="button" class="pill" data-filter="next_7">Prossimi 7 gg</button>
        </div>

        <div class="pill-bar" id="cleanScopePills">
            <button type="button" class="pill is-active" data-scope="all">Tutte le categorie</button>
            <button type="button" class="pill" data-scope="rooms">Pulizie stanze</button>
            <button type="button" class="pill" data-scope="chores">Bucato &amp; Attivita casa</button>
        </div>

        <div class="toolbar-group">
            <select id="cleanTypeFilter" class="select-inline">
                <option value="">Tutti i tipi attivita</option>
                <?php foreach ($taskTypes as $tt): ?>
                    <option value="<?= domo_e($tt['label']) ?>"><?= domo_e($tt['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="cleanRoomFilter" class="select-inline">
                <option value="">Tutte le stanze</option>
                <?php foreach ($houseRooms as $r): ?>
                    <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="cleanUserFilter" class="select-inline">
                <option value="0">Tutti gli assegnatari</option>
                <?php foreach ($usersList as $u): ?>
                    <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php if ($aiContextPreview !== ''): ?>
        <div class="alert alert-info" style="margin-top:0.75rem;padding:0.55rem 0.85rem;font-size:0.84rem;">
            <div>
                <strong>Contesto AI rilevato automaticamente:</strong> <?= domo_e($aiContextPreview) ?>.
                <a href="<?= domo_e(domo_url('index.php?page=settings&tab=house')) ?>" style="margin-left:0.35rem;font-weight:600;">Gestisci stanze &rarr;</a>
            </div>
        </div>
    <?php endif; ?>
</section>

<section class="card" id="cleaningCalendarCard" hidden>
    <div id="cleaningCalendarMount"></div>
</section>

<section class="card" id="cleaningStatsCard" hidden>
    <div class="card-header" style="margin-bottom:0.65rem;">
        <div>
            <h3>Statistiche tempi pulizie</h3>
            <small class="muted">Durate reali misurate col cronometro (settimana, mese e media per stanza)</small>
        </div>
        <span class="badge badge-mod-cleaning">Tempi reali</span>
    </div>
    <div id="cleaningStatsBody" class="stack-sm"></div>
</section>

<section class="card" id="cleaningListCard">
    <div id="cleaningList" class="stack-sm">
        <p class="muted">Caricamento attivita di pulizia...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="cleaningModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="cleaningModalTitle">
        <div class="modal-header">
            <h3 id="cleaningModalTitle">Attivita di pulizia</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="cleaningForm" class="stack-md">
            <input type="hidden" id="cf_id" name="id" value="0">

            <div class="field">
                <label for="cf_title">Attivita *</label>
                <input type="text" id="cf_title" name="title" placeholder="es. Lavare pavimenti, Fare lavatrice colorati, Stendere bucato, Differenziata plastica" required maxlength="191">
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="cf_task_type">Tipo attivita domestica</label>
                    <div class="select-with-add">
                        <select id="cf_task_type" name="task_type">
                            <?php foreach ($taskTypes as $tt): ?>
                                <option value="<?= domo_e($tt['label']) ?>"><?= domo_e($tt['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="household_task_type" data-target-select="#cf_task_type" data-sync-selects="#cleanTypeFilter" title="Nuovo tipo attivita casa">+</button>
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
                <div class="field" id="cf_days_wrap">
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
    let currentFilter = 'all';
    let currentScope = 'all';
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

    function dueBadge(dateStr) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const t = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((t - today) / 86400000);
        const it = dateStr.split('-').reverse().join('/');
        if (diff < 0) return `<span class="badge badge-danger">Arretrata (${it})</span>`;
        if (diff === 0) return `<span class="badge badge-warning">Oggi</span>`;
        if (diff === 1) return `<span class="badge badge-warning">Domani</span>`;
        if (diff <= 7) return `<span class="badge badge-info">Tra ${diff} gg (${it})</span>`;
        return `<span class="badge badge-neutral">${it}</span>`;
    }

    async function load() {
        const params = new URLSearchParams();
        if (currentFilter !== 'all') params.set('filter', currentFilter);
        if (typeSel && typeSel.value) {
            params.set('task_type', typeSel.value);
        } else if (currentScope !== 'all') {
            params.set('scope', currentScope);
        }
        if (roomSel.value) params.set('room', roomSel.value);
        if (userSel.value !== '0') params.set('assigned_user_id', userSel.value);

        try {
            const res = await Domo.api('api/cleaning.php?' + params.toString());
            cache = res.items || [];
            renderCleaningStats(res.cleaning_stats || null);
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderCleaningStats(st) {
        const card = document.getElementById('cleaningStatsCard');
        const body = document.getElementById('cleaningStatsBody');
        if (!card || !body) return;
        if (!st || (Number(st.month_runs || 0) === 0 && (!st.by_room || !st.by_room.length))) {
            card.hidden = true;
            return;
        }
        const fmtM = (m) => window.DomoTimer ? window.DomoTimer.formatMinutes(m) : `${m} min`;
        const roomsHtml = (st.by_room || []).length
            ? `<div style="display:flex;gap:0.45rem;flex-wrap:wrap;align-items:center;">
                   <small class="muted" style="font-weight:700;">Media per stanza:</small>
                   ${st.by_room.map((r) => `<span class="timer-stats-pill">${esc(r.room)}: ~${esc(r.avg_minutes)} min (${r.runs})</span>`).join('')}
               </div>`
            : '';

        body.innerHTML = `
            <div class="cleaning-stats-grid">
                <div class="cleaning-stat-box">
                    <small class="muted">Ultimi 7 giorni</small>
                    <strong>${esc(fmtM(st.week_minutes || 0))}</strong>
                    <small class="muted">${Number(st.week_runs || 0)} ${Number(st.week_runs || 0) === 1 ? 'attivita cronometrata' : 'attivita cronometrate'}</small>
                </div>
                <div class="cleaning-stat-box">
                    <small class="muted">Ultimi 30 giorni</small>
                    <strong>${esc(fmtM(st.month_minutes || 0))}</strong>
                    <small class="muted">${Number(st.month_runs || 0)} ${Number(st.month_runs || 0) === 1 ? 'attivita cronometrata' : 'attivita cronometrate'}</small>
                </div>
            </div>
            ${roomsHtml}
        `;
        card.hidden = false;
    }

    function render() {
        if (!cache.length) {
            listEl.innerHTML = '<div class="empty-inline">Nessuna attivita di pulizia per i filtri selezionati.</div>';
            return;
        }

        listEl.innerHTML = cache.map((it) => {
            const statsPill = window.DomoTimer ? window.DomoTimer.renderStatsPill(it.time_stats) : '';
            const timerBtn = (canOperate && window.DomoTimer) ? window.DomoTimer.renderStartButton('cleaning', it.id, it.title) : '';
            const tType = it.task_type || 'Pulizia stanza';
            const tColor = taskTypeColors[tType] || '#d97706';
            const roomBadge = it.room ? `<span class="badge badge-neutral">${esc(it.room)}</span>` : '';
            const timeBadge = it.due_time ? `<span class="badge badge-info">&#128339; ${esc(it.due_time)}</span>` : '';
            return `
            <div class="pantry-row">
                <div class="item-main">
                    <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
                        <strong>${esc(it.title)}</strong>
                        <span class="badge" style="background:${esc(tColor)}22;color:${esc(tColor)};border-color:${esc(tColor)}44;">${esc(tType)}</span>
                        ${roomBadge}
                        ${timeBadge}
                        <span class="badge badge-primary">${esc(freqLabel(it.frequency_type, it.interval_days))}</span>
                        ${dueBadge(it.next_due_at)}
                        ${statsPill}
                    </div>
                    <small class="muted">
                        ${it.assigned_name ? 'Assegnata a: ' + esc(it.assigned_name) : 'Turno libero'}
                        ${it.last_completed_at ? ' · Ultima volta: ' + esc(it.last_completed_at.slice(0, 16).replace('T', ' ')) + (it.last_completed_by_name ? ' (' + esc(it.last_completed_by_name) + ')' : '') : ''}
                    </small>
                    ${it.description ? `<small class="muted">${esc(it.description)}</small>` : ''}
                </div>
                ${canOperate ? `
                    <div class="toolbar-group">
                        ${timerBtn}
                        <button type="button" class="btn btn-primary btn-sm" data-complete="${it.id}">&#10003; Fatto</button>
                        <button type="button" class="btn btn-ghost btn-sm" data-edit="${it.id}">Modifica</button>
                        <button type="button" class="btn btn-danger btn-sm" data-del="${it.id}">Elimina</button>
                    </div>
                ` : ''}
            </div>
            `;
        }).join('');
    }

    function syncFreqVisibility() {
        const freq = document.getElementById('cf_freq');
        const wrap = document.getElementById('cf_days_wrap');
        if (freq && wrap) {
            wrap.hidden = freq.value !== 'custom_days';
        }
        const endMode = document.getElementById('cf_end_mode');
        const cWrap = document.getElementById('cf_end_count_wrap');
        const dWrap = document.getElementById('cf_end_date_wrap');
        if (endMode && cWrap && dWrap) {
            cWrap.hidden = endMode.value !== 'after_count';
            dWrap.hidden = endMode.value !== 'until_date';
        }
    }

    function openForm(item = null, prefill = null) {
        if (!canOperate) return;
        document.getElementById('cleaningModalTitle').textContent = item ? 'Modifica attivita casa' : 'Nuova pulizia / attivita casa';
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
        roomSelect.value = roomVal;
        document.getElementById('cf_freq').value = item ? item.frequency_type : 'weekly';
        document.getElementById('cf_days').value = item ? item.interval_days : 7;
        document.getElementById('cf_next_due').value = item
            ? item.next_due_at
            : (prefill && prefill.next_due_at ? prefill.next_due_at : new Date().toISOString().slice(0, 10));
        document.getElementById('cf_due_time').value = item
            ? (item.due_time || '')
            : (prefill && prefill.due_time ? prefill.due_time : '');
        document.getElementById('cf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('cf_remind').value = item ? item.remind_days_before : 0;
        document.getElementById('cf_end_mode').value = item && item.recurrence_end_mode ? item.recurrence_end_mode : 'never';
        document.getElementById('cf_end_count').value = item && item.end_after_count ? item.end_after_count : 8;
        document.getElementById('cf_end_date').value = item && item.end_until_date ? item.end_until_date : '';
        document.getElementById('cf_desc').value = item ? (item.description || '') : '';
        syncFreqVisibility();
        Domo.openModal('cleaningModal');
    }

    document.getElementById('cleanFilterPills').addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-filter]');
        if (!pill) return;
        currentFilter = pill.getAttribute('data-filter');
        document.querySelectorAll('#cleanFilterPills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        load();
    });

    document.getElementById('cleanScopePills')?.addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-scope]');
        if (!pill) return;
        currentScope = pill.getAttribute('data-scope') || 'all';
        if (typeSel) typeSel.value = '';
        document.querySelectorAll('#cleanScopePills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        load();
    });

    typeSel?.addEventListener('change', () => {
        if (typeSel.value) {
            currentScope = 'all';
            document.querySelectorAll('#cleanScopePills .pill').forEach((p) => p.classList.toggle('is-active', p.getAttribute('data-scope') === 'all'));
        }
        load();
    });
    roomSel.addEventListener('change', load);
    userSel.addEventListener('change', load);

    const btnNew = document.getElementById('btnNewCleaning');
    if (btnNew) btnNew.addEventListener('click', () => openForm());

    const freqSel = document.getElementById('cf_freq');
    if (freqSel) freqSel.addEventListener('change', syncFreqVisibility);
    const endModeSel = document.getElementById('cf_end_mode');
    if (endModeSel) endModeSel.addEventListener('change', syncFreqVisibility);

    const form = document.getElementById('cleaningForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.action = 'save';
            try {
                await Domo.api('api/cleaning.php', { method: 'POST', body: payload });
                Domo.closeModal('cleaningModal');
                Domo.toast('Attivita salvata.', 'success');
                refreshAllViews();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    listEl.addEventListener('click', async (ev) => {
        const btnDone = ev.target.closest('[data-complete]');
        if (btnDone) {
            const id = Number(btnDone.getAttribute('data-complete'));
            try {
                const res = await Domo.api('api/cleaning.php', { method: 'POST', body: { action: 'complete', id } });
                Domo.toast(`Completata! Prossima scadenza: ${res.next_due_at.split('-').reverse().join('/')}`, 'success');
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
            if (!window.confirm('Eliminare questa attivita di pulizia?')) return;
            try {
                await Domo.api('api/cleaning.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Attivita eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    const btnAiPlan = document.getElementById('btnAiCleanPlan');
    if (btnAiPlan) {
        btnAiPlan.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openCleaningPlanGenerator(() => refreshAllViews());
        });
    }
    const btnAiOpt = document.getElementById('btnAiTimeOpt');
    if (btnAiOpt) {
        btnAiOpt.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openCleaningTimeOptimizer(() => refreshAllViews());
        });
    }

    // Commutazione Vista Elenco / Vista Calendario Interattivo
    const MODE_STORAGE_KEY = 'domo_cleaning_mode_v1';
    const viewToggle = document.getElementById('cleanViewToggle');
    const listFilters = document.getElementById('cleaningListFilters');
    const listCard = document.getElementById('cleaningListCard');
    const calCard = document.getElementById('cleaningCalendarCard');
    const calMount = document.getElementById('cleaningCalendarMount');
    let calendarInstance = null;
    let currentMode = 'list';

    function refreshAllViews() {
        load();
        if (calendarInstance) {
            calendarInstance.reload();
        }
    }

    function setDisplayMode(mode, persist = true) {
        currentMode = mode === 'calendar' ? 'calendar' : 'list';
        if (persist) {
            try { localStorage.setItem(MODE_STORAGE_KEY, currentMode); } catch (e) {}
        }

        if (viewToggle) {
            viewToggle.querySelectorAll('[data-mode]').forEach((btn) => {
                const active = btn.getAttribute('data-mode') === currentMode;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
        }

        const isCal = currentMode === 'calendar';
        if (listFilters) listFilters.hidden = isCal;
        if (listCard) listCard.hidden = isCal;
        if (calCard) calCard.hidden = !isCal;

        if (isCal && calMount) {
            const mountNow = () => {
                if (!window.DomoCalendar) return false;
                if (!calendarInstance) {
                    calendarInstance = window.DomoCalendar.mount(calMount, {
                        defaultDomains: ['cleaning'],
                        onCreateSlot: ({ date, time }) => {
                            if (!canOperate) {
                                Domo.toast('Non disponi dei permessi per creare attivita.', 'info');
                                return;
                            }
                            openForm(null, { next_due_at: date, due_time: time || '' });
                        },
                        onEditEvent: (evObj) => {
                            if (evObj.domain === 'cleaning' && evObj.raw) {
                                openForm(evObj.raw);
                            } else if (evObj.page_url) {
                                window.location.href = evObj.page_url;
                            }
                        },
                        onDataChanged: () => load(),
                    });
                } else {
                    calendarInstance.reload();
                }
                return true;
            };
            if (!mountNow()) {
                window.addEventListener('load', () => {
                    if (currentMode === 'calendar') mountNow();
                }, { once: true });
            }
        }
    }

    if (viewToggle) {
        viewToggle.addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-mode]');
            if (!btn) return;
            setDisplayMode(btn.getAttribute('data-mode'), true);
        });
    }

    window.addEventListener('domo:timer-updated', () => render());
    window.addEventListener('domo:timer-completed', (ev) => {
        if (!ev.detail || ev.detail.domain === 'cleaning') refreshAllViews();
    });

    const urlView = new URLSearchParams(window.location.search).get('view');
    const savedMode = localStorage.getItem(MODE_STORAGE_KEY);
    const initialMode = (urlView === 'calendar' || urlView === 'list')
        ? urlView
        : (savedMode === 'calendar' ? 'calendar' : 'list');

    load();
    setDisplayMode(initialMode, false);
});
</script>
