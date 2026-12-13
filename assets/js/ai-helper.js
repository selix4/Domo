/**
 * Domo - Componenti Frontend Modulari per Assistente AI Opzionale (BYOK).
 * Caricato solo quando l'AI e attiva (personale o condivisa dalla famiglia).
 * Tutte le risposte sono JSON strutturati importabili con 1 clic nel DB.
 */
(function () {
    'use strict';

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function ensureAiModal() {
        let backdrop = document.getElementById('domoAiModal');
        if (backdrop) return backdrop;

        backdrop = document.createElement('div');
        backdrop.id = 'domoAiModal';
        backdrop.className = 'modal-backdrop';
        backdrop.hidden = true;
        backdrop.innerHTML = `
            <div class="modal" style="max-width:700px;" role="dialog" aria-modal="true" aria-labelledby="domoAiModalTitle">
                <div class="modal-header">
                    <h3 id="domoAiModalTitle">Assistente AI Domo</h3>
                    <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
                </div>
                <div id="domoAiModalBody" class="stack-md"></div>
            </div>
        `;
        document.body.appendChild(backdrop);
        return backdrop;
    }

    function showModal(title, html) {
        const backdrop = ensureAiModal();
        backdrop.querySelector('#domoAiModalTitle').textContent = title;
        const body = backdrop.querySelector('#domoAiModalBody');
        body.innerHTML = html;
        backdrop.hidden = false;
        return body;
    }

    function closeModal() {
        const backdrop = document.getElementById('domoAiModal');
        if (backdrop) backdrop.hidden = true;
    }

    async function callAi(action, payload = {}) {
        return Domo.api('api/ai.php', {
            method: 'POST',
            body: Object.assign({ action }, payload),
        });
    }

    async function loadContextBanner(moduleName, containerEl, onLoaded) {
        if (!containerEl) return null;
        containerEl.innerHTML = '<div class="alert alert-info" style="font-size:0.84rem;">Lettura contesto reale dal database di Domo...</div>';
        try {
            const ctx = await Domo.api('api/ai.php?action=context_summary&module=' + encodeURIComponent(moduleName));
            const chipsHtml = Array.isArray(ctx.chips) && ctx.chips.length
                ? `<div style="display:flex;gap:0.35rem;flex-wrap:wrap;margin-top:0.4rem;">${ctx.chips.map((c) => `<span class="badge badge-${esc(c.tone || 'neutral')}">${esc(c.label)}</span>`).join('')}</div>`
                : '';
            containerEl.innerHTML = `
                <div class="alert alert-info" style="font-size:0.86rem;">
                    <div style="width:100%;">
                        <strong>Contesto rilevato automaticamente:</strong> ${esc(ctx.summary_text || '')}
                        ${chipsHtml}
                    </div>
                </div>
            `;
            if (typeof onLoaded === 'function') onLoaded(ctx);
            return ctx;
        } catch (err) {
            containerEl.innerHTML = '';
            return null;
        }
    }

    // ------------------------------------------------------------------------
    // 1. Inserimento rapido lista spesa da testo naturale (context-aware)
    // ------------------------------------------------------------------------
    function openShoppingParser(onDone) {
        const body = showModal('Inserimento rapido spesa (AI)', `
            <div id="aiShopCtxBox"></div>
            <form id="aiShopParseForm" class="stack-md">
                <div class="field">
                    <label for="aiShopText">Scrivi o detta cosa serve comprare</label>
                    <textarea id="aiShopText" required placeholder="es. prendi 2 litri di latte parzialmente scremato, 3 barattoli di pelati, detersivo piatti e croccantini per il gatto"></textarea>
                </div>
                <div class="toolbar" style="justify-content:flex-end;">
                    <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                    <button type="submit" class="btn btn-ai" id="aiShopParseBtn">&#10024; Analizza frase</button>
                </div>
            </form>
            <div id="aiShopParseResults" class="stack-sm"></div>
        `);

        loadContextBanner('shopping', body.querySelector('#aiShopCtxBox'));
        const form = body.querySelector('#aiShopParseForm');
        const resBox = body.querySelector('#aiShopParseResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const text = body.querySelector('#aiShopText').value.trim();
            const btn = body.querySelector('#aiShopParseBtn');
            btn.disabled = true;
            btn.textContent = 'Analisi in corso...';
            resBox.innerHTML = '<p class="muted">L\'AI sta confrontando la frase con catalogo, dispensa e lista spesa attiva...</p>';

            try {
                const res = await callAi('parse_shopping_text', { text });
                const items = (res.result && Array.isArray(res.result.items)) ? res.result.items : [];
                if (!items.length) {
                    resBox.innerHTML = '<div class="alert alert-warning">Nessun articolo riconosciuto nella frase.</div>';
                    return;
                }

                resBox.innerHTML = `
                    <div class="stack-sm">
                        <strong>Articoli riconosciuti (${items.length}) — seleziona cosa importare:</strong>
                        ${items.map((it, idx) => `
                            <label class="pantry-row" style="cursor:pointer;">
                                <div style="display:flex;align-items:center;gap:0.6rem;">
                                    <input type="checkbox" class="ai-shop-cb" data-idx="${idx}" ${it.already_in_shopping ? '' : 'checked'}>
                                    <div>
                                        <strong>${esc(it.item_name)}</strong>
                                        <span class="badge badge-neutral">${esc(it.quantity || 1)} ${esc(it.unit || 'pz')}</span>
                                        <span class="badge badge-primary">${esc(it.category || 'Altro')}</span>
                                        ${it.product_id ? '<span class="badge badge-success">Catalogo</span>' : ''}
                                        ${it.already_in_shopping ? '<span class="badge badge-warning">Gia in lista</span>' : ''}
                                        ${it.notes ? `<div class="muted" style="font-size:0.8rem;">${esc(it.notes)}</div>` : ''}
                                    </div>
                                </div>
                            </label>
                        `).join('')}
                        <div class="toolbar" style="justify-content:flex-end;">
                            <button type="button" class="btn btn-primary" id="aiShopImportBtn">Aggiungi selezionati alla Lista Spesa</button>
                        </div>
                    </div>
                `;

                resBox.querySelector('#aiShopImportBtn').addEventListener('click', async (e) => {
                    const importBtn = e.currentTarget;
                    importBtn.disabled = true;
                    let added = 0;
                    const checked = Array.from(resBox.querySelectorAll('.ai-shop-cb:checked'));
                    for (const cb of checked) {
                        const it = items[Number(cb.getAttribute('data-idx'))];
                        await Domo.api('api/shopping.php', {
                            method: 'POST',
                            body: {
                                action: 'add',
                                product_id: it.product_id || null,
                                item_name: it.item_name,
                                category: it.category || 'Altro',
                                quantity: it.quantity || 1,
                                unit: it.unit || 'pz',
                                priority: it.priority || 'normal',
                                notes: it.notes || '',
                            },
                        });
                        added++;
                    }
                    closeModal();
                    Domo.toast(`${added} articoli aggiunti alla Lista della Spesa!`, 'success');
                    if (typeof onDone === 'function') onDone();
                });
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
                btn.innerHTML = '&#10024; Analizza frase';
            }
        });
    }

    // ------------------------------------------------------------------------
    // 2. Menu settimanale anti-spreco (Dispensa -> Spesa ingredienti mancanti)
    // ------------------------------------------------------------------------
    function openWeeklyMenu(onShoppingAdded) {
        const body = showModal('Menu settimanale anti-spreco (AI)', `
            <div id="aiMenuCtxBox"></div>
            <form id="aiMenuForm" class="stack-md">
                <div class="form-grid">
                    <div class="field">
                        <label for="aiMenuPeople">Persone</label>
                        <input type="number" id="aiMenuPeople" min="1" max="12" value="2">
                    </div>
                    <div class="field">
                        <label for="aiMenuDays">Giorni</label>
                        <input type="number" id="aiMenuDays" min="2" max="7" value="5">
                    </div>
                </div>
                <div class="field">
                    <label for="aiMenuPrefs">Preferenze / vincoli extra (opzionale)</label>
                    <input type="text" id="aiMenuPrefs" placeholder="es. pasti veloci la sera, vegetariano, senza lattosio...">
                </div>
                <div class="toolbar" style="justify-content:flex-end;">
                    <button type="button" class="btn btn-ghost" data-modal-close>Chiudi</button>
                    <button type="submit" class="btn btn-ai" id="aiMenuBtn">&#10024; Genera menu anti-spreco</button>
                </div>
            </form>
            <div id="aiMenuResults" class="stack-md"></div>
        `);

        loadContextBanner('pantry', body.querySelector('#aiMenuCtxBox'), (ctx) => {
            const pInp = body.querySelector('#aiMenuPeople');
            if (pInp && ctx && ctx.counts && ctx.counts.default_people) {
                pInp.value = ctx.counts.default_people;
            }
        });
        const form = body.querySelector('#aiMenuForm');
        const resBox = body.querySelector('#aiMenuResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiMenuBtn');
            btn.disabled = true;
            btn.textContent = 'Elaborazione dispensa...';
            resBox.innerHTML = '<p class="muted">Analisi prodotti in scadenza, soglie e lista spesa attiva...</p>';

            try {
                const res = await callAi('weekly_menu', {
                    people: Number(body.querySelector('#aiMenuPeople').value || 2),
                    days: Number(body.querySelector('#aiMenuDays').value || 5),
                    preferences: body.querySelector('#aiMenuPrefs').value.trim(),
                });
                const r = res.result || {};
                const meals = Array.isArray(r.meals) ? r.meals : [];
                const missing = Array.isArray(r.missing_ingredients) ? r.missing_ingredients : [];

                const peopleCount = Number(body.querySelector('#aiMenuPeople')?.value || 2);
                resBox.innerHTML = `
                    ${r.summary ? `<div class="alert alert-info">${esc(r.summary)}</div>` : ''}
                    <div class="stack-sm">
                        <div class="toolbar">
                            <strong>Proposta pasti (${meals.length})</strong>
                            ${meals.length ? '<button type="button" class="btn btn-soft btn-sm" id="aiImportAllRecipesBtn">&#128214; Salva tutti nel Ricettario + Piano Pasti</button>' : ''}
                        </div>
                        ${meals.map((m, mIdx) => `
                            <div class="pantry-row">
                                <div class="item-main">
                                    <strong>${esc(m.day)}: ${esc(m.meal_name)}</strong>
                                    ${(m.uses_expiring && m.uses_expiring.length) ? `<small style="color:var(--success);">Usa in scadenza: ${esc(m.uses_expiring.join(', '))}</small>` : ''}
                                    ${m.notes ? `<small class="muted">${esc(m.notes)}</small>` : ''}
                                </div>
                                <button type="button" class="btn btn-ghost btn-sm" data-ai-save-recipe="${mIdx}" title="Salva questa ricetta nel Ricettario">&#128214; Salva ricetta</button>
                            </div>
                        `).join('')}
                    </div>
                    ${missing.length ? `
                        <div class="stack-sm">
                            <strong>Ingredienti mancanti (${missing.length})</strong>
                            ${missing.map((it, idx) => `
                                <label class="pantry-row" style="cursor:pointer;">
                                    <div style="display:flex;align-items:center;gap:0.6rem;">
                                        <input type="checkbox" class="ai-miss-cb" data-idx="${idx}" ${it.already_in_shopping ? '' : 'checked'}>
                                        <div>
                                            <strong>${esc(it.item_name)}</strong>
                                            <span class="badge badge-neutral">${esc(it.quantity || 1)} ${esc(it.unit || 'pz')}</span>
                                            <span class="badge badge-primary">${esc(it.category || 'Altro')}</span>
                                            ${it.already_in_shopping ? '<span class="badge badge-warning">Gia in lista</span>' : ''}
                                            ${it.notes ? `<div class="muted" style="font-size:0.8rem;">${esc(it.notes)}</div>` : ''}
                                        </div>
                                    </div>
                                </label>
                            `).join('')}
                            <div class="toolbar" style="justify-content:flex-end;">
                                <button type="button" class="btn btn-primary" id="aiAddMissingBtn">Aggiungi mancanti alla Lista Spesa</button>
                            </div>
                        </div>
                    ` : '<div class="alert alert-success">Hai gia tutti gli ingredienti in casa!</div>'}
                `;

                resBox.querySelectorAll('[data-ai-save-recipe]').forEach((saveBtn) => {
                    saveBtn.addEventListener('click', async () => {
                        const idx = Number(saveBtn.getAttribute('data-ai-save-recipe'));
                        const meal = meals[idx];
                        if (!meal) return;
                        saveBtn.disabled = true;
                        try {
                            const imp = await Domo.api('api/recipes.php', {
                                method: 'POST',
                                body: {
                                    action: 'import_from_ai',
                                    meals: [meal],
                                    servings: peopleCount,
                                    add_to_plan: false,
                                },
                            });
                            saveBtn.textContent = '✓ Salvata';
                            Domo.toast(imp.message || `"${meal.meal_name}" salvata nel Ricettario!`, 'success');
                            if (typeof onShoppingAdded === 'function') onShoppingAdded();
                        } catch (err) {
                            saveBtn.disabled = false;
                            Domo.toast(err.message || 'Errore importazione ricetta.', 'danger');
                        }
                    });
                });

                const importAllBtn = resBox.querySelector('#aiImportAllRecipesBtn');
                if (importAllBtn) {
                    importAllBtn.addEventListener('click', async () => {
                        importAllBtn.disabled = true;
                        try {
                            const imp = await Domo.api('api/recipes.php', {
                                method: 'POST',
                                body: {
                                    action: 'import_from_ai',
                                    meals,
                                    servings: peopleCount,
                                    add_to_plan: true,
                                    start_date: new Date().toISOString().slice(0, 10),
                                },
                            });
                            importAllBtn.textContent = '✓ Importati nel Ricettario & Piano Pasti';
                            resBox.querySelectorAll('[data-ai-save-recipe]').forEach((b) => {
                                b.disabled = true;
                                b.textContent = '✓ Salvata';
                            });
                            Domo.toast(imp.message || 'Menu importato nel Ricettario e Piano Pasti!', 'success', 4500);
                            if (typeof onShoppingAdded === 'function') onShoppingAdded();
                        } catch (err) {
                            importAllBtn.disabled = false;
                            Domo.toast(err.message || 'Errore importazione menu.', 'danger');
                        }
                    });
                }

                const addBtn = resBox.querySelector('#aiAddMissingBtn');
                if (addBtn) {
                    addBtn.addEventListener('click', async () => {
                        addBtn.disabled = true;
                        let count = 0;
                        for (const cb of Array.from(resBox.querySelectorAll('.ai-miss-cb:checked'))) {
                            const it = missing[Number(cb.getAttribute('data-idx'))];
                            await Domo.api('api/shopping.php', {
                                method: 'POST',
                                body: {
                                    action: 'add',
                                    item_name: it.item_name,
                                    category: it.category || 'Altro',
                                    quantity: it.quantity || 1,
                                    unit: it.unit || 'pz',
                                    notes: it.notes || 'Da menu anti-spreco AI',
                                },
                            });
                            count++;
                        }
                        closeModal();
                        Domo.toast(`${count} ingredienti mancanti aggiunti alla Lista della Spesa!`, 'success');
                        if (typeof onShoppingAdded === 'function') onShoppingAdded();
                    });
                }
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
                btn.innerHTML = '&#10024; Genera menu anti-spreco';
            }
        });
    }

    // ------------------------------------------------------------------------
    // 3. Normalizzazione prodotto barcode / catalogo direttamente nel form
    // ------------------------------------------------------------------------
    async function normalizeProductForm(btnEl) {
        const nameInp = document.getElementById('pf_name');
        if (!nameInp || !nameInp.value.trim()) {
            Domo.toast('Inserisci prima un nome prodotto da normalizzare.', 'warning');
            return;
        }
        const origHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.textContent = 'Normalizzazione...';
        }
        try {
            const res = await callAi('normalize_product', {
                ean: (document.getElementById('pf_ean') || {}).value || '',
                name: nameInp.value.trim(),
                brand: (document.getElementById('pf_brand') || {}).value || '',
                notes: (document.getElementById('pf_notes') || {}).value || '',
            });
            const p = res.result || {};
            if (p.name) nameInp.value = p.name;
            if (p.brand != null && document.getElementById('pf_brand')) document.getElementById('pf_brand').value = p.brand;
            if (p.is_food != null && document.getElementById('pf_is_food')) document.getElementById('pf_is_food').value = String(Number(p.is_food) === 1 ? 1 : 0);
            if (p.default_unit && document.getElementById('pf_unit')) document.getElementById('pf_unit').value = p.default_unit;
            if (p.default_min_threshold != null && document.getElementById('pf_threshold')) document.getElementById('pf_threshold').value = p.default_min_threshold;
            if (p.notes != null && document.getElementById('pf_notes')) document.getElementById('pf_notes').value = p.notes;

            const setSelect = (id, val) => {
                const sel = document.getElementById(id);
                if (!sel || !val) return;
                if (Array.from(sel.options).some((o) => o.value === val)) sel.value = val;
            };
            setSelect('pf_category', p.category);
            setSelect('pf_location', p.default_location);
            Domo.toast('Campi normalizzati in italiano! Verifica e salva.', 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = origHtml;
            }
        }
    }

    // ------------------------------------------------------------------------
    // 4. Generatore piano pulizie basato sui dati reali della casa
    // ------------------------------------------------------------------------
    function openCleaningPlanGenerator(onImported) {
        const body = showModal('Genera piano pulizie con AI', `
            <div id="aiCleanCtxBox"></div>
            <form id="aiCleanPlanForm" class="stack-md">
                <div class="field">
                    <label for="aiHouseDesc">Note o preferenze extra (opzionale)</label>
                    <textarea id="aiHouseDesc" placeholder="es. 110 mq, pavimenti in parquet, preferisco pulizie leggere lun-ven e approfondite il sabato (non serve riscrivere stanze o animali: Domo li legge gia!)"></textarea>
                    <small class="muted">Puoi lasciare vuoto questo campo: l'AI usa automaticamente le tue stanze, gli animali domestici, le aree esterne e le pulizie gia presenti.</small>
                </div>
                <div class="toolbar" style="justify-content:flex-end;">
                    <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                    <button type="submit" class="btn btn-ai" id="aiCleanPlanBtn">&#10024; Genera piano pulizie</button>
                </div>
            </form>
            <div id="aiCleanPlanResults" class="stack-sm"></div>
        `);

        let knownRooms = [];
        loadContextBanner('cleaning', body.querySelector('#aiCleanCtxBox'), (ctx) => {
            if (ctx && Array.isArray(ctx.house_rooms)) {
                knownRooms = ctx.house_rooms;
            }
        });

        const form = body.querySelector('#aiCleanPlanForm');
        const resBox = body.querySelector('#aiCleanPlanResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiCleanPlanBtn');
            btn.disabled = true;
            btn.textContent = 'Creazione piano...';
            resBox.innerHTML = '<p class="muted">Generazione piano su stanze reali, animali domestici e aree esterne...</p>';

            try {
                const res = await callAi('generate_cleaning_plan', {
                    description: body.querySelector('#aiHouseDesc').value.trim(),
                });
                const r = res.result || {};
                const tasks = Array.isArray(r.tasks) ? r.tasks : [];
                if (Array.isArray(res.house_rooms) && res.house_rooms.length) {
                    knownRooms = res.house_rooms;
                }

                const freqIt = {
                    daily: 'Giornaliera',
                    weekly: 'Settimanale',
                    monthly: 'Mensile',
                    seasonal: 'Stagionale',
                };

                resBox.innerHTML = `
                    ${r.summary ? `<div class="alert alert-info">${esc(r.summary)}</div>` : ''}
                    ${tasks.map((t, idx) => {
                        const roomOptions = '<option value="">— Nessuna stanza —</option>' + (knownRooms.length
                            ? knownRooms.map((rm) => `<option value="${esc(rm.label)}"${rm.label === t.room ? ' selected' : ''}>${esc(rm.label)}</option>`).join('')
                            : (t.room ? `<option value="${esc(t.room)}" selected>${esc(t.room)}</option>` : ''));
                        const fLabel = t.frequency_type === 'custom_days'
                            ? `Ogni ${esc(t.interval_days)} gg`
                            : (freqIt[t.frequency_type] || esc(t.frequency_type));
                        return `
                        <div class="pantry-row">
                            <div style="display:flex;align-items:flex-start;gap:0.6rem;flex:1;">
                                <input type="checkbox" class="ai-clean-cb" data-idx="${idx}" checked style="margin-top:0.25rem;">
                                <div style="flex:1;">
                                    <div style="display:flex;align-items:center;gap:0.4rem;flex-wrap:wrap;">
                                        <strong>${esc(t.title)}</strong>
                                        ${t.task_type ? `<span class="badge badge-mod-cleaning">${esc(t.task_type)}</span>` : ''}
                                        ${t.due_time ? `<span class="badge badge-info">&#128339; ${esc(t.due_time)}</span>` : ''}
                                        <span class="badge badge-primary">${fLabel}</span>
                                    </div>
                                    ${t.description ? `<div class="muted" style="font-size:0.8rem;margin-top:0.15rem;">${esc(t.description)}</div>` : ''}
                                </div>
                            </div>
                            <select class="select-inline ai-clean-room-sel" data-idx="${idx}" aria-label="Stanza" style="min-width:140px;font-size:0.82rem;padding:0.28rem 0.45rem;">
                                ${roomOptions}
                            </select>
                        </div>
                        `;
                    }).join('')}
                    ${tasks.length ? '<div class="toolbar" style="justify-content:flex-end;"><button type="button" class="btn btn-primary" id="aiCleanImportBtn">Importa attivita selezionate</button></div>' : ''}
                `;

                const impBtn = resBox.querySelector('#aiCleanImportBtn');
                if (impBtn) {
                    impBtn.addEventListener('click', async () => {
                        impBtn.disabled = true;
                        let count = 0;
                        const today = new Date().toISOString().slice(0, 10);
                        for (const cb of Array.from(resBox.querySelectorAll('.ai-clean-cb:checked'))) {
                            const idx = Number(cb.getAttribute('data-idx'));
                            const t = tasks[idx];
                            const roomSelEl = resBox.querySelector(`.ai-clean-room-sel[data-idx="${idx}"]`);
                            const chosenRoom = roomSelEl ? roomSelEl.value : (t.room || '');
                            await Domo.api('api/cleaning.php', {
                                method: 'POST',
                                body: {
                                    action: 'save',
                                    title: t.title,
                                    task_type: t.task_type || 'Pulizia stanza',
                                    room: chosenRoom,
                                    frequency_type: t.frequency_type || 'weekly',
                                    interval_days: t.interval_days || 7,
                                    next_due_at: today,
                                    due_time: t.due_time || '',
                                    description: t.description || '',
                                },
                            });
                            count++;
                        }
                        closeModal();
                        Domo.toast(`${count} attivita di pulizia importate!`, 'success');
                        if (typeof onImported === 'function') onImported();
                    });
                }
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
                btn.innerHTML = '&#10024; Genera piano pulizie';
            }
        });
    }

    // ------------------------------------------------------------------------
    // 5. Ottimizzatore tempo ("Ho N minuti oggi" con tempi storici reali)
    // ------------------------------------------------------------------------
    function openCleaningTimeOptimizer(onTaskDone) {
        const body = showModal('Ottimizzatore tempo (AI · Tempi reali)', `
            <form id="aiTimeOptForm" class="stack-sm">
                <div class="toolbar-group">
                    <label for="aiOptMins" style="font-weight:600;">Ho a disposizione:</label>
                    <input type="number" id="aiOptMins" class="input-inline" style="width:88px;" min="5" max="240" value="45">
                    <span>minuti oggi</span>
                    <button type="submit" class="btn btn-ai btn-sm" id="aiTimeOptBtn">&#10024; Crea sequenza</button>
                </div>
                <div class="pill-bar" id="aiOptQuickMins">
                    <button type="button" class="pill" data-mins="15">15 min</button>
                    <button type="button" class="pill" data-mins="30">30 min</button>
                    <button type="button" class="pill is-active" data-mins="45">45 min</button>
                    <button type="button" class="pill" data-mins="60">1 ora</button>
                    <button type="button" class="pill" data-mins="90">1h 30m</button>
                </div>
                <label class="checkbox-row" style="font-size:0.84rem;">
                    <input type="checkbox" id="aiOptIncludeOther" checked>
                    <span>Includi anche Manutenzioni e Giardino in scadenza</span>
                </label>
            </form>
            <div id="aiTimeOptResults" class="stack-sm"></div>
        `);

        const form = body.querySelector('#aiTimeOptForm');
        const minsInp = body.querySelector('#aiOptMins');
        const resBox = body.querySelector('#aiTimeOptResults');

        body.querySelector('#aiOptQuickMins').addEventListener('click', (ev) => {
            const p = ev.target.closest('[data-mins]');
            if (!p) return;
            minsInp.value = p.getAttribute('data-mins');
            body.querySelectorAll('#aiOptQuickMins .pill').forEach((b) => b.classList.remove('is-active'));
            p.classList.add('is-active');
        });

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiTimeOptBtn');
            btn.disabled = true;
            resBox.innerHTML = '<p class="muted">Calcolo sequenza reale incrociando scadenze, stanze e medie storiche...</p>';
            try {
                const res = await callAi('optimize_cleaning_time', {
                    minutes: Number(minsInp.value || 45),
                    include_other: body.querySelector('#aiOptIncludeOther').checked ? 1 : 0,
                });
                const r = res.result || {};
                const steps = Array.isArray(r.steps) ? r.steps : [];
                const totalEst = Number(r.total_estimated_minutes || 0);
                const availMin = Number(r.available_minutes || minsInp.value || 45);
                const histUsed = Number(r.historical_steps_count || 0);

                if (!steps.length) {
                    resBox.innerHTML = '<div class="alert alert-warning">Nessuna attivita rientra nel tempo indicato. Prova ad aumentare i minuti disponibili.</div>';
                    return;
                }

                resBox.innerHTML = `
                    <div class="alert alert-info">
                        <div>
                            ${r.summary ? `<strong>${esc(r.summary)}</strong><br>` : ''}
                            <small>Totale previsto: <strong>~${totalEst} min</strong> su ${availMin} min disponibili${histUsed > 0 ? ` · ${histUsed} basate su medie storiche reali` : ' · avvia il cronometro sulle attivita per calibrare le medie reali'}.</small>
                        </div>
                    </div>
                    ${steps.map((s, idx) => {
                        const isHist = s.time_source === 'historical';
                        const runs = Number(s.runs_count || 0);
                        const durLabel = isHist
                            ? `~${esc(s.estimated_minutes)} min (media storica${runs > 1 ? ' · ' + runs + ' esec.' : ''})`
                            : `~${esc(s.estimated_minutes)} min (stima)`;
                        const dom = s.domain || 'cleaning';
                        return `
                        <div class="pantry-row">
                            <div class="item-main">
                                <strong>${idx + 1}. ${esc(s.title)}</strong>
                                <div style="display:flex;gap:0.4rem;flex-wrap:wrap;margin-top:0.2rem;">
                                    ${s.due_time ? `<span class="badge badge-info">&#128339; ${esc(s.due_time)}</span>` : ''}
                                    ${(s.task_type && s.task_type !== 'Pulizia stanza') ? `<span class="badge badge-mod-${esc(dom)}">${esc(s.task_type)}</span>` : (dom !== 'cleaning' ? `<span class="badge badge-mod-${esc(dom)}">${esc(s.domain_label || dom)}</span>` : '')}
                                    <span class="badge badge-neutral">${esc(s.room)}</span>
                                    <span class="badge ${isHist ? 'badge-success' : 'badge-info'}">${durLabel}</span>
                                </div>
                                ${s.reason ? `<small class="muted">${esc(s.reason)}</small>` : ''}
                            </div>
                            ${s.task_id ? `
                                <div class="toolbar-group">
                                    <button type="button" class="btn btn-soft btn-sm" data-ai-start-timer="${esc(dom)}" data-ai-task-id="${s.task_id}" data-ai-task-title="${esc(s.title)}">&#9654; Inizia</button>
                                    <button type="button" class="btn btn-primary btn-sm" data-ai-done-task="${esc(dom)}" data-ai-done-id="${s.task_id}">&#10003; Fatto</button>
                                </div>
                            ` : ''}
                        </div>
                        `;
                    }).join('')}
                `;

                resBox.querySelectorAll('[data-ai-start-timer]').forEach((b) => {
                    b.addEventListener('click', async () => {
                        const dom = b.getAttribute('data-ai-start-timer');
                        const id = Number(b.getAttribute('data-ai-task-id'));
                        const title = b.getAttribute('data-ai-task-title') || '';
                        if (window.DomoTimer) {
                            await window.DomoTimer.start(dom, id, title);
                            closeModal();
                        }
                    });
                });

                resBox.querySelectorAll('[data-ai-done-task]').forEach((b) => {
                    b.addEventListener('click', async () => {
                        const dom = b.getAttribute('data-ai-done-task') || 'cleaning';
                        const id = Number(b.getAttribute('data-ai-done-id'));
                        const endpoint = dom === 'maintenance' ? 'api/maintenance.php' : (dom === 'garden' ? 'api/garden.php' : 'api/cleaning.php');
                        await Domo.api(endpoint, { method: 'POST', body: { action: 'complete', id } });
                        b.disabled = true;
                        b.textContent = 'Completata';
                        Domo.toast('Attivita completata e registrata!', 'success');
                        if (typeof onTaskDone === 'function') onTaskDone();
                    });
                });
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ------------------------------------------------------------------------
    // 6. Suggerimenti manutenzione stagionale (context-aware)
    // ------------------------------------------------------------------------
    function openSeasonalMaintenance(onImported) {
        const body = showModal('Controlli di manutenzione stagionale (AI)', `
            <div id="aiMaintCtxBox"></div>
            <form id="aiMaintForm" class="stack-md">
                <div class="field">
                    <label for="aiMaintCtx">Note o impianti aggiuntivi non ancora censiti (opzionale)</label>
                    <input type="text" id="aiMaintCtx" placeholder="es. Caldaia a condensazione, 2 condizionatori, fotovoltaico, camino...">
                </div>
                <div class="toolbar" style="justify-content:flex-end;">
                    <button type="button" class="btn btn-ghost" data-modal-close>Chiudi</button>
                    <button type="submit" class="btn btn-ai" id="aiMaintBtn">&#10024; Suggerisci controlli del periodo</button>
                </div>
            </form>
            <div id="aiMaintResults" class="stack-sm"></div>
        `);

        loadContextBanner('maintenance', body.querySelector('#aiMaintCtxBox'));
        const form = body.querySelector('#aiMaintForm');
        const resBox = body.querySelector('#aiMaintResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiMaintBtn');
            btn.disabled = true;
            resBox.innerHTML = '<p class="muted">Ricerca controlli stagionali consigliati...</p>';
            try {
                const res = await callAi('seasonal_maintenance', {
                    context: body.querySelector('#aiMaintCtx').value.trim(),
                });
                const r = res.result || {};
                const list = Array.isArray(r.suggestions) ? r.suggestions : [];

                resBox.innerHTML = `
                    ${r.season_note ? `<div class="alert alert-info">${esc(r.season_note)}</div>` : ''}
                    ${list.map((m, idx) => `
                        <label class="pantry-row" style="cursor:pointer;">
                            <div style="display:flex;align-items:center;gap:0.6rem;">
                                <input type="checkbox" class="ai-maint-cb" data-idx="${idx}" checked>
                                <div>
                                    <strong>${esc(m.title)}</strong>
                                    <span class="badge badge-neutral">${esc(m.category || 'Impianti')}</span>
                                    ${m.room ? `<span class="badge badge-info">${esc(m.room)}</span>` : ''}
                                    <span class="badge badge-warning">${esc(m.due_date)}</span>
                                    ${m.description ? `<div class="muted" style="font-size:0.8rem;">${esc(m.description)}</div>` : ''}
                                </div>
                            </div>
                        </label>
                    `).join('')}
                    ${list.length ? '<div class="toolbar" style="justify-content:flex-end;"><button type="button" class="btn btn-primary" id="aiMaintImportBtn">Importa scadenze selezionate</button></div>' : ''}
                `;

                const impBtn = resBox.querySelector('#aiMaintImportBtn');
                if (impBtn) {
                    impBtn.addEventListener('click', async () => {
                        impBtn.disabled = true;
                        let count = 0;
                        for (const cb of Array.from(resBox.querySelectorAll('.ai-maint-cb:checked'))) {
                            const m = list[Number(cb.getAttribute('data-idx'))];
                            await Domo.api('api/maintenance.php', {
                                method: 'POST',
                                body: {
                                    action: 'save',
                                    title: m.title,
                                    category: m.category || 'Interventi Casa',
                                    room: m.room || '',
                                    due_date: m.due_date || new Date().toISOString().slice(0, 10),
                                    remind_days_before: m.remind_days_before ?? 14,
                                    is_recurring: m.is_recurring ? 1 : 0,
                                    recurrence_unit: m.recurrence_unit || 'none',
                                    recurrence_value: m.recurrence_value || 0,
                                    description: m.description || '',
                                },
                            });
                            count++;
                        }
                        closeModal();
                        Domo.toast(`${count} manutenzioni importate!`, 'success');
                        if (typeof onImported === 'function') onImported();
                    });
                }
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ------------------------------------------------------------------------
    // 7. Verifica autonomia scorte animali
    // ------------------------------------------------------------------------
    async function openPetStockAudit() {
        const body = showModal('Verifica autonomia scorte animali (AI)', '<p class="muted">Incrocio terapie, dosaggi e giacenze in dispensa...</p>');
        try {
            const res = await callAi('pet_stock_audit');
            const r = res.result || {};
            const alerts = Array.isArray(r.alerts) ? r.alerts : [];
            const toneMap = { urgent: 'badge-danger', warning: 'badge-warning', ok: 'badge-success' };

            body.innerHTML = `
                ${res.context_summary ? `<div class="muted" style="font-size:0.82rem;"><strong>Contesto analizzato:</strong> ${esc(res.context_summary)}</div>` : ''}
                ${r.summary ? `<div class="alert alert-info">${esc(r.summary)}</div>` : ''}
                ${alerts.length ? alerts.map((a, idx) => `
                    <div class="pantry-row">
                        <div class="item-main">
                            <div style="display:flex;gap:0.4rem;align-items:center;flex-wrap:wrap;">
                                <strong>${esc(a.pet_name)} · ${esc(a.item_name)}</strong>
                                <span class="badge ${toneMap[a.status] || 'badge-neutral'}">${esc(a.status)}</span>
                                ${a.estimated_days_left != null ? `<span class="badge badge-neutral">~${esc(a.estimated_days_left)} gg</span>` : ''}
                                ${a.already_in_shopping ? '<span class="badge badge-warning">Gia in lista spesa</span>' : ''}
                            </div>
                            <small class="muted">${esc(a.recommendation)}</small>
                        </div>
                        ${(a.suggest_shopping && !a.already_in_shopping) ? `<button type="button" class="btn btn-soft btn-sm" data-ai-pet-shop="${idx}">+ Lista Spesa</button>` : ''}
                    </div>
                `).join('') : '<p class="muted">Nessuna criticita rilevata sulle scorte.</p>'}
            `;

            body.querySelectorAll('[data-ai-pet-shop]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const a = alerts[Number(btn.getAttribute('data-ai-pet-shop'))];
                    await Domo.api('api/shopping.php', {
                        method: 'POST',
                        body: {
                            action: 'add',
                            item_name: a.item_name,
                            category: 'Animali',
                            quantity: a.quantity || 1,
                            unit: a.unit || 'pz',
                            source_type: 'pet_supply',
                            notes: `Per ${a.pet_name} (controllo autonomia AI)`,
                        },
                    });
                    btn.disabled = true;
                    btn.textContent = 'Aggiunto';
                    Domo.toast(`"${a.item_name}" aggiunto alla Lista della Spesa!`, 'success');
                });
            });
        } catch (err) {
            body.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    // ------------------------------------------------------------------------
    // 8. Riepilogo pre-visita veterinaria
    // ------------------------------------------------------------------------
    function openPetVetSummary(petsList) {
        if (!petsList || !petsList.length) {
            Domo.toast('Registra prima almeno un animale.', 'warning');
            return;
        }
        const body = showModal('Riepilogo pre-visita veterinaria (AI)', `
            <form id="aiVetForm" class="toolbar-group">
                <select id="aiVetPetSel" class="select-inline" style="flex:1;">
                    ${petsList.map((p) => `<option value="${p.id}">${esc(p.name)} (${esc(p.species)})</option>`).join('')}
                </select>
                <button type="submit" class="btn btn-ai btn-sm" id="aiVetBtn">&#10024; Genera scheda</button>
            </form>
            <div id="aiVetResults" class="stack-md"></div>
        `);

        const form = body.querySelector('#aiVetForm');
        const resBox = body.querySelector('#aiVetResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiVetBtn');
            btn.disabled = true;
            resBox.innerHTML = '<p class="muted">Sintesi di vaccini, terapie e storico operativo...</p>';
            try {
                const res = await callAi('pet_vet_summary', {
                    pet_id: Number(body.querySelector('#aiVetPetSel').value),
                });
                const r = res.result || {};
                const listBlock = (title, arr) => (arr && arr.length)
                    ? `<div><strong>${esc(title)}</strong><ul style="margin:0.3rem 0 0 1.2rem;">${arr.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></div>`
                    : '';

                const plainText = [
                    r.header || '',
                    '',
                    'VACCINI:', ...(r.vaccines_summary || []).map((x) => '- ' + x),
                    '',
                    'TERAPIE E ANTIPARASSITARI:', ...(r.therapies_summary || []).map((x) => '- ' + x),
                    '',
                    'EVENTI RECENTI:', ...(r.recent_events || []).map((x) => '- ' + x),
                    '',
                    'DOMANDE PER IL VETERINARIO:', ...(r.questions_for_vet || []).map((x) => '- ' + x),
                    r.notes ? '\nNOTE: ' + r.notes : '',
                ].join('\n');

                resBox.innerHTML = `
                    <div class="lookup-result stack-sm">
                        <h4>${esc(r.header || 'Scheda pre-visita')}</h4>
                        ${listBlock('Vaccini', r.vaccines_summary)}
                        ${listBlock('Terapie e trattamenti', r.therapies_summary)}
                        ${listBlock('Ultimi eventi registrati', r.recent_events)}
                        ${listBlock('Domande utili per il veterinario', r.questions_for_vet)}
                        ${r.notes ? `<p class="muted">${esc(r.notes)}</p>` : ''}
                    </div>
                    <div class="toolbar" style="justify-content:flex-end;">
                        <button type="button" class="btn btn-soft btn-sm" id="aiVetCopyBtn">Copia testo scheda</button>
                    </div>
                `;
                resBox.querySelector('#aiVetCopyBtn').addEventListener('click', async () => {
                    try {
                        await navigator.clipboard.writeText(plainText);
                        Domo.toast('Scheda copiata negli appunti!', 'success');
                    } catch (e) {
                        Domo.toast('Impossibile copiare automaticamente.', 'warning');
                    }
                });
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ------------------------------------------------------------------------
    // 9. Consigli lavori del mese — Giardino e Piante (context-aware)
    // ------------------------------------------------------------------------
    function openGardenMonthTips(onImported) {
        const body = showModal('Consigli lavori del mese — Giardino (AI)', `
            <div id="aiGardenCtxBox"></div>
            <form id="aiGardenForm" class="stack-sm">
                <div class="toolbar-group">
                    <input type="text" id="aiGardenClimate" class="input-inline" style="flex:1;" placeholder="Zona climatica o esposizione (opzionale, es. Nord Italia, terrazzo assolato)">
                    <button type="submit" class="btn btn-ai btn-sm" id="aiGardenBtn">&#10024; Suggerisci lavori</button>
                </div>
            </form>
            <div id="aiGardenResults" class="stack-sm"></div>
        `);

        loadContextBanner('garden', body.querySelector('#aiGardenCtxBox'));
        const form = body.querySelector('#aiGardenForm');
        const resBox = body.querySelector('#aiGardenResults');

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = body.querySelector('#aiGardenBtn');
            btn.disabled = true;
            resBox.innerHTML = '<p class="muted">Elaborazione lavori stagionali per le tue piante...</p>';
            try {
                const res = await callAi('garden_month_tips', {
                    climate: body.querySelector('#aiGardenClimate').value.trim(),
                });
                const r = res.result || {};
                const tasks = Array.isArray(r.tasks) ? r.tasks : [];

                resBox.innerHTML = `
                    ${r.month_overview ? `<div class="alert alert-info">${esc(r.month_overview)}</div>` : ''}
                    ${tasks.map((t, idx) => `
                        <label class="pantry-row" style="cursor:pointer;">
                            <div style="display:flex;align-items:center;gap:0.6rem;">
                                <input type="checkbox" class="ai-garden-cb" data-idx="${idx}" checked>
                                <div>
                                    <strong>${esc(t.title)}</strong>
                                    <span class="badge badge-neutral">${esc(t.zone_or_plant)}</span>
                                    <span class="badge badge-success">${esc(t.activity_type)}</span>
                                    ${t.description ? `<div class="muted" style="font-size:0.8rem;">${esc(t.description)}</div>` : ''}
                                </div>
                            </div>
                        </label>
                    `).join('')}
                    ${tasks.length ? '<div class="toolbar" style="justify-content:flex-end;"><button type="button" class="btn btn-primary" id="aiGardenImportBtn">Importa lavori selezionati</button></div>' : ''}
                `;

                const impBtn = resBox.querySelector('#aiGardenImportBtn');
                if (impBtn) {
                    impBtn.addEventListener('click', async () => {
                        impBtn.disabled = true;
                        let count = 0;
                        const today = new Date().toISOString().slice(0, 10);
                        for (const cb of Array.from(resBox.querySelectorAll('.ai-garden-cb:checked'))) {
                            const t = tasks[Number(cb.getAttribute('data-idx'))];
                            await Domo.api('api/garden.php', {
                                method: 'POST',
                                body: {
                                    action: 'save',
                                    title: t.title,
                                    zone_or_plant: t.zone_or_plant || 'Giardino',
                                    activity_type: t.activity_type || 'general',
                                    schedule_mode: t.schedule_mode || 'seasonal',
                                    interval_days: t.interval_days || 14,
                                    active_seasons: Array.isArray(t.active_seasons) ? t.active_seasons : [],
                                    next_due_at: t.next_due_at || today,
                                    description: t.description || '',
                                },
                            });
                            count++;
                        }
                        closeModal();
                        Domo.toast(`${count} lavori giardino aggiunti!`, 'success');
                        if (typeof onImported === 'function') onImported();
                    });
                }
            } catch (err) {
                resBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ------------------------------------------------------------------------
    // 10. Dashboard: Briefing Domestico compatto (con cache giornaliera locale)
    // ------------------------------------------------------------------------
    const BRIEFING_CACHE_KEY = 'domo_dash_briefing_v2';

    function renderBriefingData(containerEl, r, generatedAt) {
        if (!containerEl || !r) return;
        const priorities = Array.isArray(r.priorities) ? r.priorities : [];
        const urgMap = { high: 'badge-danger', medium: 'badge-warning', low: 'badge-info' };
        const urgLabel = { high: 'Alta', medium: 'Media', low: 'Info' };

        containerEl.innerHTML = `
            ${r.greeting ? `<p class="ops-briefing-lead">${esc(r.greeting)}</p>` : ''}
            <ul class="ops-briefing-list">
                ${priorities.map((p) => `
                    <li class="ops-briefing-item">
                        <a class="ops-briefing-link" href="${esc(Domo.url('index.php?page=' + encodeURIComponent(p.page || 'dashboard')))}">
                            <span class="ops-briefing-dot" aria-hidden="true"></span>
                            <div class="ops-briefing-text">
                                <strong>${esc(p.title)}</strong>
                                ${p.action_hint ? `<small class="muted">${esc(p.action_hint)}</small>` : ''}
                            </div>
                            <span class="badge ${urgMap[p.urgency] || 'badge-neutral'}">${esc(urgLabel[p.urgency] || p.urgency || 'info')}</span>
                        </a>
                    </li>
                `).join('')}
            </ul>
            ${r.quick_tip ? `<div class="ops-briefing-tip">${esc(r.quick_tip)}</div>` : ''}
            ${generatedAt ? `<small class="muted ops-briefing-ts">Aggiornato alle ${esc(generatedAt)}</small>` : ''}
        `;
    }

    function renderCachedBriefing(containerEl) {
        if (!containerEl) return false;
        try {
            const raw = localStorage.getItem(BRIEFING_CACHE_KEY);
            if (!raw) return false;
            const cached = JSON.parse(raw);
            const today = new Date().toISOString().slice(0, 10);
            if (cached && cached.date === today && cached.result) {
                renderBriefingData(containerEl, cached.result, cached.time || '');
                return true;
            }
        } catch (e) {}
        return false;
    }

    async function runDashboardBriefing(containerEl, btnEl) {
        if (!containerEl) return;
        const origLabel = btnEl ? btnEl.innerHTML : '&#10024; Genera nuovo briefing';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.textContent = 'Generazione briefing...';
        }
        containerEl.innerHTML = '<p class="muted" style="font-size:0.86rem;">Analisi scadenze, dispensa, pulizie e terapie di oggi...</p>';

        try {
            const res = await callAi('dashboard_briefing');
            const r = res.result || {};
            const now = new Date();
            const hhmm = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
            try {
                localStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
                    date: now.toISOString().slice(0, 10),
                    time: hhmm,
                    result: r,
                }));
            } catch (e) {}
            renderBriefingData(containerEl, r, hhmm);
        } catch (err) {
            containerEl.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = origLabel;
            }
        }
    }

    window.DomoAI = {
        openShoppingParser,
        openWeeklyMenu,
        normalizeProductForm,
        openCleaningPlanGenerator,
        openCleaningTimeOptimizer,
        openSeasonalMaintenance,
        openPetStockAudit,
        openPetVetSummary,
        openGardenMonthTips,
        runDashboardBriefing,
        renderCachedBriefing,
    };
})();
