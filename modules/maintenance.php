<?php
declare(strict_types=1);

/**
 * Domo - Modulo D: Manutenzioni e Scadenze Casa.
 */

$canOperate = domo_can_operate('maintenance', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$usersList = domo_db()->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$houseRooms = domo_house_rooms();
$categories = ['Impianti e Caldaia', 'Filtri e Elettrodomestici', 'Auto e Revisioni', 'Documenti e Assicurazioni', 'Interventi Casa', 'Promemoria Vari'];
?>

<section class="card">
    <div class="toolbar">
        <div class="pill-bar" id="maintStatusPills">
            <button type="button" class="pill is-active" data-status="pending">In programma</button>
            <button type="button" class="pill" data-status="completed">Completate</button>
            <button type="button" class="pill" data-status="">Tutte</button>
        </div>

        <div class="toolbar-group">
            <select id="maintCatFilter" class="select-inline">
                <option value="">Tutte le categorie</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= domo_e($c) ?>"><?= domo_e($c) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="maintRoomFilter" class="select-inline">
                <option value="">Tutte le stanze</option>
                <?php foreach ($houseRooms as $r): ?>
                    <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                <?php endforeach; ?>
            </select>
            <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar&domains=maintenance')) ?>">&#128197; Calendario</a>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewMaint">
                    <?= domo_icon('plus') ?> Nuova scadenza
                </button>
                <?php if ($aiEnabled): ?>
                    <button type="button" class="btn btn-ai btn-sm" id="btnAiSeasonMaint">&#10024; Controlli stagionali</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card">
    <div id="maintList" class="stack-sm">
        <p class="muted">Caricamento manutenzioni e scadenze...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="maintModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="maintModalTitle">
        <div class="modal-header">
            <h3 id="maintModalTitle">Manutenzione / Scadenza</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <form id="maintForm" class="stack-md">
            <input type="hidden" id="mf_id" name="id" value="0">

            <div class="form-grid">
                <div class="field">
                    <label for="mf_title">Titolo *</label>
                    <input type="text" id="mf_title" name="title" placeholder="es. Controllo caldaia, Pulizia filtri clima" required maxlength="191">
                </div>
                <div class="field">
                    <label for="mf_category">Categoria</label>
                    <input type="text" id="mf_category" name="category" list="maintCatsList" value="Impianti e Caldaia" maxlength="80">
                    <datalist id="maintCatsList">
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= domo_e($c) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="field">
                    <label for="mf_room">Stanza / Zona ("La Mia Casa")</label>
                    <div class="select-with-add">
                        <select id="mf_room" name="room">
                            <option value="">— Nessuna stanza specifica —</option>
                            <?php foreach ($houseRooms as $r): ?>
                                <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="house_room" data-target-select="#mf_room" data-sync-selects="#maintRoomFilter" title="Nuova stanza in La Mia Casa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="mf_due">Data scadenza *</label>
                    <input type="date" id="mf_due" name="due_date" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="mf_due_time">Orario (opzionale)</label>
                    <input type="time" id="mf_due_time" name="due_time">
                </div>
                <div class="field">
                    <label for="mf_remind">Giorni di anticipo avviso</label>
                    <input type="number" id="mf_remind" name="remind_days_before" min="0" max="365" value="14">
                </div>
                <div class="field">
                    <label for="mf_assigned">Responsabile (opzionale)</label>
                    <select id="mf_assigned" name="assigned_user_id">
                        <option value="">— Casa —</option>
                        <?php foreach ($usersList as $u): ?>
                            <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <label class="checkbox-row">
                <input type="checkbox" id="mf_recurring" name="is_recurring" value="1">
                <span>Manutenzione periodica ricorrente (ricalcola automaticamente la prossima scadenza al completamento)</span>
            </label>

            <div class="form-grid" id="mf_rec_box" hidden>
                <div class="field">
                    <label for="mf_rec_val">Ogni</label>
                    <input type="number" id="mf_rec_val" name="recurrence_value" min="1" max="365" value="1">
                </div>
                <div class="field">
                    <label for="mf_rec_unit">Unita</label>
                    <select id="mf_rec_unit" name="recurrence_unit">
                        <option value="years">Anni</option>
                        <option value="months">Mesi</option>
                        <option value="days">Giorni</option>
                    </select>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="mf_vendor">Tecnico / Fornitore (opzionale)</label>
                    <input type="text" id="mf_vendor" name="vendor_contact" placeholder="Nome o telefono tecnico" maxlength="191">
                </div>
                <div class="field">
                    <label for="mf_cost">Costo stimato EUR (opzionale)</label>
                    <input type="number" id="mf_cost" name="estimated_cost" step="0.01" min="0">
                </div>
            </div>

            <div class="field">
                <label for="mf_desc">Note / dettagli</label>
                <textarea id="mf_desc" name="description"></textarea>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva scadenza</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const listEl = document.getElementById('maintList');
    const catSel = document.getElementById('maintCatFilter');
    const roomSel = document.getElementById('maintRoomFilter');
    let currentStatus = 'pending';
    let cache = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function dueBadge(dateStr, status) {
        if (status === 'completed') return '<span class="badge badge-success">Completata</span>';
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const t = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((t - today) / 86400000);
        const it = dateStr.split('-').reverse().join('/');
        if (diff < 0) return `<span class="badge badge-danger">Scaduta (${it})</span>`;
        if (diff <= 7) return `<span class="badge badge-warning">Scade tra ${diff} gg (${it})</span>`;
        if (diff <= 30) return `<span class="badge badge-info">${it}</span>`;
        return `<span class="badge badge-neutral">${it}</span>`;
    }

    function recLabel(it) {
        if (Number(it.is_recurring) !== 1) return '';
        const unitMap = { days: 'gg', months: 'mesi', years: 'anni' };
        return `<span class="badge badge-primary">Ogni ${esc(it.recurrence_value)} ${esc(unitMap[it.recurrence_unit] || it.recurrence_unit)}</span>`;
    }

    async function load() {
        const params = new URLSearchParams();
        if (currentStatus) params.set('status', currentStatus);
        if (catSel.value) params.set('category', catSel.value);
        if (roomSel.value) params.set('room', roomSel.value);
        try {
            const res = await Domo.api('api/maintenance.php?' + params.toString());
            cache = res.items || [];
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function render() {
        if (!cache.length) {
            listEl.innerHTML = '<div class="empty-inline">Nessuna manutenzione trovata.</div>';
            return;
        }
        listEl.innerHTML = cache.map((it) => {
            const statsPill = window.DomoTimer ? window.DomoTimer.renderStatsPill(it.time_stats) : '';
            const timerBtn = (canOperate && it.status === 'pending' && window.DomoTimer)
                ? window.DomoTimer.renderStartButton('maintenance', it.id, it.title)
                : '';
            return `
            <div class="pantry-row">
                <div class="item-main">
                    <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
                        <strong>${esc(it.title)}</strong>
                        <span class="badge badge-neutral">${esc(it.category)}</span>
                        ${it.room ? `<span class="badge badge-info">${esc(it.room)}</span>` : ''}
                        ${it.due_time ? `<span class="badge badge-info">&#128339; ${esc(it.due_time)}</span>` : ''}
                        ${recLabel(it)}
                        ${dueBadge(it.due_date, it.status)}
                        ${statsPill}
                    </div>
                    <small class="muted">
                        Preavviso: ${esc(it.remind_days_before)} gg
                        ${it.vendor_contact ? ' · Tecnico: ' + esc(it.vendor_contact) : ''}
                        ${it.estimated_cost != null ? ' · Stima: € ' + Number(it.estimated_cost).toFixed(2).replace('.', ',') : ''}
                        ${it.assigned_name ? ' · Resp.: ' + esc(it.assigned_name) : ''}
                    </small>
                    ${it.description ? `<small class="muted">${esc(it.description)}</small>` : ''}
                </div>
                <div class="toolbar-group">
                    ${timerBtn}
                    <button type="button" class="btn btn-ghost btn-sm" data-att-maint="${it.id}" title="Garanzie, libretti, fatture">Allegati</button>
                    ${canOperate && it.status === 'pending' ? `<button type="button" class="btn btn-primary btn-sm" data-complete="${it.id}">&#10003; Completa</button>` : ''}
                    ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-edit="${it.id}">Modifica</button>` : ''}
                    ${canOperate ? `<button type="button" class="btn btn-danger btn-sm" data-del="${it.id}">Elimina</button>` : ''}
                </div>
            </div>
            `;
        }).join('');
    }

    function syncRecBox() {
        const chk = document.getElementById('mf_recurring');
        const box = document.getElementById('mf_rec_box');
        if (chk && box) box.hidden = !chk.checked;
    }

    function openForm(item = null) {
        if (!canOperate) return;
        document.getElementById('maintModalTitle').textContent = item ? 'Modifica manutenzione' : 'Nuova manutenzione / scadenza';
        document.getElementById('mf_id').value = item ? item.id : 0;
        document.getElementById('mf_title').value = item ? item.title : '';
        document.getElementById('mf_category').value = item ? item.category : 'Impianti e Caldaia';
        const mfRoom = document.getElementById('mf_room');
        const roomVal = item && item.room ? item.room : '';
        if (roomVal && !Array.from(mfRoom.options).some((o) => o.value === roomVal)) {
            const o = document.createElement('option');
            o.value = roomVal;
            o.textContent = roomVal;
            mfRoom.appendChild(o);
        }
        mfRoom.value = roomVal;
        document.getElementById('mf_due').value = item ? item.due_date : new Date().toISOString().slice(0, 10);
        document.getElementById('mf_due_time').value = item && item.due_time ? item.due_time : '';
        document.getElementById('mf_remind').value = item ? item.remind_days_before : 14;
        document.getElementById('mf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('mf_recurring').checked = item ? Number(item.is_recurring) === 1 : false;
        document.getElementById('mf_rec_val').value = item && item.recurrence_value > 0 ? item.recurrence_value : 1;
        document.getElementById('mf_rec_unit').value = item && item.recurrence_unit !== 'none' ? item.recurrence_unit : 'years';
        document.getElementById('mf_vendor').value = item ? (item.vendor_contact || '') : '';
        document.getElementById('mf_cost').value = item && item.estimated_cost != null ? item.estimated_cost : '';
        document.getElementById('mf_desc').value = item ? (item.description || '') : '';
        syncRecBox();
        Domo.openModal('maintModal');
    }

    document.getElementById('maintStatusPills').addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-status]');
        if (!pill) return;
        currentStatus = pill.getAttribute('data-status') || '';
        document.querySelectorAll('#maintStatusPills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        load();
    });

    catSel.addEventListener('change', load);
    roomSel.addEventListener('change', load);
    const btnNew = document.getElementById('btnNewMaint');
    if (btnNew) btnNew.addEventListener('click', () => openForm());
    const chkRec = document.getElementById('mf_recurring');
    if (chkRec) chkRec.addEventListener('change', syncRecBox);

    const form = document.getElementById('maintForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.action = 'save';
            payload.is_recurring = document.getElementById('mf_recurring').checked ? 1 : 0;
            try {
                await Domo.api('api/maintenance.php', { method: 'POST', body: payload });
                Domo.closeModal('maintModal');
                Domo.toast('Scadenza salvata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    listEl.addEventListener('click', async (ev) => {
        const btnAtt = ev.target.closest('[data-att-maint]');
        if (btnAtt) {
            const it = cache.find((x) => Number(x.id) === Number(btnAtt.getAttribute('data-att-maint')));
            if (it && window.Domo && window.Domo.openAttachmentsModal) {
                window.Domo.openAttachmentsModal('maintenance', it.id, it.title, canOperate);
            }
            return;
        }
        const btnDone = ev.target.closest('[data-complete]');
        if (btnDone) {
            const id = Number(btnDone.getAttribute('data-complete'));
            try {
                const res = await Domo.api('api/maintenance.php', { method: 'POST', body: { action: 'complete', id } });
                Domo.toast(
                    res.recurring_rescheduled
                        ? `Completata! Riprogrammata al ${res.due_date.split('-').reverse().join('/')}.`
                        : 'Manutenzione segnata come completata.',
                    'success'
                );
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
            if (!window.confirm('Eliminare questa scadenza?')) return;
            try {
                await Domo.api('api/maintenance.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    const btnAiMaint = document.getElementById('btnAiSeasonMaint');
    if (btnAiMaint) {
        btnAiMaint.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openSeasonalMaintenance(() => load());
        });
    }

    window.addEventListener('domo:timer-updated', () => render());
    window.addEventListener('domo:timer-completed', (ev) => {
        if (!ev.detail || ev.detail.domain === 'maintenance') load();
    });

    load();
});
</script>
