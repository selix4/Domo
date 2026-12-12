/**
 * Domo - Scanner Codici a Barre EAN "Modalita Cassa" 100% Locale (Zero CDN Esterni).
 *
 * Funzionalita:
 * 1. Motore di decodifica CSP-safe ('self'): Web BarcodeDetector nativo + fallback canvas locale
 *    (assets/js/vendor/barcode-ean-decoder.min.js) + input manuale / lettore USB-Bluetooth.
 * 2. Modalita Cassa:
 *    - Switcher rapido destinazione: Lista Spesa / Dispensa nella stessa finestra scanner.
 *    - Barra moltiplicatori pre-scansione (1x, 2x, 3x, 4x, 6x) + campo quantita modificabile + blocco.
 *    - Toggle persistente (localStorage) "Chiedi quantita ad ogni scansione":
 *      * ON  -> overlay di conferma rapida con autofocus + select() sulla quantita e Invio per salvare e continuare.
 *      * OFF -> scansione diretta 1-bip con moltiplicatore attivo, toast istantaneo e scansione continua.
 *    - Mappatura automatica Reparto Spesa -> Ubicazione Dispensa con badge ubicazione cliccabile per cambio al volo.
 * 3. Retrocompatibilita completa con chiamate semplici { onDetected(ean) }.
 */
(function () {
    'use strict';

    const STORAGE_ASK_QTY_KEY = 'domo_scanner_ask_qty_v1';
    const STORAGE_LOCK_QTY_KEY = 'domo_scanner_lock_qty_v1';
    const SAME_EAN_COOLDOWN_MS = 1600;

    let activeStream = null;
    let scanRaf = null;
    let localDecoderPromise = null;
    let scanCanvas = null;
    let audioCtx = null;

    let session = null;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtQty(n) {
        const num = Number(n);
        if (!Number.isFinite(num) || num <= 0) return '1';
        return Number.isInteger(num) ? String(num) : String(Number(num.toFixed(2)));
    }

    function readBoolStorage(key, fallbackVal) {
        try {
            const raw = localStorage.getItem(key);
            if (raw === null) return fallbackVal;
            return raw === '1' || raw === 'true';
        } catch (e) {
            return fallbackVal;
        }
    }

    function writeBoolStorage(key, val) {
        try {
            localStorage.setItem(key, val ? '1' : '0');
        } catch (e) {}
    }

    function playCashierBeep(isSuccess = true) {
        try {
            if (navigator.vibrate) {
                navigator.vibrate(isSuccess ? 55 : [40, 40, 40]);
            }
        } catch (e) {}
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            if (!audioCtx) audioCtx = new Ctx();
            if (audioCtx.state === 'suspended') {
                audioCtx.resume().catch(() => {});
            }
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = 'sine';
            osc.frequency.value = isSuccess ? 1046.5 : 440;
            gain.gain.setValueAtTime(0.001, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.09, audioCtx.currentTime + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + (isSuccess ? 0.11 : 0.22));
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start();
            osc.stop(audioCtx.currentTime + (isSuccess ? 0.12 : 0.23));
        } catch (e) {}
    }

    function loadLocalDecoder() {
        if (window.DomoLocalEanDecoder) {
            return Promise.resolve(window.DomoLocalEanDecoder);
        }
        if (localDecoderPromise) {
            return localDecoderPromise;
        }
        localDecoderPromise = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = window.Domo ? window.Domo.url('assets/js/vendor/barcode-ean-decoder.min.js') : './assets/js/vendor/barcode-ean-decoder.min.js';
            s.async = true;
            s.onload = () => resolve(window.DomoLocalEanDecoder);
            s.onerror = () => reject(new Error('Impossibile caricare il decoder EAN locale.'));
            document.head.appendChild(s);
        });
        return localDecoderPromise;
    }

    function ensureModal() {
        let backdrop = document.getElementById('domoBarcodeModal');
        if (backdrop) return backdrop;

        backdrop = document.createElement('div');
        backdrop.id = 'domoBarcodeModal';
        backdrop.className = 'modal-backdrop';
        backdrop.hidden = true;
        backdrop.innerHTML = `
            <div class="modal bc-modal" role="dialog" aria-modal="true" aria-labelledby="barcodeModalTitle">
                <div class="modal-header">
                    <div>
                        <h3 id="barcodeModalTitle">Scanner EAN · Modalit&agrave; Cassa</h3>
                        <p class="muted" id="barcodeSubtitle" style="font-size:0.78rem;margin:0.1rem 0 0;">Scansione continua con fotocamera o lettore USB/Bluetooth</p>
                    </div>
                    <button type="button" class="icon-btn" id="barcodeCloseBtn" aria-label="Chiudi">&times;</button>
                </div>

                <div class="stack-sm">
                    <!-- Barra Modalita Cassa: destinazione + moltiplicatori + toggle conferma -->
                    <div class="bc-cashier-controls" id="bcCashierControls" hidden>
                        <div class="bc-target-row" id="bcTargetRow">
                            <div class="bc-target-switch" role="group" aria-label="Destinazione scansione">
                                <button type="button" class="bc-target-btn" data-bc-target="shopping">&#128722; Lista Spesa</button>
                                <button type="button" class="bc-target-btn" data-bc-target="pantry">&#128230; Dispensa</button>
                            </div>
                            <span class="badge badge-primary" id="bcSessionCountBadge" hidden>0 scansionati</span>
                        </div>

                        <div class="bc-qty-bar">
                            <div class="bc-mult-group" role="group" aria-label="Moltiplicatore quantita">
                                <button type="button" class="bc-mult-btn is-active" data-bc-mult="1">1&times;</button>
                                <button type="button" class="bc-mult-btn" data-bc-mult="2">2&times;</button>
                                <button type="button" class="bc-mult-btn" data-bc-mult="3">3&times;</button>
                                <button type="button" class="bc-mult-btn" data-bc-mult="4">4&times;</button>
                                <button type="button" class="bc-mult-btn" data-bc-mult="6">6&times;</button>
                            </div>
                            <div class="bc-qty-manual">
                                <input type="number" id="bcQtyInput" min="0.01" step="any" value="1" aria-label="Quantita pre-scansione" title="Quantita pre-scansione">
                                <button type="button" class="bc-lock-btn" id="bcLockQtyBtn" title="Mantieni quantita tra le scansioni" aria-pressed="false">&#128275;</button>
                            </div>
                        </div>

                        <label class="bc-ask-toggle">
                            <input type="checkbox" id="bcAskQtyToggle">
                            <span>Chiedi quantit&agrave; ad ogni scansione <small class="muted">(conferma rapida con Invio)</small></span>
                        </label>
                    </div>

                    <!-- Stage fotocamera + Overlay conferma rapida post-scansione -->
                    <div class="scanner-stage bc-scanner-stage" id="barcodeStage">
                        <video id="barcodeVideo" playsinline muted hidden></video>
                        <div class="scanner-guide" aria-hidden="true"></div>

                        <div class="bc-confirm-overlay" id="bcConfirmOverlay" hidden>
                            <form id="bcConfirmForm" class="bc-confirm-card">
                                <div class="bc-confirm-head">
                                    <span class="badge badge-primary" id="bcOvTargetBadge">Dispensa</span>
                                    <span class="badge badge-neutral" id="bcOvCatBadge" hidden></span>
                                </div>
                                <div class="bc-confirm-title" id="bcOvName">Prodotto</div>
                                <div class="muted bc-confirm-sub" id="bcOvMeta"></div>

                                <div class="bc-confirm-fields">
                                    <div class="field" id="bcOvNameField" hidden>
                                        <label for="bcOvManualName">Nome prodotto *</label>
                                        <input type="text" id="bcOvManualName" placeholder="Inserisci nome prodotto..." maxlength="191">
                                    </div>
                                    <div class="bc-confirm-inline-row">
                                        <div class="field bc-confirm-qty-field">
                                            <label for="bcOvQty">Quantit&agrave;</label>
                                            <input type="number" id="bcOvQty" min="0.01" step="any" value="1" required>
                                        </div>
                                        <div class="field bc-confirm-loc-field" id="bcOvLocWrap" hidden>
                                            <label for="bcOvLocation">&#128230; Ubicazione Dispensa</label>
                                            <select id="bcOvLocation"></select>
                                        </div>
                                        <div class="field bc-confirm-loc-field" id="bcOvCatWrap" hidden>
                                            <label for="bcOvCategory">Reparto Spesa</label>
                                            <select id="bcOvCategory"></select>
                                        </div>
                                    </div>
                                </div>

                                <div class="bc-confirm-actions">
                                    <button type="button" class="btn btn-ghost btn-sm" id="bcOvCancelBtn">Annulla (Esc)</button>
                                    <button type="submit" class="btn btn-primary btn-sm" id="bcOvSubmitBtn">&#10003; Conferma (Invio)</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <p class="muted" id="barcodeStatus" style="font-size:0.83rem;margin:0;">Avvio fotocamera...</p>

                    <!-- Input manuale / Lettore USB-Bluetooth -->
                    <form id="barcodeManualForm" class="toolbar-group" style="width:100%;">
                        <input id="barcodeManualInput" type="text" inputmode="numeric" pattern="[0-9]*"
                               autocomplete="off"
                               placeholder="Digita o spara EAN (lettore USB/BT) + Invio..."
                               class="input-inline" style="flex:1;">
                        <button type="submit" class="btn btn-primary btn-sm">Leggi EAN</button>
                    </form>

                    <!-- Riepilogo live scansioni della sessione (con cambio ubicazione al volo) -->
                    <div class="bc-session-log" id="bcSessionLog" hidden>
                        <div class="bc-session-log-head">
                            <strong>Scansionati in questa sessione</strong>
                            <small class="muted">Clicca sull'ubicazione &#128230; per cambiarla al volo</small>
                        </div>
                        <div class="bc-session-items" id="bcSessionItems"></div>
                    </div>
                </div>
            </div>
        `;
        document.body.appendChild(backdrop);

        backdrop.querySelector('#barcodeCloseBtn').addEventListener('click', close);
        backdrop.addEventListener('click', (ev) => {
            if (ev.target === backdrop) close();
        });

        backdrop.querySelector('#barcodeManualForm').addEventListener('submit', (ev) => {
            ev.preventDefault();
            const inp = backdrop.querySelector('#barcodeManualInput');
            const val = (inp.value || '').replace(/\D+/g, '');
            if (val.length < 6) {
                window.Domo && window.Domo.toast('Inserisci almeno 6 cifre EAN.', 'warning');
                return;
            }
            inp.value = '';
            handleDetectedCode(val, true);
        });

        // Switcher destinazione Lista Spesa / Dispensa
        backdrop.querySelector('#bcTargetRow').addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-bc-target]');
            if (!btn || !session || btn.disabled) return;
            const next = btn.getAttribute('data-bc-target');
            if (next === 'shopping' || next === 'pantry') {
                session.target = next;
                syncCashierUi();
            }
        });

        // Moltiplicatori rapidi 1x..6x
        backdrop.querySelector('.bc-mult-group').addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-bc-mult]');
            if (!btn || !session) return;
            const val = Number(btn.getAttribute('data-bc-mult') || 1);
            setMultiplier(val);
        });

        const qtyInput = backdrop.querySelector('#bcQtyInput');
        qtyInput.addEventListener('input', () => {
            if (!session) return;
            const v = parseFloat(String(qtyInput.value).replace(',', '.'));
            if (Number.isFinite(v) && v > 0) {
                session.qty = v;
                syncMultiplierButtons();
            }
        });

        const lockBtn = backdrop.querySelector('#bcLockQtyBtn');
        lockBtn.addEventListener('click', () => {
            if (!session) return;
            session.lockQty = !session.lockQty;
            writeBoolStorage(STORAGE_LOCK_QTY_KEY, session.lockQty);
            syncCashierUi();
        });

        const askToggle = backdrop.querySelector('#bcAskQtyToggle');
        askToggle.addEventListener('change', () => {
            if (!session) return;
            session.askQty = askToggle.checked;
            writeBoolStorage(STORAGE_ASK_QTY_KEY, session.askQty);
        });

        // Overlay conferma rapida post-scansione
        const ovForm = backdrop.querySelector('#bcConfirmForm');
        const ovCancel = backdrop.querySelector('#bcOvCancelBtn');
        const ovCatSel = backdrop.querySelector('#bcOvCategory');
        const ovLocSel = backdrop.querySelector('#bcOvLocation');

        ovCatSel.addEventListener('change', () => {
            if (!session || !session.pendingConfirm) return;
            const map = session.categoryLocationMap || {};
            const mapped = map[ovCatSel.value];
            if (mapped && ovLocSel && !session.pendingConfirm.manualLocTouched) {
                ensureSelectOpt(ovLocSel, mapped);
                ovLocSel.value = mapped;
            }
        });

        ovLocSel.addEventListener('change', () => {
            if (session && session.pendingConfirm) {
                session.pendingConfirm.manualLocTouched = true;
            }
        });

        ovCancel.addEventListener('click', () => {
            dismissConfirmOverlay();
        });

        ovForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            if (!session || !session.pendingConfirm) return;
            const pend = session.pendingConfirm;
            const qtyVal = Math.max(0.1, parseFloat(String(backdrop.querySelector('#bcOvQty').value).replace(',', '.')) || 1);

            let prod = pend.product;
            let chosenLoc = '';
            let chosenCat = prod ? (prod.category || 'Altro') : 'Altro';

            if (!prod) {
                const manualName = backdrop.querySelector('#bcOvManualName').value.trim();
                if (!manualName) {
                    window.Domo && window.Domo.toast('Inserisci il nome del prodotto.', 'warning');
                    backdrop.querySelector('#bcOvManualName').focus();
                    return;
                }
                chosenCat = ovCatSel.value || 'Altro';
                prod = {
                    id: null,
                    ean: pend.ean,
                    name: manualName,
                    category: chosenCat,
                    default_unit: 'pz',
                    default_min_threshold: 1,
                    is_food: 1,
                };
            }

            if (session.target === 'pantry') {
                chosenLoc = ovLocSel.value || pend.resolvedLocation || '';
            }

            const submitBtn = backdrop.querySelector('#bcOvSubmitBtn');
            submitBtn.disabled = true;
            try {
                await commitCashierItem(prod, qtyVal, chosenLoc, pend.ean);
                dismissConfirmOverlay();
            } finally {
                submitBtn.disabled = false;
            }
        });

        // Gestione tasto Esc sull'overlay o chiusura modale
        document.addEventListener('keydown', (ev) => {
            const modal = document.getElementById('domoBarcodeModal');
            if (!modal || modal.hidden) return;
            if (ev.key === 'Escape') {
                if (session && session.pendingConfirm) {
                    ev.preventDefault();
                    dismissConfirmOverlay();
                } else {
                    ev.preventDefault();
                    close();
                }
            }
        });

        // Cambio ubicazione al volo cliccando sul badge nello storico sessione
        backdrop.querySelector('#bcSessionItems').addEventListener('change', async (ev) => {
            const sel = ev.target.closest('[data-bc-reloc-id]');
            if (!sel || !session) return;
            const pantryId = Number(sel.getAttribute('data-bc-reloc-id'));
            const newLoc = sel.value;
            if (!pantryId || !newLoc) return;
            sel.disabled = true;
            try {
                const res = await Domo.api('api/pantry.php', {
                    method: 'POST',
                    body: { action: 'change_location', id: pantryId, location: newLoc },
                });
                const logEntry = session.log.find((x) => Number(x.pantry_item_id) === pantryId);
                if (logEntry) logEntry.location = newLoc;
                Domo.toast(res.message || `Spostato in ${newLoc}.`, 'success');
                if (typeof session.options.onItemCommitted === 'function') {
                    session.options.onItemCommitted({ target: 'pantry', relocated: true, pantry_item_id: pantryId, location: newLoc });
                }
            } catch (err) {
                Domo.toast(err.message || 'Errore cambio ubicazione.', 'danger');
            } finally {
                sel.disabled = false;
            }
        });

        return backdrop;
    }

    function ensureSelectOpt(sel, val) {
        if (!sel || !val) return;
        if (!Array.from(sel.options).some((o) => o.value === val)) {
            const o = document.createElement('option');
            o.value = val;
            o.textContent = val;
            sel.appendChild(o);
        }
    }

    function setStatus(msg) {
        const el = document.getElementById('barcodeStatus');
        if (el) el.textContent = msg;
    }

    function setMultiplier(val) {
        if (!session) return;
        session.qty = Math.max(0.1, Number(val) || 1);
        const inp = document.getElementById('bcQtyInput');
        if (inp) inp.value = fmtQty(session.qty);
        syncMultiplierButtons();
    }

    function syncMultiplierButtons() {
        if (!session) return;
        document.querySelectorAll('#domoBarcodeModal .bc-mult-btn').forEach((b) => {
            const mv = Number(b.getAttribute('data-bc-mult') || 1);
            b.classList.toggle('is-active', Math.abs(mv - session.qty) < 0.001);
        });
    }

    function syncCashierUi() {
        const ctrl = document.getElementById('bcCashierControls');
        if (!ctrl || !session) return;
        const isCashier = session.isCashier;
        ctrl.hidden = !isCashier;

        const titleEl = document.getElementById('barcodeModalTitle');
        const subEl = document.getElementById('barcodeSubtitle');
        if (titleEl) {
            titleEl.textContent = isCashier ? 'Scanner EAN · Modalità Cassa' : 'Scansiona codice a barre (EAN)';
        }
        if (subEl) {
            subEl.textContent = isCashier
                ? 'Imposta la quantità prima o conferma con Invio dopo la lettura (scansione continua)'
                : 'Inquadra il codice a barre o inserisci le cifre manualmente';
        }

        if (!isCashier) return;

        const shopBtn = document.querySelector('#domoBarcodeModal [data-bc-target="shopping"]');
        const panBtn = document.querySelector('#domoBarcodeModal [data-bc-target="pantry"]');
        if (shopBtn) {
            shopBtn.disabled = !session.canShopping;
            shopBtn.hidden = !session.canShopping && session.canPantry;
            shopBtn.classList.toggle('is-active', session.target === 'shopping');
        }
        if (panBtn) {
            panBtn.disabled = !session.canPantry;
            panBtn.hidden = !session.canPantry && session.canShopping;
            panBtn.classList.toggle('is-active', session.target === 'pantry');
        }

        const askToggle = document.getElementById('bcAskQtyToggle');
        if (askToggle) askToggle.checked = Boolean(session.askQty);

        const lockBtn = document.getElementById('bcLockQtyBtn');
        if (lockBtn) {
            lockBtn.classList.toggle('is-locked', Boolean(session.lockQty));
            lockBtn.setAttribute('aria-pressed', session.lockQty ? 'true' : 'false');
            lockBtn.innerHTML = session.lockQty ? '&#128274;' : '&#128275;';
            lockBtn.title = session.lockQty
                ? 'Quantità bloccata (resta invariata dopo ogni scansione)'
                : 'Reset automatico a 1× dopo ogni scansione (clicca per bloccare)';
        }

        const qtyInp = document.getElementById('bcQtyInput');
        if (qtyInp) qtyInp.value = fmtQty(session.qty);
        syncMultiplierButtons();

        const countBadge = document.getElementById('bcSessionCountBadge');
        if (countBadge) {
            countBadge.hidden = session.log.length === 0;
            countBadge.textContent = `${session.log.length} ${session.log.length === 1 ? 'articolo' : 'articoli'}`;
        }
    }

    function renderSessionLog() {
        if (!session) return;
        const wrap = document.getElementById('bcSessionLog');
        const listEl = document.getElementById('bcSessionItems');
        const countBadge = document.getElementById('bcSessionCountBadge');
        if (!wrap || !listEl) return;

        if (countBadge) {
            countBadge.hidden = session.log.length === 0;
            countBadge.textContent = `${session.log.length} ${session.log.length === 1 ? 'articolo' : 'articoli'}`;
        }

        if (!session.log.length) {
            wrap.hidden = true;
            listEl.innerHTML = '';
            return;
        }

        wrap.hidden = false;
        const locs = session.pantryLocations || [];
        listEl.innerHTML = session.log.slice(0, 6).map((entry) => {
            let locChip = '';
            if (entry.target === 'pantry' && entry.pantry_item_id) {
                const opts = locs.slice();
                if (entry.location && !opts.includes(entry.location)) opts.push(entry.location);
                locChip = `
                    <label class="bc-loc-chip" title="Clicca per cambiare ubicazione in Dispensa">
                        <span>&#128230;</span>
                        <select data-bc-reloc-id="${entry.pantry_item_id}" aria-label="Ubicazione di ${esc(entry.name)}">
                            ${opts.map((l) => `<option value="${esc(l)}"${l === entry.location ? ' selected' : ''}>${esc(l)}</option>`).join('')}
                        </select>
                    </label>
                `;
            } else if (entry.target === 'shopping') {
                locChip = `<span class="badge badge-success">&#128722; Spesa</span>`;
            }

            return `
                <div class="bc-session-row">
                    <span class="bc-session-qty">${esc(fmtQty(entry.qty))}&times;</span>
                    <span class="bc-session-name" title="${esc(entry.name)}">${esc(entry.name)}</span>
                    ${locChip}
                </div>
            `;
        }).join('');
    }

    function showConfirmOverlay(ean, lookupRes) {
        if (!session) return;
        const backdrop = document.getElementById('domoBarcodeModal');
        const overlay = document.getElementById('bcConfirmOverlay');
        if (!backdrop || !overlay) return;

        const found = Boolean(lookupRes && lookupRes.found && lookupRes.product);
        const prod = found ? lookupRes.product : null;

        if (Array.isArray(lookupRes?.pantry_locations) && lookupRes.pantry_locations.length) {
            session.pantryLocations = lookupRes.pantry_locations;
        }
        if (lookupRes?.category_location_map && typeof lookupRes.category_location_map === 'object') {
            session.categoryLocationMap = lookupRes.category_location_map;
        }

        const resolvedLoc = (lookupRes && (lookupRes.resolved_location || lookupRes.default_location))
            || (prod && (prod.resolved_location || prod.default_location))
            || (session.pantryLocations[0] || 'Dispensa cucina');

        session.pendingConfirm = {
            ean,
            product: prod,
            resolvedLocation: resolvedLoc,
            manualLocTouched: false,
        };

        const targetBadge = backdrop.querySelector('#bcOvTargetBadge');
        targetBadge.textContent = session.target === 'pantry' ? '📦 Scarico Dispensa' : '🛒 Lista Spesa';
        targetBadge.className = 'badge ' + (session.target === 'pantry' ? 'badge-warning' : 'badge-success');

        const catBadge = backdrop.querySelector('#bcOvCatBadge');
        if (prod && prod.category) {
            catBadge.textContent = prod.category;
            catBadge.hidden = false;
        } else {
            catBadge.hidden = true;
        }

        const titleEl = backdrop.querySelector('#bcOvName');
        const metaEl = backdrop.querySelector('#bcOvMeta');
        const nameField = backdrop.querySelector('#bcOvNameField');
        const nameInp = backdrop.querySelector('#bcOvManualName');
        const catWrap = backdrop.querySelector('#bcOvCatWrap');
        const catSel = backdrop.querySelector('#bcOvCategory');
        const locWrap = backdrop.querySelector('#bcOvLocWrap');
        const locSel = backdrop.querySelector('#bcOvLocation');
        const qtyInp = backdrop.querySelector('#bcOvQty');

        if (found) {
            titleEl.textContent = prod.name;
            metaEl.textContent = [prod.brand || '', `EAN ${ean}`, prod.default_unit ? `Unità: ${prod.default_unit}` : '']
                .filter(Boolean)
                .join(' · ');
            nameField.hidden = true;
            catWrap.hidden = true;
        } else {
            titleEl.textContent = `EAN ${ean} non in catalogo`;
            metaEl.textContent = 'Inserisci il nome rapido per registrarlo subito (o premi Esc per continuare).';
            nameField.hidden = false;
            nameInp.value = '';
            const cats = Array.isArray(lookupRes?.categories) && lookupRes.categories.length
                ? lookupRes.categories
                : ['Altro'];
            catSel.innerHTML = cats.map((c) => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
            catWrap.hidden = false;
        }

        if (session.target === 'pantry') {
            const locs = session.pantryLocations.length ? session.pantryLocations.slice() : ['Dispensa cucina'];
            if (resolvedLoc && !locs.includes(resolvedLoc)) locs.push(resolvedLoc);
            locSel.innerHTML = locs.map((l) => `<option value="${esc(l)}"${l === resolvedLoc ? ' selected' : ''}>${esc(l)}</option>`).join('');
            locWrap.hidden = false;
        } else {
            locWrap.hidden = true;
        }

        qtyInp.value = fmtQty(session.qty);
        overlay.hidden = false;
        setStatus('Conferma quantità con Invio oppure premi Esc per annullare.');

        window.setTimeout(() => {
            if (!found && nameInp) {
                nameInp.focus();
            } else if (qtyInp) {
                qtyInp.focus();
                qtyInp.select();
            }
        }, 30);
    }

    function dismissConfirmOverlay() {
        const overlay = document.getElementById('bcConfirmOverlay');
        if (overlay) overlay.hidden = true;
        if (!session) return;
        session.pendingConfirm = null;
        session.busy = false;
        setStatus(activeStream
            ? 'Pronto per il prodotto successivo (scansione continua attiva).'
            : 'Pronto: spara o digita il prossimo EAN + Invio.');
        const manualInput = document.getElementById('barcodeManualInput');
        if (manualInput && (!activeStream || window.innerWidth >= 768)) {
            window.setTimeout(() => manualInput.focus(), 40);
        }
    }

    async function commitCashierItem(prod, qtyVal, manualLoc, ean) {
        if (!session) return;
        const target = session.target;

        try {
            if (target === 'pantry') {
                const res = await Domo.api('api/pantry.php', {
                    method: 'POST',
                    body: {
                        action: 'cashier_scan_add',
                        product_id: prod.id || null,
                        custom_name: prod.name,
                        category: prod.category || '',
                        is_food: prod.is_food ?? 1,
                        location: manualLoc || '',
                        quantity: qtyVal,
                        unit: prod.default_unit || 'pz',
                        min_threshold: prod.default_min_threshold ?? 1,
                    },
                });

                const assignedLoc = res.location || manualLoc || 'Dispensa cucina';
                playCashierBeep(true);
                Domo.toast(
                    `${fmtQty(qtyVal)}× ${prod.name} → 📦 ${assignedLoc}${res.merged ? ` (tot. ${fmtQty(res.new_quantity)})` : ''}`,
                    'success'
                );
                session.log.unshift({
                    target: 'pantry',
                    pantry_item_id: res.pantry_item_id || (res.item && res.item.id) || 0,
                    name: prod.name,
                    qty: qtyVal,
                    unit: prod.default_unit || 'pz',
                    location: assignedLoc,
                    ean,
                });
                renderSessionLog();

                if (typeof session.options.onItemCommitted === 'function') {
                    session.options.onItemCommitted({ target: 'pantry', product: prod, quantity: qtyVal, location: assignedLoc, response: res });
                }
            } else {
                const res = await Domo.api('api/shopping.php', {
                    method: 'POST',
                    body: {
                        action: 'add',
                        product_id: prod.id || null,
                        item_name: prod.name,
                        category: prod.category || 'Altro',
                        unit: prod.default_unit || 'pz',
                        quantity: qtyVal,
                        source_type: 'barcode',
                    },
                });

                playCashierBeep(true);
                Domo.toast(`${fmtQty(qtyVal)}× ${prod.name} aggiunto alla Lista Spesa`, 'success');
                session.log.unshift({
                    target: 'shopping',
                    shopping_item_id: res.id || 0,
                    name: prod.name,
                    qty: qtyVal,
                    unit: prod.default_unit || 'pz',
                    location: '',
                    ean,
                });
                renderSessionLog();

                if (typeof session.options.onItemCommitted === 'function') {
                    session.options.onItemCommitted({ target: 'shopping', product: prod, quantity: qtyVal, response: res });
                }
            }

            if (!session.lockQty) {
                setMultiplier(1);
            }
        } catch (err) {
            playCashierBeep(false);
            Domo.toast(err.message || 'Errore durante la registrazione.', 'danger');
        }
    }

    async function handleDetectedCode(rawCode, fromManual = false) {
        const clean = String(rawCode || '').replace(/\D+/g, '');
        if (clean.length < 6 || !session) return;

        // Modalita classica single-shot (retrocompatibilita)
        if (!session.isCashier) {
            playCashierBeep(true);
            const cb = session.options.onDetected;
            close();
            if (typeof cb === 'function') {
                cb(clean);
            }
            return;
        }

        // Evita letture duplicate mentre stiamo gia processando o confermando
        if (session.busy || session.pendingConfirm) {
            return;
        }
        const nowTs = Date.now();
        if (!fromManual && clean === session.lastEan && (nowTs - session.lastEanTs) < SAME_EAN_COOLDOWN_MS) {
            return;
        }

        session.busy = true;
        session.lastEan = clean;
        session.lastEanTs = nowTs;
        setStatus(`Ricerca EAN ${clean}...`);

        try {
            const res = await Domo.api('api/barcode.php?ean=' + encodeURIComponent(clean));

            if (Array.isArray(res.pantry_locations) && res.pantry_locations.length) {
                session.pantryLocations = res.pantry_locations;
            }
            if (typeof session.options.onLookupProduct === 'function' && res.found && res.product) {
                session.options.onLookupProduct(res);
            }

            // Se l'EAN non e trovato OPPURE "Chiedi quantita ad ogni scansione" e attivo -> apri overlay rapido
            if (!res.found || !res.product || session.askQty) {
                playCashierBeep(Boolean(res.found));
                showConfirmOverlay(clean, res);
                return;
            }

            // Scansione diretta 1-bip: applica subito moltiplicatore e ubicazione risolta
            await commitCashierItem(res.product, session.qty, res.resolved_location || '', clean);
            session.busy = false;
            setStatus('Registrato! Inquadra o spara il prodotto successivo.');
            const manualInput = document.getElementById('barcodeManualInput');
            if (manualInput && fromManual) {
                manualInput.focus();
            }
        } catch (err) {
            playCashierBeep(false);
            Domo.toast(err.message || 'Errore lookup EAN.', 'danger');
            session.busy = false;
            setStatus('Errore di rete/lookup. Riprova con la prossima scansione.');
        }
    }

    function stopCamera() {
        if (scanRaf) {
            cancelAnimationFrame(scanRaf);
            scanRaf = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach((t) => t.stop());
            activeStream = null;
        }
        const video = document.getElementById('barcodeVideo');
        if (video) {
            video.srcObject = null;
            video.hidden = true;
        }
    }

    async function startCameraStream() {
        const video = document.getElementById('barcodeVideo');
        activeStream = await navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
                height: { ideal: 720 },
            },
            audio: false,
        });
        video.srcObject = activeStream;
        video.hidden = false;
        await video.play();
        return video;
    }

    async function startNativeDetector() {
        const video = await startCameraStream();
        const detector = new window.BarcodeDetector({
            formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'],
        });
        setStatus(session && session.isCashier
            ? 'Modalità Cassa attiva: inquadra il codice a barre (scansione continua).'
            : 'Inquadra il codice a barre dentro il riquadro (motore nativo).');

        const tick = async () => {
            if (!activeStream || !session) return;
            try {
                if (!session.busy && !session.pendingConfirm && video.readyState >= 2) {
                    const codes = await detector.detect(video);
                    if (codes && codes.length > 0 && codes[0].rawValue) {
                        handleDetectedCode(codes[0].rawValue, false);
                        if (!session || !session.isCashier) return;
                    }
                }
            } catch (e) {}
            if (activeStream && session) {
                scanRaf = requestAnimationFrame(tick);
            }
        };
        scanRaf = requestAnimationFrame(tick);
    }

    async function startLocalCanvasFallback() {
        const decoder = await loadLocalDecoder();
        const video = await startCameraStream();
        if (!scanCanvas) {
            scanCanvas = document.createElement('canvas');
        }
        const ctx = scanCanvas.getContext('2d', { willReadFrequently: true });
        setStatus(session && session.isCashier
            ? 'Modalità Cassa attiva (decoder locale): inquadra l\'EAN ben illuminato.'
            : 'Inquadra il codice a barre EAN ben illuminato dentro il riquadro (decoder locale).');

        let lastScanTs = 0;
        const tick = (ts) => {
            if (!activeStream || !session) return;
            if (!session.busy && !session.pendingConfirm && video.readyState >= 2 && ts - lastScanTs > 140) {
                lastScanTs = ts;
                const vw = video.videoWidth || 640;
                const vh = video.videoHeight || 480;
                const targetW = Math.min(640, vw);
                const targetH = Math.round((vh / vw) * targetW);
                if (scanCanvas.width !== targetW || scanCanvas.height !== targetH) {
                    scanCanvas.width = targetW;
                    scanCanvas.height = targetH;
                }
                try {
                    ctx.drawImage(video, 0, 0, targetW, targetH);
                    const code = decoder.decodeCanvas(scanCanvas);
                    if (code) {
                        handleDetectedCode(code, false);
                        if (!session || !session.isCashier) return;
                    }
                } catch (e) {}
            }
            if (activeStream && session) {
                scanRaf = requestAnimationFrame(tick);
            }
        };
        scanRaf = requestAnimationFrame(tick);
    }

    async function open(options = {}) {
        const backdrop = ensureModal();
        const isCashier = options.mode === 'cashier' || Boolean(options.defaultTarget);
        const canShopping = options.canShopping !== undefined ? Boolean(options.canShopping) : true;
        const canPantry = options.canPantry !== undefined ? Boolean(options.canPantry) : true;
        let initialTarget = options.defaultTarget || 'shopping';
        if (initialTarget === 'shopping' && !canShopping && canPantry) initialTarget = 'pantry';
        if (initialTarget === 'pantry' && !canPantry && canShopping) initialTarget = 'shopping';

        session = {
            options,
            isCashier,
            canShopping,
            canPantry,
            target: initialTarget,
            qty: Math.max(0.1, Number(options.initialQty || 1)),
            askQty: readBoolStorage(STORAGE_ASK_QTY_KEY, false),
            lockQty: readBoolStorage(STORAGE_LOCK_QTY_KEY, false),
            pantryLocations: Array.isArray(options.locations) ? options.locations.slice() : [],
            categoryLocationMap: options.categoryLocationMap || {},
            log: [],
            busy: false,
            pendingConfirm: null,
            lastEan: '',
            lastEanTs: 0,
        };

        const manualInput = backdrop.querySelector('#barcodeManualInput');
        if (manualInput) manualInput.value = '';
        const overlay = backdrop.querySelector('#bcConfirmOverlay');
        if (overlay) overlay.hidden = true;

        syncCashierUi();
        renderSessionLog();
        backdrop.hidden = false;

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Fotocamera non disponibile (usa HTTPS su smartphone, oppure digita/spara l\'EAN con lettore USB/BT qui sotto).');
            if (manualInput) window.setTimeout(() => manualInput.focus(), 60);
            return;
        }

        try {
            if ('BarcodeDetector' in window) {
                await startNativeDetector();
            } else {
                await startLocalCanvasFallback();
            }
        } catch (err) {
            setStatus('Fotocamera non avviata (' + (err && err.message ? err.message : 'permesso negato') + '). Puoi usare il campo EAN manuale o un lettore USB/Bluetooth.');
            if (manualInput) window.setTimeout(() => manualInput.focus(), 60);
        }
    }

    function close() {
        stopCamera();
        const backdrop = document.getElementById('domoBarcodeModal');
        if (backdrop) {
            backdrop.hidden = true;
            const overlay = backdrop.querySelector('#bcConfirmOverlay');
            if (overlay) overlay.hidden = true;
        }
        const finishedSession = session;
        session = null;
        if (finishedSession && finishedSession.log.length > 0 && typeof finishedSession.options.onClose === 'function') {
            finishedSession.options.onClose(finishedSession.log);
        }
    }

    window.DomoBarcodeScanner = {
        open,
        close,
    };
})();
