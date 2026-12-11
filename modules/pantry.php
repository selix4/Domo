<?php
declare(strict_types=1);

/**
 * Domo - Modulo B: Dispensa, Giacenze, Soglie Minime, Scadenze e Riordino Automatico.
 */

$canOperate = domo_can_operate('pantry', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$locations = domo_pantry_locations();
$defaultLocation = domo_lookup_default_label('pantry_location', 'Dispensa cucina');
$productsList = domo_db()->query('SELECT id, name, brand, default_unit, default_location, default_min_threshold FROM products WHERE is_archived = 0 ORDER BY name ASC LIMIT 500')->fetchAll();
?>

<section class="kpi-grid pantry-kpi-strip" id="pantrySummaryGrid">
    <button type="button" class="kpi-card tone-danger kpi-filter" data-pantry-filter="expired">
        <div class="kpi-icon"><?= domo_icon('alert') ?></div>
        <div class="kpi-body">
            <span class="kpi-value" id="sumExpired">0</span>
            <span class="kpi-label">Scaduti</span>
            <small class="kpi-hint">Da controllare subito</small>
        </div>
    </button>
    <button type="button" class="kpi-card tone-warning kpi-filter" data-pantry-filter="expiring">
        <div class="kpi-icon"><?= domo_icon('clock') ?></div>
        <div class="kpi-body">
            <span class="kpi-value" id="sumExpiring">0</span>
            <span class="kpi-label"><span class="m-lbl-full">In scadenza</span><span class="m-lbl-short" aria-hidden="true">Scad.</span></span>
            <small class="kpi-hint">Prossimi 7 giorni</small>
        </div>
    </button>
    <button type="button" class="kpi-card tone-info kpi-filter" data-pantry-filter="low_stock">
        <div class="kpi-icon"><?= domo_icon('cart') ?></div>
        <div class="kpi-body">
            <span class="kpi-value" id="sumLowStock">0</span>
            <span class="kpi-label"><span class="m-lbl-full">Sotto soglia</span><span class="m-lbl-short" aria-hidden="true">Sotto</span></span>
            <small class="kpi-hint">Da riordinare</small>
        </div>
    </button>
    <button type="button" class="kpi-card tone-primary kpi-filter is-selected" data-pantry-filter="all">
        <div class="kpi-icon"><?= domo_icon('box') ?></div>
        <div class="kpi-body">
            <span class="kpi-value" id="sumTotal">0</span>
            <span class="kpi-label"><span class="m-lbl-full">Totale lotti</span><span class="m-lbl-short" aria-hidden="true">Totali</span></span>
            <small class="kpi-hint">Mostra tutti</small>
        </div>
    </button>
</section>

<section class="card pantry-toolbar-card">
    <div class="toolbar pantry-toolbar">
        <div class="pill-bar pantry-loc-pills" id="locationPills">
            <button type="button" class="pill is-active" data-loc="">Tutte</button>
            <?php foreach ($locations as $k => $label): ?>
                <button type="button" class="pill" data-loc="<?= domo_e($k) ?>"><?= domo_e($label) ?></button>
            <?php endforeach; ?>
        </div>

        <div class="toolbar-group pantry-main-bar">
            <select id="pantryLocationSelect" class="select-inline pantry-loc-select" aria-label="Filtra per ubicazione">
                <option value="">Tutte le zone</option>
                <?php foreach ($locations as $k => $label): ?>
                    <option value="<?= domo_e($k) ?>"><?= domo_e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="search" id="pantrySearch" placeholder="Cerca in dispensa..." class="input-inline pantry-search-inp">
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-soft btn-sm pantry-ean-btn" id="btnScanToPantry" title="Scansiona codice a barre">
                    <?= domo_icon('barcode') ?> <span class="m-lbl-full">Scansiona EAN</span><span class="m-lbl-short" aria-hidden="true">EAN</span>
                </button>
            <?php endif; ?>
        </div>

        <div class="toolbar-group pantry-secondary-bar">
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-ghost btn-sm" id="btnSearchOnlinePantry" title="Cerca prodotto per nome o marca">
                    <span class="m-lbl-full">Cerca per nome</span><span class="m-lbl-short" aria-hidden="true">Cerca</span>
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewPantry">
                    <?= domo_icon('plus') ?> Aggiungi
                </button>
            <?php endif; ?>
            <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm" id="btnAiWeeklyMenuPantry">
                    <span class="m-lbl-full">&#10024; Menu anti-spreco</span><span class="m-lbl-short" aria-hidden="true">&#10024; Menu</span>
                </button>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card">
    <div id="pantryListWrap" class="stack-sm">
        <p class="muted">Caricamento dispensa...</p>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="pantryModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="pantryModalTitle">
        <div class="modal-header">
            <h3 id="pantryModalTitle">Articolo in Dispensa</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <form id="pantryForm" class="stack-md">
            <input type="hidden" id="pan_id" name="id" value="0">

            <div class="field">
                <label for="pan_product_id">Collega al catalogo prodotti (opzionale)</label>
                <select id="pan_product_id" name="product_id">
                    <option value="">— Inserimento libero —</option>
                    <?php foreach ($productsList as $pr): ?>
                        <option value="<?= (int) $pr['id'] ?>"
                                data-name="<?= domo_e($pr['name']) ?>"
                                data-unit="<?= domo_e($pr['default_unit']) ?>"
                                data-loc="<?= domo_e($pr['default_location']) ?>"
                                data-min="<?= domo_e($pr['default_min_threshold']) ?>">
                            <?= domo_e($pr['name'] . ($pr['brand'] ? ' (' . $pr['brand'] . ')' : '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pan_name">Nome articolo *</label>
                    <input type="text" id="pan_name" name="custom_name" required maxlength="191">
                </div>
                <div class="field">
                    <label for="pan_location">Ubicazione</label>
                    <div class="select-with-add">
                        <select id="pan_location" name="location">
                            <?php foreach ($locations as $k => $label): ?>
                                <option value="<?= domo_e($k) ?>"><?= domo_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" id="btnQuickAddPantryLoc" title="Nuova ubicazione dispensa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pan_qty">Quantita attuale</label>
                    <input type="number" id="pan_qty" name="quantity" step="0.1" min="0" value="1" required>
                </div>
                <div class="field">
                    <label for="pan_unit">Unita</label>
                    <input type="text" id="pan_unit" name="unit" value="pz" maxlength="30">
                </div>
                <div class="field">
                    <label for="pan_min">Soglia minima</label>
                    <input type="number" id="pan_min" name="min_threshold" step="0.1" min="0" value="1">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pan_expiry">Data di scadenza</label>
                    <input type="date" id="pan_expiry" name="expiry_date">
                </div>
                <div class="field">
                    <label for="pan_opened">Data apertura (opzionale)</label>
                    <input type="date" id="pan_opened" name="opened_at">
                </div>
            </div>

            <label class="checkbox-row">
                <input type="checkbox" id="pan_auto_reorder" name="auto_reorder" value="1" checked>
                <span>Aggiungi automaticamente alla Lista della Spesa sotto soglia o se terminato</span>
            </label>

            <div class="field">
                <label for="pan_notes">Note</label>
                <textarea id="pan_notes" name="notes" placeholder="Lotto, scaffale, note..."></textarea>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva in dispensa</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const locationsMap = <?= json_encode($locations, JSON_UNESCAPED_UNICODE) ?>;
    const defaultLocation = <?= json_encode($defaultLocation, JSON_UNESCAPED_UNICODE) ?>;

    let currentLocation = '';
    let currentFilter = 'all';
    let itemsCache = [];

    const wrap = document.getElementById('pantryListWrap');
    const searchInput = document.getElementById('pantrySearch');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtQty(n) {
        const v = Number(n || 0);
        return Number.isInteger(v) ? String(v) : String(v).replace('.', ',');
    }

    function expiryBadge(dateStr) {
        if (!dateStr) return '';
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const target = new Date(dateStr + 'T00:00:00');
        const days = Math.round((target - today) / 86400000);
        const itDate = dateStr.split('-').reverse().join('/');
        if (days < 0) return `<span class="badge badge-danger">Scaduto (${itDate})</span>`;
        if (days === 0) return `<span class="badge badge-danger">Scade oggi</span>`;
        if (days <= 3) return `<span class="badge badge-warning">Scade tra ${days} gg (${itDate})</span>`;
        if (days <= 7) return `<span class="badge badge-info">Scad. ${itDate}</span>`;
        return `<span class="badge badge-neutral">Scad. ${itDate}</span>`;
    }

    async function loadPantry() {
        const params = new URLSearchParams();
        if (currentLocation) params.set('location', currentLocation);
        if (currentFilter !== 'all') params.set('filter', currentFilter);
        if (searchInput.value.trim()) params.set('q', searchInput.value.trim());

        try {
            const res = await Domo.api('api/pantry.php?' + params.toString());
            itemsCache = res.items || [];
            const s = res.summary || {};
            document.getElementById('sumExpired').textContent = s.expired || 0;
            document.getElementById('sumExpiring').textContent = s.expiring || 0;
            document.getElementById('sumLowStock').textContent = s.low_stock || 0;
            document.getElementById('sumTotal').textContent = s.total || 0;
            renderPantry();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderPantry() {
        if (!itemsCache.length) {
            wrap.innerHTML = '<div class="empty-inline">Nessun articolo trovato con i filtri correnti.</div>';
            return;
        }

        wrap.innerHTML = itemsCache.map((it) => {
            const qty = Number(it.quantity || 0);
            const min = Number(it.min_threshold || 0);
            const isLow = qty <= 0 || (min > 0 && qty <= min);

            return `
                <div class="pantry-row${isLow ? ' is-low' : ''}">
                    <div class="item-main">
                        <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
                            <strong>${esc(it.custom_name)}</strong>
                            <span class="badge badge-neutral">${esc(locationsMap[it.location] || it.location)}</span>
                            ${expiryBadge(it.expiry_date)}
                            ${isLow ? `<span class="badge badge-warning">${qty <= 0 ? 'Terminato' : 'Sotto soglia'}</span>` : ''}
                        </div>
                        <small class="muted">
                            Soglia min: ${fmtQty(min)} ${esc(it.unit)}
                            ${Number(it.auto_reorder) === 1 ? '· Riordino auto ON' : ''}
                            ${it.notes ? ' · ' + esc(it.notes) : ''}
                        </small>
                    </div>

                    <div class="pantry-controls">
                        <div class="qty-stepper">
                            ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-delta="-1" data-id="${it.id}" aria-label="Riduci">−</button>` : ''}
                            <span class="qty-value">${fmtQty(qty)} ${esc(it.unit)}</span>
                            ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-delta="1" data-id="${it.id}" aria-label="Aumenta">+</button>` : ''}
                        </div>
                        ${canOperate ? `
                            <div class="toolbar-group">
                                <button type="button" class="btn btn-soft btn-sm" data-finish="${it.id}" title="Segna terminato (0)">Terminato</button>
                                <button type="button" class="btn btn-ghost btn-sm" data-reorder="${it.id}" title="Aggiungi alla Lista Spesa">+ Spesa</button>
                                <button type="button" class="btn btn-ghost btn-sm" data-edit="${it.id}">Modifica</button>
                                <button type="button" class="btn btn-danger btn-sm" data-del="${it.id}">Elimina</button>
                            </div>
                        ` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function ensureLocationOption(val) {
        const sel = document.getElementById('pan_location');
        if (!sel || !val) return;
        if (!Array.from(sel.options).some((o) => o.value === val)) {
            const opt = document.createElement('option');
            opt.value = val;
            opt.textContent = val;
            sel.appendChild(opt);
        }
    }

    function openPantryForm(item = null, fromProduct = null) {
        if (!canOperate) return;
        document.getElementById('pantryModalTitle').textContent = item ? 'Modifica articolo dispensa' : 'Nuovo articolo in dispensa';
        document.getElementById('pan_id').value = item ? item.id : 0;
        document.getElementById('pan_product_id').value = item ? (item.product_id || '') : (fromProduct ? (fromProduct.id || '') : '');
        document.getElementById('pan_name').value = item ? item.custom_name : (fromProduct ? fromProduct.name : '');
        const locVal = item ? item.location : (fromProduct ? (fromProduct.default_location || defaultLocation) : (currentLocation || defaultLocation));
        ensureLocationOption(locVal);
        document.getElementById('pan_location').value = locVal;
        document.getElementById('pan_qty').value = item ? item.quantity : 1;
        document.getElementById('pan_unit').value = item ? item.unit : (fromProduct ? (fromProduct.default_unit || 'pz') : 'pz');
        document.getElementById('pan_min').value = item ? item.min_threshold : (fromProduct ? (fromProduct.default_min_threshold ?? 1) : 1);
        document.getElementById('pan_expiry').value = item ? (item.expiry_date || '') : '';
        document.getElementById('pan_opened').value = item ? (item.opened_at || '') : '';
        document.getElementById('pan_auto_reorder').checked = item ? Number(item.auto_reorder) === 1 : true;
        document.getElementById('pan_notes').value = item ? (item.notes || '') : '';
        Domo.openModal('pantryModal');
    }

    const btnQuickLoc = document.getElementById('btnQuickAddPantryLoc');
    if (btnQuickLoc) {
        btnQuickLoc.addEventListener('click', () => {
            Domo.openQuickLookup('pantry_location', document.getElementById('pan_location'), [], (created) => {
                locationsMap[created.label] = created.label;
                const bar = document.getElementById('locationPills');
                if (bar && !bar.querySelector(`[data-loc="${CSS.escape(created.label)}"]`)) {
                    const pill = document.createElement('button');
                    pill.type = 'button';
                    pill.className = 'pill';
                    pill.setAttribute('data-loc', created.label);
                    pill.textContent = created.label;
                    bar.appendChild(pill);
                }
                const locSel = document.getElementById('pantryLocationSelect');
                if (locSel && !Array.from(locSel.options).some((o) => o.value === created.label)) {
                    const opt = document.createElement('option');
                    opt.value = created.label;
                    opt.textContent = created.label;
                    locSel.appendChild(opt);
                }
            });
        });
    }

    document.querySelectorAll('[data-pantry-filter]').forEach((btn) => {
        btn.addEventListener('click', () => {
            currentFilter = btn.getAttribute('data-pantry-filter');
            document.querySelectorAll('[data-pantry-filter]').forEach((b) => b.classList.remove('is-selected'));
            btn.classList.add('is-selected');
            loadPantry();
        });
    });

    const locSelectMobile = document.getElementById('pantryLocationSelect');
    document.getElementById('locationPills').addEventListener('click', (ev) => {
        const pill = ev.target.closest('[data-loc]');
        if (!pill) return;
        currentLocation = pill.getAttribute('data-loc') || '';
        document.querySelectorAll('#locationPills .pill').forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        if (locSelectMobile) locSelectMobile.value = currentLocation;
        loadPantry();
    });
    if (locSelectMobile) {
        locSelectMobile.addEventListener('change', () => {
            currentLocation = locSelectMobile.value || '';
            document.querySelectorAll('#locationPills .pill').forEach((p) => {
                p.classList.toggle('is-active', (p.getAttribute('data-loc') || '') === currentLocation);
            });
            loadPantry();
        });
    }

    const prodSel = document.getElementById('pan_product_id');
    if (prodSel) {
        prodSel.addEventListener('change', () => {
            const opt = prodSel.options[prodSel.selectedIndex];
            if (!opt || !opt.value) return;
            document.getElementById('pan_name').value = opt.getAttribute('data-name') || '';
            document.getElementById('pan_unit').value = opt.getAttribute('data-unit') || 'pz';
            const optLoc = opt.getAttribute('data-loc') || defaultLocation;
            ensureLocationOption(optLoc);
            document.getElementById('pan_location').value = optLoc;
            document.getElementById('pan_min').value = opt.getAttribute('data-min') || 1;
        });
    }

    const btnNew = document.getElementById('btnNewPantry');
    if (btnNew) btnNew.addEventListener('click', () => openPantryForm());

    const btnScan = document.getElementById('btnScanToPantry');
    if (btnScan) {
        btnScan.addEventListener('click', () => {
            if (!window.DomoBarcodeScanner) return;
            window.DomoBarcodeScanner.open({
                onDetected: async (ean) => {
                    try {
                        const res = await Domo.api('api/barcode.php?ean=' + encodeURIComponent(ean));
                        if (res.found && res.product) {
                            Domo.toast(`Trovato: ${res.product.name}`, 'success');
                            openPantryForm(null, res.product);
                        } else {
                            Domo.toast('EAN non trovato: inserisci i dati manualmente.', 'warning');
                            openPantryForm(null, { name: '', default_location: defaultLocation, default_unit: 'pz', default_min_threshold: 1 });
                        }
                    } catch (err) {
                        Domo.toast(err.message, 'danger');
                    }
                },
            });
        });
    }

    const form = document.getElementById('pantryForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fd = new FormData(form);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'save';
            payload.auto_reorder = document.getElementById('pan_auto_reorder').checked ? 1 : 0;
            try {
                const res = await Domo.api('api/pantry.php', { method: 'POST', body: payload });
                Domo.closeModal('pantryModal');
                Domo.toast(
                    res.auto_reordered
                        ? 'Salvato in dispensa e aggiunto automaticamente alla Lista della Spesa!'
                        : 'Dispensa aggiornata.',
                    'success'
                );
                loadPantry();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    wrap.addEventListener('click', async (ev) => {
        const deltaBtn = ev.target.closest('[data-delta]');
        if (deltaBtn) {
            const id = Number(deltaBtn.getAttribute('data-id'));
            const delta = Number(deltaBtn.getAttribute('data-delta'));
            try {
                const res = await Domo.api('api/pantry.php', { method: 'POST', body: { action: 'adjust', id, delta } });
                if (res.auto_reordered) {
                    Domo.toast('Sotto soglia: aggiunto automaticamente alla Lista della Spesa!', 'warning');
                }
                loadPantry();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }

        const finishBtn = ev.target.closest('[data-finish]');
        if (finishBtn) {
            const id = Number(finishBtn.getAttribute('data-finish'));
            try {
                const res = await Domo.api('api/pantry.php', { method: 'POST', body: { action: 'adjust', id, mode: 'finish' } });
                Domo.toast(
                    res.auto_reordered
                        ? 'Segnato terminato e aggiunto alla Lista della Spesa.'
                        : 'Articolo segnato come terminato (0).',
                    'success'
                );
                loadPantry();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }

        const reorderBtn = ev.target.closest('[data-reorder]');
        if (reorderBtn) {
            const id = Number(reorderBtn.getAttribute('data-reorder'));
            try {
                const res = await Domo.api('api/pantry.php', { method: 'POST', body: { action: 'reorder', id } });
                Domo.toast(res.message || 'Aggiornato.', res.added ? 'success' : 'info');
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }

        const editBtn = ev.target.closest('[data-edit]');
        if (editBtn) {
            const item = itemsCache.find((x) => Number(x.id) === Number(editBtn.getAttribute('data-edit')));
            if (item) openPantryForm(item);
            return;
        }

        const delBtn = ev.target.closest('[data-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-del'));
            if (!window.confirm('Eliminare questo lotto dalla dispensa?')) return;
            try {
                await Domo.api('api/pantry.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Articolo rimosso dalla dispensa.', 'success');
                loadPantry();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    let debounce;
    searchInput.addEventListener('input', () => {
        clearTimeout(debounce);
        debounce = setTimeout(loadPantry, 220);
    });

    const btnAiMenu = document.getElementById('btnAiWeeklyMenuPantry');
    if (btnAiMenu) {
        btnAiMenu.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openWeeklyMenu();
        });
    }

    const btnSearchPantry = document.getElementById('btnSearchOnlinePantry');
    if (btnSearchPantry) {
        btnSearchPantry.addEventListener('click', () => {
            if (window.DomoProductSearch) {
                window.DomoProductSearch.open({
                    mode: 'pantry',
                    initialQuery: searchInput.value.trim(),
                    onSelected: (prod) => openPantryForm(null, prod),
                });
            }
        });
    }
    const panNameEl = document.getElementById('pan_name');
    if (panNameEl && window.DomoProductSearch) {
        window.DomoProductSearch.attachInlineSuggest(panNameEl, {
            mode: 'pantry',
            onPickLocal: (prod) => openPantryForm(null, prod),
            onImportedOnline: (prod) => openPantryForm(null, prod),
        });
    }

    loadPantry();
});
</script>
