<?php
declare(strict_types=1);

/**
 * Domo - Modulo Cura della Persona (personal_care) con Privacy Granulare (Privata / Condivisa / Delega),
 * Scorte Farmaci collegate alla Dispensa, Allegati protetti e Assistente AI.
 */

$pdo = domo_db();
domo_ensure_personal_care_schema($pdo);

$canOperate = domo_can_operate('personal_care', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$canViewPantry = domo_can_view('pantry', $currentUser);
$aiEnabled = domo_ai_is_available($currentUser);

$careTypes = domo_get_lookups('personal_care_type', true);
$defaultCareType = domo_lookup_default_label('personal_care_type', 'Terapie & Farmaci');

$pantryItems = [];
if ($canViewPantry) {
    $pantryItems = $pdo->query(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         ORDER BY custom_name ASC
         LIMIT 300'
    )->fetchAll();
}
?>

<!-- Fascia 1 (Header Modulo) + Fascia 2 (Barra Filtri Unificata a 1 riga) -->
<section class="card mod-shell-card pc-shell-card">
    <div class="mod-header pc-header">
        <div class="mod-header-title pc-header-title">
            <span class="ops-card-icon mod-personal-care"><?= domo_icon('heart') ?></span>
            <h2><?= domo_e(domo_t('personal_care.title', 'Cura Persona')) ?></h2>
        </div>
        <div class="mod-header-actions pc-header-actions">
            <button type="button" class="btn btn-soft btn-sm pc-act-btn" id="btnPcStockAudit">
                <?= $aiEnabled ? '&#10024; ' : '' ?><span class="m-lbl-full">Autonomia scorte</span><span class="m-lbl-short" aria-hidden="true">Scorte</span>
            </button>
            <button type="button" class="btn btn-soft btn-sm pc-act-btn" id="btnPcPreVisit">
                <?= $aiEnabled ? '&#10024; ' : '' ?><span class="m-lbl-full">Scheda pre-visita</span><span class="m-lbl-short" aria-hidden="true">Pre-visita</span>
            </button>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-primary btn-sm pc-act-btn pc-btn-new" id="btnNewPersonalCare">
                    <?= domo_icon('plus') ?> <span class="m-lbl-full">Nuova cura / visita</span><span class="m-lbl-short" aria-hidden="true">Nuova</span>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="mod-filterbar">
        <div class="mod-filter-left pill-bar" id="pcScopePills">
            <button type="button" class="pill is-active" data-scope="due">
                <span class="m-lbl-full">Da fare / In scadenza</span><span class="m-lbl-short" aria-hidden="true">In scadenza</span>
            </button>
            <button type="button" class="pill" data-scope="all">Tutte</button>
        </div>

        <div class="mod-filter-center">
            <select id="pcPersonFilter" class="select-inline" aria-label="Filtra per persona" hidden>
                <option value="all">Tutte le visibili</option>
                <option value="mine">Solo le mie</option>
            </select>
            <select id="pcTypeFilter" class="select-inline" aria-label="Filtra per categoria">
                <option value="">Tutte le categorie</option>
                <?php foreach ($careTypes as $ct): ?>
                    <option value="<?= domo_e($ct['label']) ?>"><?= domo_e($ct['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mod-filter-right">
            <label class="mod-filter-search">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
                <input type="search" id="pcSearchInput" placeholder="Cerca terapia, medico, nota..." aria-label="Cerca cura persona">
            </label>
        </div>
    </div>
</section>

<!-- Elenco compatto su singola linea -->
<section class="card" style="padding:0.8rem 0.9rem;">
    <div id="pcList" class="mod-compact-list">
        <p class="muted">Caricamento terapie e visite...</p>
    </div>
</section>

<!-- Modale Crea / Modifica Cura Persona -->
<?php if ($canOperate): ?>
<div class="modal-backdrop" id="pcModal" hidden>
    <div class="modal" style="max-width:600px;" role="dialog" aria-modal="true" aria-labelledby="pcModalTitle">
        <div class="modal-header">
            <h3 id="pcModalTitle">Nuova cura / visita</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <form id="pcForm" class="stack-md">
            <input type="hidden" id="pcf_id" name="id" value="0">

            <!-- Selettore Persona (visibile solo se l'utente ha deleghe caregiver verso altri familiari) -->
            <div class="field" id="pcf_owner_wrap" hidden>
                <label for="pcf_owner_id">Persona interessata</label>
                <select id="pcf_owner_id" name="owner_user_id"></select>
            </div>

            <!-- Interruttore Privacy Granulare (Privata di default) -->
            <div class="pc-privacy-box" id="pcf_privacy_box">
                <div class="pc-privacy-text">
                    <strong id="pcf_privacy_title">&#128274; Privata (visibile solo a me)</strong>
                    <small class="muted" id="pcf_privacy_desc">
                        Nessun altro familiare (neanche l'amministratore) potra vedere questa voce in Dashboard, Calendario, Storico, Allegati o AI.
                    </small>
                </div>
                <label class="domo-switch" title="Privacy voce">
                    <input type="checkbox" id="pcf_is_private" name="is_private" value="1" checked>
                    <span class="domo-switch-slider" aria-hidden="true"></span>
                </label>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pcf_title">Terapia, farmaco o visita *</label>
                    <input type="text" id="pcf_title" name="title" placeholder="es. Vitamina D, Controllo tiroide, Dentista..." required maxlength="191">
                </div>
                <div class="field">
                    <label for="pcf_type">Categoria</label>
                    <div class="select-with-add">
                        <select id="pcf_type" name="care_type">
                            <?php foreach ($careTypes as $ct): ?>
                                <option value="<?= domo_e($ct['label']) ?>"><?= domo_e($ct['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="personal_care_type" data-target-select="#pcf_type" data-sync-selects="#pcTypeFilter" title="Nuova categoria Cura Persona">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pcf_date">Data *</label>
                    <input type="date" id="pcf_date" name="due_date" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="pcf_time">Orario (opzionale)</label>
                    <input type="time" id="pcf_time" name="due_time">
                </div>
                <div class="field">
                    <label for="pcf_remind">Preavviso (giorni)</label>
                    <input type="number" id="pcf_remind" name="remind_days_before" min="0" max="60" value="0">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pcf_doctor">Medico / Studio / Luogo (opzionale)</label>
                    <input type="text" id="pcf_doctor" name="doctor_or_location" placeholder="es. Dott. Rossi · Poliambulatorio" maxlength="191">
                </div>
                <div class="field">
                    <label for="pcf_is_rec">Ricorrenza</label>
                    <select id="pcf_is_rec" name="is_recurring">
                        <option value="0">Singola (una tantum)</option>
                        <option value="1">Ricorrente / Terapia ciclica</option>
                    </select>
                </div>
            </div>

            <div id="pcf_rec_panel" class="stack-sm" hidden>
                <div class="form-grid">
                    <div class="field">
                        <label for="pcf_rec_val">Ripeti ogni</label>
                        <input type="number" id="pcf_rec_val" name="recurrence_value" min="1" max="365" value="1">
                    </div>
                    <div class="field">
                        <label for="pcf_rec_unit">Unita</label>
                        <select id="pcf_rec_unit" name="recurrence_unit">
                            <option value="days">Giorni</option>
                            <option value="hours">Ore</option>
                            <option value="weeks">Settimane</option>
                            <option value="months">Mesi</option>
                            <option value="years">Anni</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="pcf_end_mode">Fine ricorrenza</label>
                        <select id="pcf_end_mode" name="recurrence_end_mode">
                            <option value="never">Nessuna fine (finestra 90 gg)</option>
                            <option value="after_count">Dopo N assunzioni</option>
                            <option value="until_date">Fino a una data</option>
                        </select>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="field" id="pcf_end_count_wrap" hidden>
                        <label for="pcf_end_count">Numero assunzioni / cicli</label>
                        <input type="number" id="pcf_end_count" name="end_after_count" min="1" max="365" value="14">
                    </div>
                    <div class="field" id="pcf_end_date_wrap" hidden>
                        <label for="pcf_end_date">Fino al (incluso)</label>
                        <input type="date" id="pcf_end_date" name="end_until_date">
                    </div>
                </div>
            </div>

            <?php if ($canViewPantry): ?>
            <div class="est-timer-sync-box">
                <strong style="font-size:0.84rem;">Collegamento Armadietto Farmaci / Dispensa (opzionale)</strong>
                <div class="form-grid">
                    <div class="field">
                        <label for="pcf_pantry_id">Prodotto in Dispensa</label>
                        <select id="pcf_pantry_id" name="pantry_item_id">
                            <option value="">— Nessun collegamento scorta —</option>
                            <?php foreach ($pantryItems as $pi): ?>
                                <option value="<?= (int) $pi['id'] ?>">
                                    <?= domo_e($pi['custom_name'] . ' (' . domo_format_qty($pi['quantity']) . ' ' . $pi['unit'] . ' · ' . $pi['location'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="pcf_dose_qty">Dose scaricata a ogni "Preso"</label>
                        <input type="number" id="pcf_dose_qty" name="dose_quantity" step="any" min="0.01" max="100" value="1">
                    </div>
                </div>
                <label class="checkbox-row" style="font-size:0.82rem;">
                    <input type="checkbox" id="pcf_discreet_shop" name="discreet_shopping_label" value="1" checked>
                    <span>Se la voce e privata e va in riordino in Lista Spesa, usa un'etichetta discreta ("Articolo personale / Farmacia")</span>
                </label>
            </div>
            <?php endif; ?>

            <div class="field">
                <label for="pcf_dosage">Posologia / Note</label>
                <textarea id="pcf_dosage" name="dosage_or_notes" placeholder="es. 1 compressa dopo colazione, portare esami precedenti..."></textarea>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modale Risultati Autonomia Scorte / Scheda Pre-Visita -->
<div class="modal-backdrop" id="pcReportModal" hidden>
    <div class="modal" style="max-width:620px;" role="dialog" aria-modal="true" aria-labelledby="pcReportTitle">
        <div class="modal-header">
            <h3 id="pcReportTitle">Riepilogo</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <div id="pcReportBody" class="stack-md"></div>
        <div class="toolbar" style="justify-content:flex-end;margin-top:0.8rem;">
            <button type="button" class="btn btn-primary btn-sm" data-modal-close>Chiudi</button>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currentUserId = <?= (int) $currentUser['id'] ?>;
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const aiEnabled = <?= $aiEnabled ? 'true' : 'false' ?>;
    const defaultCareType = <?= json_encode($defaultCareType, JSON_UNESCAPED_UNICODE) ?>;
    const careTypeColors = {};
    <?= json_encode($careTypes, JSON_UNESCAPED_UNICODE) ?>.forEach((t) => {
        careTypeColors[t.label] = t.icon_or_color || '#e11d48';
    });

    const listEl = document.getElementById('pcList');
    const personSel = document.getElementById('pcPersonFilter');
    const typeSel = document.getElementById('pcTypeFilter');
    const searchInp = document.getElementById('pcSearchInput');

    let currentScope = 'due';
    let itemsCache = [];
    let manageableOwners = [];
    let visiblePeople = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtDueBadge(dateStr, timeStr) {
        if (!dateStr) return { urgent: false, html: '' };
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const t = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((t - today) / 86400000);
        const it = dateStr.split('-').reverse().join('/');
        const hm = timeStr ? ` · ${timeStr}` : '';
        if (diff < 0) return { urgent: true, html: `<span class="badge badge-danger">Arretrata (${it})</span>` };
        if (diff === 0) return { urgent: false, html: `<span class="badge badge-warning">Oggi${hm}</span>` };
        if (diff === 1) return { urgent: false, html: `<span class="badge badge-warning">Domani${hm}</span>` };
        if (diff <= 7) return { urgent: false, html: `<span class="badge badge-info">Tra ${diff} gg${hm}</span>` };
        return { urgent: false, html: `<span class="badge badge-neutral">${it}${hm}</span>` };
    }

    function syncPeopleDropdown() {
        if (!personSel) return;
        const prev = personSel.value || 'all';
        if (!visiblePeople.length) {
            personSel.hidden = true;
            personSel.value = 'all';
            return;
        }
        personSel.innerHTML = '<option value="all">Tutte le visibili</option><option value="mine">Solo le mie</option>'
            + visiblePeople.map((p) => `<option value="${Number(p.id)}">${esc(p.name)}${p.is_delegated ? ' (Delega)' : ''}</option>`).join('');
        personSel.value = Array.from(personSel.options).some((o) => o.value === prev) ? prev : 'all';
        personSel.hidden = false;
    }

    async function load() {
        const params = new URLSearchParams();
        params.set('scope', currentScope);
        if (personSel && !personSel.hidden && personSel.value) {
            params.set('person', personSel.value);
        }
        if (typeSel && typeSel.value) {
            params.set('care_type', typeSel.value);
        }

        try {
            const res = await Domo.api('api/personal_care.php?' + params.toString());
            itemsCache = res.items || [];
            visiblePeople = res.visible_people || [];
            manageableOwners = res.manageable_owners || [];
            syncPeopleDropdown();
            render();
        } catch (err) {
            Domo.toast(err.message || 'Errore caricamento Cura Persona', 'danger');
        }
    }

    function render() {
        const q = searchInp ? searchInp.value.trim().toLowerCase() : '';
        const list = q
            ? itemsCache.filter((it) => `${it.title || ''} ${it.care_type || ''} ${it.dosage_or_notes || ''} ${it.doctor_or_location || ''} ${it.owner_name || ''}`.toLowerCase().includes(q))
            : itemsCache;

        if (!list.length) {
            listEl.innerHTML = '<div class="empty-inline">Nessuna terapia, visita o promemoria per i filtri selezionati.</div>';
            return;
        }

        listEl.innerHTML = list.map((it) => {
            const col = careTypeColors[it.care_type] || '#e11d48';
            const due = fmtDueBadge(it.due_date, it.due_time);
            const isPriv = Number(it.is_private) === 1;
            const privacyBadge = isPriv
                ? '<span class="badge pc-badge-private" title="Visibile solo a te">&#128274; Privata</span>'
                : '<span class="badge pc-badge-shared" title="Visibile ai familiari autorizzati">&#128106; Condivisa</span>';
            const personBadge = (!it.is_owner || visiblePeople.length > 0) && !isPriv
                ? `<span class="badge badge-neutral">${esc(it.owner_name || '')}</span>`
                : '';

            let stockBadge = '';
            if (it.stock_info && it.stock_info.linked) {
                const st = it.stock_info;
                const dTxt = st.days_left !== null ? ` · ~${st.days_left} gg` : '';
                stockBadge = `<span class="badge ${st.is_low ? 'badge-danger' : 'badge-info'}" title="Scorta in dispensa: ${esc(st.pantry_name)}">${st.doses_left} dosi${dTxt}</span>`;
            }

            const noteParts = [];
            if (it.dosage_or_notes) noteParts.push(it.dosage_or_notes);
            if (it.doctor_or_location) noteParts.push(it.doctor_or_location);
            const noteStr = noteParts.join(' · ');

            const attCount = Number(it.attachments_count || 0);
            const attLabel = attCount > 0 ? `Allegati (${attCount})` : 'Allegati';

            return `
                <div class="mod-row${due.urgent ? ' is-urgent' : ''}">
                    <div class="mod-row-main">
                        ${personBadge}
                        ${privacyBadge}
                        <span class="badge" style="background:${esc(col)}1c;color:${esc(col)};border-color:${esc(col)}44;">${esc(it.care_type || 'Cura Persona')}</span>
                        ${it.due_time ? `<span class="ops-time-pill">${esc(it.due_time)}</span>` : ''}
                        <span class="mod-row-title" title="${esc(it.title)}${noteStr ? ' · ' + esc(noteStr) : ''}">${esc(it.title)}</span>
                        ${noteStr ? `<span class="mod-row-note">${esc(noteStr)}</span>` : ''}
                        <div class="mod-row-meta">
                            ${stockBadge}
                            ${due.html}
                        </div>
                    </div>
                    <div class="mod-row-actions">
                        ${it.can_operate ? `<button type="button" class="btn btn-primary btn-sm" data-pc-done="${it.id}">&#10003; Preso</button>` : ''}
                        <button type="button" class="mod-icon-act" data-pc-att="${it.id}" title="Ricette, referti e allegati">${esc(attLabel)}</button>
                        ${it.can_operate ? `<button type="button" class="mod-icon-act" data-pc-edit="${it.id}" title="Modifica">Modifica</button>` : ''}
                        ${it.can_operate ? `<button type="button" class="mod-icon-act is-danger" data-pc-del="${it.id}" title="Elimina">&times;</button>` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function syncFormState() {
        const isRec = document.getElementById('pcf_is_rec')?.value === '1';
        const recPanel = document.getElementById('pcf_rec_panel');
        if (recPanel) recPanel.hidden = !isRec;

        const endMode = document.getElementById('pcf_end_mode')?.value || 'never';
        const cw = document.getElementById('pcf_end_count_wrap');
        const dw = document.getElementById('pcf_end_date_wrap');
        if (cw) cw.hidden = endMode !== 'after_count';
        if (dw) dw.hidden = endMode !== 'until_date';

        const ownerSel = document.getElementById('pcf_owner_id');
        const privChk = document.getElementById('pcf_is_private');
        const privTitle = document.getElementById('pcf_privacy_title');
        const privDesc = document.getElementById('pcf_privacy_desc');
        if (privChk && privTitle && privDesc) {
            const targetOwner = ownerSel && ownerSel.value ? Number(ownerSel.value) : currentUserId;
            if (targetOwner !== currentUserId) {
                privChk.checked = false;
                privChk.disabled = true;
                privTitle.innerHTML = '&#128106; Condivisa (gestione Caregiver)';
                privDesc.textContent = 'Stai inserendo una voce per un familiare in delega: sara condivisa con i familiari autorizzati.';
            } else {
                privChk.disabled = false;
                if (privChk.checked) {
                    privTitle.innerHTML = '&#128274; Privata (visibile solo a me)';
                    privDesc.textContent = 'Nessun altro familiare (neanche l\'amministratore) potra vedere questa voce in Dashboard, Calendario, Storico, Allegati o AI.';
                } else {
                    privTitle.innerHTML = '&#128106; Condivisa con la famiglia';
                    privDesc.textContent = 'Questa voce sara visibile ai familiari autorizzati su Cura Persona, Calendario e Dashboard.';
                }
            }
        }
    }

    function openForm(item = null) {
        if (!canOperate) return;
        document.getElementById('pcModalTitle').textContent = item ? 'Modifica cura / visita' : 'Nuova cura / visita';
        document.getElementById('pcf_id').value = item ? item.id : 0;
        document.getElementById('pcf_title').value = item ? (item.title || '') : '';

        const ownerWrap = document.getElementById('pcf_owner_wrap');
        const ownerSel = document.getElementById('pcf_owner_id');
        if (ownerWrap && ownerSel) {
            if (!item && manageableOwners.length > 1) {
                ownerSel.innerHTML = manageableOwners.map((o) => `<option value="${Number(o.id)}">${esc(o.name)}</option>`).join('');
                ownerSel.value = String(currentUserId);
                ownerWrap.hidden = false;
            } else {
                ownerSel.innerHTML = `<option value="${item ? Number(item.owner_user_id) : currentUserId}">${esc(item ? item.owner_name : 'Io')}</option>`;
                ownerSel.value = String(item ? Number(item.owner_user_id) : currentUserId);
                ownerWrap.hidden = true;
            }
        }

        const privChk = document.getElementById('pcf_is_private');
        if (privChk) {
            // Default sicuro: Privata = true su ogni nuova voce
            privChk.checked = item ? (Number(item.is_private) === 1) : true;
        }

        const typeSelect = document.getElementById('pcf_type');
        const tVal = item && item.care_type ? item.care_type : defaultCareType;
        if (typeSelect && tVal && !Array.from(typeSelect.options).some((o) => o.value === tVal)) {
            const opt = document.createElement('option');
            opt.value = tVal;
            opt.textContent = tVal;
            typeSelect.appendChild(opt);
        }
        if (typeSelect) typeSelect.value = tVal;

        document.getElementById('pcf_date').value = item && item.due_date ? item.due_date : new Date().toISOString().slice(0, 10);
        document.getElementById('pcf_time').value = item && item.due_time ? item.due_time : '';
        document.getElementById('pcf_remind').value = item ? (item.remind_days_before || 0) : 0;
        document.getElementById('pcf_doctor').value = item ? (item.doctor_or_location || '') : '';
        document.getElementById('pcf_dosage').value = item ? (item.dosage_or_notes || '') : '';

        const isRec = item ? (item.is_recurring ? '1' : '0') : '0';
        document.getElementById('pcf_is_rec').value = isRec;
        document.getElementById('pcf_rec_val').value = item && item.recurrence_value ? item.recurrence_value : 1;
        document.getElementById('pcf_rec_unit').value = item && item.recurrence_unit && item.recurrence_unit !== 'none' ? item.recurrence_unit : 'days';
        document.getElementById('pcf_end_mode').value = item && item.recurrence_end_mode ? item.recurrence_end_mode : 'never';
        document.getElementById('pcf_end_count').value = item && item.end_after_count ? item.end_after_count : 14;
        document.getElementById('pcf_end_date').value = item && item.end_until_date ? item.end_until_date : '';

        const panSel = document.getElementById('pcf_pantry_id');
        if (panSel) panSel.value = item && item.pantry_item_id ? String(item.pantry_item_id) : '';
        const dqInp = document.getElementById('pcf_dose_qty');
        if (dqInp) dqInp.value = item && item.dose_quantity ? String(item.dose_quantity) : '1';
        const dslChk = document.getElementById('pcf_discreet_shop');
        if (dslChk) dslChk.checked = item ? (Number(item.discreet_shopping_label ?? 1) === 1) : true;

        syncFormState();
        Domo.openModal('pcModal');
    }

    document.getElementById('pcScopePills')?.addEventListener('click', (ev) => {
        const p = ev.target.closest('[data-scope]');
        if (!p) return;
        currentScope = p.getAttribute('data-scope') || 'due';
        document.querySelectorAll('#pcScopePills .pill').forEach((x) => x.classList.remove('is-active'));
        p.classList.add('is-active');
        load();
    });

    personSel?.addEventListener('change', load);
    typeSel?.addEventListener('change', load);
    searchInp?.addEventListener('input', render);

    document.getElementById('btnNewPersonalCare')?.addEventListener('click', () => openForm());
    document.getElementById('pcf_is_rec')?.addEventListener('change', syncFormState);
    document.getElementById('pcf_end_mode')?.addEventListener('change', syncFormState);
    document.getElementById('pcf_is_private')?.addEventListener('change', syncFormState);
    document.getElementById('pcf_owner_id')?.addEventListener('change', syncFormState);

    document.getElementById('pcForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save';
        payload.is_private = document.getElementById('pcf_is_private')?.checked ? 1 : 0;
        payload.discreet_shopping_label = document.getElementById('pcf_discreet_shop')?.checked ? 1 : 0;
        try {
            await Domo.api('api/personal_care.php', { method: 'POST', body: payload });
            Domo.closeModal('pcModal');
            Domo.toast('Voce Cura Persona salvata.', 'success');
            load();
        } catch (err) {
            Domo.toast(err.message || 'Errore salvataggio', 'danger');
        }
    });

    listEl.addEventListener('click', async (ev) => {
        const doneBtn = ev.target.closest('[data-pc-done]');
        if (doneBtn) {
            const id = Number(doneBtn.getAttribute('data-pc-done'));
            doneBtn.disabled = true;
            try {
                const res = await Domo.api('api/personal_care.php', { method: 'POST', body: { action: 'complete', id } });
                Domo.toast(res.message || 'Registrato!', 'success', 4200);
                load();
            } catch (err) {
                doneBtn.disabled = false;
                Domo.toast(err.message || 'Errore', 'danger');
            }
            return;
        }

        const attBtn = ev.target.closest('[data-pc-att]');
        if (attBtn) {
            const id = Number(attBtn.getAttribute('data-pc-att'));
            const it = itemsCache.find((x) => Number(x.id) === id);
            if (it && window.Domo && typeof window.Domo.openAttachmentsModal === 'function') {
                window.Domo.openAttachmentsModal('personal_care', id, it.title, Boolean(it.can_operate));
            }
            return;
        }

        const editBtn = ev.target.closest('[data-pc-edit]');
        if (editBtn) {
            const id = Number(editBtn.getAttribute('data-pc-edit'));
            const it = itemsCache.find((x) => Number(x.id) === id);
            if (it) openForm(it);
            return;
        }

        const delBtn = ev.target.closest('[data-pc-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-pc-del'));
            const it = itemsCache.find((x) => Number(x.id) === id);
            if (!it) return;
            const dateLbl = it.due_date ? it.due_date.split('-').reverse().join('/') + (it.due_time ? ' · ore ' + it.due_time : '') : '';
            const scope = await Domo.confirmRecurrenceDelete({
                title: it.title,
                dateLabel: dateLbl,
                isRecurring: Boolean(it.is_recurring),
            });
            if (!scope) return;
            try {
                const res = await Domo.api('api/recurrence.php', {
                    method: 'POST',
                    body: {
                        action: 'delete',
                        domain: 'personal_care',
                        series_id: id,
                        due_date: it.due_date || '',
                        scope,
                    },
                });
                Domo.toast(res.message || 'Voce eliminata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message || 'Errore eliminazione', 'danger');
            }
        }
    });

    // Autonomia scorte farmaci (AI BYOK oppure analisi immediata locale)
    document.getElementById('btnPcStockAudit')?.addEventListener('click', async () => {
        const titleEl = document.getElementById('pcReportTitle');
        const bodyEl = document.getElementById('pcReportBody');
        titleEl.textContent = 'Autonomia scorte farmaci & integratori';
        bodyEl.innerHTML = '<p class="muted">Analisi scorte in corso (solo voci visibili al tuo account)...</p>';
        Domo.openModal('pcReportModal');

        if (aiEnabled) {
            try {
                const res = await Domo.api('api/ai.php', { method: 'POST', body: { action: 'personal_care_stock_audit' } });
                const r = res.result || {};
                const alerts = Array.isArray(r.alerts) ? r.alerts : [];
                bodyEl.innerHTML = `
                    <p style="font-size:0.9rem;">${esc(r.summary || 'Verifica completata.')}</p>
                    ${alerts.length ? `<div class="stack-sm">${alerts.map((a) => `
                        <div class="mod-row${a.status === 'urgent' ? ' is-urgent' : ''}">
                            <div class="mod-row-main">
                                <span class="badge ${a.status === 'urgent' ? 'badge-danger' : (a.status === 'warning' ? 'badge-warning' : 'badge-success')}">${esc(a.estimated_days_left != null ? ('~' + a.estimated_days_left + ' gg') : a.status)}</span>
                                <strong class="mod-row-title">${esc(a.item_name || '')}</strong>
                                <span class="mod-row-note">${esc(a.recommendation || '')}</span>
                            </div>
                        </div>
                    `).join('')}</div>` : '<p class="muted">Tutte le scorte collegate risultano in ordine.</p>'}
                `;
                return;
            } catch (err) {
                Domo.toast('AI non disponibile: mostro riepilogo locale (' + err.message + ')', 'warning');
            }
        }

        const linked = itemsCache.filter((it) => it.stock_info && it.stock_info.linked);
        if (!linked.length) {
            bodyEl.innerHTML = '<p class="muted">Nessuna terapia collegata a un prodotto in Dispensa. Apri una terapia in modifica per collegarla all\'armadietto farmaci.</p>';
            return;
        }
        bodyEl.innerHTML = `<div class="stack-sm">${linked.map((it) => {
            const st = it.stock_info;
            return `
                <div class="mod-row${st.is_low ? ' is-urgent' : ''}">
                    <div class="mod-row-main">
                        <span class="badge ${st.is_low ? 'badge-danger' : 'badge-success'}">${st.doses_left} dosi${st.days_left !== null ? ' · ~' + st.days_left + ' gg' : ''}</span>
                        <strong class="mod-row-title">${esc(it.title)}</strong>
                        <span class="mod-row-note">${esc(st.pantry_name)} (${st.quantity} ${esc(st.unit)})</span>
                    </div>
                </div>
            `;
        }).join('')}</div>`;
    });

    // Scheda pre-visita medica (AI BYOK oppure riepilogo locale pulito)
    document.getElementById('btnPcPreVisit')?.addEventListener('click', async () => {
        const titleEl = document.getElementById('pcReportTitle');
        const bodyEl = document.getElementById('pcReportBody');
        titleEl.textContent = 'Scheda pre-visita medica';
        bodyEl.innerHTML = '<p class="muted">Preparazione riepilogo (solo le tue voci e quelle visibili)...</p>';
        Domo.openModal('pcReportModal');

        const targetOwner = (personSel && !personSel.hidden && /^\d+$/.test(personSel.value))
            ? Number(personSel.value)
            : currentUserId;

        if (aiEnabled) {
            try {
                const res = await Domo.api('api/ai.php', {
                    method: 'POST',
                    body: { action: 'personal_care_pre_visit', owner_user_id: targetOwner },
                });
                const r = res.result || {};
                const renderList = (lbl, arr) => (Array.isArray(arr) && arr.length)
                    ? `<div><strong style="font-size:0.86rem;">${esc(lbl)}</strong><ul style="margin:0.3rem 0 0 1.1rem;font-size:0.85rem;">${arr.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></div>`
                    : '';
                bodyEl.innerHTML = `
                    <div class="alert alert-info"><strong>${esc(r.header || 'Riepilogo pre-visita')}</strong></div>
                    ${renderList('Terapie e integratori attivi', r.therapies_summary)}
                    ${renderList('Prossime visite ed esami', r.upcoming_visits)}
                    ${renderList('Eventi recenti registrati', r.recent_events)}
                    ${renderList('Domande utili per il medico', r.questions_for_doctor)}
                    ${r.notes ? `<p class="muted" style="font-size:0.84rem;">${esc(r.notes)}</p>` : ''}
                `;
                return;
            } catch (err) {
                Domo.toast('AI non disponibile: mostro riepilogo locale (' + err.message + ')', 'warning');
            }
        }

        const mine = itemsCache.filter((it) => Number(it.owner_user_id) === targetOwner);
        if (!mine.length) {
            bodyEl.innerHTML = '<p class="muted">Nessuna voce attiva da riepilogare per questa persona.</p>';
            return;
        }
        bodyEl.innerHTML = `<ul style="margin:0 0 0 1.1rem;font-size:0.88rem;display:flex;flex-direction:column;gap:0.4rem;">`
            + mine.map((it) => `<li><strong>${esc(it.title)}</strong> (${esc(it.care_type)}) — ${esc(it.due_date || '')}${it.dosage_or_notes ? ' · ' + esc(it.dosage_or_notes) : ''}${it.doctor_or_location ? ' · ' + esc(it.doctor_or_location) : ''}</li>`).join('')
            + '</ul>';
    });

    load();
});
</script>
