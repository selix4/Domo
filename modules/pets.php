<?php
declare(strict_types=1);

/**
 * Domo - Modulo E: Animali Domestici (anagrafica, vaccini, visite, terapie, antiparassitari e scorte).
 */

$canOperate = domo_can_operate('pets', $currentUser);
$canOrderShop = domo_can_operate('shopping', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$petCareTypes = domo_get_lookups('pet_care_type', true);
$defaultCareType = domo_lookup_default_label('pet_care_type', 'Farmaci');
$productsList = domo_db()->query('SELECT id, name, brand, category FROM products WHERE is_archived = 0 ORDER BY CASE WHEN category = \'Animali\' THEN 0 ELSE 1 END, name ASC LIMIT 500')->fetchAll();
?>

<section class="card mod-shell-card" id="anagrafica-animali">
    <div class="mod-header">
        <div class="mod-header-title">
            <span class="ops-card-icon mod-pets"><?= domo_icon('paw') ?></span>
            <h2>I nostri animali</h2>
        </div>
        <div class="mod-header-actions">
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-soft btn-sm" id="btnNewPet">
                    <?= domo_icon('plus') ?> Aggiungi animale
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewCare">
                    <?= domo_icon('plus') ?> Nuova cura / promemoria
                </button>
            <?php endif; ?>
            <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm" id="btnAiPetStock">&#10024; Autonomia scorte</button>
                <button type="button" class="btn btn-ai btn-sm" id="btnAiPetVet">&#10024; Scheda pre-visita</button>
            <?php endif; ?>
            <?php if (domo_is_admin($currentUser)): ?>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=settings&tab=system&bulk=pets#import-massa')) ?>">
                    Importa CSV
                </a>
            <?php endif; ?>
        </div>
    </div>

    <div id="petsCardsGrid" class="pet-grid-uniform">
        <p class="muted">Caricamento anagrafica animali...</p>
    </div>
</section>

<section class="card mod-shell-card" id="calendario-cure">
    <div class="mod-header">
        <div class="mod-header-title">
            <span class="ops-card-icon mod-pets"><?= domo_icon('calendar') ?></span>
            <h3>Vaccini, visite, terapie e scorte</h3>
        </div>
        <div class="mod-header-actions">
            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar&domains=pets')) ?>">
                <?= domo_icon('calendar') ?> Apri Calendario &rarr;
            </a>
        </div>
    </div>

    <div class="mod-filterbar">
        <div class="mod-filter-left">
            <button type="button" class="pill" id="btnOnlyDueFilter" aria-pressed="false">Solo da fare / in scadenza</button>
        </div>

        <div class="mod-filter-center">
            <select id="petFilterSelect" class="select-inline" aria-label="Filtra per animale">
                <option value="0">Tutti gli animali</option>
            </select>
            <select id="careTypeFilter" class="select-inline" aria-label="Filtra per tipo cura">
                <option value="">Tutti i tipi</option>
                <?php foreach ($petCareTypes as $ct): ?>
                    <option value="<?= domo_e($ct['label']) ?>"><?= domo_e($ct['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mod-filter-right">
            <label class="mod-filter-search">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
                <input type="search" id="careSearchInput" placeholder="Cerca..." aria-label="Cerca terapie e scorte">
            </label>
        </div>
    </div>

    <div id="petCareList" class="mod-compact-list">
        <p class="muted">Caricamento calendario cure...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<!-- Modale Anagrafica Animale -->
<div class="modal-backdrop" id="petModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="petModalTitle">
        <div class="modal-header">
            <h3 id="petModalTitle">Scheda Animale</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="petForm" class="stack-md">
            <input type="hidden" id="pet_id" name="id" value="0">
            <div id="petAvatarPicker"></div>
            <div class="form-grid">
                <div class="field">
                    <label for="pet_name">Nome *</label>
                    <input type="text" id="pet_name" name="name" required maxlength="100">
                </div>
                <div class="field">
                    <label for="pet_species">Specie *</label>
                    <input type="text" id="pet_species" name="species" placeholder="Cane, Gatto, Coniglio..." required maxlength="60">
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="pet_breed">Razza</label>
                    <input type="text" id="pet_breed" name="breed" maxlength="100">
                </div>
                <div class="field">
                    <label for="pet_birth">Data di nascita</label>
                    <input type="date" id="pet_birth" name="birth_date">
                </div>
                <div class="field">
                    <label for="pet_weight">Peso (kg)</label>
                    <input type="number" id="pet_weight" name="weight_kg" step="0.1" min="0">
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="pet_chip">Microchip</label>
                    <input type="text" id="pet_chip" name="microchip" maxlength="64">
                </div>
                <div class="field">
                    <label for="pet_vet">Veterinario (nome / tel.)</label>
                    <input type="text" id="pet_vet" name="vet_info" maxlength="255">
                </div>
            </div>
            <div class="field">
                <label for="pet_notes">Note (allergie, alimentazione, carattere)</label>
                <textarea id="pet_notes" name="notes"></textarea>
            </div>
            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva animale</button>
            </div>
        </form>
    </div>
</div>

<!-- Modale Cura / Terapia / Vaccino / Scorta -->
<div class="modal-backdrop" id="careModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="careModalTitle">
        <div class="modal-header">
            <h3 id="careModalTitle">Cura / Promemoria animale</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="careForm" class="stack-md">
            <input type="hidden" id="care_id" name="id" value="0">
            <div class="form-grid">
                <div class="field">
                    <label for="care_pet_id">Animale *</label>
                    <select id="care_pet_id" name="pet_id" required></select>
                </div>
                <div class="field">
                    <label for="care_type">Tipo attivita / cura</label>
                    <div class="select-with-add">
                        <select id="care_type" name="care_type">
                            <?php foreach ($petCareTypes as $ct): ?>
                                <option value="<?= domo_e($ct['label']) ?>"><?= domo_e($ct['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" id="btnQuickAddPetCareType" title="Nuovo tipo attivita animali">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="field">
                <label for="care_title">Titolo *</label>
                <input type="text" id="care_title" name="title" placeholder="es. Pastiglia mattina, Antiparassitario mensile, Richiamo vaccino" required maxlength="191">
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="care_next_due">Prossima data e ora *</label>
                    <input type="datetime-local" id="care_next_due" name="next_due_at" required>
                </div>
                <div class="field">
                    <label for="care_remind">Avviso anticipo (giorni)</label>
                    <input type="number" id="care_remind" name="remind_days_before" min="0" max="90" value="1">
                </div>
            </div>

            <label class="checkbox-row">
                <input type="checkbox" id="care_recurring" name="is_recurring" value="1" checked>
                <span>Ricorrente (aggiorna automaticamente la prossima scadenza dopo la somministrazione)</span>
            </label>

            <div class="form-grid" id="care_rec_box">
                <div class="field">
                    <label for="care_rec_val">Ogni</label>
                    <input type="number" id="care_rec_val" name="recurrence_value" min="1" max="365" value="1">
                </div>
                <div class="field">
                    <label for="care_rec_unit">Unita</label>
                    <select id="care_rec_unit" name="recurrence_unit">
                        <option value="hours">Ore</option>
                        <option value="days" selected>Giorni</option>
                        <option value="weeks">Settimane</option>
                        <option value="months">Mesi</option>
                        <option value="years">Anni</option>
                    </select>
                </div>
            </div>

            <div class="field">
                <label for="care_product_id">Prodotto collegato in catalogo (opzionale, utile per scorte/spesa)</label>
                <select id="care_product_id" name="product_id">
                    <option value="">— Nessun prodotto collegato —</option>
                    <?php foreach ($productsList as $pr): ?>
                        <option value="<?= (int) $pr['id'] ?>">
                            <?= domo_e($pr['name'] . ($pr['brand'] ? ' (' . $pr['brand'] . ')' : '') . ' · ' . $pr['category']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="care_dosage">Dosaggio / Note</label>
                <textarea id="care_dosage" name="dosage_or_notes" placeholder="es. 1/2 compressa dopo cena, clinica veterinaria..."></textarea>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva promemoria</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const canOrderShop = <?= $canOrderShop ? 'true' : 'false' ?>;
    const defaultCareType = <?= json_encode($defaultCareType, JSON_UNESCAPED_UNICODE) ?>;
    const careTypeColors = {};
    <?= json_encode($petCareTypes, JSON_UNESCAPED_UNICODE) ?>.forEach((c) => {
        careTypeColors[c.label] = c.icon_or_color || '#0f766e';
    });

    const petsGrid = document.getElementById('petsCardsGrid');
    const careList = document.getElementById('petCareList');
    const petFilterSel = document.getElementById('petFilterSelect');
    const typeFilterSel = document.getElementById('careTypeFilter');
    const careSearchInp = document.getElementById('careSearchInput');
    const btnOnlyDue = document.getElementById('btnOnlyDueFilter');
    const petAvatarPicker = (canOperate && window.DomoAvatar)
        ? window.DomoAvatar.createPicker(document.getElementById('petAvatarPicker'), { type: 'pet' })
        : null;

    const urlParams = new URLSearchParams(window.location.search);
    let initialPetFilter = Number(urlParams.get('pet_id') || 0);
    let onlyDueActive = urlParams.get('only_due') === '1';
    let highlightedPetId = initialPetFilter;
    let didInitialScroll = false;

    if (btnOnlyDue && onlyDueActive) {
        btnOnlyDue.classList.add('is-active');
        btnOnlyDue.setAttribute('aria-pressed', 'true');
    }

    let petsCache = [];
    let schedulesCache = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function calcAge(birthDate) {
        if (!birthDate) return '';
        const b = new Date(birthDate + 'T00:00:00');
        const now = new Date();
        let months = (now.getFullYear() - b.getFullYear()) * 12 + (now.getMonth() - b.getMonth());
        if (months < 0) return '';
        if (months < 12) return `${months} mesi`;
        const years = Math.floor(months / 12);
        return years === 1 ? '1 anno' : `${years} anni`;
    }

    function fmtDt(dt) {
        if (!dt) return '—';
        const parts = dt.slice(0, 16).split(' ');
        const d = (parts[0] || '').split('-').reverse().join('/');
        return `${d}${parts[1] ? ' ' + parts[1] : ''}`;
    }

    async function load() {
        const params = new URLSearchParams();
        const activePetId = initialPetFilter > 0 ? String(initialPetFilter) : petFilterSel.value;
        if (activePetId && activePetId !== '0') params.set('pet_id', activePetId);
        if (typeFilterSel.value) params.set('care_type', typeFilterSel.value);
        if (onlyDueActive) params.set('only_due', '1');

        try {
            const res = await Domo.api('api/pets.php?' + params.toString());
            petsCache = res.pets || [];
            schedulesCache = res.schedules || [];
            populatePetSelects();
            if (initialPetFilter > 0) {
                petFilterSel.value = String(initialPetFilter);
                initialPetFilter = 0;
            }
            renderPets();
            renderSchedules();
            if (!didInitialScroll && (highlightedPetId > 0 || onlyDueActive)) {
                didInitialScroll = true;
                const targetSec = document.getElementById(onlyDueActive ? 'calendario-cure' : 'anagrafica-animali');
                if (targetSec) targetSec.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function populatePetSelects() {
        const currentFilter = petFilterSel.value;
        petFilterSel.innerHTML = '<option value="0">Tutti gli animali</option>' +
            petsCache.map((p) => `<option value="${p.id}">${esc(p.name)} (${esc(p.species)})</option>`).join('');
        petFilterSel.value = currentFilter;

        const carePetSel = document.getElementById('care_pet_id');
        if (carePetSel) {
            carePetSel.innerHTML = petsCache.map((p) => `<option value="${p.id}">${esc(p.name)} (${esc(p.species)})</option>`).join('');
        }
    }

    function renderPets() {
        if (!petsCache.length) {
            petsGrid.innerHTML = '<div class="empty-inline">Nessun animale registrato. Aggiungi il primo profilo!</div>';
            return;
        }
        const selectedPetId = Number(petFilterSel.value || 0);
        petsGrid.innerHTML = petsCache.map((p) => {
            const age = calcAge(p.birth_date);
            const actCount = Number(p.activity_count || 0);
            const actHint = p.activity_hint || 'Tutto in ordine';
            const isHi = selectedPetId === Number(p.id) || (selectedPetId === 0 && highlightedPetId === Number(p.id));
            const avHtml = window.DomoAvatar
                ? window.DomoAvatar.renderAvatar(p, {
                    type: 'pet',
                    size: 'md',
                    badge_count: actCount,
                    badge_title: actHint,
                })
                : '';

            const bioParts = [];
            if (p.breed) bioParts.push(p.breed);
            if (age) bioParts.push(age);
            if (p.weight_kg) bioParts.push(`${p.weight_kg} kg`);
            if (p.vet_info) bioParts.push(`Vet: ${p.vet_info}`);
            const bioLine = bioParts.length ? bioParts.join(' · ') : 'Anagrafica base';

            return `
                <article class="pet-card-compact${isHi ? ' is-highlighted' : ''}">
                    <div class="pet-card-top">
                        <button type="button" class="pet-card-avatar-btn" data-filter-pet="${p.id}" title="Filtra attivita di ${esc(p.name)}">
                            ${avHtml}
                        </button>
                        <div class="pet-card-identity">
                            <div class="pet-card-name-row">
                                <strong>${esc(p.name)}</strong>
                                <span class="badge badge-mod-pets">${esc(p.species)}</span>
                            </div>
                            <div class="pet-card-status${actCount > 0 ? ' has-due' : ''}">${esc(actCount > 0 ? actHint : 'Tutto in ordine')}</div>
                            <div class="pet-card-bio" title="${esc(bioLine)}${p.notes ? ' · ' + esc(p.notes) : ''}">${esc(bioLine)}</div>
                        </div>
                    </div>
                    <div class="pet-card-actions">
                        <button type="button" class="btn btn-soft btn-sm" data-filter-pet="${p.id}">${actCount > 0 ? `Attivita (${actCount})` : 'Attivita'}</button>
                        <button type="button" class="btn btn-ghost btn-sm" data-att-pet="${p.id}" title="Referti, libretto vaccini, ricette">Allegati</button>
                        ${canOperate ? `<button type="button" class="mod-icon-act" data-edit-pet="${p.id}" title="Modifica">Modifica</button>` : ''}
                        ${canOperate ? `<button type="button" class="mod-icon-act is-danger" data-del-pet="${p.id}" title="Elimina">&times;</button>` : ''}
                    </div>
                </article>
            `;
        }).join('');
    }

    function renderSchedules() {
        const q = careSearchInp ? careSearchInp.value.trim().toLowerCase() : '';
        const list = q
            ? schedulesCache.filter((s) => `${s.pet_name || ''} ${s.title || ''} ${s.care_type || ''} ${s.dosage_or_notes || ''} ${s.product_name || ''}`.toLowerCase().includes(q))
            : schedulesCache;

        if (!list.length) {
            careList.innerHTML = '<div class="empty-inline">Nessuna terapia, vaccino o promemoria per i filtri selezionati.</div>';
            return;
        }

        const nowMs = Date.now();
        careList.innerHTML = list.map((s) => {
            const typeColor = careTypeColors[s.care_type] || '#0f766e';
            const isSupply = String(s.care_type || '').toLowerCase().includes('scort') || Boolean(s.product_id);
            const dueMs = new Date(s.next_due_at.replace(' ', 'T')).getTime();
            const isOverdue = dueMs <= nowMs;
            const noteParts = [];
            if (s.dosage_or_notes) noteParts.push(s.dosage_or_notes);
            if (s.product_name) noteParts.push(s.product_name);
            const noteLine = noteParts.join(' · ');

            return `
                <div class="mod-row${isOverdue ? ' is-urgent' : ''}">
                    <div class="mod-row-main">
                        <span class="badge" style="background:${esc(typeColor)}1f;color:${esc(typeColor)};border-color:${esc(typeColor)}44;">${esc(s.care_type)}</span>
                        <span class="badge ${isOverdue ? 'badge-danger' : 'badge-info'}">${fmtDt(s.next_due_at)}</span>
                        <span class="mod-row-title" title="${esc(s.pet_name)}: ${esc(s.title)}">${esc(s.pet_name)}: ${esc(s.title)}</span>
                        ${noteLine ? `<span class="mod-row-note" title="${esc(noteLine)}">${esc(noteLine)}</span>` : ''}
                    </div>
                    ${canOperate ? `
                        <div class="mod-row-actions">
                            <button type="button" class="btn btn-primary btn-sm" data-done-care="${s.id}">&#10003; Registrato</button>
                            ${canOrderShop && isSupply ? `<button type="button" class="btn btn-soft btn-sm" data-order-care="${s.id}">+ Spesa</button>` : ''}
                            <button type="button" class="mod-icon-act" data-edit-care="${s.id}" title="Modifica">Modifica</button>
                            <button type="button" class="mod-icon-act is-danger" data-del-care="${s.id}" title="Elimina">&times;</button>
                        </div>
                    ` : ''}
                </div>
            `;
        }).join('');
    }

    function openPetForm(pet = null) {
        if (!canOperate) return;
        document.getElementById('petModalTitle').textContent = pet ? 'Modifica animale' : 'Nuovo animale';
        document.getElementById('pet_id').value = pet ? pet.id : 0;
        document.getElementById('pet_name').value = pet ? pet.name : '';
        document.getElementById('pet_species').value = pet ? pet.species : '';
        document.getElementById('pet_breed').value = pet ? (pet.breed || '') : '';
        document.getElementById('pet_birth').value = pet ? (pet.birth_date || '') : '';
        document.getElementById('pet_weight').value = pet && pet.weight_kg != null ? pet.weight_kg : '';
        document.getElementById('pet_chip').value = pet ? (pet.microchip || '') : '';
        document.getElementById('pet_vet').value = pet ? (pet.vet_info || '') : '';
        document.getElementById('pet_notes').value = pet ? (pet.notes || '') : '';
        if (petAvatarPicker) {
            petAvatarPicker.setEntity(pet || {});
        }
        Domo.openModal('petModal');
    }

    function syncCareRec() {
        const chk = document.getElementById('care_recurring');
        const box = document.getElementById('care_rec_box');
        if (chk && box) box.hidden = !chk.checked;
    }

    function openCareForm(item = null) {
        if (!canOperate) return;
        if (!petsCache.length) {
            Domo.toast('Aggiungi prima almeno un animale in anagrafica.', 'warning');
            openPetForm();
            return;
        }
        document.getElementById('careModalTitle').textContent = item ? 'Modifica promemoria animale' : 'Nuova cura / promemoria';
        document.getElementById('care_id').value = item ? item.id : 0;
        document.getElementById('care_pet_id').value = item ? item.pet_id : petsCache[0].id;
        const ctSel = document.getElementById('care_type');
        const ctVal = item ? item.care_type : defaultCareType;
        if (ctVal && !Array.from(ctSel.options).some((o) => o.value === ctVal)) {
            const o = document.createElement('option');
            o.value = ctVal;
            o.textContent = ctVal;
            ctSel.appendChild(o);
        }
        ctSel.value = ctVal;
        document.getElementById('care_title').value = item ? item.title : '';
        const defaultDt = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
        document.getElementById('care_next_due').value = item ? item.next_due_at.replace(' ', 'T').slice(0, 16) : defaultDt;
        document.getElementById('care_remind').value = item ? item.remind_days_before : 1;
        document.getElementById('care_recurring').checked = item ? Number(item.is_recurring) === 1 : true;
        document.getElementById('care_rec_val').value = item && item.recurrence_value > 0 ? item.recurrence_value : 1;
        document.getElementById('care_rec_unit').value = item && item.recurrence_unit !== 'none' ? item.recurrence_unit : 'days';
        document.getElementById('care_product_id').value = item ? (item.product_id || '') : '';
        document.getElementById('care_dosage').value = item ? (item.dosage_or_notes || '') : '';
        syncCareRec();
        Domo.openModal('careModal');
    }

    petFilterSel.addEventListener('change', () => {
        highlightedPetId = Number(petFilterSel.value || 0);
        load();
    });
    typeFilterSel.addEventListener('change', load);
    careSearchInp?.addEventListener('input', renderSchedules);
    if (btnOnlyDue) {
        btnOnlyDue.addEventListener('click', () => {
            onlyDueActive = !onlyDueActive;
            btnOnlyDue.classList.toggle('is-active', onlyDueActive);
            btnOnlyDue.setAttribute('aria-pressed', onlyDueActive ? 'true' : 'false');
            load();
        });
    }

    const petSpeciesInp = document.getElementById('pet_species');
    const petBreedInp = document.getElementById('pet_breed');
    const petNameInp = document.getElementById('pet_name');
    if (petAvatarPicker) {
        const onSpeciesChange = () => petAvatarPicker.suggestForSpecies(petSpeciesInp?.value, petBreedInp?.value);
        petSpeciesInp?.addEventListener('input', onSpeciesChange);
        petBreedInp?.addEventListener('input', onSpeciesChange);
        petNameInp?.addEventListener('input', () => petAvatarPicker.updateLabel(petNameInp.value));
    }

    const btnNewPet = document.getElementById('btnNewPet');
    if (btnNewPet) btnNewPet.addEventListener('click', () => openPetForm());
    const btnNewCare = document.getElementById('btnNewCare');
    if (btnNewCare) btnNewCare.addEventListener('click', () => openCareForm());
    const btnQuickPetType = document.getElementById('btnQuickAddPetCareType');
    if (btnQuickPetType) {
        btnQuickPetType.addEventListener('click', () => {
            Domo.openQuickLookup('pet_care_type', document.getElementById('care_type'), ['#careTypeFilter'], (created) => {
                careTypeColors[created.label] = created.icon_or_color || '#0f766e';
            });
        });
    }
    const chkRec = document.getElementById('care_recurring');
    if (chkRec) chkRec.addEventListener('change', syncCareRec);

    const petForm = document.getElementById('petForm');
    if (petForm) {
        petForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(petForm).entries());
            payload.action = 'save_pet';
            try {
                const saved = await Domo.api('api/pets.php', { method: 'POST', body: payload });
                const savedId = Number(saved.id || payload.id || 0);
                if (petAvatarPicker && savedId > 0) {
                    await petAvatarPicker.commitChanges(savedId);
                }
                Domo.closeModal('petModal');
                Domo.toast('Scheda animale salvata.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    const careForm = document.getElementById('careForm');
    if (careForm) {
        careForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const payload = Object.fromEntries(new FormData(careForm).entries());
            payload.action = 'save_care';
            payload.is_recurring = document.getElementById('care_recurring').checked ? 1 : 0;
            try {
                await Domo.api('api/pets.php', { method: 'POST', body: payload });
                Domo.closeModal('careModal');
                Domo.toast('Promemoria salvato.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    petsGrid.addEventListener('click', async (ev) => {
        const btnFilt = ev.target.closest('[data-filter-pet]');
        if (btnFilt) {
            const pid = String(btnFilt.getAttribute('data-filter-pet') || '0');
            petFilterSel.value = pid;
            highlightedPetId = Number(pid);
            await load();
            const sec = document.getElementById('calendario-cure');
            if (sec) sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }
        const btnAtt = ev.target.closest('[data-att-pet]');
        if (btnAtt) {
            const p = petsCache.find((x) => Number(x.id) === Number(btnAtt.getAttribute('data-att-pet')));
            if (p && window.Domo && window.Domo.openAttachmentsModal) {
                window.Domo.openAttachmentsModal('pet', p.id, p.name, canOperate);
            }
            return;
        }
        const btnEd = ev.target.closest('[data-edit-pet]');
        if (btnEd) {
            const p = petsCache.find((x) => Number(x.id) === Number(btnEd.getAttribute('data-edit-pet')));
            if (p) openPetForm(p);
            return;
        }
        const btnDel = ev.target.closest('[data-del-pet]');
        if (btnDel) {
            const id = Number(btnDel.getAttribute('data-del-pet'));
            if (!window.confirm('Eliminare questo animale e tutti i suoi promemoria collegati?')) return;
            try {
                await Domo.api('api/pets.php', { method: 'POST', body: { action: 'delete_pet', id } });
                Domo.toast('Animale eliminato.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    careList.addEventListener('click', async (ev) => {
        const btnDone = ev.target.closest('[data-done-care]');
        if (btnDone) {
            const id = Number(btnDone.getAttribute('data-done-care'));
            try {
                const res = await Domo.api('api/pets.php', { method: 'POST', body: { action: 'complete_care', id } });
                Domo.toast(
                    res.is_active ? `Registrato! Prossima: ${fmtDt(res.next_due_at)}` : 'Intervento completato e registrato nello storico.',
                    'success'
                );
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }
        const btnOrd = ev.target.closest('[data-order-care]');
        if (btnOrd) {
            const id = Number(btnOrd.getAttribute('data-order-care'));
            try {
                await Domo.api('api/pets.php', { method: 'POST', body: { action: 'order_supply', id } });
                Domo.toast('Scorta aggiunta alla Lista della Spesa (Animali)!', 'success');
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }
        const btnEd = ev.target.closest('[data-edit-care]');
        if (btnEd) {
            const item = schedulesCache.find((x) => Number(x.id) === Number(btnEd.getAttribute('data-edit-care')));
            if (item) openCareForm(item);
            return;
        }
        const btnDel = ev.target.closest('[data-del-care]');
        if (btnDel) {
            const id = Number(btnDel.getAttribute('data-del-care'));
            if (!window.confirm('Eliminare questo promemoria?')) return;
            try {
                await Domo.api('api/pets.php', { method: 'POST', body: { action: 'delete_care', id } });
                Domo.toast('Promemoria eliminato.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    const btnAiStock = document.getElementById('btnAiPetStock');
    if (btnAiStock) {
        btnAiStock.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openPetStockAudit();
        });
    }
    const btnAiVet = document.getElementById('btnAiPetVet');
    if (btnAiVet) {
        btnAiVet.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openPetVetSummary(petsCache);
        });
    }

    load();
});
</script>
