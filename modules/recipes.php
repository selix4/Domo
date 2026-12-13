<?php
declare(strict_types=1);

/**
 * Domo - Modulo Ricettario & Pianificatore Pasti (Collegato a Dispensa, Spesa e Menu AI).
 */

$pdo = domo_db();
domo_ensure_recipes_schema($pdo);

$canOperate = domo_can_operate('recipes', $currentUser);
$canOpShopping = domo_can_operate('shopping', $currentUser);
$canOpPantry = domo_can_operate('pantry', $currentUser);
$canViewPantry = domo_can_view('pantry', $currentUser);
$aiEnabled = domo_ai_is_available($currentUser);

$courses = domo_recipe_courses();
$mealSlots = domo_meal_slots();
$shopCategories = domo_default_categories();
$pantryItems = $canViewPantry
    ? $pdo->query('SELECT id, custom_name, quantity, unit, location FROM pantry_items ORDER BY custom_name ASC LIMIT 300')->fetchAll()
    : [];
$productsList = domo_can_view('products', $currentUser)
    ? $pdo->query('SELECT id, name, category, default_unit FROM products WHERE is_archived = 0 ORDER BY name ASC LIMIT 300')->fetchAll()
    : [];
?>

<section class="card mod-shell-card rec-shell-card">
    <div class="mod-header">
        <div class="mod-header-title">
            <span class="ops-card-icon mod-recipes"><?= domo_icon('utensils') ?></span>
            <div>
                <h2>Ricettario &amp; Pasti</h2>
            </div>
        </div>
        <div class="mod-header-actions">
            <?php if ($aiEnabled && $canViewPantry): ?>
                <button type="button" class="btn btn-ai btn-sm" id="btnRecipesAiMenu">
                    &#10024; Menu anti-spreco AI
                </button>
            <?php endif; ?>
            <?php if ($canOperate): ?>
                <button type="button" class="btn btn-soft btn-sm" id="btnNewMealPlan">
                    <?= domo_icon('calendar') ?> + Pianifica pasto
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="btnNewRecipe">
                    <?= domo_icon('plus') ?> Nuova ricetta
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Switcher 2 schede: Ricettario / Piano Pasti Settimanale -->
    <div class="rec-tabs-row">
        <div class="pill-bar" id="recMainTabs" role="tablist">
            <button type="button" class="pill is-active" data-rec-tab="book" role="tab" aria-selected="true">
                &#128214; Ricettario <span class="badge badge-neutral" id="recTabCountBook" style="margin-left:0.25rem;">0</span>
            </button>
            <button type="button" class="pill" data-rec-tab="plan" role="tab" aria-selected="false">
                &#128197; Piano Pasti <span class="badge badge-neutral" id="recTabCountPlan" style="margin-left:0.25rem;">0</span>
            </button>
        </div>
        <span class="pc-summary-pill" id="recReadySummary" hidden></span>
    </div>

    <!-- ====================================================================
         TAB 1: ARCHIVIO RICETTE + VERIFICA DISPENSA
         ==================================================================== -->
    <div id="recBookView">
        <div class="mod-filterbar" style="margin-bottom:0.8rem;">
            <div class="pill-bar" id="recStatusPills">
                <button type="button" class="pill is-active" data-rec-filter="all">Tutte</button>
                <button type="button" class="pill" data-rec-filter="ready">&#10003; Pronte in Dispensa</button>
                <button type="button" class="pill" data-rec-filter="favorites">&#9733; Preferite</button>
            </div>
            <div class="mod-filterbar-selects">
                <select id="recCourseFilter" class="select-inline" aria-label="Filtra per portata">
                    <option value="">Tutte le portate</option>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= domo_e($c) ?>"><?= domo_e($c) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="search" id="recSearchInput" class="input-inline" placeholder="Cerca piatto o ingrediente...">
            </div>
        </div>

        <div id="recGrid" class="rec-grid">
            <p class="muted">Caricamento ricettario...</p>
        </div>
    </div>

    <!-- ====================================================================
         TAB 2: PIANO PASTI SETTIMANALE
         ==================================================================== -->
    <div id="recPlanView" hidden>
        <div class="rec-plan-toolbar">
            <div class="toolbar-group">
                <button type="button" class="btn btn-soft btn-sm" id="btnPlanToday">Oggi</button>
                <button type="button" class="btn btn-ghost btn-sm" id="btnPlanPrev" aria-label="Settimana precedente">&larr;</button>
                <button type="button" class="btn btn-ghost btn-sm" id="btnPlanNext" aria-label="Settimana successiva">&rarr;</button>
                <strong id="recPlanRangeLabel" style="font-size:0.94rem;"></strong>
            </div>
            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">
                <?= domo_icon('calendar') ?> Vedi in Calendario &rarr;
            </a>
        </div>

        <div id="recPlanGrid" class="rec-plan-grid">
            <p class="muted">Caricamento piano pasti...</p>
        </div>
    </div>
</section>

<!-- ========================================================================
     MODALE 1: DETTAGLIO RICETTA, SCALING PORZIONI & CONFRONTO DISPENSA
     ======================================================================== -->
<div class="modal-backdrop" id="recipeDetailModal" hidden>
    <div class="modal" style="max-width:640px;" role="dialog" aria-modal="true" aria-labelledby="rdTitle">
        <div class="modal-header">
            <div>
                <h3 id="rdTitle">Ricetta</h3>
                <div id="rdMetaRow" style="display:flex;gap:0.4rem;flex-wrap:wrap;margin-top:0.25rem;"></div>
            </div>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <div class="stack-md">
            <div class="rec-servings-bar">
                <div>
                    <strong style="font-size:0.88rem;">Porzioni da preparare</strong>
                    <div class="muted" id="rdCoverageText" style="font-size:0.8rem;">Verifica giacenze Dispensa...</div>
                </div>
                <div class="qty-stepper">
                    <button type="button" class="btn btn-ghost btn-sm" id="rdServMinus" aria-label="Riduci porzioni">&minus;</button>
                    <span class="qty-value" id="rdServVal">2</span>
                    <button type="button" class="btn btn-ghost btn-sm" id="rdServPlus" aria-label="Aumenta porzioni">+</button>
                </div>
            </div>

            <div class="stack-sm">
                <strong style="font-size:0.88rem;">Ingredienti &amp; Verifica Dispensa</strong>
                <div id="rdIngredientsList" class="stack-sm"></div>
            </div>

            <div id="rdInstructionsWrap" class="stack-sm" hidden>
                <strong style="font-size:0.88rem;">Procedimento / Note</strong>
                <div id="rdInstructions" class="rec-instructions-box"></div>
            </div>

            <div class="rec-detail-actions">
                <?php if ($canOpShopping): ?>
                    <button type="button" class="btn btn-soft btn-sm" id="rdBtnAddMissing">
                        &#128722; Aggiungi mancanti alla Spesa
                    </button>
                <?php endif; ?>
                <?php if ($canOpPantry): ?>
                    <button type="button" class="btn btn-primary btn-sm" id="rdBtnCookDeduct">
                        &#127859; Prepara e scala Dispensa
                    </button>
                <?php endif; ?>
                <?php if ($canOperate): ?>
                    <button type="button" class="btn btn-ghost btn-sm" id="rdBtnPlanThis">
                        &#128197; Metti in Piano Pasti
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================================
     MODALE 2: CREA / MODIFICA RICETTA
     ======================================================================== -->
<?php if ($canOperate): ?>
<div class="modal-backdrop" id="recipeFormModal" hidden>
    <div class="modal" style="max-width:680px;" role="dialog" aria-modal="true" aria-labelledby="rfModalTitle">
        <div class="modal-header">
            <h3 id="rfModalTitle">Nuova ricetta</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="recipeForm" class="stack-md">
            <input type="hidden" id="rf_id" value="0">

            <div class="form-grid">
                <div class="field">
                    <label for="rf_title">Titolo piatto *</label>
                    <input type="text" id="rf_title" required maxlength="191" placeholder="es. Pasta al pesto e patate, Pollo al curry...">
                </div>
                <div class="field">
                    <label for="rf_course">Portata / Categoria</label>
                    <select id="rf_course">
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= domo_e($c) ?>"><?= domo_e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="rf_servings">Porzioni base *</label>
                    <input type="number" id="rf_servings" min="1" max="30" value="2" required>
                </div>
                <div class="field">
                    <label for="rf_prep_min">Tempo preparazione (min)</label>
                    <input type="number" id="rf_prep_min" min="1" max="600" placeholder="es. 25">
                </div>
                <div class="field" style="justify-content:flex-end;">
                    <label class="checkbox-row" style="margin-top:1.4rem;">
                        <input type="checkbox" id="rf_fav" value="1">
                        <span>&#9733; Segna tra le preferite</span>
                    </label>
                </div>
            </div>

            <div class="stack-sm">
                <div class="toolbar">
                    <strong style="font-size:0.88rem;">Ingredienti</strong>
                    <button type="button" class="btn btn-soft btn-sm" id="btnAddIngRow">+ Aggiungi ingrediente</button>
                </div>
                <div id="rfIngredientsRows" class="stack-sm"></div>
                <small class="muted" style="font-size:0.78rem;">Suggerimento: usa unita standard (<code>g</code>, <code>kg</code>, <code>ml</code>, <code>l</code>, <code>pz</code>) per il confronto e scarico automatico con la Dispensa.</small>
            </div>

            <div class="field">
                <label for="rf_instructions">Procedimento</label>
                <textarea id="rf_instructions" rows="3" placeholder="Passaggi principali di preparazione..."></textarea>
            </div>

            <div class="field">
                <label for="rf_notes">Note / varianti</label>
                <input type="text" id="rf_notes" maxlength="255" placeholder="es. Ottima anche fredda il giorno dopo...">
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva ricetta</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================
     MODALE 3: PIANIFICA PASTO
     ======================================================================== -->
<div class="modal-backdrop" id="mealPlanModal" hidden>
    <div class="modal" style="max-width:480px;" role="dialog" aria-modal="true" aria-labelledby="mpModalTitle">
        <div class="modal-header">
            <h3 id="mpModalTitle">Pianifica pasto</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>
        <form id="mealPlanForm" class="stack-md">
            <input type="hidden" id="mpf_id" value="0">
            <div class="form-grid">
                <div class="field">
                    <label for="mpf_date">Data *</label>
                    <input type="date" id="mpf_date" value="<?= domo_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label for="mpf_slot">Momento *</label>
                    <select id="mpf_slot">
                        <?php foreach ($mealSlots as $sKey => $sMeta): ?>
                            <option value="<?= domo_e($sKey) ?>"<?= $sKey === 'dinner' ? ' selected' : '' ?>>
                                <?= domo_e($sMeta['emoji'] . ' ' . $sMeta['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="field">
                <label for="mpf_recipe_id">Scegli dal Ricettario (opzionale)</label>
                <select id="mpf_recipe_id">
                    <option value="">— Piatto libero (senza ricetta) —</option>
                </select>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="mpf_custom_title">Nome piatto (se libero o personalizzato)</label>
                    <input type="text" id="mpf_custom_title" maxlength="191" placeholder="es. Pizza fatta in casa, Insalatona...">
                </div>
                <div class="field" style="max-width:120px;">
                    <label for="mpf_servings">Porzioni</label>
                    <input type="number" id="mpf_servings" min="1" max="30" value="2">
                </div>
            </div>

            <div class="field">
                <label for="mpf_notes">Note</label>
                <input type="text" id="mpf_notes" maxlength="255" placeholder="es. Scongelare al mattino, ospiti a cena...">
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva nel Piano Pasti</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const canOpShopping = <?= $canOpShopping ? 'true' : 'false' ?>;
    const canOpPantry = <?= $canOpPantry ? 'true' : 'false' ?>;
    const shopCategories = <?= json_encode($shopCategories, JSON_UNESCAPED_UNICODE) ?>;
    const pantryItemsList = <?= json_encode($pantryItems, JSON_UNESCAPED_UNICODE) ?>;
    const mealSlots = <?= json_encode($mealSlots, JSON_UNESCAPED_UNICODE) ?>;

    const DAYS_IT = ['Domenica', 'Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato'];
    const MONTHS_IT = ['Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic'];

    let activeTab = 'book';
    let activeFilter = 'all';
    let recipesCache = [];
    let allRecipesForSelect = [];
    let currentDetail = null;
    let currentDetailServings = 2;
    let currentDetailMealPlanId = null;

    let planWeekStart = startOfMonday(new Date());
    let planEntries = [];

    const gridEl = document.getElementById('recGrid');
    const planGridEl = document.getElementById('recPlanGrid');
    const courseFilterEl = document.getElementById('recCourseFilter');
    const searchEl = document.getElementById('recSearchInput');
    const readySumEl = document.getElementById('recReadySummary');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtQty(n) {
        const v = Number(n || 0);
        return Number.isInteger(v) ? String(v) : String(Number(v.toFixed(2))).replace('.', ',');
    }

    function pad2(n) { return String(n).padStart(2, '0'); }
    function toIso(d) { return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`; }
    function addDays(d, delta) { const n = new Date(d.getFullYear(), d.getMonth(), d.getDate()); n.setDate(n.getDate() + delta); return n; }
    function startOfMonday(d) { const dow = d.getDay(); return addDays(d, dow === 0 ? -6 : 1 - dow); }

    function statusBadgeHtml(ev) {
        if (!ev) return '';
        if (ev.status === 'ready') return '<span class="badge badge-success">&#10003; Pronta in Dispensa</span>';
        const missTot = Number(ev.missing_count || 0) + Number(ev.partial_count || 0);
        if (ev.status === 'partial') return `<span class="badge badge-warning">${missTot} da integrare</span>`;
        return `<span class="badge badge-danger">${missTot} mancanti</span>`;
    }

    // ------------------------------------------------------------------------
    // Caricamento & Render Ricettario
    // ------------------------------------------------------------------------
    async function loadRecipes() {
        const params = new URLSearchParams({ action: 'list', filter: activeFilter });
        if (courseFilterEl && courseFilterEl.value) params.set('course', courseFilterEl.value);
        if (searchEl && searchEl.value.trim()) params.set('q', searchEl.value.trim());

        try {
            const res = await Domo.api('api/recipes.php?' + params.toString());
            recipesCache = res.items || [];
            if (activeFilter === 'all' && (!courseFilterEl || !courseFilterEl.value) && (!searchEl || !searchEl.value.trim())) {
                allRecipesForSelect = recipesCache.slice();
                syncMealPlanRecipeSelect();
            }
            const sum = res.summary || {};
            const cntBook = document.getElementById('recTabCountBook');
            if (cntBook) cntBook.textContent = String(sum.total ?? recipesCache.length);
            if (readySumEl) {
                if ((sum.total || 0) > 0) {
                    readySumEl.hidden = false;
                    readySumEl.textContent = `${sum.ready || 0} su ${sum.total || 0} pronte con la Dispensa attuale`;
                } else {
                    readySumEl.hidden = true;
                }
            }
            renderRecipes();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function syncMealPlanRecipeSelect() {
        const sel = document.getElementById('mpf_recipe_id');
        if (!sel) return;
        const cur = sel.value;
        sel.innerHTML = '<option value="">— Piatto libero (senza ricetta) —</option>' +
            allRecipesForSelect.map((r) => `<option value="${r.id}" data-servings="${r.servings || 2}">${esc(r.title)} (${esc(r.course)})</option>`).join('');
        if (cur) sel.value = cur;
    }

    function renderRecipes() {
        if (!recipesCache.length) {
            gridEl.innerHTML = `
                <div class="empty-inline" style="grid-column:1 / -1;">
                    <p class="muted">Nessuna ricetta trovata con questi filtri.</p>
                    ${canOperate ? '<button type="button" class="btn btn-primary btn-sm" id="recEmptyNewBtn">+ Crea la tua prima ricetta</button>' : ''}
                </div>
            `;
            document.getElementById('recEmptyNewBtn')?.addEventListener('click', () => openRecipeForm());
            return;
        }

        gridEl.innerHTML = recipesCache.map((r) => {
            const ev = r.evaluation || {};
            const isFav = Number(r.is_favorite) === 1;
            const ingPreview = (r.ingredients || []).slice(0, 4).map((i) => i.ingredient_name).join(', ');
            const moreIng = (r.ingredients_count || 0) > 4 ? ` +${r.ingredients_count - 4}` : '';

            return `
                <article class="rec-card" data-rec-card="${r.id}">
                    <div class="rec-card-top">
                        <div class="rec-card-badges">
                            <span class="badge badge-mod-recipes">${esc(r.course || 'Piatto unico')}</span>
                            ${statusBadgeHtml(ev)}
                            ${r.source_type === 'ai_menu' ? '<span class="badge badge-info">&#10024; AI</span>' : ''}
                        </div>
                        ${canOperate ? `<button type="button" class="rec-fav-btn${isFav ? ' is-fav' : ''}" data-rec-fav="${r.id}" title="Preferita">${isFav ? '&#9733;' : '&#9734;'}</button>` : ''}
                    </div>

                    <h3 class="rec-card-title" data-rec-open="${r.id}">${esc(r.title)}</h3>
                    <div class="rec-card-meta muted">
                        <span>&#127869; ${Number(r.servings || 2)} porz.</span>
                        ${r.prep_minutes ? `<span>&#9201; ${Number(r.prep_minutes)} min</span>` : ''}
                        <span>${Number(r.ingredients_count || 0)} ingredienti</span>
                    </div>
                    ${ingPreview ? `<p class="rec-card-ings muted">${esc(ingPreview)}${esc(moreIng)}</p>` : ''}

                    <div class="rec-card-actions">
                        <button type="button" class="btn btn-soft btn-sm" data-rec-open="${r.id}">Verifica &amp; Cucina</button>
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-rec-plan="${r.id}">Pianifica</button>` : ''}
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-rec-edit="${r.id}">Modifica</button>` : ''}
                        ${canOperate ? `<button type="button" class="btn btn-danger btn-sm" data-rec-del="${r.id}">Elimina</button>` : ''}
                    </div>
                </article>
            `;
        }).join('');
    }

    // ------------------------------------------------------------------------
    // Modale Dettaglio Ricetta & Confronto Dispensa live per porzioni
    // ------------------------------------------------------------------------
    async function openRecipeDetail(recipeId, servingsOverride = null, mealPlanId = null) {
        currentDetailMealPlanId = mealPlanId;
        const params = new URLSearchParams({ action: 'detail', id: String(recipeId) });
        if (servingsOverride !== null) params.set('servings', String(servingsOverride));
        try {
            const res = await Domo.api('api/recipes.php?' + params.toString());
            currentDetail = res;
            currentDetailServings = Number(res.evaluation?.servings || res.recipe?.servings || 2);
            renderRecipeDetail();
            Domo.openModal('recipeDetailModal');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderRecipeDetail() {
        if (!currentDetail) return;
        const r = currentDetail.recipe || {};
        const ev = currentDetail.evaluation || {};
        const ings = ev.ingredients || [];

        document.getElementById('rdTitle').textContent = r.title || 'Ricetta';
        document.getElementById('rdMetaRow').innerHTML = `
            <span class="badge badge-mod-recipes">${esc(r.course || 'Piatto unico')}</span>
            ${r.prep_minutes ? `<span class="badge badge-neutral">&#9201; ${Number(r.prep_minutes)} min</span>` : ''}
            ${statusBadgeHtml(ev)}
        `;
        document.getElementById('rdServVal').textContent = String(currentDetailServings);

        const covEl = document.getElementById('rdCoverageText');
        if (ev.status === 'ready') {
            covEl.textContent = `Tutti i ${ev.required_count || 0} ingredienti principali sono disponibili in Dispensa!`;
        } else {
            covEl.textContent = `Copertura Dispensa: ${ev.coverage_pct || 0}% · ${ev.available_count || 0} ok, ${ev.partial_count || 0} parziali, ${ev.missing_count || 0} mancanti.`;
        }

        const listEl = document.getElementById('rdIngredientsList');
        if (!ings.length) {
            listEl.innerHTML = '<p class="muted" style="font-size:0.85rem;">Nessun ingrediente registrato per questa ricetta.</p>';
        } else {
            listEl.innerHTML = ings.map((ing) => {
                let badge = '<span class="badge badge-success">&#10003; Disponibile</span>';
                let sub = ing.matched_pantry_label ? `In dispensa: ${esc(ing.matched_pantry_label)}` : '';
                if (ing.status === 'partial') {
                    badge = `<span class="badge badge-warning">Parziale · mancano ${fmtQty(ing.missing_quantity)} ${esc(ing.unit)}</span>`;
                } else if (ing.status === 'missing') {
                    badge = Number(ing.is_optional) === 1
                        ? '<span class="badge badge-neutral">Facoltativo</span>'
                        : '<span class="badge badge-danger">Mancante</span>';
                }
                return `
                    <div class="rec-ing-check-row is-${esc(ing.status)}">
                        <div class="rec-ing-check-main">
                            <strong>${esc(ing.ingredient_name)}</strong>
                            <span class="rec-ing-qty">${fmtQty(ing.required_quantity)} ${esc(ing.unit)}</span>
                            ${Number(ing.is_optional) === 1 ? '<small class="muted">(facoltativo)</small>' : ''}
                            ${sub ? `<div class="muted" style="font-size:0.76rem;">${sub}</div>` : ''}
                        </div>
                        <div>${badge}</div>
                    </div>
                `;
            }).join('');
        }

        const instWrap = document.getElementById('rdInstructionsWrap');
        const instEl = document.getElementById('rdInstructions');
        const txt = [r.instructions || '', r.notes ? `Note: ${r.notes}` : ''].filter(Boolean).join('\n\n');
        if (txt) {
            instWrap.hidden = false;
            instEl.textContent = txt;
        } else {
            instWrap.hidden = true;
        }

        const btnMiss = document.getElementById('rdBtnAddMissing');
        if (btnMiss) {
            const missCount = Number(ev.missing_count || 0) + Number(ev.partial_count || 0);
            btnMiss.disabled = missCount === 0;
            btnMiss.innerHTML = missCount > 0
                ? `&#128722; Aggiungi ${missCount} mancanti alla Spesa`
                : '&#10003; Tutto gia in Dispensa';
        }
    }

    document.getElementById('rdServMinus')?.addEventListener('click', () => {
        if (!currentDetail || currentDetailServings <= 1) return;
        openRecipeDetail(currentDetail.recipe.id, currentDetailServings - 1, currentDetailMealPlanId);
    });
    document.getElementById('rdServPlus')?.addEventListener('click', () => {
        if (!currentDetail || currentDetailServings >= 30) return;
        openRecipeDetail(currentDetail.recipe.id, currentDetailServings + 1, currentDetailMealPlanId);
    });

    document.getElementById('rdBtnAddMissing')?.addEventListener('click', async () => {
        if (!currentDetail) return;
        const btn = document.getElementById('rdBtnAddMissing');
        btn.disabled = true;
        try {
            const res = await Domo.api('api/recipes.php', {
                method: 'POST',
                body: {
                    action: 'add_missing_to_shopping',
                    recipe_id: currentDetail.recipe.id,
                    servings: currentDetailServings,
                },
            });
            Domo.toast(res.message || 'Ingredienti aggiunti alla Lista Spesa!', 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('rdBtnCookDeduct')?.addEventListener('click', async () => {
        if (!currentDetail) return;
        if (!window.confirm(`Preparare "${currentDetail.recipe.title}" (${currentDetailServings} porz.) e scalare gli ingredienti disponibili dalla Dispensa?`)) return;
        const btn = document.getElementById('rdBtnCookDeduct');
        btn.disabled = true;
        try {
            const res = await Domo.api('api/recipes.php', {
                method: 'POST',
                body: {
                    action: 'cook_and_deduct',
                    recipe_id: currentDetail.recipe.id,
                    servings: currentDetailServings,
                    meal_plan_id: currentDetailMealPlanId || 0,
                },
            });
            Domo.toast(res.message || 'Dispensa scalata e evento registrato!', 'success', 4500);
            Domo.closeModal('recipeDetailModal');
            loadRecipes();
            loadMealPlan();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('rdBtnPlanThis')?.addEventListener('click', () => {
        if (!currentDetail) return;
        const rid = currentDetail.recipe.id;
        const serv = currentDetailServings;
        Domo.closeModal('recipeDetailModal');
        openMealPlanModal(null, { recipe_id: rid, servings: serv });
    });

    // ------------------------------------------------------------------------
    // Form Crea / Modifica Ricetta (righe ingredienti dinamiche)
    // ------------------------------------------------------------------------
    function createIngRow(ing = null) {
        const div = document.createElement('div');
        div.className = 'rec-ing-edit-row';
        const catOpts = shopCategories.map((c) =>
            `<option value="${esc(c)}"${ing && ing.category === c ? ' selected' : ''}>${esc(c)}</option>`
        ).join('');
        const panOpts = '<option value="">Auto (nome)</option>' + pantryItemsList.map((p) =>
            `<option value="${p.id}"${ing && Number(ing.pantry_item_id) === Number(p.id) ? ' selected' : ''}>${esc(p.custom_name)} (${esc(p.unit)})</option>`
        ).join('');

        div.innerHTML = `
            <input type="text" class="ri-name" placeholder="Ingrediente *" value="${esc(ing ? ing.ingredient_name : '')}" required maxlength="191">
            <input type="number" class="ri-qty" step="any" min="0.01" value="${esc(ing ? ing.quantity : 1)}" placeholder="Qta" aria-label="Quantita" required>
            <input type="text" class="ri-unit" value="${esc(ing ? ing.unit : 'g')}" placeholder="g / ml / pz" maxlength="30" aria-label="Unita">
            <select class="ri-cat" aria-label="Reparto">${catOpts}</select>
            <select class="ri-pantry" aria-label="Collega Dispensa" title="Collegamento diretto a lotto Dispensa (opzionale)">${panOpts}</select>
            <label class="ri-opt-lbl" title="Ingrediente facoltativo"><input type="checkbox" class="ri-opt"${ing && Number(ing.is_optional) === 1 ? ' checked' : ''}> Opz.</label>
            <button type="button" class="btn btn-ghost btn-sm ri-del" aria-label="Rimuovi ingrediente">&times;</button>
        `;
        div.querySelector('.ri-del').addEventListener('click', () => div.remove());
        return div;
    }

    function openRecipeForm(recipe = null) {
        if (!canOperate) return;
        document.getElementById('rfModalTitle').textContent = recipe ? 'Modifica ricetta' : 'Nuova ricetta';
        document.getElementById('rf_id').value = recipe ? recipe.id : 0;
        document.getElementById('rf_title').value = recipe ? recipe.title : '';
        document.getElementById('rf_course').value = recipe ? (recipe.course || 'Piatto unico') : 'Piatto unico';
        document.getElementById('rf_servings').value = recipe ? (recipe.servings || 2) : 2;
        document.getElementById('rf_prep_min').value = recipe && recipe.prep_minutes ? recipe.prep_minutes : '';
        document.getElementById('rf_fav').checked = recipe ? Number(recipe.is_favorite) === 1 : false;
        document.getElementById('rf_instructions').value = recipe ? (recipe.instructions || '') : '';
        document.getElementById('rf_notes').value = recipe ? (recipe.notes || '') : '';

        const wrap = document.getElementById('rfIngredientsRows');
        wrap.innerHTML = '';
        const ings = recipe && Array.isArray(recipe.ingredients) && recipe.ingredients.length
            ? recipe.ingredients
            : [{ ingredient_name: '', quantity: 100, unit: 'g', category: 'Dispensa e Pasta' }];
        ings.forEach((it) => wrap.appendChild(createIngRow(it)));

        Domo.openModal('recipeFormModal');
    }

    document.getElementById('btnAddIngRow')?.addEventListener('click', () => {
        document.getElementById('rfIngredientsRows')?.appendChild(createIngRow());
    });

    document.getElementById('recipeForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const rows = Array.from(document.querySelectorAll('#rfIngredientsRows .rec-ing-edit-row'));
        const ingredients = rows.map((row) => ({
            ingredient_name: row.querySelector('.ri-name').value.trim(),
            quantity: Number(String(row.querySelector('.ri-qty').value).replace(',', '.')) || 1,
            unit: row.querySelector('.ri-unit').value.trim() || 'pz',
            category: row.querySelector('.ri-cat').value || 'Altro',
            pantry_item_id: Number(row.querySelector('.ri-pantry').value || 0) || null,
            is_optional: row.querySelector('.ri-opt').checked ? 1 : 0,
        })).filter((x) => x.ingredient_name !== '');

        try {
            await Domo.api('api/recipes.php', {
                method: 'POST',
                body: {
                    action: 'save',
                    id: Number(document.getElementById('rf_id').value || 0),
                    title: document.getElementById('rf_title').value.trim(),
                    course: document.getElementById('rf_course').value,
                    servings: Number(document.getElementById('rf_servings').value || 2),
                    prep_minutes: document.getElementById('rf_prep_min').value,
                    is_favorite: document.getElementById('rf_fav').checked ? 1 : 0,
                    instructions: document.getElementById('rf_instructions').value.trim(),
                    notes: document.getElementById('rf_notes').value.trim(),
                    ingredients,
                },
            });
            Domo.closeModal('recipeFormModal');
            Domo.toast('Ricetta salvata!', 'success');
            loadRecipes();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    // ------------------------------------------------------------------------
    // Piano Pasti Settimanale
    // ------------------------------------------------------------------------
    async function loadMealPlan() {
        const startIso = toIso(planWeekStart);
        const endDate = addDays(planWeekStart, 6);
        const endIso = toIso(endDate);

        const lbl = document.getElementById('recPlanRangeLabel');
        if (lbl) {
            lbl.textContent = `${planWeekStart.getDate()} ${MONTHS_IT[planWeekStart.getMonth()]} – ${endDate.getDate()} ${MONTHS_IT[endDate.getMonth()]} ${endDate.getFullYear()}`;
        }

        try {
            const res = await Domo.api(`api/recipes.php?action=meal_plan&start=${encodeURIComponent(startIso)}&end=${encodeURIComponent(endIso)}`);
            planEntries = res.entries || [];
            const cntEl = document.getElementById('recTabCountPlan');
            if (cntEl) cntEl.textContent = String(planEntries.length);
            renderMealPlan();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function renderMealPlan() {
        const todayIso = toIso(new Date());
        const byDate = {};
        planEntries.forEach((e) => {
            if (!byDate[e.plan_date]) byDate[e.plan_date] = [];
            byDate[e.plan_date].push(e);
        });

        const cols = [];
        for (let i = 0; i < 7; i++) {
            const d = addDays(planWeekStart, i);
            const iso = toIso(d);
            const isToday = iso === todayIso;
            const list = byDate[iso] || [];

            const itemsHtml = list.length ? list.map((e) => {
                const sm = e.slot_meta || mealSlots[e.meal_slot] || mealSlots.dinner;
                const isCooked = e.status === 'cooked';
                const ps = e.pantry_summary;
                return `
                    <div class="rec-meal-pill${isCooked ? ' is-cooked' : ''}">
                        <div class="rec-meal-pill-top">
                            <span class="rec-meal-slot">${esc(sm.emoji)} ${esc(sm.label)}</span>
                            ${ps ? statusBadgeHtml(ps) : ''}
                        </div>
                        <div class="rec-meal-title">
                            ${e.recipe_id
                                ? `<button type="button" class="rec-link-btn" data-mp-open-rec="${e.recipe_id}" data-mp-serv="${e.servings || 2}" data-mp-id="${e.id}">${esc(e.display_title)}</button>`
                                : `<strong>${esc(e.display_title)}</strong>`}
                            <small class="muted">(${Number(e.servings || 2)} porz.)</small>
                        </div>
                        ${e.notes ? `<small class="muted">${esc(e.notes)}</small>` : ''}
                        ${canOperate ? `
                            <div class="rec-meal-actions">
                                ${e.recipe_id ? `<button type="button" class="btn btn-soft btn-sm" data-mp-open-rec="${e.recipe_id}" data-mp-serv="${e.servings || 2}" data-mp-id="${e.id}">&#127859; Prepara</button>` : ''}
                                <button type="button" class="btn btn-ghost btn-sm" data-mp-cooked="${e.id}" title="Segna fatto">${isCooked ? '&#8634;' : '&#10003;'}</button>
                                <button type="button" class="btn btn-ghost btn-sm" data-mp-del="${e.id}" aria-label="Rimuovi">&times;</button>
                            </div>
                        ` : ''}
                    </div>
                `;
            }).join('') : '<p class="muted rec-day-empty">Nessun pasto previsto</p>';

            cols.push(`
                <div class="rec-plan-day${isToday ? ' is-today' : ''}">
                    <div class="rec-plan-day-head">
                        <div>
                            <strong>${esc(DAYS_IT[d.getDay()])}</strong>
                            <small class="muted">${d.getDate()} ${MONTHS_IT[d.getMonth()]}</small>
                        </div>
                        ${canOperate ? `<button type="button" class="btn btn-ghost btn-sm" data-mp-add-date="${iso}" title="Aggiungi pasto">+</button>` : ''}
                    </div>
                    <div class="rec-plan-day-body">${itemsHtml}</div>
                </div>
            `);
        }

        planGridEl.innerHTML = cols.join('');
    }

    function openMealPlanModal(entry = null, prefill = null) {
        if (!canOperate) return;
        syncMealPlanRecipeSelect();
        document.getElementById('mpModalTitle').textContent = entry ? 'Modifica pasto' : 'Pianifica pasto';
        document.getElementById('mpf_id').value = entry ? entry.id : 0;
        document.getElementById('mpf_date').value = entry ? entry.plan_date : (prefill?.date || toIso(new Date()));
        document.getElementById('mpf_slot').value = entry ? entry.meal_slot : (prefill?.slot || 'dinner');
        document.getElementById('mpf_recipe_id').value = entry ? (entry.recipe_id || '') : (prefill?.recipe_id || '');
        document.getElementById('mpf_custom_title').value = entry ? (entry.custom_title || '') : '';
        document.getElementById('mpf_servings').value = entry ? (entry.servings || 2) : (prefill?.servings || 2);
        document.getElementById('mpf_notes').value = entry ? (entry.notes || '') : '';
        Domo.openModal('mealPlanModal');
    }

    document.getElementById('mpf_recipe_id')?.addEventListener('change', (ev) => {
        const opt = ev.target.options[ev.target.selectedIndex];
        if (opt && opt.value) {
            const defServ = opt.getAttribute('data-servings');
            if (defServ) document.getElementById('mpf_servings').value = defServ;
        }
    });

    document.getElementById('mealPlanForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await Domo.api('api/recipes.php', {
                method: 'POST',
                body: {
                    action: 'save_meal_plan',
                    id: Number(document.getElementById('mpf_id').value || 0),
                    plan_date: document.getElementById('mpf_date').value,
                    meal_slot: document.getElementById('mpf_slot').value,
                    recipe_id: Number(document.getElementById('mpf_recipe_id').value || 0) || null,
                    custom_title: document.getElementById('mpf_custom_title').value.trim(),
                    servings: Number(document.getElementById('mpf_servings').value || 2),
                    notes: document.getElementById('mpf_notes').value.trim(),
                },
            });
            Domo.closeModal('mealPlanModal');
            Domo.toast('Pasto pianificato!', 'success');
            loadMealPlan();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    // ------------------------------------------------------------------------
    // Eventi UI (Tab, Filtri, Card Ricette, Piano Pasti, AI Menu)
    // ------------------------------------------------------------------------
    document.getElementById('recMainTabs').addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-rec-tab]');
        if (!btn) return;
        activeTab = btn.getAttribute('data-rec-tab');
        document.querySelectorAll('#recMainTabs .pill').forEach((p) => {
            const on = p === btn;
            p.classList.toggle('is-active', on);
            p.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        document.getElementById('recBookView').hidden = activeTab !== 'book';
        document.getElementById('recPlanView').hidden = activeTab !== 'plan';
        if (activeTab === 'plan') loadMealPlan();
    });

    document.getElementById('recStatusPills').addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-rec-filter]');
        if (!btn) return;
        activeFilter = btn.getAttribute('data-rec-filter');
        document.querySelectorAll('#recStatusPills .pill').forEach((p) => p.classList.toggle('is-active', p === btn));
        loadRecipes();
    });

    courseFilterEl?.addEventListener('change', loadRecipes);
    let qDeb;
    searchEl?.addEventListener('input', () => {
        clearTimeout(qDeb);
        qDeb = setTimeout(loadRecipes, 220);
    });

    document.getElementById('btnNewRecipe')?.addEventListener('click', () => openRecipeForm());
    document.getElementById('btnNewMealPlan')?.addEventListener('click', () => openMealPlanModal());
    document.getElementById('btnRecipesAiMenu')?.addEventListener('click', () => {
        if (window.DomoAI) {
            window.DomoAI.openWeeklyMenu(() => {
                loadRecipes();
                loadMealPlan();
            });
        }
    });

    gridEl.addEventListener('click', async (ev) => {
        const openBtn = ev.target.closest('[data-rec-open]');
        if (openBtn) {
            openRecipeDetail(Number(openBtn.getAttribute('data-rec-open')));
            return;
        }
        const planBtn = ev.target.closest('[data-rec-plan]');
        if (planBtn) {
            const r = recipesCache.find((x) => Number(x.id) === Number(planBtn.getAttribute('data-rec-plan')));
            openMealPlanModal(null, { recipe_id: r ? r.id : 0, servings: r ? (r.servings || 2) : 2 });
            return;
        }
        const favBtn = ev.target.closest('[data-rec-fav]');
        if (favBtn) {
            await Domo.api('api/recipes.php', { method: 'POST', body: { action: 'toggle_favorite', id: Number(favBtn.getAttribute('data-rec-fav')) } });
            loadRecipes();
            return;
        }
        const editBtn = ev.target.closest('[data-rec-edit]');
        if (editBtn) {
            const r = recipesCache.find((x) => Number(x.id) === Number(editBtn.getAttribute('data-rec-edit')));
            if (r) openRecipeForm(r);
            return;
        }
        const delBtn = ev.target.closest('[data-rec-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-rec-del'));
            if (!window.confirm('Eliminare questa ricetta dal Ricettario?')) return;
            await Domo.api('api/recipes.php', { method: 'POST', body: { action: 'delete', id } });
            Domo.toast('Ricetta eliminata.', 'success');
            loadRecipes();
        }
    });

    planGridEl.addEventListener('click', async (ev) => {
        const addBtn = ev.target.closest('[data-mp-add-date]');
        if (addBtn) {
            openMealPlanModal(null, { date: addBtn.getAttribute('data-mp-add-date') });
            return;
        }
        const openRec = ev.target.closest('[data-mp-open-rec]');
        if (openRec) {
            openRecipeDetail(
                Number(openRec.getAttribute('data-mp-open-rec')),
                Number(openRec.getAttribute('data-mp-serv') || 2),
                Number(openRec.getAttribute('data-mp-id') || 0) || null
            );
            return;
        }
        const cookedBtn = ev.target.closest('[data-mp-cooked]');
        if (cookedBtn) {
            await Domo.api('api/recipes.php', { method: 'POST', body: { action: 'toggle_meal_cooked', id: Number(cookedBtn.getAttribute('data-mp-cooked')) } });
            loadMealPlan();
            return;
        }
        const delBtn = ev.target.closest('[data-mp-del]');
        if (delBtn) {
            await Domo.api('api/recipes.php', { method: 'POST', body: { action: 'delete_meal_plan', id: Number(delBtn.getAttribute('data-mp-del')) } });
            Domo.toast('Pasto rimosso dal piano.', 'info');
            loadMealPlan();
        }
    });

    document.getElementById('btnPlanToday')?.addEventListener('click', () => { planWeekStart = startOfMonday(new Date()); loadMealPlan(); });
    document.getElementById('btnPlanPrev')?.addEventListener('click', () => { planWeekStart = addDays(planWeekStart, -7); loadMealPlan(); });
    document.getElementById('btnPlanNext')?.addEventListener('click', () => { planWeekStart = addDays(planWeekStart, 7); loadMealPlan(); });

    // Supporto parametri URL (?tab=plan oppure ?recipe_id=N)
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('tab') === 'plan') {
        document.querySelector('[data-rec-tab="plan"]')?.click();
    }
    const preOpenId = Number(urlParams.get('recipe_id') || 0);

    loadRecipes().then(() => {
        if (preOpenId > 0) {
            openRecipeDetail(preOpenId);
        }
    });
    loadMealPlan();
});
</script>
