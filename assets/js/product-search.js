/**
 * Domo - Widget Ricerca Prodotti per Nome/Marca (Livello 1 Locale + Livello 2 Online OFF/OPF).
 *
 * - Ricerca locale immediata (>= 3 caratteri) sul catalogo privato MySQL/SQLite.
 * - Pulsante dedicato "Cerca nei database online" (Open Food Facts + Open Products Facts)
 *   con anteprima CSP-safe e pulsante "Importa e usa" 1-click.
 */
(function () {
    'use strict';

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function ensureModal() {
        let backdrop = document.getElementById('domoProductSearchModal');
        if (backdrop) return backdrop;

        backdrop = document.createElement('div');
        backdrop.id = 'domoProductSearchModal';
        backdrop.className = 'modal-backdrop';
        backdrop.hidden = true;
        backdrop.innerHTML = `
            <div class="modal" style="max-width:720px;" role="dialog" aria-modal="true" aria-labelledby="psModalTitle">
                <div class="modal-header">
                    <h3 id="psModalTitle">Cerca prodotto per nome o marca</h3>
                    <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
                </div>
                <div class="stack-md">
                    <form id="psSearchForm" class="toolbar-group" style="width:100%;">
                        <input type="search" id="psQueryInput" class="input-inline" style="flex:1;min-width:210px;"
                               placeholder="es. latte intero Granarolo, croccantini, detersivo piatti..." autocomplete="off">
                        <button type="submit" class="btn btn-primary btn-sm" id="psOnlineBtn">Cerca nei database online</button>
                    </form>
                    <p class="muted" style="font-size:0.82rem;">
                        Digitando almeno 3 caratteri cerchiamo subito nel <strong>catalogo locale privato</strong>; premi <strong>"Cerca nei database online"</strong> per interrogare Open Food Facts e Open Products Facts.
                    </p>
                    <div id="psLocalSection" class="stack-sm" hidden>
                        <div class="toolbar">
                            <strong style="font-size:0.9rem;">Risultati nel catalogo locale</strong>
                            <span class="badge badge-success" id="psLocalCount">0</span>
                        </div>
                        <div id="psLocalList" class="stack-sm"></div>
                    </div>
                    <div id="psOnlineSection" class="stack-sm" hidden>
                        <div class="toolbar">
                            <strong style="font-size:0.9rem;">Risultati nei database online (Open Food / Products Facts)</strong>
                            <span class="badge badge-info" id="psOnlineMeta">0</span>
                        </div>
                        <div id="psOnlineList" class="stack-sm"></div>
                    </div>
                </div>
            </div>
        `;
        document.body.appendChild(backdrop);
        return backdrop;
    }

    function open(options = {}) {
        const mode = options.mode || 'catalog'; // 'shopping' | 'pantry' | 'catalog'
        const onSelected = options.onSelected || null;
        const actionLabel = mode === 'shopping'
            ? 'Importa e aggiungi a Spesa'
            : (mode === 'pantry' ? 'Importa e usa in Dispensa' : 'Importa nel Catalogo');
        const localLabel = mode === 'shopping'
            ? '+ Aggiungi a Spesa'
            : (mode === 'pantry' ? 'Usa in Dispensa' : 'Apri scheda');

        const backdrop = ensureModal();
        const titleEl = backdrop.querySelector('#psModalTitle');
        const form = backdrop.querySelector('#psSearchForm');
        const inp = backdrop.querySelector('#psQueryInput');
        const onlineBtn = backdrop.querySelector('#psOnlineBtn');
        const localSec = backdrop.querySelector('#psLocalSection');
        const localList = backdrop.querySelector('#psLocalList');
        const localCount = backdrop.querySelector('#psLocalCount');
        const onlineSec = backdrop.querySelector('#psOnlineSection');
        const onlineList = backdrop.querySelector('#psOnlineList');
        const onlineMeta = backdrop.querySelector('#psOnlineMeta');

        titleEl.textContent = mode === 'shopping'
            ? 'Cerca prodotto da aggiungere alla Spesa'
            : (mode === 'pantry' ? 'Cerca prodotto da caricare in Dispensa' : 'Cerca prodotto per nome o marca');

        inp.value = options.initialQuery || '';
        localSec.hidden = true;
        onlineSec.hidden = true;
        localList.innerHTML = '';
        onlineList.innerHTML = '';
        backdrop.hidden = false;

        let localItems = [];
        let onlineItems = [];
        let debounceTimer = null;

        async function runLocalSearch() {
            const q = inp.value.trim();
            if (q.length < 3) {
                localSec.hidden = true;
                localList.innerHTML = '';
                return;
            }
            try {
                const res = await Domo.api('api/product_search.php?scope=local&q=' + encodeURIComponent(q));
                localItems = res.items || [];
                localSec.hidden = false;
                localCount.textContent = String(localItems.length);
                if (!localItems.length) {
                    localList.innerHTML = '<div class="muted" style="font-size:0.86rem;">Nessun prodotto corrispondente nel catalogo locale. Premi "Cerca nei database online".</div>';
                    return;
                }
                localList.innerHTML = localItems.map((p, idx) => `
                    <div class="pantry-row">
                        <div class="item-main">
                            <div style="display:flex;align-items:center;gap:0.4rem;flex-wrap:wrap;">
                                <strong>${esc(p.name)}</strong>
                                ${p.brand ? `<span class="muted" style="font-size:0.84rem;">· ${esc(p.brand)}</span>` : ''}
                                <span class="badge badge-neutral">${esc(p.category || 'Altro')}</span>
                                ${p.ean ? `<code>${esc(p.ean)}</code>` : ''}
                            </div>
                        </div>
                        <button type="button" class="btn btn-soft btn-sm" data-ps-local="${idx}">${esc(localLabel)}</button>
                    </div>
                `).join('');
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }

        async function runOnlineSearch() {
            const q = inp.value.trim();
            if (q.length < 3) {
                Domo.toast('Digita almeno 3 caratteri per cercare nei database online.', 'warning');
                return;
            }
            onlineBtn.disabled = true;
            onlineBtn.textContent = 'Ricerca online...';
            onlineSec.hidden = false;
            onlineMeta.className = 'badge badge-info';
            onlineMeta.textContent = '...';
            onlineList.innerHTML = '<p class="muted">Interrogazione Open Food Facts e Open Products Facts in corso...</p>';

            try {
                const res = await Domo.api('api/product_search.php?scope=online&q=' + encodeURIComponent(q));
                onlineItems = res.items || [];
                const warnings = Array.isArray(res.warnings) ? res.warnings : [];
                onlineMeta.textContent = onlineItems.length + (res.cached ? ' (cache)' : '');

                const warnHtml = warnings.length
                    ? `<div class="alert alert-warning" style="font-size:0.84rem;"><strong>Avviso sorgente esterna:</strong> ${esc(warnings.join(' · '))}</div>`
                    : '';

                if (!onlineItems.length) {
                    onlineList.innerHTML = warnHtml + '<div class="empty-inline">Nessun prodotto trovato nei database esterni per questa ricerca.</div>';
                    return;
                }
                onlineList.innerHTML = warnHtml + onlineItems.map((p, idx) => `
                    <div class="pantry-row">
                        <div style="display:flex;align-items:center;gap:0.75rem;flex:1;min-width:200px;">
                            ${p.thumb_url ? `<img src="${esc(p.thumb_url)}" alt="" width="46" height="46" style="width:46px;height:46px;object-fit:contain;border-radius:8px;background:var(--domo-bg-subtle);flex-shrink:0;" loading="lazy">` : ''}
                            <div class="item-main">
                                <strong>${esc(p.name)}</strong>
                                <div style="display:flex;gap:0.35rem;flex-wrap:wrap;align-items:center;margin-top:0.15rem;">
                                    ${p.brand ? `<span class="muted" style="font-size:0.82rem;">${esc(p.brand)}</span>` : ''}
                                    <span class="badge badge-primary">${esc(p.category || 'Altro')}</span>
                                    <span class="badge ${p.lookup_source === 'openfoodfacts' ? 'badge-success' : 'badge-info'}">
                                        ${p.lookup_source === 'openfoodfacts' ? 'Alimentari' : 'Casa/Altro'}
                                    </span>
                                    ${p.ean ? `<code>${esc(p.ean)}</code>` : ''}
                                </div>
                                ${p.notes ? `<small class="muted">${esc(p.notes)}</small>` : ''}
                            </div>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm" data-ps-online="${idx}">${esc(actionLabel)}</button>
                    </div>
                `).join('');
            } catch (err) {
                onlineMeta.className = 'badge badge-danger';
                onlineMeta.textContent = 'Errore';
                onlineList.innerHTML = `
                    <div class="alert alert-danger" style="font-size:0.86rem;">
                        <div>
                            <strong>Ricerca online non riuscita:</strong><br>
                            ${esc(err.message || 'Errore di connessione verso i database esterni.')}
                        </div>
                    </div>
                `;
            } finally {
                onlineBtn.disabled = false;
                onlineBtn.textContent = 'Cerca nei database online';
            }
        }

        inp.oninput = () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(runLocalSearch, 250);
        };

        form.onsubmit = (ev) => {
            ev.preventDefault();
            runLocalSearch();
            runOnlineSearch();
        };

        localList.onclick = async (ev) => {
            const btn = ev.target.closest('[data-ps-local]');
            if (!btn) return;
            const prod = localItems[Number(btn.getAttribute('data-ps-local'))];
            if (!prod) return;
            if (mode === 'shopping') {
                btn.disabled = true;
                try {
                    await Domo.api('api/shopping.php', {
                        method: 'POST',
                        body: { action: 'add', product_id: prod.id, quantity: 1 },
                    });
                    backdrop.hidden = true;
                    Domo.toast(`"${prod.name}" aggiunto alla Lista della Spesa!`, 'success');
                    if (typeof onSelected === 'function') onSelected(prod);
                } catch (err) {
                    Domo.toast(err.message, 'danger');
                    btn.disabled = false;
                }
            } else {
                backdrop.hidden = true;
                if (typeof onSelected === 'function') onSelected(prod);
            }
        };

        onlineList.onclick = async (ev) => {
            const btn = ev.target.closest('[data-ps-online]');
            if (!btn) return;
            const prod = onlineItems[Number(btn.getAttribute('data-ps-online'))];
            if (!prod) return;
            btn.disabled = true;
            btn.textContent = 'Importazione...';
            try {
                const res = await Domo.api('api/product_search.php', {
                    method: 'POST',
                    body: Object.assign({ action: 'import', target: mode }, prod),
                });
                backdrop.hidden = true;
                const savedProd = res.product || prod;
                if (mode === 'shopping') {
                    Domo.toast(`"${savedProd.name}" importato nel catalogo e aggiunto alla Spesa!`, 'success');
                } else if (mode === 'pantry') {
                    Domo.toast(`"${savedProd.name}" importato nel catalogo: completa giacenza/scadenza.`, 'success');
                } else {
                    Domo.toast(`"${savedProd.name}" importato nel catalogo privato!`, 'success');
                }
                if (typeof onSelected === 'function') onSelected(savedProd);
            } catch (err) {
                Domo.toast(err.message, 'danger');
                btn.disabled = false;
                btn.textContent = actionLabel;
            }
        };

        window.setTimeout(() => {
            inp.focus();
            if (inp.value.trim().length >= 3) {
                runLocalSearch();
            }
        }, 40);
    }

    /**
     * Aggancia autocompletamento locale immediato (>= 3 caratteri) a un campo input testuale,
     * con opzione rapida "Cerca nei database online" in coda ai suggerimenti.
     */
    function attachInlineSuggest(inputEl, options = {}) {
        if (!inputEl) return;
        const mode = options.mode || 'shopping';
        const onPickLocal = options.onPickLocal || null;
        const onImportedOnline = options.onImportedOnline || null;

        let box = inputEl.parentElement.querySelector('.ps-suggest-box');
        if (!box) {
            box = document.createElement('div');
            box.className = 'ps-suggest-box';
            box.hidden = true;
            inputEl.parentElement.style.position = 'relative';
            inputEl.parentElement.appendChild(box);
        }

        let timer = null;
        let lastItems = [];

        inputEl.addEventListener('input', () => {
            clearTimeout(timer);
            const q = inputEl.value.trim();
            if (q.length < 3) {
                box.hidden = true;
                return;
            }
            timer = setTimeout(async () => {
                try {
                    const res = await Domo.api('api/product_search.php?scope=local&q=' + encodeURIComponent(q));
                    lastItems = res.items || [];
                    const rows = lastItems.slice(0, 6).map((p, idx) => `
                        <button type="button" class="ps-suggest-item" data-ps-sug="${idx}">
                            <span><strong>${esc(p.name)}</strong>${p.brand ? ' · ' + esc(p.brand) : ''}</span>
                            <span class="badge badge-neutral">${esc(p.category || 'Altro')}</span>
                        </button>
                    `).join('');
                    box.innerHTML = rows + `
                        <button type="button" class="ps-suggest-item ps-suggest-online" data-ps-open-online="1">
                            <span>Cerca "${esc(q)}" nei database online</span>
                            <span class="badge badge-primary">Online</span>
                        </button>
                    `;
                    box.hidden = false;
                } catch (e) {
                    box.hidden = true;
                }
            }, 220);
        });

        box.addEventListener('click', (ev) => {
            const sug = ev.target.closest('[data-ps-sug]');
            if (sug) {
                const prod = lastItems[Number(sug.getAttribute('data-ps-sug'))];
                box.hidden = true;
                if (prod && typeof onPickLocal === 'function') onPickLocal(prod);
                return;
            }
            if (ev.target.closest('[data-ps-open-online]')) {
                box.hidden = true;
                open({
                    mode,
                    initialQuery: inputEl.value.trim(),
                    onSelected: onImportedOnline,
                });
            }
        });

        document.addEventListener('click', (ev) => {
            if (!box.hidden && !box.contains(ev.target) && ev.target !== inputEl) {
                box.hidden = true;
            }
        });
    }

    window.DomoProductSearch = {
        open,
        attachInlineSuggest,
    };
})();
