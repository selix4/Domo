<?php
declare(strict_types=1);

/**
 * Domo - Modulo F: Giardino e Piante (attivita periodiche e stagionali).
 */

$canOperate = domo_can_operate('garden', $currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$usersList = domo_db()->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$zones = ['Giardino', 'Orto', 'Terrazzo / Balcone', 'Prato', 'Siepe / Alberi', 'Piante da interno'];
?>

<section class="card">
    <div class="toolbar">
        <div class="toolbar-group">
            <select id="gardenTypeFilter" class="select-inline">
                <option value="">Tutte le attivita</option>
                <option value="watering">Annaffiatura</option>
                <option value="pruning">Potatura</option>
                <option value="fertilizing">Concimazione</option>
                <option value="treatment">Trattamenti</option>
                <option value="seeding">Semina / Rinvaso</option>
                <option value="general">Cura generale</option>
            </select>
        </div>

        <div class="toolbar-group">
            <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar&domains=garden')) ?>">&#128197; Calendario</a>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewGarden">
                    <?= domo_icon('plus') ?> Nuova attivita verde
                </button>
                <?php if ($aiEnabled): ?>
                    <button type="button" class="btn btn-ai btn-sm" id="btnAiGardenTips">&#10024; Lavori del mese</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card">
    <div id="gardenList" class="stack-sm">
        <p class="muted">Caricamento attivita giardino e piante...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="gardenModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="gardenModalTitle">
        <div class="modal-header">
            <h3 id="gardenModalTitle">Attivita Giardino / Piante</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <form id="gardenForm" class="stack-md">
            <input type="hidden" id="gf_id" name="id" value="0">

            <div class="form-grid">
                <div class="field">
                    <label for="gf_title">Attivita *</label>
                    <input type="text" id="gf_title" name="title" placeholder="es. Annaffiare orchidee, Taglio prato, Potatura rose" required maxlength="191">
                </div>
                <div class="field">
                    <label for="gf_zone">Zona o Pianta</label>
                    <input type="text" id="gf_zone" name="zone_or_plant" list="gardenZonesList" value="Giardino" maxlength="120">
                    <datalist id="gardenZonesList">
                        <?php foreach ($zones as $z): ?>
                            <option value="<?= domo_e($z) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="gf_type">Tipo intervento</label>
                    <select id="gf_type" name="activity_type">
                        <option value="watering">Annaffiatura</option>
                        <option value="pruning">Potatura</option>
                        <option value="fertilizing">Concimazione</option>
                        <option value="treatment">Trattamento</option>
                        <option value="seeding">Semina / Rinvaso</option>
                        <option value="general">Cura generale</option>
                    </select>
                </div>
                <div class="field">
                    <label for="gf_mode">Regola pianificazione</label>
                    <select id="gf_mode" name="schedule_mode">
                        <option value="interval_days">Ogni N giorni (tutto l'anno)</option>
                        <option value="seasonal">Stagionale (solo stagioni/mesi attivi)</option>
                    </select>
                </div>
                <div class="field">
                    <label for="gf_days">Intervallo (giorni)</label>
                    <input type="number" id="gf_days" name="interval_days" min="1" max="365" value="7">
                </div>
            </div>

            <div class="stack-sm" id="gf_seasonal_box" hidden>
                <label style="font-size:0.85rem;font-weight:600;">Stagioni attive</label>
                <div class="toolbar-group">
                    <label class="checkbox-row"><input type="checkbox" name="season_cb" value="spring"> Primavera</label>
                    <label class="checkbox-row"><input type="checkbox" name="season_cb" value="summer"> Estate</label>
                    <label class="checkbox-row"><input type="checkbox" name="season_cb" value="autumn"> Autunno</label>
                    <label class="checkbox-row"><input type="checkbox" name="season_cb" value="winter"> Inverno</label>
                </div>
                <div class="field">
                    <label for="gf_months">Oppure mesi specifici (es. 3,4,5,9,10 — opzionale)</label>
                    <input type="text" id="gf_months" name="active_months" placeholder="es. 4,5,6,7,8,9" maxlength="40">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="gf_next_due">Prossima scadenza *</label>
                    <input type="date" id="gf_next_due" name="next_due_at" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="gf_due_time">Orario (opzionale)</label>
                    <input type="time" id="gf_due_time" name="due_time">
                </div>
                <div class="field">
                    <label for="gf_assigned">Assegnata a</label>
                    <select id="gf_assigned" name="assigned_user_id">
                        <option value="">— Casa —</option>
                        <?php foreach ($usersList as $u): ?>
                            <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="gf_remind">Anticipo avviso (gg)</label>
                    <input type="number" id="gf_remind" name="remind_days_before" min="0" max="30" value="0">
                </div>
            </div>

            <div class="field">
                <label for="gf_desc">Note (concime, esposizione, dosi)</label>
                <textarea id="gf_desc" name="description"></textarea>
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
    const listEl = document.getElementById('gardenList');
    const typeSel = document.getElementById('gardenTypeFilter');
    let cache = [];

    const typeLabels = {
        watering: ['Annaffiatura', 'badge-info'],
        pruning: ['Potatura', 'badge-warning'],
        fertilizing: ['Concimazione', 'badge-success'],
        treatment: ['Trattamento', 'badge-danger'],
        seeding: ['Semina/Rinvaso', 'badge-primary'],
        general: ['Cura generale', 'badge-neutral'],
    };

    const seasonIt = { spring: 'Primavera', summer: 'Estate', autumn: 'Autunno', winter: 'Inverno' };

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function dueBadge(dateStr) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const t = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((t - today) / 86400000);
        const it = dateStr.split('-').reverse().join('/');
        if (diff < 0) return `<span class="badge badge-danger">Arretrata (${it})</span>`;
        if (diff === 0) return `<span class="badge badge-warning">Oggi</span>`;
        if (diff <= 7) return `<span class="badge badge-info">Tra ${diff} gg (${it})</span>`;
        return `<span class="badge badge-neutral">${it}</span>`;
    }

    async function load() {
        const params = new URLSearchParams();
        if (typeSel.value) params.set('activity_type', typeSel.value);
        try {
            const res = await Domo.api('api/garden.php?' + params.toString());
            cache = res.items || [];
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function render() {
        if (!cache.length) {
            listEl.innerHTML = '<div class="empty-inline">Nessuna attivita giardino pianificata.</div>';
            return;
        }
        listEl.innerHTML = cache.map((it) => {
            const meta = typeLabels[it.activity_type] || typeLabels.general;
            const seasons = (it.active_seasons || '')
                .split(',')
                .filter(Boolean)
                .map((s) => seasonIt[s] || s)
                .join(', ');
            const statsPill = window.DomoTimer ? window.DomoTimer.renderStatsPill(it.time_stats) : '';
            const timerBtn = (canOperate && window.DomoTimer) ? window.DomoTimer.renderStartButton('garden', it.id, it.title) : '';
            return `
                <div class="pantry-row">
                    <div class="item-main">
                        <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
                            <strong>${esc(it.title)}</strong>
                            <span class="badge badge-neutral">${esc(it.zone_or_plant)}</span>
                            <span class="badge ${meta[1]}">${esc(meta[0])}</span>
                            ${it.due_time ? `<span class="badge badge-info">&#128339; ${esc(it.due_time)}</span>` : ''}
                            ${dueBadge(it.next_due_at)}
                            ${statsPill}
                        </div>
                        <small class="muted">
                            Ogni ${esc(it.interval_days)} gg
                            ${it.schedule_mode === 'seasonal' && seasons ? ' · Stagioni: ' + esc(seasons) : ''}
                            ${it.assigned_name ? ' · ' + esc(it.assigned_name) : ''}
                            ${it.last_completed_at ? ' · Ultima: ' + esc(it.last_completed_at.slice(0, 10).split('-').reverse().join('/')) : ''}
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

    function syncSeasonBox() {
        const mode = document.getElementById('gf_mode');
        const box = document.getElementById('gf_seasonal_box');
        if (mode && box) box.hidden = mode.value !== 'seasonal';
    }

    function openForm(item = null) {
        if (!canOperate) return;
        document.getElementById('gardenModalTitle').textContent = item ? 'Modifica attivita verde' : 'Nuova attivita giardino / piante';
        document.getElementById('gf_id').value = item ? item.id : 0;
        document.getElementById('gf_title').value = item ? item.title : '';
        document.getElementById('gf_zone').value = item ? item.zone_or_plant : 'Giardino';
        document.getElementById('gf_type').value = item ? item.activity_type : 'watering';
        document.getElementById('gf_mode').value = item ? item.schedule_mode : 'interval_days';
        document.getElementById('gf_days').value = item ? item.interval_days : 7;
        document.getElementById('gf_months').value = item ? (item.active_months || '') : '';
        document.getElementById('gf_next_due').value = item ? item.next_due_at : new Date().toISOString().slice(0, 10);
        document.getElementById('gf_due_time').value = item && item.due_time ? item.due_time : '';
        document.getElementById('gf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('gf_remind').value = item ? item.remind_days_before : 0;
        document.getElementById('gf_desc').value = item ? (item.description || '') : '';

        const activeSet = new Set((item && item.active_seasons ? item.active_seasons : '').split(',').filter(Boolean));
        document.querySelectorAll('input[name="season_cb"]').forEach((cb) => {
            cb.checked = activeSet.has(cb.value);
        });

        syncSeasonBox();
        Domo.openModal('gardenModal');
    }

    typeSel.addEventListener('change', load);
    const btnNew = document.getElementById('btnNewGarden');
    if (btnNew) btnNew.addEventListener('click', () => openForm());
    const modeSel = document.getElementById('gf_mode');
    if (modeSel) modeSel.addEventListener('change', syncSeasonBox);

    const form = document.getElementById('gardenForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.action = 'save';
            payload.active_seasons = Array.from(document.querySelectorAll('input[name="season_cb"]:checked')).map((c) => c.value);
            try {
                await Domo.api('api/garden.php', { method: 'POST', body: payload });
                Domo.closeModal('gardenModal');
                Domo.toast('Attivita salvata.', 'success');
                load();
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
                const res = await Domo.api('api/garden.php', { method: 'POST', body: { action: 'complete', id } });
                Domo.toast(`Registrata! Prossima: ${res.next_due_at.split('-').reverse().join('/')}`, 'success');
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
            if (!window.confirm('Eliminare questa attivita di giardino?')) return;
            try {
                await Domo.api('api/garden.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    const btnAiGarden = document.getElementById('btnAiGardenTips');
    if (btnAiGarden) {
        btnAiGarden.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openGardenMonthTips(() => load());
        });
    }

    window.addEventListener('domo:timer-updated', () => render());
    window.addEventListener('domo:timer-completed', (ev) => {
        if (!ev.detail || ev.detail.domain === 'garden') load();
    });

    load();
});
</script>
