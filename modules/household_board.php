<?php
declare(strict_types=1);

/**
 * Domo - Modulo Bacheca Famiglia, Liste Riutilizzabili e Rubrica Contatti Utili.
 *
 * 3 sezioni in un'unica vista compatta Desktop + Mobile-First (CSP 'self'):
 * - Bacheca Note / Post-it condivisi (tag, colore, scadenza, archiviazione, "Fissa in Dashboard")
 * - Liste di controllo riutilizzabili (modelli 1-clic, spunta rapida, aggiunta inline, "Resetta spunte")
 * - Rubrica contatti utili e di emergenza (link tel:/mailto: rapidi, orari/note, allegati protetti).
 */

domo_require_permission('household_board', 'view');

$pdo = domo_db();
domo_ensure_household_board_schema($pdo);

$canOperate = domo_can_operate('household_board', $currentUser);
$noteColors = domo_household_note_colors();
$contactCategories = domo_household_contact_categories();
$checklistTemplates = domo_household_checklist_templates();

$requestedTab = trim((string) ($_GET['tab'] ?? 'notes'));
if (!in_array($requestedTab, ['notes', 'checklists', 'contacts'], true)) {
    $requestedTab = 'notes';
}

$pageTitle = 'Bacheca & Rubrica';
require DOMO_ROOT . '/includes/header.php';
?>

<section class="stack">
    <!-- Header Modulo unificato (1 riga) -->
    <div class="mod-page-header">
        <div class="mod-page-title">
            <span class="ops-card-icon mod-household-board" aria-hidden="true"><?= domo_icon('clipboard') ?></span>
            <div>
                <h1>Bacheca &amp; Rubrica Casa</h1>
                <p class="muted hide-mobile">Note condivise fissabili in Home, checklist riutilizzabili e numeri utili/emergenza</p>
            </div>
        </div>
        <?php if ($canOperate): ?>
            <div class="mod-page-actions">
                <button type="button" class="btn btn-primary btn-sm" id="btnHbNewNote">+ Nuova nota</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnHbNewChecklist">+ Nuova checklist</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnHbNewContact">+ Nuovo contatto</button>
            </div>
        <?php endif; ?>
    </div>

    <!-- Tab principali compatti -->
    <div class="hb-tabs-bar" id="hbMainTabs" role="tablist" aria-label="Sezioni Bacheca e Rubrica">
        <button type="button" class="hb-tab-btn<?= $requestedTab === 'notes' ? ' is-active' : '' ?>" data-hb-tab="notes" role="tab" aria-selected="<?= $requestedTab === 'notes' ? 'true' : 'false' ?>">
            <span>📌 Note</span>
            <span class="hb-tab-count" id="hbCountNotes">0</span>
        </button>
        <button type="button" class="hb-tab-btn<?= $requestedTab === 'checklists' ? ' is-active' : '' ?>" data-hb-tab="checklists" role="tab" aria-selected="<?= $requestedTab === 'checklists' ? 'true' : 'false' ?>">
            <span>☑️ Checklist</span>
            <span class="hb-tab-count" id="hbCountChecklists">0</span>
        </button>
        <button type="button" class="hb-tab-btn<?= $requestedTab === 'contacts' ? ' is-active' : '' ?>" data-hb-tab="contacts" role="tab" aria-selected="<?= $requestedTab === 'contacts' ? 'true' : 'false' ?>">
            <span>📞 Rubrica</span>
            <span class="hb-tab-count" id="hbCountContacts">0</span>
        </button>
    </div>

    <!-- ================================================================== -->
    <!-- TAB 1: NOTE CONDIVISE / POST-IT                                    -->
    <!-- ================================================================== -->
    <div id="hbPanelNotes" class="stack-sm"<?= $requestedTab !== 'notes' ? ' hidden' : '' ?>>
        <div class="mod-filter-bar">
            <div class="mod-filter-controls">
                <label class="hb-inline-toggle">
                    <input type="checkbox" id="hbNotesIncludeArchived">
                    <span>Mostra archiviate</span>
                </label>
            </div>
            <div class="mod-filter-search">
                <input type="search" id="hbNotesSearch" placeholder="Cerca nelle note (es. Wi-Fi, pacco, taglie)...">
            </div>
        </div>

        <div id="hbNotesGrid" class="hb-notes-grid">
            <div class="card"><div class="card-body muted">Caricamento bacheca note...</div></div>
        </div>
    </div>

    <!-- ================================================================== -->
    <!-- TAB 2: LISTE DI CONTROLLO RIUTILIZZABILI (CHECKLIST)               -->
    <!-- ================================================================== -->
    <div id="hbPanelChecklists" class="stack-sm"<?= $requestedTab !== 'checklists' ? ' hidden' : '' ?>>
        <div class="mod-filter-bar">
            <?php if ($canOperate): ?>
                <div class="hb-templates-strip" id="hbTemplatesStrip">
                    <span class="hb-templates-label">Modelli pronti:</span>
                    <?php foreach ($checklistTemplates as $tplKey => $tpl): ?>
                        <button type="button" class="btn btn-ghost btn-sm hb-tpl-btn" data-hb-template="<?= domo_e($tplKey) ?>">
                            <?= domo_e($tpl['icon'] . ' ' . $tpl['title']) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="mod-filter-search">
                <input type="search" id="hbChecklistsSearch" placeholder="Cerca checklist o voci...">
            </div>
        </div>

        <div id="hbChecklistsGrid" class="hb-checklists-grid">
            <div class="card"><div class="card-body muted">Caricamento checklist riutilizzabili...</div></div>
        </div>
    </div>

    <!-- ================================================================== -->
    <!-- TAB 3: RUBRICA CONTATTI UTILI E DI EMERGENZA                       -->
    <!-- ================================================================== -->
    <div id="hbPanelContacts" class="stack-sm"<?= $requestedTab !== 'contacts' ? ' hidden' : '' ?>>
        <div class="mod-filter-bar">
            <div class="mod-filter-controls">
                <select id="hbContactsCategory" aria-label="Filtra per categoria contatto">
                    <option value="">Tutte le categorie</option>
                    <option value="__emergency__">🚨 Solo emergenze</option>
                    <?php foreach ($contactCategories as $cat): ?>
                        <option value="<?= domo_e($cat) ?>"><?= domo_e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mod-filter-search">
                <input type="search" id="hbContactsSearch" placeholder="Cerca nome, telefono, ruolo o orari...">
            </div>
        </div>

        <div id="hbContactsGrid" class="hb-contacts-grid">
            <div class="card"><div class="card-body muted">Caricamento rubrica casa...</div></div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- MODALE 1: CREA / MODIFICA NOTA                                         -->
<!-- ====================================================================== -->
<div class="modal-backdrop" id="hbNoteModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="hbNoteModalTitle">
        <div class="modal-header">
            <h3 id="hbNoteModalTitle">Nuova nota condivisa</h3>
            <button type="button" class="icon-btn" data-modal-close="hbNoteModal" aria-label="Chiudi"><?= domo_icon('x') ?></button>
        </div>
        <form id="hbNoteForm" class="modal-body stack-sm">
            <input type="hidden" name="id" id="hbn_id" value="0">
            <input type="hidden" name="color" id="hbn_color" value="#f59e0b">

            <div class="field">
                <label for="hbn_title">Titolo *</label>
                <input type="text" name="title" id="hbn_title" required maxlength="191" placeholder="Es. Wi-Fi Ospiti, Ritiro pacco corriere, Taglie famiglia...">
            </div>

            <div class="field">
                <label for="hbn_content">Contenuto / Dettagli</label>
                <textarea name="content" id="hbn_content" rows="4" placeholder="Scrivi istruzioni, codici, promemoria o info utili per tutti..."></textarea>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="hbn_tag">Tag / Etichetta (opzionale)</label>
                    <input type="text" name="tag" id="hbn_tag" maxlength="60" placeholder="Es. Wi-Fi, Pacchi, Famiglia, Scuola">
                </div>
                <div class="field">
                    <label for="hbn_expires">Scadenza opzionale</label>
                    <input type="date" name="expires_at" id="hbn_expires">
                </div>
            </div>

            <div class="field">
                <label>Colore post-it</label>
                <div class="hb-color-swatches" id="hbNoteColorSwatches">
                    <?php foreach ($noteColors as $hex => $lbl): ?>
                        <button type="button" class="hb-swatch-btn" data-color="<?= domo_e($hex) ?>" title="<?= domo_e($lbl) ?>" aria-label="<?= domo_e($lbl) ?>" style="background:<?= domo_e($hex) ?>;"></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <label class="hb-check-row-toggle">
                <input type="checkbox" name="is_pinned" id="hbn_pinned" value="1">
                <span><strong>📌 Fissa in Dashboard</strong> — Mostra questa nota in primo piano nella schermata Home</span>
            </label>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-modal-close="hbNoteModal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva nota</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODALE 2: CREA / MODIFICA CHECKLIST RIUTILIZZABILE                     -->
<!-- ====================================================================== -->
<div class="modal-backdrop" id="hbChecklistModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="hbChecklistModalTitle">
        <div class="modal-header">
            <h3 id="hbChecklistModalTitle">Nuova checklist riutilizzabile</h3>
            <button type="button" class="icon-btn" data-modal-close="hbChecklistModal" aria-label="Chiudi"><?= domo_icon('x') ?></button>
        </div>
        <form id="hbChecklistForm" class="modal-body stack-sm">
            <input type="hidden" name="id" id="hbc_id" value="0">

            <div class="grid-2">
                <div class="field">
                    <label for="hbc_title">Titolo checklist *</label>
                    <input type="text" name="title" id="hbc_title" required maxlength="191" placeholder="Es. Partenza weekend, Chiusura casa...">
                </div>
                <div class="field">
                    <label for="hbc_category">Categoria</label>
                    <input type="text" name="category" id="hbc_category" maxlength="60" value="Casa" placeholder="Es. Viaggi, Casa, Ospiti, Salute">
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="hbc_icon">Icona (emoji)</label>
                    <input type="text" name="icon" id="hbc_icon" maxlength="8" value="📋" placeholder="📋">
                </div>
                <div class="field">
                    <label for="hbc_description">Nota breve (opzionale)</label>
                    <input type="text" name="description" id="hbc_description" maxlength="255" placeholder="Quando usare questa lista">
                </div>
            </div>

            <div class="field" id="hbcInitialItemsWrap">
                <label for="hbc_items_text">Voci iniziali (una per riga — potrai sempre aggiungerle o rimuoverle dopo)</label>
                <textarea id="hbc_items_text" rows="5" placeholder="Documenti e tessera sanitaria&#10;Caricabatterie&#10;Chiudere rubinetto acqua&#10;Controllare finestre"></textarea>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-modal-close="hbChecklistModal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva checklist</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODALE 3: CREA / MODIFICA CONTATTO RUBRICA                             -->
<!-- ====================================================================== -->
<div class="modal-backdrop" id="hbContactModal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="hbContactModalTitle">
        <div class="modal-header">
            <h3 id="hbContactModalTitle">Nuovo contatto utile</h3>
            <button type="button" class="icon-btn" data-modal-close="hbContactModal" aria-label="Chiudi"><?= domo_icon('x') ?></button>
        </div>
        <form id="hbContactForm" class="modal-body stack-sm">
            <input type="hidden" name="id" id="hbct_id" value="0">

            <div class="grid-2">
                <div class="field">
                    <label for="hbct_name">Nome / Azienda / Studio *</label>
                    <input type="text" name="name" id="hbct_name" required maxlength="191" placeholder="Es. Clinica Vet San Marco, Idraulico Rossi">
                </div>
                <div class="field">
                    <label for="hbct_role">Ruolo / Categoria</label>
                    <input type="text" name="role_category" id="hbct_role" list="hbContactCatList" maxlength="80" value="Altro" placeholder="Es. Veterinario, Idraulico, Emergenze">
                    <datalist id="hbContactCatList">
                        <?php foreach ($contactCategories as $cat): ?>
                            <option value="<?= domo_e($cat) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="hbct_phone">Telefono principale</label>
                    <input type="tel" name="phone" id="hbct_phone" maxlength="60" placeholder="Es. +39 02 1234567">
                </div>
                <div class="field">
                    <label for="hbct_phone_alt">Telefono secondario / Reperibilità</label>
                    <input type="tel" name="phone_alt" id="hbct_phone_alt" maxlength="60" placeholder="Es. Cellulare urgenze">
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="hbct_email">Email</label>
                    <input type="email" name="email" id="hbct_email" maxlength="191" placeholder="info@esempio.it">
                </div>
                <div class="field">
                    <label for="hbct_address">Indirizzo (opzionale)</label>
                    <input type="text" name="address" id="hbct_address" maxlength="255" placeholder="Via Roma 12, Città">
                </div>
            </div>

            <div class="field">
                <label for="hbct_notes">Orari, codici cliente o note utili</label>
                <textarea name="hours_or_notes" id="hbct_notes" rows="3" placeholder="Es. Lun-Ven 08:30-19:00, codice caldaia/contratto, piano di reperibilità..."></textarea>
            </div>

            <label class="hb-check-row-toggle">
                <input type="checkbox" name="is_emergency" id="hbct_emergency" value="1">
                <span><strong>🚨 Contatto di emergenza / prioritario</strong> — Evidenziato in cima alla rubrica</span>
            </label>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-modal-close="hbContactModal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva contatto</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const canOperate = <?= $canOperate ? 'true' : 'false' ?>;
    const esc = (s) => Domo.escapeHtml(s ?? '');
    const sanitizeTel = (raw) => String(raw || '').replace(/[^\d+]/g, '');

    let activeTab = <?= json_encode($requestedTab, JSON_UNESCAPED_UNICODE) ?>;
    let notesCache = [];
    let checklistsCache = [];
    let contactsCache = [];

    const panels = {
        notes: document.getElementById('hbPanelNotes'),
        checklists: document.getElementById('hbPanelChecklists'),
        contacts: document.getElementById('hbPanelContacts'),
    };
    const notesGrid = document.getElementById('hbNotesGrid');
    const checklistsGrid = document.getElementById('hbChecklistsGrid');
    const contactsGrid = document.getElementById('hbContactsGrid');

    const notesArchChk = document.getElementById('hbNotesIncludeArchived');
    const notesSearch = document.getElementById('hbNotesSearch');
    const checklistsSearch = document.getElementById('hbChecklistsSearch');
    const contactsCat = document.getElementById('hbContactsCategory');
    const contactsSearch = document.getElementById('hbContactsSearch');

    function fmtDateIt(iso) {
        if (!iso || !/^\d{4}-\d{2}-\d{2}/.test(iso)) return '';
        const p = iso.slice(0, 10).split('-');
        return `${p[2]}/${p[1]}/${p[0]}`;
    }

    function todayIso() {
        const d = new Date();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${d.getFullYear()}-${m}-${day}`;
    }

    function switchTab(tab) {
        if (!panels[tab]) return;
        activeTab = tab;
        document.querySelectorAll('#hbMainTabs [data-hb-tab]').forEach((btn) => {
            const isAct = btn.getAttribute('data-hb-tab') === tab;
            btn.classList.toggle('is-active', isAct);
            btn.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        Object.keys(panels).forEach((k) => {
            if (panels[k]) panels[k].hidden = (k !== tab);
        });
        try {
            const u = new URL(window.location.href);
            u.searchParams.set('tab', tab);
            window.history.replaceState({}, '', u.toString());
        } catch (e) {}
    }

    document.getElementById('hbMainTabs')?.addEventListener('click', (ev) => {
        const btn = ev.target.closest('[data-hb-tab]');
        if (!btn) return;
        switchTab(btn.getAttribute('data-hb-tab'));
    });

    async function loadAll(section = 'all') {
        const params = new URLSearchParams();
        params.set('section', section);
        if (notesArchChk && notesArchChk.checked) params.set('include_archived', '1');
        if (section === 'contacts' && contactsCat && contactsCat.value) {
            params.set('category', contactsCat.value);
        }
        try {
            const res = await Domo.api('api/household_board.php?' + params.toString());
            if (Array.isArray(res.notes)) {
                notesCache = res.notes;
                const activeNotesCount = notesCache.filter((n) => Number(n.is_archived || 0) === 0).length;
                document.getElementById('hbCountNotes').textContent = String(activeNotesCount);
                renderNotes();
            }
            if (Array.isArray(res.checklists)) {
                checklistsCache = res.checklists;
                document.getElementById('hbCountChecklists').textContent = String(checklistsCache.length);
                renderChecklists();
            }
            if (Array.isArray(res.contacts)) {
                contactsCache = res.contacts;
                document.getElementById('hbCountContacts').textContent = String(contactsCache.length);
                renderContacts();
            }
        } catch (err) {
            Domo.toast(err.message || 'Errore caricamento Bacheca & Rubrica', 'danger');
        }
    }

    // ------------------------------------------------------------------------
    // RENDER 1: NOTE CONDIVISE / POST-IT
    // ------------------------------------------------------------------------
    function renderNotes() {
        const q = (notesSearch?.value || '').trim().toLowerCase();
        const today = todayIso();
        const rows = notesCache.filter((n) => {
            if (!q) return true;
            const hay = `${n.title || ''} ${n.content || ''} ${n.tag || ''} ${n.author_name || ''}`.toLowerCase();
            return hay.includes(q);
        });

        if (!rows.length) {
            notesGrid.innerHTML = `
                <div class="card" style="grid-column:1 / -1;">
                    <div class="card-body" style="text-align:center;padding:1.6rem 1rem;">
                        <p class="muted" style="margin:0 0 0.7rem;">Nessuna nota in bacheca${q ? ' per questa ricerca' : ''}.</p>
                        ${canOperate ? '<button type="button" class="btn btn-primary btn-sm" data-hb-open-new-note>+ Crea la prima nota</button>' : ''}
                    </div>
                </div>`;
            return;
        }

        notesGrid.innerHTML = rows.map((n) => {
            const isPinned = Number(n.is_pinned || 0) === 1;
            const isArchived = Number(n.is_archived || 0) === 1;
            const color = /^#[0-9a-fA-F]{6}$/.test(String(n.color || '')) ? n.color : '#f59e0b';
            let expBadge = '';
            if (n.expires_at) {
                const isExpired = n.expires_at < today;
                expBadge = `<span class="badge ${isExpired ? 'badge-danger' : 'badge-warning'}">${isExpired ? 'Scaduta' : 'Scade'} ${esc(fmtDateIt(n.expires_at))}</span>`;
            }
            const metaParts = [];
            if (n.author_name) metaParts.push(esc(n.author_name));
            if (n.updated_at) metaParts.push(esc(fmtDateIt(n.updated_at)));

            return `
                <article class="hb-note-card${isPinned ? ' is-pinned' : ''}${isArchived ? ' is-archived' : ''}" style="--hb-note-color:${esc(color)};">
                    <div class="hb-note-head">
                        <div class="hb-note-badges">
                            ${isPinned ? '<span class="badge badge-mod-household-board">📌 In Dashboard</span>' : ''}
                            ${isArchived ? '<span class="badge badge-neutral">Archiviata</span>' : ''}
                            ${n.tag ? `<span class="badge badge-neutral">${esc(n.tag)}</span>` : ''}
                            ${expBadge}
                        </div>
                    </div>
                    <h3 class="hb-note-title">${esc(n.title)}</h3>
                    ${n.content ? `<div class="hb-note-content">${esc(n.content)}</div>` : ''}
                    <div class="hb-note-foot">
                        <span class="hb-note-meta">${metaParts.join(' · ')}</span>
                        ${canOperate ? `
                            <div class="hb-card-actions">
                                ${!isArchived ? `<button type="button" class="btn btn-ghost btn-xs" data-note-pin="${n.id}" title="${isPinned ? 'Rimuovi dalla Dashboard' : 'Fissa in Dashboard'}">${isPinned ? '📌 Togli' : '📌 Fissa'}</button>` : ''}
                                <button type="button" class="btn btn-ghost btn-xs" data-note-edit="${n.id}">Modifica</button>
                                <button type="button" class="btn btn-ghost btn-xs" data-note-archive="${n.id}">${isArchived ? 'Ripristina' : 'Archivia'}</button>
                                <button type="button" class="btn btn-ghost btn-xs btn-danger-text" data-note-del="${n.id}">Elimina</button>
                            </div>
                        ` : ''}
                    </div>
                </article>
            `;
        }).join('');
    }

    // ------------------------------------------------------------------------
    // RENDER 2: LISTE RIUTILIZZABILI (CHECKLIST)
    // ------------------------------------------------------------------------
    function renderChecklists() {
        const q = (checklistsSearch?.value || '').trim().toLowerCase();
        const rows = checklistsCache.filter((cl) => {
            if (!q) return true;
            let hay = `${cl.title || ''} ${cl.category || ''} ${cl.description || ''}`.toLowerCase();
            (cl.items || []).forEach((it) => { hay += ' ' + String(it.label || '').toLowerCase(); });
            return hay.includes(q);
        });

        if (!rows.length) {
            checklistsGrid.innerHTML = `
                <div class="card" style="grid-column:1 / -1;">
                    <div class="card-body" style="text-align:center;padding:1.6rem 1rem;">
                        <p class="muted" style="margin:0 0 0.7rem;">Nessuna checklist riutilizzabile${q ? ' trovata' : ' ancora creata'}. Usa un modello pronto qui sopra o creane una personalizzata.</p>
                        ${canOperate ? '<button type="button" class="btn btn-primary btn-sm" data-hb-open-new-checklist>+ Crea checklist</button>' : ''}
                    </div>
                </div>`;
            return;
        }

        checklistsGrid.innerHTML = rows.map((cl) => {
            const items = Array.isArray(cl.items) ? cl.items : [];
            const total = Number(cl.total_count ?? items.length);
            const checked = Number(cl.checked_count ?? items.filter((x) => Number(x.is_checked) === 1).length);
            const pct = total > 0 ? Math.round((checked / total) * 100) : 0;
            const isComplete = total > 0 && checked === total;

            return `
                <article class="hb-checklist-card${isComplete ? ' is-complete' : ''}" data-checklist-id="${cl.id}">
                    <div class="hb-cl-header">
                        <div class="hb-cl-title-wrap">
                            <span class="hb-cl-emoji" aria-hidden="true">${esc(cl.icon || '📋')}</span>
                            <div>
                                <h3 class="hb-cl-title">${esc(cl.title)}</h3>
                                <div class="hb-cl-sub">
                                    ${cl.category ? `<span class="badge badge-neutral">${esc(cl.category)}</span>` : ''}
                                    <span class="badge ${isComplete ? 'badge-success' : 'badge-mod-household-board'}">${checked}/${total}</span>
                                </div>
                            </div>
                        </div>
                        ${canOperate ? `
                            <div class="hb-cl-head-actions">
                                <button type="button" class="btn btn-secondary btn-xs" data-cl-reset="${cl.id}" title="Azzera tutte le spunte per riutilizzare la lista" ${checked === 0 ? 'disabled' : ''}>↺ Resetta spunte</button>
                                <button type="button" class="btn btn-ghost btn-xs" data-cl-edit="${cl.id}">Modifica</button>
                                <button type="button" class="btn btn-ghost btn-xs btn-danger-text" data-cl-del="${cl.id}" aria-label="Elimina checklist">✕</button>
                            </div>
                        ` : ''}
                    </div>

                    ${cl.description ? `<p class="hb-cl-desc">${esc(cl.description)}</p>` : ''}

                    <div class="hb-check-progress" aria-hidden="true">
                        <div class="hb-check-progress-fill" style="width:${pct}%;"></div>
                    </div>

                    <ul class="hb-check-list">
                        ${items.length ? items.map((it) => {
                            const done = Number(it.is_checked || 0) === 1;
                            return `
                                <li class="hb-check-item${done ? ' is-checked' : ''}">
                                    <label class="hb-check-label">
                                        <input type="checkbox" data-cl-item-toggle="${it.id}" ${done ? 'checked' : ''} ${canOperate ? '' : 'disabled'}>
                                        <span>${esc(it.label)}</span>
                                    </label>
                                    ${canOperate ? `<button type="button" class="hb-item-del" data-cl-item-del="${it.id}" aria-label="Rimuovi voce" title="Rimuovi voce">×</button>` : ''}
                                </li>
                            `;
                        }).join('') : '<li class="muted" style="font-size:0.84rem;padding:0.35rem 0;">Nessuna voce ancora inserita.</li>'}
                    </ul>

                    ${canOperate ? `
                        <form class="hb-cl-add-form" data-cl-add-form="${cl.id}">
                            <input type="text" name="label" placeholder="+ Aggiungi voce..." maxlength="191" required>
                            <button type="submit" class="btn btn-primary btn-xs">Aggiungi</button>
                        </form>
                    ` : ''}
                </article>
            `;
        }).join('');
    }

    // ------------------------------------------------------------------------
    // RENDER 3: RUBRICA CONTATTI UTILI E DI EMERGENZA
    // ------------------------------------------------------------------------
    function renderContacts() {
        const q = (contactsSearch?.value || '').trim().toLowerCase();
        const cat = contactsCat?.value || '';
        const rows = contactsCache.filter((c) => {
            if (cat === '__emergency__' && Number(c.is_emergency || 0) !== 1) return false;
            if (cat && cat !== '__emergency__' && String(c.role_category || '') !== cat) return false;
            if (!q) return true;
            const hay = `${c.name || ''} ${c.role_category || ''} ${c.phone || ''} ${c.phone_alt || ''} ${c.email || ''} ${c.address || ''} ${c.hours_or_notes || ''}`.toLowerCase();
            return hay.includes(q);
        });

        if (!rows.length) {
            contactsGrid.innerHTML = `
                <div class="card" style="grid-column:1 / -1;">
                    <div class="card-body" style="text-align:center;padding:1.6rem 1rem;">
                        <p class="muted" style="margin:0 0 0.7rem;">Nessun contatto in rubrica${q || cat ? ' con i filtri attuali' : ''}.</p>
                        ${canOperate ? '<button type="button" class="btn btn-primary btn-sm" data-hb-open-new-contact>+ Aggiungi primo contatto</button>' : ''}
                    </div>
                </div>`;
            return;
        }

        contactsGrid.innerHTML = rows.map((c) => {
            const isEmg = Number(c.is_emergency || 0) === 1;
            const tel1 = sanitizeTel(c.phone);
            const tel2 = sanitizeTel(c.phone_alt);
            const attCnt = Number(c.attachments_count || 0);

            return `
                <article class="hb-contact-card${isEmg ? ' is-emergency' : ''}">
                    <div class="hb-contact-head">
                        <div>
                            <div class="hb-note-badges">
                                ${isEmg ? '<span class="badge badge-danger">🚨 Emergenza</span>' : ''}
                                <span class="badge badge-mod-household-board">${esc(c.role_category || 'Altro')}</span>
                            </div>
                            <h3 class="hb-contact-name">${esc(c.name)}</h3>
                        </div>
                    </div>

                    <div class="hb-contact-quick-links">
                        ${c.phone ? `<a class="btn btn-primary btn-sm hb-tel-btn" href="tel:${esc(tel1)}">📞 ${esc(c.phone)}</a>` : ''}
                        ${c.phone_alt ? `<a class="btn btn-secondary btn-sm hb-tel-btn" href="tel:${esc(tel2)}">📱 ${esc(c.phone_alt)}</a>` : ''}
                        ${c.email ? `<a class="btn btn-ghost btn-sm hb-tel-btn" href="mailto:${esc(c.email)}">✉️ ${esc(c.email)}</a>` : ''}
                    </div>

                    ${c.address ? `<div class="hb-contact-detail">📍 ${esc(c.address)}</div>` : ''}
                    ${c.hours_or_notes ? `<div class="hb-contact-notes">${esc(c.hours_or_notes)}</div>` : ''}

                    <div class="hb-contact-foot">
                        <button type="button" class="btn btn-ghost btn-xs" data-contact-att="${c.id}">
                            📎 Allegati${attCnt > 0 ? ` (${attCnt})` : ''}
                        </button>
                        ${canOperate ? `
                            <div class="hb-card-actions">
                                <button type="button" class="btn btn-ghost btn-xs" data-contact-edit="${c.id}">Modifica</button>
                                <button type="button" class="btn btn-ghost btn-xs btn-danger-text" data-contact-del="${c.id}">Elimina</button>
                            </div>
                        ` : ''}
                    </div>
                </article>
            `;
        }).join('');
    }

    // ------------------------------------------------------------------------
    // MODALI: APERTURA E SALVATAGGIO
    // ------------------------------------------------------------------------
    function setNoteColor(hex) {
        const clean = /^#[0-9a-fA-F]{6}$/.test(String(hex || '')) ? hex : '#f59e0b';
        document.getElementById('hbn_color').value = clean;
        document.querySelectorAll('#hbNoteColorSwatches .hb-swatch-btn').forEach((b) => {
            b.classList.toggle('is-selected', (b.getAttribute('data-color') || '').toLowerCase() === clean.toLowerCase());
        });
    }

    function openNoteModal(note = null) {
        document.getElementById('hbNoteModalTitle').textContent = note ? 'Modifica nota' : 'Nuova nota condivisa';
        document.getElementById('hbn_id').value = note ? String(note.id) : '0';
        document.getElementById('hbn_title').value = note ? (note.title || '') : '';
        document.getElementById('hbn_content').value = note ? (note.content || '') : '';
        document.getElementById('hbn_tag').value = note ? (note.tag || '') : '';
        document.getElementById('hbn_expires').value = note && note.expires_at ? note.expires_at : '';
        document.getElementById('hbn_pinned').checked = note ? (Number(note.is_pinned || 0) === 1) : true;
        setNoteColor(note ? note.color : '#f59e0b');
        Domo.openModal('hbNoteModal');
    }

    function openChecklistModal(cl = null) {
        document.getElementById('hbChecklistModalTitle').textContent = cl ? 'Modifica checklist' : 'Nuova checklist riutilizzabile';
        document.getElementById('hbc_id').value = cl ? String(cl.id) : '0';
        document.getElementById('hbc_title').value = cl ? (cl.title || '') : '';
        document.getElementById('hbc_category').value = cl ? (cl.category || 'Casa') : 'Casa';
        document.getElementById('hbc_icon').value = cl ? (cl.icon || '📋') : '📋';
        document.getElementById('hbc_description').value = cl ? (cl.description || '') : '';
        const initWrap = document.getElementById('hbcInitialItemsWrap');
        const initTxt = document.getElementById('hbc_items_text');
        if (initWrap) initWrap.hidden = Boolean(cl);
        if (initTxt) initTxt.value = '';
        Domo.openModal('hbChecklistModal');
    }

    function openContactModal(c = null) {
        document.getElementById('hbContactModalTitle').textContent = c ? 'Modifica contatto' : 'Nuovo contatto utile';
        document.getElementById('hbct_id').value = c ? String(c.id) : '0';
        document.getElementById('hbct_name').value = c ? (c.name || '') : '';
        document.getElementById('hbct_role').value = c ? (c.role_category || 'Altro') : 'Veterinario';
        document.getElementById('hbct_phone').value = c ? (c.phone || '') : '';
        document.getElementById('hbct_phone_alt').value = c ? (c.phone_alt || '') : '';
        document.getElementById('hbct_email').value = c ? (c.email || '') : '';
        document.getElementById('hbct_address').value = c ? (c.address || '') : '';
        document.getElementById('hbct_notes').value = c ? (c.hours_or_notes || '') : '';
        document.getElementById('hbct_emergency').checked = c ? (Number(c.is_emergency || 0) === 1) : false;
        Domo.openModal('hbContactModal');
    }

    document.getElementById('btnHbNewNote')?.addEventListener('click', () => { switchTab('notes'); openNoteModal(); });
    document.getElementById('btnHbNewChecklist')?.addEventListener('click', () => { switchTab('checklists'); openChecklistModal(); });
    document.getElementById('btnHbNewContact')?.addEventListener('click', () => { switchTab('contacts'); openContactModal(); });

    document.getElementById('hbNoteColorSwatches')?.addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-color]');
        if (b) setNoteColor(b.getAttribute('data-color'));
    });

    document.getElementById('hbNoteForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save_note';
        payload.is_pinned = document.getElementById('hbn_pinned')?.checked ? 1 : 0;
        try {
            await Domo.api('api/household_board.php', { method: 'POST', body: payload });
            Domo.closeModal('hbNoteModal');
            Domo.toast('Nota salvata in bacheca.', 'success');
            loadAll('notes');
        } catch (err) {
            Domo.toast(err.message || 'Errore salvataggio nota', 'danger');
        }
    });

    document.getElementById('hbChecklistForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save_checklist';
        if (Number(payload.id || 0) === 0) {
            const rawLines = (document.getElementById('hbc_items_text')?.value || '').split(/\r?\n/).map((x) => x.trim()).filter(Boolean);
            payload.items = rawLines;
        }
        try {
            await Domo.api('api/household_board.php', { method: 'POST', body: payload });
            Domo.closeModal('hbChecklistModal');
            Domo.toast('Checklist salvata.', 'success');
            loadAll('checklists');
        } catch (err) {
            Domo.toast(err.message || 'Errore salvataggio checklist', 'danger');
        }
    });

    document.getElementById('hbContactForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.currentTarget).entries());
        payload.action = 'save_contact';
        payload.is_emergency = document.getElementById('hbct_emergency')?.checked ? 1 : 0;
        try {
            await Domo.api('api/household_board.php', { method: 'POST', body: payload });
            Domo.closeModal('hbContactModal');
            Domo.toast('Contatto salvato in rubrica.', 'success');
            loadAll('contacts');
        } catch (err) {
            Domo.toast(err.message || 'Errore salvataggio contatto', 'danger');
        }
    });

    // ------------------------------------------------------------------------
    // EVENT DELEGATION: NOTE, CHECKLIST, CONTATTI
    // ------------------------------------------------------------------------
    notesArchChk?.addEventListener('change', () => loadAll('notes'));
    notesSearch?.addEventListener('input', renderNotes);
    checklistsSearch?.addEventListener('input', renderChecklists);
    contactsCat?.addEventListener('change', renderContacts);
    contactsSearch?.addEventListener('input', renderContacts);

    notesGrid?.addEventListener('click', async (ev) => {
        if (ev.target.closest('[data-hb-open-new-note]')) {
            openNoteModal();
            return;
        }
        const pinBtn = ev.target.closest('[data-note-pin]');
        if (pinBtn) {
            const id = Number(pinBtn.getAttribute('data-note-pin'));
            try {
                const res = await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'toggle_pin_note', id } });
                Domo.toast(res.message || 'Aggiornato.', 'success');
                loadAll('notes');
            } catch (err) {
                Domo.toast(err.message || 'Errore', 'danger');
            }
            return;
        }
        const editBtn = ev.target.closest('[data-note-edit]');
        if (editBtn) {
            const id = Number(editBtn.getAttribute('data-note-edit'));
            const n = notesCache.find((x) => Number(x.id) === id);
            if (n) openNoteModal(n);
            return;
        }
        const archBtn = ev.target.closest('[data-note-archive]');
        if (archBtn) {
            const id = Number(archBtn.getAttribute('data-note-archive'));
            try {
                await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'toggle_archive_note', id } });
                Domo.toast('Stato nota aggiornato.', 'success');
                loadAll('notes');
            } catch (err) {
                Domo.toast(err.message || 'Errore', 'danger');
            }
            return;
        }
        const delBtn = ev.target.closest('[data-note-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-note-del'));
            if (!window.confirm('Eliminare definitivamente questa nota?')) return;
            try {
                await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'delete_note', id } });
                Domo.toast('Nota eliminata.', 'success');
                loadAll('notes');
            } catch (err) {
                Domo.toast(err.message || 'Errore', 'danger');
            }
        }
    });

    document.getElementById('hbTemplatesStrip')?.addEventListener('click', async (ev) => {
        const btn = ev.target.closest('[data-hb-template]');
        if (!btn) return;
        const tplKey = btn.getAttribute('data-hb-template');
        btn.disabled = true;
        try {
            const res = await Domo.api('api/household_board.php', {
                method: 'POST',
                body: { action: 'create_from_template', template_key: tplKey },
            });
            Domo.toast(res.message || 'Checklist creata dal modello!', 'success');
            loadAll('checklists');
        } catch (err) {
            Domo.toast(err.message || 'Errore creazione modello', 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    checklistsGrid?.addEventListener('click', async (ev) => {
        if (ev.target.closest('[data-hb-open-new-checklist]')) {
            openChecklistModal();
            return;
        }
        const resetBtn = ev.target.closest('[data-cl-reset]');
        if (resetBtn) {
            const id = Number(resetBtn.getAttribute('data-cl-reset'));
            try {
                const res = await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'reset_checklist', checklist_id: id } });
                Domo.toast(res.message || 'Spunte azzerate!', 'success');
                loadAll('checklists');
            } catch (err) {
                Domo.toast(err.message || 'Errore reset spunte', 'danger');
            }
            return;
        }
        const editBtn = ev.target.closest('[data-cl-edit]');
        if (editBtn) {
            const id = Number(editBtn.getAttribute('data-cl-edit'));
            const cl = checklistsCache.find((x) => Number(x.id) === id);
            if (cl) openChecklistModal(cl);
            return;
        }
        const delBtn = ev.target.closest('[data-cl-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-cl-del'));
            if (!window.confirm('Eliminare questa checklist e tutte le sue voci?')) return;
            try {
                await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'delete_checklist', id } });
                Domo.toast('Checklist eliminata.', 'success');
                loadAll('checklists');
            } catch (err) {
                Domo.toast(err.message || 'Errore eliminazione', 'danger');
            }
            return;
        }
        const delItBtn = ev.target.closest('[data-cl-item-del]');
        if (delItBtn) {
            const id = Number(delItBtn.getAttribute('data-cl-item-del'));
            try {
                await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'delete_checklist_item', id } });
                loadAll('checklists');
            } catch (err) {
                Domo.toast(err.message || 'Errore rimozione voce', 'danger');
            }
        }
    });

    checklistsGrid?.addEventListener('change', async (ev) => {
        const chk = ev.target.closest('[data-cl-item-toggle]');
        if (!chk) return;
        const id = Number(chk.getAttribute('data-cl-item-toggle'));
        try {
            await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'toggle_checklist_item', id } });
            loadAll('checklists');
        } catch (err) {
            chk.checked = !chk.checked;
            Domo.toast(err.message || 'Errore aggiornamento spunta', 'danger');
        }
    });

    checklistsGrid?.addEventListener('submit', async (ev) => {
        const form = ev.target.closest('[data-cl-add-form]');
        if (!form) return;
        ev.preventDefault();
        const cid = Number(form.getAttribute('data-cl-add-form'));
        const inp = form.querySelector('input[name="label"]');
        const label = (inp?.value || '').trim();
        if (!label) return;
        try {
            await Domo.api('api/household_board.php', {
                method: 'POST',
                body: { action: 'add_checklist_item', checklist_id: cid, label },
            });
            if (inp) inp.value = '';
            loadAll('checklists');
        } catch (err) {
            Domo.toast(err.message || 'Errore aggiunta voce', 'danger');
        }
    });

    contactsGrid?.addEventListener('click', async (ev) => {
        if (ev.target.closest('[data-hb-open-new-contact]')) {
            openContactModal();
            return;
        }
        const attBtn = ev.target.closest('[data-contact-att]');
        if (attBtn) {
            const id = Number(attBtn.getAttribute('data-contact-att'));
            const c = contactsCache.find((x) => Number(x.id) === id);
            if (c && window.Domo && typeof window.Domo.openAttachmentsModal === 'function') {
                window.Domo.openAttachmentsModal('household_contact', id, c.name, canOperate);
            }
            return;
        }
        const editBtn = ev.target.closest('[data-contact-edit]');
        if (editBtn) {
            const id = Number(editBtn.getAttribute('data-contact-edit'));
            const c = contactsCache.find((x) => Number(x.id) === id);
            if (c) openContactModal(c);
            return;
        }
        const delBtn = ev.target.closest('[data-contact-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-contact-del'));
            if (!window.confirm('Eliminare questo contatto dalla rubrica?')) return;
            try {
                await Domo.api('api/household_board.php', { method: 'POST', body: { action: 'delete_contact', id } });
                Domo.toast('Contatto eliminato.', 'success');
                loadAll('contacts');
            } catch (err) {
                Domo.toast(err.message || 'Errore eliminazione', 'danger');
            }
        }
    });

    // Ricarica conteggio allegati contatti quando si chiude la modale allegati globale
    document.addEventListener('click', (ev) => {
        if (activeTab === 'contacts' && ev.target.closest('[data-modal-close="attachmentsModal"]')) {
            setTimeout(() => loadAll('contacts'), 200);
        }
    });

    loadAll('all');
})();
</script>

<?php require DOMO_ROOT . '/includes/footer.php'; ?>
