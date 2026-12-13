<?php
declare(strict_types=1);

/**
 * Domo - Vista Calendario Unificata (stile Google Calendar con 5 viste e Drag & Drop).
 */

$canOperateCleaning = domo_can_operate('cleaning', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$enabledCalDomains = [];
foreach (['cleaning', 'maintenance', 'garden', 'pets', 'personal_care', 'recipes'] as $domKey) {
    if (domo_can_view($domKey, $currentUser)) {
        $enabledCalDomains[] = $domKey;
    }
}
$usersList = domo_db()->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$houseRooms = domo_house_rooms();
$defaultRoom = domo_lookup_default_label('house_room', 'Generale');
$taskTypes = domo_get_lookups('household_task_type', true);
$defaultTaskType = domo_lookup_default_label('household_task_type', 'Pulizia stanza');
?>

<section class="card mod-shell-card cal-page-card">
    <div class="mod-header cal-page-header">
        <div class="mod-header-title">
            <span class="ops-card-icon mod-maintenance"><?= domo_icon('calendar') ?></span>
            <h2>Calendario</h2>
        </div>
        <div class="mod-header-actions">
            <?php if (domo_can_view('cleaning', $currentUser)): ?>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=cleaning')) ?>">Vista Elenco Pulizie &rarr;</a>
            <?php endif; ?>
            <?php if ($canOperateCleaning): ?>
                <button type="button" class="btn btn-primary btn-sm" id="btnCalNewTask">
                    <?= domo_icon('plus') ?> Nuova attivita
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div id="unifiedCalendarMount">
        <p class="muted">Caricamento calendario...</p>
    </div>
</section>

<?php if ($canOperateCleaning): ?>
<div class="modal-backdrop" id="calTaskModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="calTaskModalTitle">
        <div class="modal-header">
            <h3 id="calTaskModalTitle">Nuova attivita casa</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="calTaskForm" class="stack-md">
            <input type="hidden" id="ctf_id" name="id" value="0">

            <div class="field">
                <label for="ctf_title">Attivita *</label>
                <input type="text" id="ctf_title" name="title" placeholder="es. Lavatrice colorati, Lavare pavimenti, Stendere bucato, Differenziata..." required maxlength="191">
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="ctf_task_type">Tipo attivita domestica</label>
                    <select id="ctf_task_type" name="task_type">
                        <?php foreach ($taskTypes as $tt): ?>
                            <option value="<?= domo_e($tt['label']) ?>"><?= domo_e($tt['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="ctf_room">Stanza / Zona (opzionale)</label>
                    <select id="ctf_room" name="room">
                        <option value="">— Nessuna stanza specifica —</option>
                        <?php foreach ($houseRooms as $r): ?>
                            <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="ctf_freq">Ricorrenza</label>
                    <select id="ctf_freq" name="frequency_type">
                        <option value="daily">Giornaliera</option>
                        <option value="weekly" selected>Settimanale</option>
                        <option value="monthly">Mensile</option>
                        <option value="seasonal">Stagionale (3 mesi)</option>
                        <option value="custom_days">Personalizzata (ogni N giorni)</option>
                    </select>
                </div>
                <div class="field" id="ctf_days_wrap" hidden>
                    <label for="ctf_days">Ogni quanti giorni</label>
                    <input type="number" id="ctf_days" name="interval_days" min="1" max="365" value="7">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="ctf_end_mode">Fine ricorrenza</label>
                    <select id="ctf_end_mode" name="recurrence_end_mode">
                        <option value="never">Nessuna fine (finestra 90 gg)</option>
                        <option value="after_count">Dopo N occorrenze</option>
                        <option value="until_date">Fino a una data</option>
                    </select>
                </div>
                <div class="field" id="ctf_end_count_wrap" hidden>
                    <label for="ctf_end_count">Numero occorrenze</label>
                    <input type="number" id="ctf_end_count" name="end_after_count" min="1" max="365" value="8">
                </div>
                <div class="field" id="ctf_end_date_wrap" hidden>
                    <label for="ctf_end_date">Fino al (incluso)</label>
                    <input type="date" id="ctf_end_date" name="end_until_date">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="ctf_next_due">Data *</label>
                    <input type="date" id="ctf_next_due" name="next_due_at" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="ctf_due_time">Orario (opzionale)</label>
                    <input type="time" id="ctf_due_time" name="due_time">
                </div>
                <div class="field">
                    <label for="ctf_est_min">Durata stimata (minuti)</label>
                    <input type="number" id="ctf_est_min" name="estimated_minutes" min="1" max="360" placeholder="es. 20, 30, 45">
                </div>
                <div class="field">
                    <label for="ctf_assigned">Assegnata a (opzionale)</label>
                    <select id="ctf_assigned" name="assigned_user_id">
                        <option value="">— Chiunque in casa —</option>
                        <?php foreach ($usersList as $u): ?>
                            <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="est-timer-sync-box">
                <div class="est-timer-hint" id="ctf_timer_hint" hidden>
                    <span id="ctf_timer_hint_text"></span>
                    <div class="est-timer-hint-btns">
                        <button type="button" class="btn btn-soft btn-sm" id="ctf_btn_use_avg">Usa media timer</button>
                        <button type="button" class="btn btn-ghost btn-sm" id="ctf_btn_use_last">Usa ultimo</button>
                    </div>
                </div>
                <label class="checkbox-row" style="font-size:0.84rem;">
                    <input type="checkbox" id="ctf_auto_est" name="auto_estimate_from_timer" value="1" checked>
                    <span>Aggiorna automaticamente la stima in base alla media dei timer</span>
                </label>
            </div>

            <div class="field">
                <label for="ctf_desc">Note / dettagli</label>
                <textarea id="ctf_desc" name="description" placeholder="Dettagli o prodotti da usare..."></textarea>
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
    const canOperateCleaning = <?= $canOperateCleaning ? 'true' : 'false' ?>;
    const cleaningListUrl = <?= domo_can_view('cleaning', $currentUser) ? json_encode(domo_url('index.php?page=cleaning'), JSON_UNESCAPED_UNICODE) : 'null' ?>;
    const defaultRoom = <?= json_encode($defaultRoom, JSON_UNESCAPED_UNICODE) ?>;
    const defaultTaskType = <?= json_encode($defaultTaskType, JSON_UNESCAPED_UNICODE) ?>;
    const enabledCalDomains = <?= json_encode($enabledCalDomains, JSON_UNESCAPED_UNICODE) ?>;
    const mountEl = document.getElementById('unifiedCalendarMount');
    let calInstance = null;

    function syncFreq() {
        const f = document.getElementById('ctf_freq');
        const w = document.getElementById('ctf_days_wrap');
        if (f && w) w.hidden = f.value !== 'custom_days';
        const em = document.getElementById('ctf_end_mode');
        const cw = document.getElementById('ctf_end_count_wrap');
        const dw = document.getElementById('ctf_end_date_wrap');
        if (em && cw && dw) {
            cw.hidden = em.value !== 'after_count';
            dw.hidden = em.value !== 'until_date';
        }
    }

    function openTaskModal(item = null, prefill = null) {
        if (!canOperateCleaning) {
            Domo.toast('Non disponi dei permessi per creare attivita casa.', 'info');
            return;
        }
        document.getElementById('calTaskModalTitle').textContent = item ? 'Modifica attivita casa' : 'Nuova attivita casa';
        document.getElementById('ctf_id').value = item ? item.id : 0;
        document.getElementById('ctf_title').value = item ? item.title : '';
        const tSel = document.getElementById('ctf_task_type');
        const tVal = item && item.task_type ? item.task_type : defaultTaskType;
        if (tSel && tVal) tSel.value = tVal;
        const rSel = document.getElementById('ctf_room');
        if (rSel) rSel.value = item ? (item.room || '') : (tVal === 'Pulizia stanza' ? defaultRoom : '');
        document.getElementById('ctf_freq').value = item ? item.frequency_type : 'weekly';
        document.getElementById('ctf_days').value = item ? item.interval_days : 7;
        document.getElementById('ctf_next_due').value = item
            ? item.next_due_at
            : (prefill && prefill.date ? prefill.date : new Date().toISOString().slice(0, 10));
        document.getElementById('ctf_due_time').value = item
            ? (item.due_time || '')
            : (prefill && prefill.time ? prefill.time : '');

        const ctfEst = document.getElementById('ctf_est_min');
        const ctfAuto = document.getElementById('ctf_auto_est');
        const ctfHint = document.getElementById('ctf_timer_hint');
        const ctfHintTxt = document.getElementById('ctf_timer_hint_text');
        const ctfBtnAvg = document.getElementById('ctf_btn_use_avg');
        const ctfBtnLast = document.getElementById('ctf_btn_use_last');
        const ctfTs = item && item.time_stats && Number(item.time_stats.runs_count || 0) > 0 ? item.time_stats : null;
        if (ctfEst) {
            const pMin = item && item.estimated_minutes
                ? Number(item.estimated_minutes)
                : (ctfTs && ctfTs.avg_minutes ? Number(ctfTs.avg_minutes) : '');
            ctfEst.value = pMin !== '' ? String(pMin) : '';
        }
        if (ctfAuto) {
            ctfAuto.checked = item ? Number(item.auto_estimate_from_timer ?? 1) === 1 : true;
        }
        if (ctfHint && ctfHintTxt) {
            if (ctfTs) {
                ctfHintTxt.textContent = `Storico timer: ultima ${ctfTs.last_minutes} min • media ${ctfTs.avg_minutes} min (${ctfTs.runs_count} esec.)`;
                ctfHint.hidden = false;
                if (ctfBtnAvg) ctfBtnAvg.onclick = () => { if (ctfEst) ctfEst.value = String(ctfTs.avg_minutes); };
                if (ctfBtnLast) ctfBtnLast.onclick = () => { if (ctfEst) ctfEst.value = String(ctfTs.last_minutes); };
            } else {
                ctfHint.hidden = true;
            }
        }

        document.getElementById('ctf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('ctf_end_mode').value = item && item.recurrence_end_mode ? item.recurrence_end_mode : 'never';
        document.getElementById('ctf_end_count').value = item && item.end_after_count ? item.end_after_count : 8;
        document.getElementById('ctf_end_date').value = item && item.end_until_date ? item.end_until_date : '';
        document.getElementById('ctf_desc').value = item ? (item.description || '') : '';
        syncFreq();
        Domo.openModal('calTaskModal');
    }

    document.getElementById('ctf_freq')?.addEventListener('change', syncFreq);
    document.getElementById('ctf_end_mode')?.addEventListener('change', syncFreq);
    document.getElementById('btnCalNewTask')?.addEventListener('click', () => openTaskModal());

    document.getElementById('calTaskForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save';
        payload.auto_estimate_from_timer = document.getElementById('ctf_auto_est')?.checked ? 1 : 0;
        try {
            await Domo.api('api/cleaning.php', { method: 'POST', body: payload });
            Domo.closeModal('calTaskModal');
            Domo.toast('Attivita salvata nel calendario!', 'success');
            if (calInstance) calInstance.reload();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    function initCal() {
        if (!mountEl || calInstance) return;
        if (!window.DomoCalendar) return;
        calInstance = window.DomoCalendar.mount(mountEl, {
            defaultDomains: enabledCalDomains,
            canCreate: canOperateCleaning,
            cleaningListUrl,
            onCreateSlot: ({ date, time }) => openTaskModal(null, { date, time }),
            onEditEvent: (evObj) => {
                if (evObj.domain === 'cleaning' && evObj.raw && canOperateCleaning) {
                    openTaskModal(evObj.raw);
                } else if (evObj.page_url) {
                    window.location.href = evObj.page_url;
                }
            },
        });
    }

    initCal();
    if (!calInstance) {
        window.addEventListener('load', initCal, { once: true });
    }
});
</script>
