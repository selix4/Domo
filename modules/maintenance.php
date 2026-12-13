<?php
declare(strict_types=1);

/**
 * Domo - Modulo D: Manutenzioni Casa & Scadenze Amministrative, Veicoli e Garanzie.
 *
 * - Filtri per tipologia (Tutte / Tecniche casa / Amministrative, Veicoli & Garanzie)
 * - Categorie dinamiche configurabili (lookup_options: deadline_category + pulsante rapido +)
 * - Campi opzionali: Riferimento/Targa/Matricola, Fornitore/Compagnia, Importo stimato (€),
 *   Giorni di anticipo avviso (preset 30/15/7/1 gg), Fine ricorrenza e Allegati protetti (PDF/foto).
 */

$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_deadlines_schema($pdo);

$canOperate = domo_can_operate('maintenance', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$usersList = $pdo->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC')->fetchAll();
$houseRooms = domo_house_rooms();
$deadlineCats = domo_deadline_categories(true);

$initialKind = trim((string) ($_GET['kind'] ?? ''));
if (!in_array($initialKind, ['', 'technical', 'admin'], true)) {
    $initialKind = '';
}
$initialStatus = trim((string) ($_GET['status'] ?? 'pending'));
if (!in_array($initialStatus, ['pending', 'notice', 'completed', ''], true)) {
    $initialStatus = 'pending';
}

$techCats = array_values(array_filter($deadlineCats, static fn (array $c): bool => $c['kind'] === 'technical'));
$adminCats = array_values(array_filter($deadlineCats, static fn (array $c): bool => $c['kind'] === 'admin'));
?>

<section class="stack">
    <!-- Header Modulo unificato (1 riga) -->
    <div class="mod-page-header">
        <div class="mod-page-title">
            <span class="ops-card-icon mod-maintenance" aria-hidden="true"><?= domo_icon('wrench') ?></span>
            <div>
                <h1>Manutenzioni &amp; Scadenze</h1>
                <p class="muted hide-mobile">Impianti e manutenzioni casa, bollo/assicurazione/revisione auto, utenze, contratti e garanzie</p>
            </div>
        </div>
        <div class="mod-page-actions">
            <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar&domains=maintenance')) ?>">&#128197; Calendario</a>
            <?php if ($canOperate && $aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm" id="btnAiSeasonMaint">&#10024; Controlli stagionali</button>
            <?php endif; ?>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewMaint">
                    <?= domo_icon('plus') ?> Nuova scadenza
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Tab Tipologia: Tutte | Tecniche casa | Amministrative / Veicoli / Garanzie -->
    <div class="maint-kind-tabs" id="maintKindTabs" role="tablist" aria-label="Tipologia scadenze">
        <button type="button" class="hb-tab-btn<?= $initialKind === '' ? ' is-active' : '' ?>" data-kind="" role="tab" aria-selected="<?= $initialKind === '' ? 'true' : 'false' ?>">
            <span>Tutte</span>
            <span class="hb-tab-count" id="maintCountAll">0</span>
        </button>
        <button type="button" class="hb-tab-btn<?= $initialKind === 'technical' ? ' is-active' : '' ?>" data-kind="technical" role="tab" aria-selected="<?= $initialKind === 'technical' ? 'true' : 'false' ?>">
            <span>&#128295; Tecniche casa</span>
            <span class="hb-tab-count" id="maintCountTech">0</span>
        </button>
        <button type="button" class="hb-tab-btn<?= $initialKind === 'admin' ? ' is-active' : '' ?>" data-kind="admin" role="tab" aria-selected="<?= $initialKind === 'admin' ? 'true' : 'false' ?>">
            <span>&#128196; Amm. / Veicoli / Garanzie</span>
            <span class="hb-tab-count" id="maintCountAdmin">0</span>
        </button>
    </div>

    <!-- Barra Filtri Unificata (1 riga) -->
    <div class="mod-filter-bar">
        <div class="mod-filter-controls">
            <div class="pill-bar" id="maintStatusPills">
                <button type="button" class="pill<?= $initialStatus === 'pending' ? ' is-active' : '' ?>" data-status="pending">In programma</button>
                <button type="button" class="pill<?= $initialStatus === 'notice' ? ' is-active' : '' ?>" data-status="notice">In preavviso <span id="maintCountNotice"></span></button>
                <button type="button" class="pill<?= $initialStatus === 'completed' ? ' is-active' : '' ?>" data-status="completed">Completate</button>
                <button type="button" class="pill<?= $initialStatus === '' ? ' is-active' : '' ?>" data-status="">Tutte</button>
            </div>
            <select id="maintCatFilter" class="select-inline" aria-label="Filtra per categoria">
                <option value="">Tutte le categorie</option>
                <?php if (!empty($techCats)): ?>
                    <optgroup label="Tecniche casa">
                        <?php foreach ($techCats as $c): ?>
                            <option value="<?= domo_e($c['label']) ?>"><?= domo_e($c['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
                <?php if (!empty($adminCats)): ?>
                    <optgroup label="Amministrative, Veicoli &amp; Garanzie">
                        <?php foreach ($adminCats as $c): ?>
                            <option value="<?= domo_e($c['label']) ?>"><?= domo_e($c['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
            </select>
            <select id="maintRoomFilter" class="select-inline" aria-label="Filtra per stanza">
                <option value="">Tutte le stanze</option>
                <?php foreach ($houseRooms as $r): ?>
                    <option value="<?= domo_e($r) ?>"><?= domo_e($r) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="mod-filter-search">
            <input type="search" id="maintSearch" placeholder="Cerca titolo, targa, matricola, fornitore...">
        </div>
    </div>

    <!-- Elenco Scadenze & Manutenzioni -->
    <section class="card">
        <div id="maintList" class="stack-sm">
            <p class="muted">Caricamento manutenzioni e scadenze...</p>
        </div>
    </section>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="maintModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="maintModalTitle">
        <div class="modal-header">
            <h3 id="maintModalTitle">Nuova manutenzione / scadenza</h3>
            <button type="button" class="icon-btn" data-modal-close="maintModal" aria-label="Chiudi">&times;</button>
        </div>

        <form id="maintForm" class="modal-body stack-sm">
            <input type="hidden" id="mf_id" name="id" value="0">

            <div class="form-grid">
                <div class="field">
                    <label for="mf_kind">Tipologia *</label>
                    <select id="mf_kind" name="item_kind">
                        <option value="technical">&#128295; Manutenzione tecnica casa</option>
                        <option value="admin">&#128196; Scadenza amministrativa / Veicolo / Garanzia</option>
                    </select>
                </div>
                <div class="field">
                    <label for="mf_category">Categoria *</label>
                    <div class="select-with-add">
                        <select id="mf_category" name="category" required>
                            <?php if (!empty($techCats)): ?>
                                <optgroup label="Tecniche casa">
                                    <?php foreach ($techCats as $c): ?>
                                        <option value="<?= domo_e($c['label']) ?>" data-cat-kind="technical"><?= domo_e($c['label']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if (!empty($adminCats)): ?>
                                <optgroup label="Amministrative, Veicoli &amp; Garanzie">
                                    <?php foreach ($adminCats as $c): ?>
                                        <option value="<?= domo_e($c['label']) ?>" data-cat-kind="admin"><?= domo_e($c['label']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="deadline_category" data-target-select="#mf_category" data-sync-selects="#maintCatFilter" title="Nuova categoria scadenza">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="field">
                <label for="mf_title">Titolo *</label>
                <input type="text" id="mf_title" name="title" placeholder="es. Assicurazione auto, Bollo auto, Controllo caldaia, Garanzia lavatrice..." required maxlength="191">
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
                    <div class="maint-notice-presets" id="mfRemindPresets">
                        <button type="button" class="btn btn-ghost btn-xs" data-remind-val="30">30 gg</button>
                        <button type="button" class="btn btn-ghost btn-xs" data-remind-val="15">15 gg</button>
                        <button type="button" class="btn btn-ghost btn-xs" data-remind-val="7">7 gg</button>
                        <button type="button" class="btn btn-ghost btn-xs" data-remind-val="1">1 gg</button>
                        <button type="button" class="btn btn-ghost btn-xs" data-remind-val="0">Giorno stesso</button>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="mf_ref">Riferimento / Targa / Matricola / Polizza (opzionale)</label>
                    <input type="text" id="mf_ref" name="reference_code" placeholder="es. Targa AB123CD, Polizza #4821, Matricola lavatrice..." maxlength="120">
                </div>
                <div class="field">
                    <label for="mf_vendor">Fornitore / Compagnia / Tecnico (opzionale)</label>
                    <input type="text" id="mf_vendor" name="vendor_contact" placeholder="es. UnipolSai, Enel, Idraulico Rossi" maxlength="191">
                </div>
                <div class="field">
                    <label for="mf_cost">Importo stimato &euro; (opzionale)</label>
                    <input type="number" id="mf_cost" name="estimated_cost" step="any" min="0" placeholder="es. 180,00">
                </div>
            </div>

            <div class="form-grid">
                <div class="field" id="mf_room_wrap">
                    <label for="mf_room">Stanza / Zona (opzionale)</label>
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

            <label class="hb-check-row-toggle">
                <input type="checkbox" id="mf_recurring" name="is_recurring" value="1">
                <span><strong>Scadenza periodica ricorrente</strong> — Ricalcola automaticamente la prossima data al rinnovo/completamento</span>
            </label>

            <div class="stack-sm" id="mf_rec_box" hidden>
                <div class="form-grid">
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
                    <div class="field">
                        <label for="mf_end_mode">Fine ricorrenza</label>
                        <select id="mf_end_mode" name="recurrence_end_mode">
                            <option value="never">Nessuna fine</option>
                            <option value="after_count">Dopo N occorrenze</option>
                            <option value="until_date">Fino a una data</option>
                        </select>
                    </div>
                    <div class="field" id="mf_end_count_wrap" hidden>
                        <label for="mf_end_count">N. occorrenze</label>
                        <input type="number" id="mf_end_count" name="end_after_count" min="1" max="365" value="5">
                    </div>
                    <div class="field" id="mf_end_date_wrap" hidden>
                        <label for="mf_end_date">Fino al (incluso)</label>
                        <input type="date" id="mf_end_date" name="end_until_date">
                    </div>
                </div>
            </div>

            <div class="field">
                <label for="mf_desc">Note / dettagli (polizze, ricevute e scontrini di garanzia si allegano dal pulsante Allegati sulla riga)</label>
                <textarea id="mf_desc" name="description" rows="2" placeholder="Es. Pagamento F24 / IBAN, durata garanzia 24 mesi, codice cliente..."></textarea>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-modal-close="maintModal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva scadenza</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const categoryMeta = <?= json_encode($deadlineCats, JSON_UNESCAPED_UNICODE) ?>;
    const listEl = document.getElementById('maintList');
    const catSel = document.getElementById('maintCatFilter');
    const roomSel = document.getElementById('maintRoomFilter');
    const searchInp = document.getElementById('maintSearch');

    let currentKind = <?= json_encode($initialKind, JSON_UNESCAPED_UNICODE) ?>;
    let currentStatus = <?= json_encode($initialStatus, JSON_UNESCAPED_UNICODE) ?>;
    let cache = [];

    const esc = (s) => Domo.escapeHtml(s ?? '');

    function inferKindByCat(catName) {
        const found = categoryMeta.find((c) => String(c.label).toLowerCase() === String(catName || '').toLowerCase());
        if (found) return found.kind;
        const low = String(catName || '').toLowerCase();
        if (/(auto|veicol|bollo|assicur|revision|utenz|bollett|contratt|garanz|document|abbonam|tass|polizz)/.test(low)) {
            return 'admin';
        }
        return 'technical';
    }

    function fmtEuro(val) {
        if (val == null || val === '') return '';
        const n = Number(val);
        if (Number.isNaN(n) || n <= 0) return '';
        return '€ ' + n.toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function dueBadge(it) {
        if (it.status === 'completed') return '<span class="badge badge-success">Completata</span>';
        const diff = Number(it.days_until_due ?? 0);
        const dIt = String(it.due_date || '').split('-').reverse().join('/');
        if (diff < 0) return `<span class="badge badge-danger">Scaduta (${dIt})</span>`;
        if (diff === 0) return `<span class="badge badge-danger">Scade oggi (${dIt})</span>`;
        if (it.is_in_notice_window) return `<span class="badge badge-warning">In preavviso · tra ${diff} gg (${dIt})</span>`;
        if (diff <= 30) return `<span class="badge badge-info">${dIt} (tra ${diff} gg)</span>`;
        return `<span class="badge badge-neutral">${dIt}</span>`;
    }

    function recLabel(it) {
        if (Number(it.is_recurring) !== 1) return '';
        const unitMap = { days: 'gg', months: 'mesi', years: 'anni' };
        return `<span class="badge badge-primary">Ogni ${esc(it.recurrence_value)} ${esc(unitMap[it.recurrence_unit] || it.recurrence_unit)}</span>`;
    }

    async function load() {
        const params = new URLSearchParams();
        if (currentStatus) params.set('status', currentStatus);
        if (currentKind) params.set('item_kind', currentKind);
        if (catSel.value) params.set('category', catSel.value);
        if (roomSel.value) params.set('room', roomSel.value);
        try {
            const res = await Domo.api('api/maintenance.php?' + params.toString());
            cache = res.items || [];
            if (res.summary) {
                document.getElementById('maintCountAll').textContent = String(res.summary.all_pending ?? 0);
                document.getElementById('maintCountTech').textContent = String(res.summary.technical_pending ?? 0);
                document.getElementById('maintCountAdmin').textContent = String(res.summary.admin_pending ?? 0);
                const nSpan = document.getElementById('maintCountNotice');
                if (nSpan) {
                    const nCnt = Number(res.summary.in_notice_window ?? 0);
                    nSpan.textContent = nCnt > 0 ? `(${nCnt})` : '';
                }
            }
            render();
        } catch (err) {
            Domo.toast(err.message || 'Errore caricamento scadenze', 'danger');
        }
    }

    function render() {
        const q = (searchInp?.value || '').trim().toLowerCase();
        const rows = cache.filter((it) => {
            if (!q) return true;
            const hay = `${it.title || ''} ${it.category || ''} ${it.reference_code || ''} ${it.vendor_contact || ''} ${it.room || ''} ${it.description || ''}`.toLowerCase();
            return hay.includes(q);
        });

        if (!rows.length) {
            listEl.innerHTML = `<div class="empty-inline">Nessuna ${currentKind === 'admin' ? 'scadenza amministrativa / garanzia' : 'manutenzione o scadenza'} trovata.</div>`;
            return;
        }

        listEl.innerHTML = rows.map((it) => {
            const isAdmin = it.item_kind === 'admin';
            const statsPill = (!isAdmin && window.DomoTimer) ? window.DomoTimer.renderStatsPill(it.time_stats) : '';
            const timerBtn = (canOperate && !isAdmin && it.status === 'pending' && window.DomoTimer)
                ? window.DomoTimer.renderStartButton('maintenance', it.id, it.title)
                : '';
            const attCnt = Number(it.attachments_count || 0);
            const euroStr = fmtEuro(it.estimated_cost);
            const metaParts = [`Preavviso: ${it.remind_days_before} gg`];
            if (it.vendor_contact) metaParts.push((isAdmin ? 'Fornitore: ' : 'Tecnico: ') + it.vendor_contact);
            if (euroStr) metaParts.push('Stima: ' + euroStr);
            if (it.assigned_name) metaParts.push('Resp.: ' + it.assigned_name);

            return `
                <div class="pantry-row maint-item-row${it.is_in_notice_window ? ' is-in-notice' : ''}${Number(it.days_until_due) < 0 && it.status === 'pending' ? ' is-overdue' : ''}">
                    <div class="item-main">
                        <div class="maint-row-badges">
                            <span class="badge ${isAdmin ? 'badge-kind-admin' : 'badge-kind-tech'}">${isAdmin ? '&#128196; Amm./Garanzia' : '&#128295; Tecnica'}</span>
                            <strong>${esc(it.title)}</strong>
                            <span class="badge badge-neutral">${esc(it.category)}</span>
                            ${it.reference_code ? `<span class="badge badge-info">&#128278; ${esc(it.reference_code)}</span>` : ''}
                            ${it.room ? `<span class="badge badge-neutral">${esc(it.room)}</span>` : ''}
                            ${it.due_time ? `<span class="badge badge-info">&#128339; ${esc(it.due_time)}</span>` : ''}
                            ${recLabel(it)}
                            ${dueBadge(it)}
                            ${statsPill}
                        </div>
                        <small class="muted">${esc(metaParts.join(' · '))}</small>
                        ${it.description ? `<small class="muted">${esc(it.description)}</small>` : ''}
                    </div>
                    <div class="toolbar-group maint-row-actions">
                        ${timerBtn}
                        <button type="button" class="btn btn-ghost btn-sm" data-att-maint="${it.id}" title="Polizze, ricevute, scontrini di garanzia, libretti PDF">
                            &#128206; Allegati${attCnt > 0 ? ` (${attCnt})` : ''}
                        </button>
                        ${canOperate && it.status === 'pending' ? `<button type="button" class="btn btn-primary btn-sm" data-complete="${it.id}">&#10003; ${Number(it.is_recurring) === 1 && isAdmin ? 'Rinnova' : 'Completa'}</button>` : ''}
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-edit="${it.id}">Modifica</button>` : ''}
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm btn-danger-text" data-del="${it.id}">Elimina</button>` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function syncFormState() {
        const chk = document.getElementById('mf_recurring');
        const box = document.getElementById('mf_rec_box');
        if (chk && box) box.hidden = !chk.checked;

        const endMode = document.getElementById('mf_end_mode')?.value || 'never';
        const cntW = document.getElementById('mf_end_count_wrap');
        const dtW = document.getElementById('mf_end_date_wrap');
        if (cntW) cntW.hidden = endMode !== 'after_count';
        if (dtW) dtW.hidden = endMode !== 'until_date';
    }

    function openForm(item = null) {
        if (!canOperate) return;
        const defaultKind = item ? (item.item_kind || inferKindByCat(item.category)) : (currentKind || 'technical');
        document.getElementById('maintModalTitle').textContent = item ? 'Modifica scadenza / manutenzione' : 'Nuova manutenzione / scadenza';
        document.getElementById('mf_id').value = item ? item.id : 0;
        document.getElementById('mf_kind').value = defaultKind;
        document.getElementById('mf_title').value = item ? item.title : '';

        const catInput = document.getElementById('mf_category');
        let targetCat = item ? item.category : (defaultKind === 'admin' ? 'Bollo / Assicurazione / Revisione auto' : 'Impianti e Caldaia');
        if (targetCat && !Array.from(catInput.options).some((o) => o.value === targetCat)) {
            const o = document.createElement('option');
            o.value = targetCat;
            o.textContent = targetCat;
            catInput.appendChild(o);
        }
        catInput.value = targetCat;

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
        document.getElementById('mf_remind').value = item ? item.remind_days_before : (defaultKind === 'admin' ? 30 : 14);
        document.getElementById('mf_assigned').value = item ? (item.assigned_user_id || '') : '';
        document.getElementById('mf_recurring').checked = item ? Number(item.is_recurring) === 1 : false;
        document.getElementById('mf_rec_val').value = item && item.recurrence_value > 0 ? item.recurrence_value : 1;
        document.getElementById('mf_rec_unit').value = item && item.recurrence_unit !== 'none' ? item.recurrence_unit : 'years';
        document.getElementById('mf_end_mode').value = item && item.recurrence_end_mode ? item.recurrence_end_mode : 'never';
        document.getElementById('mf_end_count').value = item && item.end_after_count ? item.end_after_count : 5;
        document.getElementById('mf_end_date').value = item && item.end_until_date ? item.end_until_date : '';
        document.getElementById('mf_ref').value = item ? (item.reference_code || '') : '';
        document.getElementById('mf_vendor').value = item ? (item.vendor_contact || '') : '';
        document.getElementById('mf_cost').value = item && item.estimated_cost != null ? item.estimated_cost : '';
        document.getElementById('mf_desc').value = item ? (item.description || '') : '';
        syncFormState();
        Domo.openModal('maintModal');
    }

    document.getElementById('maintKindTabs')?.addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-kind]');
        if (!btn) return;
        currentKind = btn.getAttribute('data-kind') || '';
        document.querySelectorAll('#maintKindTabs [data-kind]').forEach((b) => {
            const isAct = (b.getAttribute('data-kind') || '') === currentKind;
            b.classList.toggle('is-active', isAct);
            b.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        load();
    });

    document.getElementById('maintStatusPills')?.addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-status]');
        if (!pill) return;
        currentStatus = pill.getAttribute('data-status') || '';
        document.querySelectorAll('#maintStatusPills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        load();
    });

    catSel?.addEventListener('change', load);
    roomSel?.addEventListener('change', load);
    searchInp?.addEventListener('input', render);

    document.getElementById('btnNewMaint')?.addEventListener('click', () => openForm());
    document.getElementById('mf_recurring')?.addEventListener('change', syncFormState);
    document.getElementById('mf_end_mode')?.addEventListener('change', syncFormState);

    // Sincronizza automaticamente tipologia e preavviso suggerito al cambio categoria (solo in creazione)
    document.getElementById('mf_category')?.addEventListener('change', (ev) => {
        const sel = ev.currentTarget;
        const opt = sel.options[sel.selectedIndex];
        const catKind = opt?.getAttribute('data-cat-kind') || inferKindByCat(sel.value);
        const kindSel = document.getElementById('mf_kind');
        if (kindSel) kindSel.value = catKind;
        if (Number(document.getElementById('mf_id')?.value || 0) === 0) {
            const remInp = document.getElementById('mf_remind');
            if (remInp) remInp.value = catKind === 'admin' ? '30' : '14';
        }
    });

    document.getElementById('mfRemindPresets')?.addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-remind-val]');
        if (!b) return;
        const remInp = document.getElementById('mf_remind');
        if (remInp) remInp.value = b.getAttribute('data-remind-val') || '14';
    });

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
                Domo.toast(err.message || 'Errore salvataggio', 'danger');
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
                        ? `Registrata! Prossima scadenza al ${res.due_date.split('-').reverse().join('/')}.`
                        : 'Scadenza segnata come completata.',
                    'success'
                );
                load();
            } catch (err) {
                Domo.toast(err.message || 'Errore', 'danger');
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
            const it = cache.find((x) => Number(x.id) === id);
            if (!it) return;
            if (window.Domo && typeof window.Domo.confirmRecurrenceDelete === 'function' && Number(it.is_recurring) === 1) {
                const dateLbl = it.due_date ? it.due_date.split('-').reverse().join('/') : '';
                const scope = await Domo.confirmRecurrenceDelete({
                    title: it.title,
                    dateLabel: dateLbl,
                    isRecurring: true,
                });
                if (!scope) return;
                try {
                    const res = await Domo.api('api/recurrence.php', {
                        method: 'POST',
                        body: { action: 'delete', domain: 'maintenance', series_id: id, due_date: it.due_date || '', scope },
                    });
                    Domo.toast(res.message || 'Scadenza eliminata.', 'success');
                    load();
                } catch (err) {
                    Domo.toast(err.message || 'Errore eliminazione', 'danger');
                }
                return;
            }
            if (!window.confirm('Eliminare questa scadenza?')) return;
            try {
                await Domo.api('api/maintenance.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Scadenza eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message || 'Errore', 'danger');
            }
        }
    });

    document.addEventListener('click', (ev) => {
        if (ev.target.closest('[data-modal-close="attachmentsModal"]')) {
            setTimeout(() => load(), 200);
        }
    });

    document.getElementById('btnAiSeasonMaint')?.addEventListener('click', () => {
        if (window.DomoAI) window.DomoAI.openSeasonalMaintenance(() => load());
    });

    window.addEventListener('domo:timer-updated', () => render());
    window.addEventListener('domo:timer-completed', (ev) => {
        if (!ev.detail || ev.detail.domain === 'maintenance') load();
    });

    load();
});
</script>
