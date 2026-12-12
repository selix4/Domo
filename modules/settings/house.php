<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: La Mia Casa & Categorie (lookup_options — Admin e Standard).
 */

$lookupDomains = domo_lookup_domains();
$isAdminHouse = domo_is_admin($currentUser ?? null);
$optionalModulesCatalog = domo_optional_house_modules();
$optionalModulesState = domo_get_house_modules_state(true);
?>

<?php if ($isAdminHouse): ?>
<section class="card" id="moduli-casa" style="margin-bottom:1.1rem;">
    <div class="card-header">
        <div>
            <h3><?= domo_e(domo_t('house_modules.title', 'Moduli Attivi della Casa')) ?></h3>
            <p class="muted" style="font-size:0.86rem;">
                <?= domo_e(domo_t('house_modules.subtitle', 'Attiva o nascondi i moduli opzionali non pertinenti alla tua abitazione. I moduli disattivati vengono nascosti automaticamente da menu, Dashboard, Calendario, feed .ics, notifiche e AI senza perdere i dati gia registrati.')) ?>
            </p>
        </div>
        <span class="badge badge-info">Admin</span>
    </div>

    <div class="house-modules-list" id="houseModulesList">
        <?php foreach ($optionalModulesCatalog as $modKey => $modMeta): ?>
            <?php $isOn = !empty($optionalModulesState[$modKey]); ?>
            <div class="house-module-row<?= $isOn ? '' : ' is-disabled' ?>" data-house-module-row="<?= domo_e($modKey) ?>">
                <div class="house-module-info">
                    <span class="ops-card-icon <?= domo_e($modMeta['mod_class']) ?>" aria-hidden="true">
                        <?= domo_icon($modMeta['icon']) ?>
                    </span>
                    <div class="house-module-text">
                        <div class="house-module-title-line">
                            <strong><?= domo_e($modMeta['label']) ?></strong>
                            <span class="badge <?= $isOn ? 'badge-success' : 'badge-neutral' ?>" data-house-module-badge="<?= domo_e($modKey) ?>">
                                <?= domo_e($isOn ? domo_t('house_modules.status_on', 'Attivo') : domo_t('house_modules.status_off', 'Disattivato')) ?>
                            </span>
                        </div>
                        <p class="muted house-module-desc"><?= domo_e($modMeta['description']) ?></p>
                    </div>
                </div>
                <label class="domo-switch" title="<?= domo_e($modMeta['label']) ?>">
                    <input type="checkbox"
                           class="house-module-toggle"
                           data-house-module-key="<?= domo_e($modKey) ?>"
                           <?= $isOn ? 'checked' : '' ?>
                           aria-label="<?= domo_e($modMeta['label']) ?>">
                    <span class="domo-switch-slider" aria-hidden="true"></span>
                </label>
            </div>
        <?php endforeach; ?>
    </div>

    <p class="muted" style="font-size:0.8rem;margin:0.75rem 0 0;">
        <?= domo_e(domo_t('house_modules.core_note', 'I moduli essenziali (Dashboard, Calendario, Lista Spesa, Dispensa, Catalogo Prodotti e Pulizie & Casa) restano sempre attivi.')) ?>
    </p>
</section>
<?php endif; ?>

<section class="card" id="la-mia-casa">
    <div class="card-header">
        <div>
            <h3>La Mia Casa e Categorie</h3>
            <p class="muted" style="font-size:0.86rem;">
                Personalizza stanze dell'abitazione, tipi di attivita domestiche (pulizie, lavatrice, stendere, differenziata), reparti spesa, ubicazioni dispensa e tipi di cura animali. Le rinomine aggiornano automaticamente i record collegati; le voci gia usate vengono disattivate in sicurezza senza perdere dati.
            </p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#casa-temi')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.25rem;">
                <?= domo_icon('help') ?> Come funziona la configurazione de "La Mia Casa" &#8599;
            </a>
        </div>
        <span class="badge badge-primary">Configurabile</span>
    </div>

    <div class="pill-bar" id="lookupDomainTabs" style="margin-bottom:0.9rem;">
        <?php $firstTab = true; foreach ($lookupDomains as $dKey => $dMeta): ?>
            <button type="button" class="pill<?= $firstTab ? ' is-active' : '' ?>" data-lookup-tab="<?= domo_e($dKey) ?>">
                <?= domo_e($dMeta['title']) ?>
            </button>
        <?php $firstTab = false; endforeach; ?>
    </div>

    <p class="muted" id="lookupDomainDesc" style="font-size:0.86rem;margin-bottom:0.75rem;"></p>

    <form id="lookupCreateForm" class="toolbar-group" style="margin-bottom:0.9rem;">
        <input type="text" id="lookupNewLabel" class="input-inline" style="flex:1;min-width:200px;" required maxlength="100" placeholder="Aggiungi nuova voce...">
        <select id="lookupNewTargetLoc" class="select-inline" hidden aria-label="Destinazione predefinita in Dispensa" title="Destinazione predefinita in Dispensa"></select>
        <input type="color" id="lookupNewColor" value="#0b6e7c" title="Colore badge" style="width:44px;height:38px;padding:0.15rem;border:1px solid var(--domo-border-strong);border-radius:8px;background:var(--domo-bg-surface);">
        <button type="submit" class="btn btn-primary btn-sm">
            <?= domo_icon('plus') ?> Aggiungi
        </button>
    </form>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:88px;">Ordine</th>
                    <th>Nome</th>
                    <th id="lookupTargetColHead" hidden>Destinazione predefinita in Dispensa</th>
                    <th>Utilizzo</th>
                    <th>Stato</th>
                    <th style="text-align:right;">Azioni</th>
                </tr>
            </thead>
            <tbody id="lookupTableBody">
                <tr><td colspan="6" class="muted">Caricamento classificazioni...</td></tr>
            </tbody>
        </table>
    </div>
</section>

<div class="modal-backdrop" id="lookupEditModal" hidden>
    <div class="modal" style="max-width:440px;" role="dialog" aria-modal="true" aria-labelledby="lookupEditTitle">
        <div class="modal-header">
            <h3 id="lookupEditTitle">Modifica voce</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="lookupEditForm" class="stack-md">
            <input type="hidden" id="le_id" value="0">
            <div class="field">
                <label for="le_label">Nome *</label>
                <input type="text" id="le_label" required maxlength="100">
            </div>
            <div class="field" id="le_target_wrap" hidden>
                <label for="le_target_loc">Destinazione predefinita in Dispensa</label>
                <select id="le_target_loc"></select>
                <small class="muted" style="font-size:0.78rem;">Usata automaticamente allo scarico da Scanner EAN e Lista Spesa.</small>
            </div>
            <div class="field">
                <label for="le_color">Colore badge</label>
                <input type="color" id="le_color" value="#0b6e7c" style="height:42px;padding:0.2rem;">
            </div>
            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva modifica</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const lookupDomainsMeta = <?= json_encode($lookupDomains, JSON_UNESCAPED_UNICODE) ?>;
    const defaultPantryFallback = <?= json_encode(domo_default_pantry_location(), JSON_UNESCAPED_UNICODE) ?>;
    let activeDomain = 'house_room';
    let lookupItems = [];
    let pantryLocations = [];

    const tbody = document.getElementById('lookupTableBody');
    const descEl = document.getElementById('lookupDomainDesc');
    const newLabelInp = document.getElementById('lookupNewLabel');
    const newColorInp = document.getElementById('lookupNewColor');
    const newTargetSel = document.getElementById('lookupNewTargetLoc');
    const targetColHead = document.getElementById('lookupTargetColHead');
    const editTargetWrap = document.getElementById('le_target_wrap');
    const editTargetSel = document.getElementById('le_target_loc');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function buildLocationOptionsHtml(selectedVal) {
        const sel = selectedVal || '';
        const list = pantryLocations.slice();
        if (sel && !list.includes(sel)) list.push(sel);
        const opts = [`<option value="">Automatica (${esc(defaultPantryFallback)})</option>`];
        list.forEach((loc) => {
            opts.push(`<option value="${esc(loc)}"${loc === sel ? ' selected' : ''}>${esc(loc)}</option>`);
        });
        return opts.join('');
    }

    function syncDomainHeader() {
        const meta = lookupDomainsMeta[activeDomain] || {};
        descEl.textContent = meta.description || '';
        newLabelInp.placeholder = meta.placeholder || 'Nuova voce...';
        const isShopCat = activeDomain === 'shopping_category';
        if (targetColHead) targetColHead.hidden = !isShopCat;
        if (newTargetSel) {
            newTargetSel.hidden = !isShopCat;
            if (isShopCat) {
                newTargetSel.innerHTML = buildLocationOptionsHtml('');
            }
        }
    }

    async function loadLookups() {
        syncDomainHeader();
        try {
            const res = await Domo.api(`api/lookups.php?domain=${encodeURIComponent(activeDomain)}&include_inactive=1&with_usage=1`);
            lookupItems = res.items || [];
            if (Array.isArray(res.pantry_locations) && res.pantry_locations.length) {
                pantryLocations = res.pantry_locations;
            }
            syncDomainHeader();
            renderLookups();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderLookups() {
        const isShopCat = activeDomain === 'shopping_category';
        const colSpan = isShopCat ? 6 : 5;
        if (!lookupItems.length) {
            tbody.innerHTML = `<tr><td colspan="${colSpan}" class="muted">Nessuna voce configurata in questa sezione.</td></tr>`;
            return;
        }
        tbody.innerHTML = lookupItems.map((it, idx) => `
            <tr style="${Number(it.is_active) === 0 ? 'opacity:0.6;' : ''}">
                <td style="white-space:nowrap;">
                    <button type="button" class="btn btn-ghost btn-sm" data-move-up="${it.id}" ${idx === 0 ? 'disabled' : ''} title="Sposta su">&uarr;</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-move-down="${it.id}" ${idx === lookupItems.length - 1 ? 'disabled' : ''} title="Sposta giu">&darr;</button>
                </td>
                <td>
                    <div style="display:flex;align-items:center;gap:0.5rem;">
                        <span class="color-dot" style="background:${esc(it.icon_or_color || '#64748b')};"></span>
                        <strong>${esc(it.label)}</strong>
                    </div>
                </td>
                ${isShopCat ? `
                <td>
                    <select class="select-inline lk-target-select" data-lk-target="${it.id}" aria-label="Destinazione in Dispensa per ${esc(it.label)}">
                        ${buildLocationOptionsHtml(it.default_target_label || '')}
                    </select>
                </td>` : ''}
                <td><span class="badge badge-neutral">${Number(it.usage_count || 0)} record</span></td>
                <td>
                    <span class="badge ${Number(it.is_active) === 1 ? 'badge-success' : 'badge-warning'}">
                        ${Number(it.is_active) === 1 ? 'Attiva' : 'Disattivata'}
                    </span>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                    <div class="toolbar-group" style="justify-content:flex-end;">
                        <button type="button" class="btn btn-ghost btn-sm" data-lk-edit="${it.id}">Rinomina</button>
                        <button type="button" class="btn btn-ghost btn-sm" data-lk-toggle="${it.id}">
                            ${Number(it.is_active) === 1 ? 'Disattiva' : 'Riattiva'}
                        </button>
                        <button type="button" class="btn btn-danger btn-sm" data-lk-del="${it.id}">Elimina</button>
                    </div>
                </td>
            </tr>
        `).join('');
    }

    document.getElementById('lookupDomainTabs').addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-lookup-tab]');
        if (!btn) return;
        activeDomain = btn.getAttribute('data-lookup-tab');
        document.querySelectorAll('#lookupDomainTabs .pill').forEach((p) => p.classList.remove('is-active'));
        btn.classList.add('is-active');
        loadLookups();
    });

    document.getElementById('lookupCreateForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const label = newLabelInp.value.trim();
        if (!label) return;
        const body = { action: 'create', domain: activeDomain, label, icon_or_color: newColorInp.value };
        if (activeDomain === 'shopping_category' && newTargetSel) {
            body.default_target_label = newTargetSel.value;
        }
        try {
            await Domo.api('api/lookups.php', { method: 'POST', body });
            newLabelInp.value = '';
            Domo.toast(`"${label}" aggiunta.`, 'success');
            loadLookups();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.getElementById('lookupEditForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const body = {
            action: 'update',
            id: Number(document.getElementById('le_id').value),
            label: document.getElementById('le_label').value.trim(),
            icon_or_color: document.getElementById('le_color').value,
        };
        if (activeDomain === 'shopping_category' && editTargetSel) {
            body.default_target_label = editTargetSel.value;
        }
        try {
            await Domo.api('api/lookups.php', { method: 'POST', body });
            Domo.closeModal('lookupEditModal');
            Domo.toast('Voce aggiornata e record collegati riallineati.', 'success');
            loadLookups();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    tbody.addEventListener('change', async (ev) => {
        const sel = ev.target.closest('[data-lk-target]');
        if (!sel) return;
        const id = Number(sel.getAttribute('data-lk-target'));
        sel.disabled = true;
        try {
            const res = await Domo.api('api/lookups.php', {
                method: 'POST',
                body: { action: 'set_target_mapping', id, default_target_label: sel.value },
            });
            const found = lookupItems.find((x) => Number(x.id) === id);
            if (found) found.default_target_label = sel.value || null;
            Domo.toast(res.message || 'Destinazione Dispensa salvata.', 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
            loadLookups();
        } finally {
            sel.disabled = false;
        }
    });

    tbody.addEventListener('click', async (ev) => {
        const up = ev.target.closest('[data-move-up]');
        if (up) {
            await Domo.api('api/lookups.php', { method: 'POST', body: { action: 'reorder', domain: activeDomain, id: Number(up.getAttribute('data-move-up')), direction: 'up' } });
            loadLookups();
            return;
        }
        const down = ev.target.closest('[data-move-down]');
        if (down) {
            await Domo.api('api/lookups.php', { method: 'POST', body: { action: 'reorder', domain: activeDomain, id: Number(down.getAttribute('data-move-down')), direction: 'down' } });
            loadLookups();
            return;
        }
        const ed = ev.target.closest('[data-lk-edit]');
        if (ed) {
            const it = lookupItems.find((x) => Number(x.id) === Number(ed.getAttribute('data-lk-edit')));
            if (!it) return;
            document.getElementById('le_id').value = it.id;
            document.getElementById('le_label').value = it.label;
            document.getElementById('le_color').value = (it.icon_or_color && it.icon_or_color.startsWith('#')) ? it.icon_or_color : '#0b6e7c';
            const isShopCat = activeDomain === 'shopping_category';
            if (editTargetWrap && editTargetSel) {
                editTargetWrap.hidden = !isShopCat;
                if (isShopCat) {
                    editTargetSel.innerHTML = buildLocationOptionsHtml(it.default_target_label || '');
                }
            }
            Domo.openModal('lookupEditModal');
            return;
        }
        const tog = ev.target.closest('[data-lk-toggle]');
        if (tog) {
            await Domo.api('api/lookups.php', { method: 'POST', body: { action: 'toggle_active', id: Number(tog.getAttribute('data-lk-toggle')) } });
            loadLookups();
            return;
        }
        const del = ev.target.closest('[data-lk-del]');
        if (del) {
            const id = Number(del.getAttribute('data-lk-del'));
            if (!window.confirm('Eliminare questa voce? Se e gia usata in record esistenti verra disattivata in sicurezza (soft-delete).')) return;
            try {
                const res = await Domo.api('api/lookups.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast(res.message || 'Operazione completata.', res.soft_deleted ? 'warning' : 'success', 4500);
                loadLookups();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    // Gestione interruttori "Moduli Attivi della Casa" (solo Admin)
    const houseModulesList = document.getElementById('houseModulesList');
    if (houseModulesList) {
        houseModulesList.addEventListener('change', async (ev) => {
            const chk = ev.target.closest('.house-module-toggle');
            if (!chk) return;
            const modKey = chk.getAttribute('data-house-module-key');
            const enabled = chk.checked;
            const row = houseModulesList.querySelector(`[data-house-module-row="${modKey}"]`);
            const badge = houseModulesList.querySelector(`[data-house-module-badge="${modKey}"]`);

            chk.disabled = true;
            try {
                await Domo.api('api/house_modules.php', {
                    method: 'POST',
                    body: { module_key: modKey, enabled: enabled ? 1 : 0 },
                });
                if (row) row.classList.toggle('is-disabled', !enabled);
                if (badge) {
                    badge.className = `badge ${enabled ? 'badge-success' : 'badge-neutral'}`;
                    badge.textContent = enabled ? 'Attivo' : 'Disattivato';
                }
                // Aggiorna subito la sidebar corrente per riscontro visivo immediato
                document.querySelectorAll(`.sidebar-nav .nav-link[data-mod="${modKey}"]`).forEach((link) => {
                    link.hidden = !enabled;
                });
                Domo.toast(
                    enabled
                        ? 'Modulo riattivato per la casa.'
                        : 'Modulo nascosto da menu, Dashboard, Calendario, notifiche e AI.',
                    'success'
                );
            } catch (err) {
                chk.checked = !enabled;
                Domo.toast(err.message || 'Errore salvataggio modulo.', 'danger');
            } finally {
                chk.disabled = false;
            }
        });
    }

    loadLookups();
});
</script>
