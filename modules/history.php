<?php
declare(strict_types=1);

/**
 * Domo - Modulo G: Storico Operativo (consultabile con filtri per modulo, date e utente).
 */

$canOperate = domo_can_operate('history', $currentUser);
$isAdmin = domo_is_admin($currentUser);
$usersList = domo_db()->query('SELECT id, username, display_name FROM users ORDER BY display_name ASC')->fetchAll();

$historyDomainCatalog = [
    'cleaning' => 'Pulizie & Casa',
    'pets' => 'Animali',
    'maintenance' => 'Manut. & Scadenze',
    'garden' => 'Giardino',
    'personal_care' => 'Cura Persona',
    'shopping' => 'Spesa',
    'pantry' => 'Dispensa',
    'recipes' => 'Ricettario & Pasti',
    'household_board' => 'Bacheca & Rubrica',
];
$visibleHistoryDomains = [];
foreach ($historyDomainCatalog as $dKey => $dLabel) {
    if (domo_can_view($dKey, $currentUser)) {
        $visibleHistoryDomains[$dKey] = $dLabel;
    }
}
?>

<section class="card">
    <div class="toolbar">
        <div class="toolbar-group">
            <select id="histDomain" class="select-inline">
                <option value="">Tutti i moduli</option>
                <?php foreach ($visibleHistoryDomains as $dKey => $dLabel): ?>
                    <option value="<?= domo_e($dKey) ?>"><?= domo_e($dLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="histUser" class="select-inline">
                <option value="0">Tutti gli utenti</option>
                <?php foreach ($usersList as $u): ?>
                    <option value="<?= (int) $u['id'] ?>"><?= domo_e($u['display_name'] ?: $u['username']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="date" id="histFrom" class="input-inline" aria-label="Dal">
            <input type="date" id="histTo" class="input-inline" aria-label="Al">
            <input type="search" id="histSearch" placeholder="Cerca nello storico..." class="input-inline">
        </div>

        <?php if ($canOperate): ?>
            <button type="button" class="btn btn-soft btn-sm" id="btnLogManual">
                <?= domo_icon('plus') ?> Annota attivita
            </button>
        <?php endif; ?>
    </div>
</section>

<section class="card">
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Data e ora</th>
                    <th>Modulo</th>
                    <th>Attivita / Evento</th>
                    <th>Eseguito da</th>
                    <?php if ($isAdmin): ?>
                        <th style="text-align:right;">Azioni</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody id="historyBody">
                <tr><td colspan="<?= $isAdmin ? 5 : 4 ?>" class="muted">Caricamento storico operativo...</td></tr>
            </tbody>
        </table>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="historyLogModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="historyLogTitle">
        <div class="modal-header">
            <h3 id="historyLogTitle">Registra evento operativo</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="historyLogForm" class="stack-md">
            <div class="field">
                <label for="hl_domain">Modulo</label>
                <select id="hl_domain" name="domain">
                    <?php foreach ($visibleHistoryDomains as $dKey => $dLabel): ?>
                        <option value="<?= domo_e($dKey) ?>"><?= domo_e($dLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="hl_title">Titolo evento *</label>
                <input type="text" id="hl_title" name="title" placeholder="es. Sostituita lampadina corridoio" required maxlength="191">
            </div>
            <div class="field">
                <label for="hl_details">Note</label>
                <textarea id="hl_details" name="details"></textarea>
            </div>
            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Registra nello storico</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
    const tbody = document.getElementById('historyBody');
    const domainSel = document.getElementById('histDomain');
    const userSel = document.getElementById('histUser');
    const fromInp = document.getElementById('histFrom');
    const toInp = document.getElementById('histTo');
    const searchInp = document.getElementById('histSearch');

    const domainMeta = {
        cleaning: ['Pulizie', 'badge-mod-cleaning'],
        pets: ['Animali', 'badge-mod-pets'],
        maintenance: ['Manutenzioni', 'badge-mod-maintenance'],
        garden: ['Giardino', 'badge-mod-garden'],
        personal_care: ['Cura Persona', 'badge-mod-personal-care'],
        shopping: ['Spesa', 'badge-mod-shopping'],
        pantry: ['Dispensa', 'badge-mod-pantry'],
        recipes: ['Ricettario', 'badge-mod-recipes'],
        household_board: ['Bacheca & Rubrica', 'badge-mod-household-board'],
    };

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtDt(dt) {
        if (!dt) return '—';
        const [d, t] = dt.slice(0, 16).split(' ');
        return `${(d || '').split('-').reverse().join('/')}${t ? ' ' + t : ''}`;
    }

    async function load() {
        const params = new URLSearchParams();
        if (domainSel.value) params.set('domain', domainSel.value);
        if (userSel.value !== '0') params.set('user_id', userSel.value);
        if (fromInp.value) params.set('date_from', fromInp.value);
        if (toInp.value) params.set('date_to', toInp.value);
        if (searchInp.value.trim()) params.set('q', searchInp.value.trim());

        try {
            const res = await Domo.api('api/history.php?' + params.toString());
            const items = res.items || [];
            if (!items.length) {
                tbody.innerHTML = `<tr><td colspan="${isAdmin ? 5 : 4}" class="muted">Nessun evento operativo trovato.</td></tr>`;
                return;
            }
            tbody.innerHTML = items.map((h) => {
                const dm = domainMeta[h.domain] || [h.domain, 'badge-neutral'];
                const durMin = Number(h.duration_minutes || 0);
                const durBadge = durMin > 0
                    ? ` <span class="timer-stats-pill">&#9201; ${durMin} min</span>`
                    : '';
                return `
                    <tr>
                        <td style="white-space:nowrap;">${fmtDt(h.performed_at)}</td>
                        <td><span class="badge ${dm[1]}">${esc(dm[0])}</span></td>
                        <td>
                            <strong>${esc(h.title)}</strong>${durBadge}
                            ${h.details ? `<div class="muted" style="font-size:0.84rem;">${esc(h.details)}</div>` : ''}
                        </td>
                        <td>${esc(h.performed_by_name || 'Sistema')}</td>
                        ${isAdmin ? `<td style="text-align:right;"><button type="button" class="btn btn-ghost btn-sm" data-del="${h.id}">&times;</button></td>` : ''}
                    </tr>
                `;
            }).join('');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    const btnLog = document.getElementById('btnLogManual');
    if (btnLog) btnLog.addEventListener('click', () => Domo.openModal('historyLogModal'));

    const form = document.getElementById('historyLogForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.action = 'log';
            try {
                await Domo.api('api/history.php', { method: 'POST', body: payload });
                form.reset();
                Domo.closeModal('historyLogModal');
                Domo.toast('Evento registrato nello storico.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    if (isAdmin) {
        tbody.addEventListener('click', async (ev) => {
            const btnDel = ev.target.closest('[data-del]');
            if (!btnDel) return;
            const id = Number(btnDel.getAttribute('data-del'));
            if (!window.confirm('Rimuovere questa voce dallo storico operativo?')) return;
            try {
                await Domo.api('api/history.php', { method: 'POST', body: { action: 'delete', id } });
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    let debounce;
    searchInp.addEventListener('input', () => {
        clearTimeout(debounce);
        debounce = setTimeout(load, 220);
    });
    domainSel.addEventListener('change', load);
    userSel.addEventListener('change', load);
    fromInp.addEventListener('change', load);
    toInp.addEventListener('change', load);

    load();
});
</script>
