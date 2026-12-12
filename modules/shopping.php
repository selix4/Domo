<?php
declare(strict_types=1);

/**
 * Domo - Modulo B: Lista della Spesa Condivisa (Mobile-first supermercato).
 */

$canOperate = domo_can_operate('shopping', $currentUser);
$canMovePantry = domo_can_operate('pantry', $currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiEnabled = domo_ai_is_available($currentUser);
$canViewPantry = domo_can_view('pantry', $currentUser);
$categories = domo_default_categories();
$locations = domo_pantry_locations();
$defaultPantryLocation = domo_default_pantry_location();
$categoryLocationMap = domo_category_pantry_location_map();
?>

<div id="shoppingOfflineBanner" class="offline-banner" hidden>
    <span id="shoppingOfflineBannerText">Offline — modifiche in coda</span>
    <button type="button" class="btn btn-primary btn-sm" id="btnSyncOfflineNow" hidden>Sincronizza ora</button>
</div>

<?php if ($canOperate): ?>
<section class="card shop-quick-card">
    <form id="quickAddShoppingForm" class="shopping-add-bar">
        <div class="shop-quick-main">
            <div class="shop-quick-input-wrap">
                <input type="text" id="shopQuickName" name="item_name" placeholder="Cosa serve comprare?" required maxlength="191">
            </div>
            <button type="submit" class="btn btn-primary shop-quick-submit">
                <?= domo_icon('plus') ?> <span class="m-lbl-full">Aggiungi</span><span class="m-lbl-short" aria-hidden="true">Agg.</span>
            </button>
            <button type="button" class="shop-opts-toggle" id="btnShopOptsToggle" aria-expanded="false" aria-controls="shopQuickExtras" title="Quantita, reparto e priorita">
                Opzioni &#9662;
            </button>
        </div>

        <div class="shop-quick-extras" id="shopQuickExtras">
            <input type="number" id="shopQuickQty" name="quantity" step="0.1" min="0.1" value="1" class="input-qty" aria-label="Quantita" placeholder="Qta">
            <input type="text" id="shopQuickUnit" name="unit" value="pz" class="input-unit" aria-label="Unita" maxlength="30" placeholder="Unita">
            <div class="select-with-add shop-cat-wrap">
                <select id="shopQuickCat" name="category" aria-label="Reparto">
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= domo_e($cat) ?>"><?= domo_e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($canManageLookups): ?>
                    <button type="button" class="btn-quick-add" data-quick-lookup="shopping_category" data-target-select="#shopQuickCat" title="Nuovo reparto spesa">+</button>
                <?php endif; ?>
            </div>
            <select id="shopQuickPriority" name="priority" aria-label="Priorita" class="shop-prio-select">
                <option value="normal">Normale</option>
                <option value="high">Urgente</option>
                <option value="low">Bassa</option>
            </select>
        </div>

        <div class="shop-quick-tools">
            <button type="button" class="btn btn-soft shop-tool-btn" id="btnScanToShop" title="Scansiona codice a barre">
                <?= domo_icon('barcode') ?> <span>EAN</span>
            </button>
            <button type="button" class="btn btn-ghost shop-tool-btn" id="btnSearchOnlineShop" title="Cerca per nome o marca nel catalogo e online">
                <span class="m-lbl-full">Cerca online</span><span class="m-lbl-short" aria-hidden="true">Online</span>
            </button>
            <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-ai btn-sm shop-tool-btn" id="btnAiParseShop" title="Inserisci piu articoli da una frase naturale">
                    <span class="m-lbl-full">&#10024; Da testo</span><span class="m-lbl-short" aria-hidden="true">&#10024; Testo</span>
                </button>
                <?php if ($canViewPantry): ?>
                    <button type="button" class="btn btn-ai btn-sm shop-tool-btn" id="btnAiWeeklyMenuShop" title="Menu settimanale anti-spreco da dispensa">
                        <span class="m-lbl-full">&#10024; Menu anti-spreco</span><span class="m-lbl-short" aria-hidden="true">&#10024; Menu</span>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </form>
</section>
<?php endif; ?>

<section class="stack-md" id="shoppingPendingContainer">
    <div class="card"><p class="muted">Caricamento lista della spesa...</p></div>
</section>

<section class="card" id="pantryMovedBanner" hidden>
    <div class="card-header">
        <div>
            <h3>&#128230; Caricati in Dispensa</h3>
            <p class="muted" style="font-size:0.82rem;margin:0.1rem 0 0;">Ubicazione assegnata automaticamente per reparto: clicca sul badge per cambiarla al volo.</p>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" id="btnCloseMovedBanner">Chiudi</button>
    </div>
    <div id="pantryMovedList" class="bc-moved-list"></div>
</section>

<section class="card" id="shoppingPurchasedCard" hidden>
    <div class="card-header">
        <h3>Acquistati (<span id="purchasedCount">0</span>)</h3>
        <?php if ($canOperate): ?>
            <div class="toolbar-group">
                <?php if ($canMovePantry): ?>
                    <button type="button" class="btn btn-primary btn-sm" id="btnMoveAllPantry">
                        <?= domo_icon('box') ?> Sposta tutti in Dispensa
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-ghost btn-sm" id="btnClearPurchased">
                    Pulisci acquistati
                </button>
            </div>
        <?php endif; ?>
    </div>
    <div id="shoppingPurchasedList" class="stack-sm"></div>
</section>

<?php if ($canOperate && $canMovePantry): ?>
<div class="modal-backdrop" id="movePantryModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="movePantryTitle">
        <div class="modal-header">
            <h3 id="movePantryTitle">Sposta in Dispensa</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="movePantryForm" class="stack-md">
            <input type="hidden" id="mp_id" name="id" value="0">
            <p id="mp_label" style="font-weight:600;"></p>
            <div class="form-grid">
                <div class="field">
                    <label for="mp_location">Ubicazione</label>
                    <div class="select-with-add">
                        <select id="mp_location" name="location">
                            <?php foreach ($locations as $k => $label): ?>
                                <option value="<?= domo_e($k) ?>"><?= domo_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($canManageLookups): ?>
                            <button type="button" class="btn-quick-add" data-quick-lookup="pantry_location" data-target-select="#mp_location" title="Nuova ubicazione dispensa">+</button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="field">
                    <label for="mp_expiry">Scadenza (opzionale)</label>
                    <input type="date" id="mp_expiry" name="expiry_date">
                </div>
            </div>
            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Conferma in Dispensa</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const canMovePantry = <?= $canMovePantry ? 'true' : 'false' ?>;
    const defaultPantryLocation = <?= json_encode($defaultPantryLocation, JSON_UNESCAPED_UNICODE) ?>;
    const categoryLocationMap = <?= json_encode($categoryLocationMap, JSON_UNESCAPED_UNICODE) ?>;
    let pantryLocations = <?= json_encode(array_values($locations), JSON_UNESCAPED_UNICODE) ?>;

    const pendingContainer = document.getElementById('shoppingPendingContainer');
    const purchasedCard = document.getElementById('shoppingPurchasedCard');
    const purchasedList = document.getElementById('shoppingPurchasedList');
    const purchasedCount = document.getElementById('purchasedCount');
    const movedBanner = document.getElementById('pantryMovedBanner');
    const movedListEl = document.getElementById('pantryMovedList');

    const shopOptsToggle = document.getElementById('btnShopOptsToggle');
    const shopExtrasEl = document.getElementById('shopQuickExtras');
    if (shopOptsToggle && shopExtrasEl) {
        shopOptsToggle.addEventListener('click', () => {
            const isOpen = shopExtrasEl.classList.toggle('is-open');
            shopOptsToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            shopOptsToggle.innerHTML = isOpen ? 'Opzioni &#9652;' : 'Opzioni &#9662;';
        });
    }

    let pendingItems = [];
    let purchasedItems = [];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtQty(n) {
        const v = Number(n || 0);
        return Number.isInteger(v) ? String(v) : String(v).replace('.', ',');
    }

    async function loadShopping() {
        try {
            const res = await Domo.api('api/shopping.php');
            pendingItems = res.pending || [];
            purchasedItems = res.purchased || [];
            if (Array.isArray(res.pantry_locations) && res.pantry_locations.length) {
                pantryLocations = res.pantry_locations;
            }
            if (window.DomoOffline) {
                window.DomoOffline.saveShoppingSnapshot({ pending: pendingItems, purchased: purchasedItems });
            }
            render();
        } catch (err) {
            if (window.DomoOffline && window.DomoOffline.isLikelyNetworkError(err)) {
                const snap = window.DomoOffline.loadShoppingSnapshot();
                pendingItems = snap.pending || [];
                purchasedItems = snap.purchased || [];
                render();
                window.DomoOffline.updateBadges();
            } else {
                Domo.toast(err.message, 'danger');
            }
        }
    }

    function render() {
        if (!pendingItems.length) {
            pendingContainer.innerHTML = `
                <section class="card empty-state">
                    <h3>Lista della spesa completata!</h3>
                    <p class="muted">Non ci sono articoli in sospeso da acquistare.</p>
                </section>
            `;
        } else {
            const groups = {};
            pendingItems.forEach((it) => {
                const cat = it.category || 'Altro';
                if (!groups[cat]) groups[cat] = [];
                groups[cat].push(it);
            });

            pendingContainer.innerHTML = Object.keys(groups).sort().map((cat) => {
                const rows = groups[cat].map((it) => `
                    <div class="shop-row">
                        <button type="button" class="shop-check" data-toggle="${it.id}" ${canOperate ? '' : 'disabled'} aria-label="Segna acquistato">
                            <span class="check-circle"></span>
                        </button>
                        <div class="shop-body" ${canOperate ? `data-toggle="${it.id}"` : ''}>
                            <div style="display:flex;align-items:center;gap:0.4rem;flex-wrap:wrap;">
                                <strong>${esc(it.item_name)}</strong>
                                <span class="badge ${it.priority === 'high' ? 'badge-danger' : 'badge-neutral'}">
                                    ${fmtQty(it.quantity)} ${esc(it.unit)}
                                </span>
                                ${it.source_type === 'auto_threshold' ? '<span class="badge badge-warning">Auto-soglia</span>' : ''}
                                ${it.source_type === 'pet_supply' ? '<span class="badge badge-info">Animali</span>' : ''}
                            </div>
                            <small class="muted">
                                Aggiunto da ${esc(it.added_by_name || 'Casa')}
                                ${it.notes ? ' · ' + esc(it.notes) : ''}
                            </small>
                        </div>
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-del="${it.id}" aria-label="Rimuovi">&times;</button>` : ''}
                    </div>
                `).join('');

                return `
                    <section class="card">
                        <div class="card-header">
                            <h3>${esc(cat)}</h3>
                            <span class="badge badge-primary">${groups[cat].length}</span>
                        </div>
                        <div class="stack-sm">${rows}</div>
                    </section>
                `;
            }).join('');
        }

        purchasedCount.textContent = purchasedItems.length;
        purchasedCard.hidden = purchasedItems.length === 0;
        if (purchasedItems.length) {
            purchasedList.innerHTML = purchasedItems.map((it) => {
                const targetLoc = it.resolved_location || it.product_default_location || categoryLocationMap[it.category] || defaultPantryLocation;
                return `
                <div class="shop-row is-done">
                    <button type="button" class="shop-check is-checked" data-toggle="${it.id}" ${canOperate ? '' : 'disabled'} aria-label="Rimetti in lista">
                        <span class="check-circle">&#10003;</span>
                    </button>
                    <div class="shop-body">
                        <div style="display:flex;align-items:center;gap:0.4rem;flex-wrap:wrap;">
                            <strong>${esc(it.item_name)}</strong>
                            ${canMovePantry ? `<button type="button" class="bc-loc-pill-btn" data-move="${it.id}" title="Destinazione automatica in Dispensa (clicca per cambiare)">&#128230; ${esc(targetLoc)}</button>` : ''}
                        </div>
                        <small class="muted">
                            ${fmtQty(it.quantity)} ${esc(it.unit)} · Acquistato da ${esc(it.purchased_by_name || 'Casa')}
                        </small>
                    </div>
                    ${canOperate ? `
                        <div class="toolbar-group">
                            ${canMovePantry ? `<button type="button" class="btn btn-soft btn-sm" data-move="${it.id}">In Dispensa</button>` : ''}
                            <button type="button" class="btn btn-ghost btn-sm" data-del="${it.id}">&times;</button>
                        </div>
                    ` : ''}
                </div>
                `;
            }).join('');
        }
    }

    const addForm = document.getElementById('quickAddShoppingForm');
    if (addForm) {
        addForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fd = new FormData(addForm);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'add';
            try {
                await Domo.api('api/shopping.php', { method: 'POST', body: payload });
                document.getElementById('shopQuickName').value = '';
                document.getElementById('shopQuickQty').value = '1';
                document.getElementById('shopQuickName').focus();
                loadShopping();
            } catch (err) {
                if (window.DomoOffline && window.DomoOffline.isLikelyNetworkError(err)) {
                    const tempId = 'temp_' + Date.now();
                    const localItem = {
                        id: tempId,
                        item_name: payload.item_name,
                        category: payload.category || 'Altro',
                        quantity: Number(payload.quantity || 1),
                        unit: payload.unit || 'pz',
                        priority: payload.priority || 'normal',
                        status: 'pending',
                        source_type: 'manual',
                        added_by_name: 'Offline (in coda)',
                    };
                    pendingItems.unshift(localItem);
                    window.DomoOffline.saveShoppingSnapshot({ pending: pendingItems, purchased: purchasedItems });
                    window.DomoOffline.enqueueShoppingAction({ temp_id: tempId, payload });
                    document.getElementById('shopQuickName').value = '';
                    document.getElementById('shopQuickQty').value = '1';
                    render();
                    Domo.toast('Salvato in coda offline: verra sincronizzato al ritorno della rete.', 'warning');
                } else {
                    Domo.toast(err.message, 'danger');
                }
            }
        });
    }

    function showMovedSummary(movedItems) {
        if (!movedBanner || !movedListEl || !Array.isArray(movedItems) || !movedItems.length) return;
        movedListEl.innerHTML = movedItems.map((m) => {
            const opts = pantryLocations.slice();
            if (m.location && !opts.includes(m.location)) opts.push(m.location);
            return `
                <div class="bc-moved-item">
                    <div class="bc-moved-item-main">
                        <strong>${esc(m.item_name)}</strong>
                        <small class="muted">${fmtQty(m.quantity)} ${esc(m.unit)}</small>
                    </div>
                    <label class="bc-loc-chip" title="Clicca per cambiare ubicazione in Dispensa">
                        <span>&#128230;</span>
                        <select data-moved-reloc="${m.pantry_item_id}" aria-label="Ubicazione di ${esc(m.item_name)}">
                            ${opts.map((l) => `<option value="${esc(l)}"${l === m.location ? ' selected' : ''}>${esc(l)}</option>`).join('')}
                        </select>
                    </label>
                </div>
            `;
        }).join('');
        movedBanner.hidden = false;
    }

    const btnCloseMoved = document.getElementById('btnCloseMovedBanner');
    if (btnCloseMoved && movedBanner) {
        btnCloseMoved.addEventListener('click', () => { movedBanner.hidden = true; });
    }
    if (movedListEl) {
        movedListEl.addEventListener('change', async (ev) => {
            const sel = ev.target.closest('[data-moved-reloc]');
            if (!sel) return;
            const id = Number(sel.getAttribute('data-moved-reloc'));
            const newLoc = sel.value;
            sel.disabled = true;
            try {
                const res = await Domo.api('api/pantry.php', {
                    method: 'POST',
                    body: { action: 'change_location', id, location: newLoc },
                });
                Domo.toast(res.message || `Spostato in ${newLoc}.`, 'success');
            } catch (err) {
                Domo.toast(err.message || 'Errore cambio ubicazione.', 'danger');
            } finally {
                sel.disabled = false;
            }
        });
    }

    const btnScan = document.getElementById('btnScanToShop');
    if (btnScan) {
        btnScan.addEventListener('click', () => {
            if (!window.DomoBarcodeScanner) return;
            window.DomoBarcodeScanner.open({
                mode: 'cashier',
                defaultTarget: 'shopping',
                canShopping: canOperate,
                canPantry: canMovePantry,
                locations: pantryLocations,
                categoryLocationMap,
                onItemCommitted: () => loadShopping(),
            });
        });
    }

    async function handleListClick(ev) {
        const toggleEl = ev.target.closest('[data-toggle]');
        if (toggleEl && canOperate) {
            const rawId = toggleEl.getAttribute('data-toggle');
            const id = String(rawId).startsWith('temp_') ? rawId : Number(rawId);
            const applyLocalToggle = () => {
                let idx = pendingItems.findIndex((x) => String(x.id) === String(id));
                if (idx >= 0) {
                    const [it] = pendingItems.splice(idx, 1);
                    it.status = 'purchased';
                    it.purchased_by_name = 'Offline (in coda)';
                    purchasedItems.unshift(it);
                } else {
                    idx = purchasedItems.findIndex((x) => String(x.id) === String(id));
                    if (idx >= 0) {
                        const [it] = purchasedItems.splice(idx, 1);
                        it.status = 'pending';
                        pendingItems.unshift(it);
                    }
                }
                if (window.DomoOffline) {
                    window.DomoOffline.saveShoppingSnapshot({ pending: pendingItems, purchased: purchasedItems });
                }
                render();
            };

            if (!navigator.onLine || String(id).startsWith('temp_')) {
                applyLocalToggle();
                if (window.DomoOffline) {
                    window.DomoOffline.enqueueShoppingAction({ payload: { action: 'toggle', id } });
                }
                return;
            }

            try {
                await Domo.api('api/shopping.php', { method: 'POST', body: { action: 'toggle', id } });
                loadShopping();
            } catch (err) {
                if (window.DomoOffline && window.DomoOffline.isLikelyNetworkError(err)) {
                    applyLocalToggle();
                    window.DomoOffline.enqueueShoppingAction({ payload: { action: 'toggle', id } });
                } else {
                    Domo.toast(err.message, 'danger');
                }
            }
            return;
        }

        const moveEl = ev.target.closest('[data-move]');
        if (moveEl && canMovePantry) {
            const id = Number(moveEl.getAttribute('data-move'));
            const item = purchasedItems.find((x) => Number(x.id) === id);
            if (!item) return;
            document.getElementById('mp_id').value = item.id;
            document.getElementById('mp_label').textContent = `${item.item_name} (${fmtQty(item.quantity)} ${item.unit})`;
            const mpLoc = document.getElementById('mp_location');
            const defaultLoc = item.resolved_location || item.product_default_location || categoryLocationMap[item.category] || defaultPantryLocation;
            if (!Array.from(mpLoc.options).some((o) => o.value === defaultLoc)) {
                const o = document.createElement('option');
                o.value = defaultLoc;
                o.textContent = defaultLoc;
                mpLoc.appendChild(o);
            }
            mpLoc.value = defaultLoc;
            document.getElementById('mp_expiry').value = '';
            Domo.openModal('movePantryModal');
            return;
        }

        const delEl = ev.target.closest('[data-del]');
        if (delEl && canOperate) {
            const id = Number(delEl.getAttribute('data-del'));
            try {
                await Domo.api('api/shopping.php', { method: 'POST', body: { action: 'delete', id } });
                loadShopping();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    }

    pendingContainer.addEventListener('click', handleListClick);
    purchasedList.addEventListener('click', handleListClick);

    const mpForm = document.getElementById('movePantryForm');
    if (mpForm) {
        mpForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fd = new FormData(mpForm);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'move_to_pantry';
            try {
                const res = await Domo.api('api/shopping.php', { method: 'POST', body: payload });
                Domo.closeModal('movePantryModal');
                Domo.toast(`Articolo spostato in Dispensa (📦 ${res.location || payload.location})!`, 'success');
                if (Array.isArray(res.moved_items) && res.moved_items.length) {
                    showMovedSummary(res.moved_items);
                }
                loadShopping();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    const btnMoveAll = document.getElementById('btnMoveAllPantry');
    if (btnMoveAll) {
        btnMoveAll.addEventListener('click', async () => {
            if (!window.confirm('Spostare tutti gli articoli acquistati in Dispensa?')) return;
            try {
                const res = await Domo.api('api/shopping.php', { method: 'POST', body: { action: 'move_to_pantry' } });
                Domo.toast(`${res.moved || 0} articoli spostati in Dispensa.`, 'success');
                if (Array.isArray(res.moved_items) && res.moved_items.length) {
                    showMovedSummary(res.moved_items);
                }
                loadShopping();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    const btnClear = document.getElementById('btnClearPurchased');
    if (btnClear) {
        btnClear.addEventListener('click', async () => {
            if (!window.confirm('Rimuovere dalla vista tutti gli articoli gia acquistati?')) return;
            try {
                await Domo.api('api/shopping.php', { method: 'POST', body: { action: 'clear_purchased' } });
                Domo.toast('Elenco acquistati ripulito.', 'success');
                loadShopping();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    }

    const btnAiParse = document.getElementById('btnAiParseShop');
    if (btnAiParse) {
        btnAiParse.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openShoppingParser(() => loadShopping());
        });
    }
    const btnAiMenu = document.getElementById('btnAiWeeklyMenuShop');
    if (btnAiMenu) {
        btnAiMenu.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openWeeklyMenu(() => loadShopping());
        });
    }

    const btnSyncNow = document.getElementById('btnSyncOfflineNow');
    if (btnSyncNow) {
        btnSyncNow.addEventListener('click', () => {
            if (window.DomoOffline) window.DomoOffline.syncQueue(false);
        });
    }
    window.addEventListener('domo:offline-synced', () => loadShopping());

    const btnSearchOnline = document.getElementById('btnSearchOnlineShop');
    if (btnSearchOnline) {
        btnSearchOnline.addEventListener('click', () => {
            if (window.DomoProductSearch) {
                window.DomoProductSearch.open({
                    mode: 'shopping',
                    initialQuery: (document.getElementById('shopQuickName') || {}).value || '',
                    onSelected: () => loadShopping(),
                });
            }
        });
    }
    const quickNameEl = document.getElementById('shopQuickName');
    if (quickNameEl && window.DomoProductSearch) {
        window.DomoProductSearch.attachInlineSuggest(quickNameEl, {
            mode: 'shopping',
            onPickLocal: (prod) => {
                quickNameEl.value = prod.name;
                const catSel = document.getElementById('shopQuickCat');
                if (catSel && prod.category) {
                    if (!Array.from(catSel.options).some((o) => o.value === prod.category)) {
                        const o = document.createElement('option');
                        o.value = prod.category;
                        o.textContent = prod.category;
                        catSel.appendChild(o);
                    }
                    catSel.value = prod.category;
                }
                const unitEl = document.getElementById('shopQuickUnit');
                if (unitEl && prod.default_unit) unitEl.value = prod.default_unit;
            },
            onImportedOnline: () => {
                quickNameEl.value = '';
                loadShopping();
            },
        });
    }

    loadShopping();
});
</script>
