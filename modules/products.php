<?php
declare(strict_types=1);

/**
 * Domo - Modulo A: Catalogo Prodotti Privato + Scanner Codici a Barre (EAN).
 */

$canOperate = domo_can_operate('products', $currentUser);
$canAddShopping = domo_can_operate('shopping', $currentUser);
$canAddPantry = domo_can_operate('pantry', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$categories = domo_default_categories();
$locations = domo_pantry_locations();
$defaultCategory = domo_lookup_default_label('shopping_category', 'Altro');
$defaultLocation = domo_default_pantry_location();
$categoryLocationMap = domo_category_pantry_location_map();
?>

<section class="card">
    <div class="toolbar">
        <div class="toolbar-group">
            <button type="button" class="btn btn-primary" id="btnScanProduct">
                <?= domo_icon('barcode') ?> Scansiona EAN
            </button>
            <button type="button" class="btn btn-soft" id="btnSearchProductOnline">
                Cerca per nome / marca
            </button>
            <form id="eanQuickForm" class="toolbar-group">
                <input type="text" id="eanQuickInput" inputmode="numeric" placeholder="Cerca codice EAN..."
                       class="input-inline">
                <button type="submit" class="btn btn-soft">Lookup EAN</button>
            </form>
        </div>
        <?php if ($canOperate): ?>
            <button type="button" class="btn btn-ghost" id="btnNewProduct">
                <?= domo_icon('plus') ?> Nuovo manuale
            </button>
        <?php endif; ?>
    </div>

    <div id="lookupResultBox" class="lookup-result" hidden></div>
</section>

<section class="card">
    <div class="card-header">
        <h3>Catalogo privato</h3>
        <div class="toolbar-group">
            <input type="search" id="prodSearch" placeholder="Filtra nome, marca, EAN..." class="input-inline">
            <select id="prodCategoryFilter" class="select-inline">
                <option value="">Tutte le categorie</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= domo_e($cat) ?>"><?= domo_e($cat) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="prodFoodFilter" class="select-inline">
                <option value="">Tutti</option>
                <option value="1">Alimentari</option>
                <option value="0">Non alimentari / Casa / Animali</option>
            </select>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Prodotto</th>
                    <th>EAN</th>
                    <th>Categoria</th>
                    <th>Default</th>
                    <th>Origine</th>
                    <th style="text-align:right;">Azioni</th>
                </tr>
            </thead>
            <tbody id="productsTableBody">
                <tr><td colspan="6" class="muted">Caricamento catalogo...</td></tr>
            </tbody>
        </table>
    </div>
</section>

<?php if ($canOperate): ?>
<div class="modal-backdrop" id="productModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="productModalTitle">
        <div class="modal-header">
            <h3 id="productModalTitle">Prodotto</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="productForm" class="stack-md">
            <input type="hidden" name="id" id="pf_id" value="0">
            <div class="form-grid">
                <div class="field">
                    <label for="pf_name">Nome prodotto *</label>
                    <input type="text" id="pf_name" name="name" required maxlength="191">
                </div>
                <div class="field">
                    <label for="pf_brand">Marca</label>
                    <input type="text" id="pf_brand" name="brand" maxlength="120">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pf_ean">Codice EAN (opzionale)</label>
                    <input type="text" id="pf_ean" name="ean" inputmode="numeric" maxlength="32">
                </div>
                <div class="field">
                    <label for="pf_category">Categoria / Reparto</label>
                    <div class="select-with-add">
                        <select id="pf_category" name="category">
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= domo_e($cat) ?>"><?= domo_e($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="shopping_category" data-target-select="#pf_category" data-sync-selects="#prodCategoryFilter" title="Nuovo reparto / categoria">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pf_is_food">Tipologia</label>
                    <select id="pf_is_food" name="is_food">
                        <option value="1">Alimentare</option>
                        <option value="0">Non alimentare (Casa / Animali / Igiene)</option>
                    </select>
                </div>
                <div class="field">
                    <label for="pf_location">Ubicazione predefinita</label>
                    <div class="select-with-add">
                        <select id="pf_location" name="default_location">
                            <?php foreach ($locations as $k => $label): ?>
                                <option value="<?= domo_e($k) ?>"><?= domo_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="pantry_location" data-target-select="#pf_location" title="Nuova ubicazione dispensa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="pf_unit">Unita di misura</label>
                    <input type="text" id="pf_unit" name="default_unit" value="pz" maxlength="30">
                </div>
                <div class="field">
                    <label for="pf_threshold">Soglia minima predefinita</label>
                    <input type="number" id="pf_threshold" name="default_min_threshold" step="0.1" min="0" value="1">
                </div>
            </div>

            <div class="field">
                <label for="pf_notes">Note</label>
                <textarea id="pf_notes" name="notes" placeholder="Formato, formato preferito, negozio..."></textarea>
            </div>

            <div class="toolbar" style="justify-content:space-between;">
                <div>
                    <?php if ($aiEnabled): ?>
                        <button type="button" class="btn btn-ai btn-sm" id="btnAiNormalizeProd">&#10024; Normalizza con AI</button>
                    <?php endif; ?>
                </div>
                <div class="toolbar-group">
                    <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                    <button type="submit" class="btn btn-primary">Salva nel catalogo</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const canAddShopping = <?= $canAddShopping ? 'true' : 'false' ?>;
    const canAddPantry = <?= $canAddPantry ? 'true' : 'false' ?>;
    const defaultCategory = <?= json_encode($defaultCategory, JSON_UNESCAPED_UNICODE) ?>;
    const defaultLocation = <?= json_encode($defaultLocation, JSON_UNESCAPED_UNICODE) ?>;
    const pantryLocationsList = <?= json_encode(array_values($locations), JSON_UNESCAPED_UNICODE) ?>;
    const categoryLocationMap = <?= json_encode($categoryLocationMap, JSON_UNESCAPED_UNICODE) ?>;

    const tbody = document.getElementById('productsTableBody');
    const searchInput = document.getElementById('prodSearch');
    const catFilter = document.getElementById('prodCategoryFilter');
    const foodFilter = document.getElementById('prodFoodFilter');
    const lookupBox = document.getElementById('lookupResultBox');
    let productsCache = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function sourceBadge(src) {
        const map = {
            local: ['Locale', 'badge-success'],
            manual: ['Manuale', 'badge-neutral'],
            openfoodfacts: ['OpenFoodFacts', 'badge-primary'],
            openproductsfacts: ['OpenProductsFacts', 'badge-info'],
            upcitemdb: ['UPCitemdb', 'badge-warning'],
        };
        const pair = map[src] || [src || 'Manuale', 'badge-neutral'];
        return `<span class="badge ${pair[1]}">${esc(pair[0])}</span>`;
    }

    async function loadProducts() {
        const params = new URLSearchParams();
        if (searchInput.value.trim()) params.set('q', searchInput.value.trim());
        if (catFilter.value) params.set('category', catFilter.value);
        if (foodFilter.value !== '') params.set('is_food', foodFilter.value);

        try {
            const res = await Domo.api('api/barcode.php?' + params.toString());
            productsCache = res.items || [];
            renderTable();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderTable() {
        if (!productsCache.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="muted">Nessun prodotto trovato nel catalogo privato.</td></tr>';
            return;
        }
        tbody.innerHTML = productsCache.map((p) => {
            const actions = [];
            if (canAddShopping) {
                actions.push(`<button type="button" class="btn btn-soft btn-sm" data-to-shop="${p.id}">+ Spesa</button>`);
            }
            if (canAddPantry) {
                actions.push(`<button type="button" class="btn btn-ghost btn-sm" data-to-pantry="${p.id}">+ Dispensa</button>`);
            }
            if (canOperate) {
                actions.push(`<button type="button" class="btn btn-ghost btn-sm" data-edit="${p.id}">Modifica</button>`);
                actions.push(`<button type="button" class="btn btn-danger btn-sm" data-del="${p.id}">Elimina</button>`);
            }
            return `
                <tr>
                    <td>
                        <strong>${esc(p.name)}</strong>
                        ${p.brand ? `<div class="muted" style="font-size:0.82rem;">${esc(p.brand)}</div>` : ''}
                    </td>
                    <td><code>${esc(p.ean || '—')}</code></td>
                    <td>
                        <span class="badge badge-neutral">${esc(p.category)}</span>
                        <span class="badge ${Number(p.is_food) === 1 ? 'badge-success' : 'badge-info'}">
                            ${Number(p.is_food) === 1 ? 'Alimentare' : 'Casa/Altro'}
                        </span>
                    </td>
                    <td>
                        <small class="muted">${esc(p.default_location)} · soglia ${esc(p.default_min_threshold)} ${esc(p.default_unit)}</small>
                    </td>
                    <td>${sourceBadge(p.lookup_source)}</td>
                    <td style="text-align:right;white-space:nowrap;">
                        <div class="toolbar-group" style="justify-content:flex-end;">${actions.join('')}</div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function ensureSelectValue(selId, val) {
        const sel = document.getElementById(selId);
        if (!sel || !val) return;
        if (!Array.from(sel.options).some((o) => o.value === val)) {
            const o = document.createElement('option');
            o.value = val;
            o.textContent = val;
            sel.appendChild(o);
        }
        sel.value = val;
    }

    function openProductForm(prod = null, prefillEan = '') {
        if (!canOperate) return;
        document.getElementById('productModalTitle').textContent = prod ? 'Modifica prodotto' : 'Nuovo prodotto nel catalogo';
        document.getElementById('pf_id').value = prod ? prod.id : 0;
        document.getElementById('pf_name').value = prod ? prod.name : '';
        document.getElementById('pf_brand').value = prod ? (prod.brand || '') : '';
        document.getElementById('pf_ean').value = prod ? (prod.ean || '') : prefillEan;
        const initCat = prod ? (prod.category || defaultCategory) : defaultCategory;
        ensureSelectValue('pf_category', initCat);
        document.getElementById('pf_is_food').value = prod ? String(prod.is_food) : '1';
        const initLoc = prod
            ? (prod.default_location || categoryLocationMap[initCat] || defaultLocation)
            : (categoryLocationMap[initCat] || defaultLocation);
        ensureSelectValue('pf_location', initLoc);
        document.getElementById('pf_unit').value = prod ? (prod.default_unit || 'pz') : 'pz';
        document.getElementById('pf_threshold').value = prod ? prod.default_min_threshold : 1;
        document.getElementById('pf_notes').value = prod ? (prod.notes || '') : '';
        Domo.openModal('productModal');
    }

    const pfCatEl = document.getElementById('pf_category');
    if (pfCatEl) {
        pfCatEl.addEventListener('change', () => {
            if (Number(document.getElementById('pf_id')?.value || 0) === 0) {
                const mapped = categoryLocationMap[pfCatEl.value] || defaultLocation;
                ensureSelectValue('pf_location', mapped);
            }
        });
    }

    async function runLookup(ean) {
        const clean = String(ean || '').replace(/\D+/g, '');
        if (clean.length < 6) {
            Domo.toast('Inserisci un codice EAN valido (minimo 6 cifre).', 'warning');
            return;
        }
        lookupBox.hidden = false;
        lookupBox.innerHTML = `<p class="muted">Ricerca EAN <code>${esc(clean)}</code> nel catalogo locale e sui database esterni...</p>`;

        try {
            const res = await Domo.api('api/barcode.php?ean=' + encodeURIComponent(clean));
            if (res.found && res.product) {
                const p = res.product;
                const savedMsg = res.saved_automatically
                    ? '<span class="badge badge-success">Salvato automaticamente nel catalogo privato</span>'
                    : '<span class="badge badge-primary">Trovato nel catalogo privato</span>';

                lookupBox.innerHTML = `
                    <div class="toolbar">
                        <div>
                            <strong>${esc(p.name)}</strong> ${p.brand ? '· ' + esc(p.brand) : ''}
                            <div style="margin-top:0.3rem;display:flex;gap:0.4rem;flex-wrap:wrap;">
                                <code>${esc(p.ean)}</code>
                                <span class="badge badge-neutral">${esc(p.category)}</span>
                                <span class="badge badge-info">&#128230; ${esc(res.resolved_location || p.default_location || defaultLocation)}</span>
                                ${sourceBadge(res.source)}
                                ${savedMsg}
                            </div>
                        </div>
                        <div class="toolbar-group">
                            ${canAddShopping && p.id ? `<button type="button" class="btn btn-primary btn-sm" id="luAddShop">+ Lista Spesa</button>` : ''}
                            ${canAddPantry && p.id ? `<button type="button" class="btn btn-soft btn-sm" id="luAddPantry">+ In Dispensa</button>` : ''}
                            ${canOperate && p.id ? `<button type="button" class="btn btn-ghost btn-sm" id="luEdit">Modifica</button>` : ''}
                        </div>
                    </div>
                `;

                const btnShop = document.getElementById('luAddShop');
                if (btnShop) btnShop.addEventListener('click', () => quickAddToShopping(p));
                const btnPan = document.getElementById('luAddPantry');
                if (btnPan) btnPan.addEventListener('click', () => quickAddToPantry(p));
                const btnEd = document.getElementById('luEdit');
                if (btnEd) btnEd.addEventListener('click', () => openProductForm(p));

                if (res.saved_automatically) {
                    loadProducts();
                }
            } else {
                lookupBox.innerHTML = `
                    <div class="toolbar">
                        <div>
                            <strong>EAN <code>${esc(clean)}</code> non trovato</strong>
                            <p class="muted" style="font-size:0.86rem;">${esc(res.message || 'Puoi registrarlo ora nel catalogo privato.')}</p>
                        </div>
                        ${canOperate ? `<button type="button" class="btn btn-primary btn-sm" id="luCreateManual">Crea prodotto con questo EAN</button>` : ''}
                    </div>
                `;
                const btnNew = document.getElementById('luCreateManual');
                if (btnNew) btnNew.addEventListener('click', () => openProductForm(null, clean));
            }
        } catch (err) {
            lookupBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    async function quickAddToShopping(p) {
        try {
            await Domo.api('api/shopping.php', {
                method: 'POST',
                body: { action: 'add', product_id: p.id, source_type: 'barcode', quantity: 1 },
            });
            Domo.toast(`"${p.name}" aggiunto alla Lista della Spesa.`, 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    async function quickAddToPantry(p) {
        const targetLoc = p.resolved_location || (p.default_location && p.default_location.toLowerCase() !== 'dispensa' ? p.default_location : '') || categoryLocationMap[p.category] || defaultLocation;
        try {
            const res = await Domo.api('api/pantry.php', {
                method: 'POST',
                body: {
                    action: 'cashier_scan_add',
                    product_id: p.id,
                    custom_name: p.name,
                    category: p.category || '',
                    is_food: p.is_food ?? 1,
                    location: targetLoc,
                    quantity: 1,
                    unit: p.default_unit || 'pz',
                    min_threshold: p.default_min_threshold ?? 1,
                },
            });
            Domo.toast(`"${p.name}" caricato in Dispensa (📦 ${res.location || targetLoc}).`, 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function openCashierScanner() {
        if (!window.DomoBarcodeScanner) return;
        if (canAddShopping || canAddPantry) {
            window.DomoBarcodeScanner.open({
                mode: 'cashier',
                defaultTarget: canAddPantry ? 'pantry' : 'shopping',
                canShopping: canAddShopping,
                canPantry: canAddPantry,
                locations: pantryLocationsList,
                categoryLocationMap,
                onItemCommitted: () => loadProducts(),
            });
        } else {
            window.DomoBarcodeScanner.open({ onDetected: (ean) => runLookup(ean) });
        }
    }

    document.getElementById('btnScanProduct').addEventListener('click', openCashierScanner);

    document.getElementById('eanQuickForm').addEventListener('submit', (ev) => {
        ev.preventDefault();
        const inp = document.getElementById('eanQuickInput');
        runLookup(inp.value);
    });

    const btnNew = document.getElementById('btnNewProduct');
    if (btnNew) btnNew.addEventListener('click', () => openProductForm(null, ''));

    const form = document.getElementById('productForm');
    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fd = new FormData(form);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'save';
            try {
                await Domo.api('api/barcode.php', { method: 'POST', body: payload });
                Domo.closeModal('productModal');
                Domo.toast('Prodotto salvato nel catalogo privato.', 'success');
                loadProducts();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    tbody.addEventListener('click', async (ev) => {
        const btnShop = ev.target.closest('[data-to-shop]');
        if (btnShop) {
            const p = productsCache.find((x) => Number(x.id) === Number(btnShop.getAttribute('data-to-shop')));
            if (p) quickAddToShopping(p);
            return;
        }
        const btnPan = ev.target.closest('[data-to-pantry]');
        if (btnPan) {
            const p = productsCache.find((x) => Number(x.id) === Number(btnPan.getAttribute('data-to-pantry')));
            if (p) quickAddToPantry(p);
            return;
        }
        const btnEd = ev.target.closest('[data-edit]');
        if (btnEd) {
            const p = productsCache.find((x) => Number(x.id) === Number(btnEd.getAttribute('data-edit')));
            if (p) openProductForm(p);
            return;
        }
        const btnDel = ev.target.closest('[data-del]');
        if (btnDel) {
            const id = Number(btnDel.getAttribute('data-del'));
            if (!window.confirm('Eliminare questo prodotto dal catalogo privato?')) return;
            try {
                await Domo.api('api/barcode.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Prodotto eliminato.', 'success');
                loadProducts();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    let debounce;
    searchInput.addEventListener('input', () => {
        clearTimeout(debounce);
        debounce = setTimeout(loadProducts, 220);
    });
    catFilter.addEventListener('change', loadProducts);
    foodFilter.addEventListener('change', loadProducts);

    const btnAiNorm = document.getElementById('btnAiNormalizeProd');
    if (btnAiNorm) {
        btnAiNorm.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.normalizeProductForm(btnAiNorm);
        });
    }

    const btnSearchOnlineProd = document.getElementById('btnSearchProductOnline');
    if (btnSearchOnlineProd) {
        btnSearchOnlineProd.addEventListener('click', () => {
            if (window.DomoProductSearch) {
                window.DomoProductSearch.open({
                    mode: 'catalog',
                    initialQuery: searchInput.value.trim(),
                    onSelected: (prod) => {
                        loadProducts();
                        if (canOperate && prod) openProductForm(prod);
                    },
                });
            }
        });
    }

    loadProducts();

    // Se aperto dal pulsante centrale Barcode della bottom-bar mobile (?scan=1)
    if (new URLSearchParams(window.location.search).get('scan') === '1') {
        window.setTimeout(() => {
            openCashierScanner();
        }, 180);
    }
});
</script>
