<?php
declare(strict_types=1);

/**
 * Domo - Gestione Utenti, Ruoli e Permessi Granulari sui Moduli.
 * - admin    : controllo completo su tutti i ruoli (admin, standard, limited).
 * - standard : crea e gestisce utenti 'limited' assegnando i permessi per modulo.
 */

$isAdmin = domo_is_admin($currentUser);
$assignableModules = domo_assignable_modules();
$allowedRoles = domo_allowed_roles_to_assign($currentUser);
$houseModulesState = domo_get_house_modules_state(true);
?>

<section class="card mod-shell-card">
    <div class="mod-header">
        <div class="mod-header-title">
            <span class="ops-card-icon mod-maintenance"><?= domo_icon('users') ?></span>
            <div>
                <h2>Gestione utenze e permessi</h2>
                <p class="muted" style="font-size:0.83rem;margin:0.12rem 0 0;">
                    <?php if ($isAdmin): ?>
                        Controllo completo su utenti (<code>admin</code>, <code>standard</code>, <code>limited</code>) e permessi per modulo.
                    <?php else: ?>
                        Crea e gestisci utenti <code>limited</code> scegliendo i moduli abilitati (<code>Nessuno</code>, <code>Vista</code>, <code>Operativo</code>).
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="mod-header-actions">
            <?php if ($isAdmin): ?>
                <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=settings&tab=house#moduli-casa')) ?>">
                    Moduli casa
                </a>
                <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=settings&tab=system&bulk=users#import-massa')) ?>">
                    Importa CSV
                </a>
            <?php endif; ?>
            <button type="button" class="btn btn-primary btn-sm" id="btnNewUser">
                <?= domo_icon('plus') ?> <?= $isAdmin ? 'Nuovo utente' : 'Nuovo utente limitato' ?>
            </button>
        </div>
    </div>

    <div class="table-wrap users-table-wrap">
        <table class="data-table users-table">
            <thead>
                <tr>
                    <th>Utente</th>
                    <th>Ruolo</th>
                    <th>Stato</th>
                    <th>Permessi moduli</th>
                    <th>Ultimo accesso</th>
                    <th style="text-align:right;">Azioni</th>
                </tr>
            </thead>
            <tbody id="usersTableBody">
                <tr><td colspan="6" class="muted">Caricamento utenti...</td></tr>
            </tbody>
        </table>
    </div>
</section>

<!-- Modale Crea / Modifica Utente + Matrice Permessi -->
<div class="modal-backdrop" id="userModal" hidden>
    <div class="modal" style="max-width:680px;" role="dialog" aria-modal="true" aria-labelledby="userModalTitle">
        <div class="modal-header">
            <h3 id="userModalTitle">Nuovo utente</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <form id="userForm" class="stack-md">
            <input type="hidden" id="uf_id" name="id" value="0">
            <div id="userAvatarPicker"></div>

            <div class="form-grid">
                <div class="field">
                    <label for="uf_username">Username *</label>
                    <input type="text" id="uf_username" name="username" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9._-]+" placeholder="es. nonna, collaboratrice">
                </div>
                <div class="field">
                    <label for="uf_display_name">Nome visualizzato *</label>
                    <input type="text" id="uf_display_name" name="display_name" required maxlength="100" placeholder="es. Maria">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="uf_email">Email (opzionale)</label>
                    <input type="email" id="uf_email" name="email" maxlength="191" placeholder="nome@esempio.it">
                </div>
                <div class="field">
                    <label for="uf_role">Ruolo</label>
                    <select id="uf_role" name="role">
                        <?php foreach ($allowedRoles as $r): ?>
                            <option value="<?= domo_e($r) ?>">
                                <?= domo_e(match ($r) {
                                    'admin' => 'Admin (controllo totale)',
                                    'standard' => 'Standard (tutti i moduli + gestione limited)',
                                    default => 'Limited (solo moduli abilitati)',
                                }) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="uf_password" id="uf_password_label">Password * (min. 8 caratteri)</label>
                    <div class="toolbar-group" style="gap:0.4rem;flex-wrap:nowrap;">
                        <input type="password" id="uf_password" name="password" minlength="8" autocomplete="new-password" style="flex:1;min-width:0;">
                        <button type="button" class="btn btn-soft btn-sm" id="btnGenUserPwd" title="Genera una password sicura">Genera</button>
                    </div>
                </div>
                <div class="field">
                    <label for="uf_active">Stato account</label>
                    <select id="uf_active" name="is_active">
                        <option value="1">Attivo</option>
                        <option value="0">Disattivato</option>
                    </select>
                </div>
            </div>

            <div class="stack-sm" style="gap:0.45rem;">
                <label class="checkbox-row">
                    <input type="checkbox" id="uf_must_change" name="must_change_password" value="1">
                    <span>Suggerisci cambio password al prossimo accesso</span>
                </label>
                <label class="checkbox-row" id="uf_open_invite_row">
                    <input type="checkbox" id="uf_open_invite" value="1" checked>
                    <span>Apri subito l'invito 1-click con il link dell'app dopo il salvataggio</span>
                </label>
            </div>

            <!-- Matrice Permessi Granulari (attiva quando ruolo === 'limited') -->
            <div id="permMatrixSection" class="stack-sm" style="border-top:1px solid var(--border);padding-top:0.9rem;">
                <div class="toolbar">
                    <div>
                        <strong style="font-size:0.95rem;">Permessi granulari per modulo</strong>
                        <p class="muted" style="font-size:0.82rem;">Le sezioni impostate su <strong>Nessuno</strong> vengono completamente nascoste all'utente.</p>
                    </div>
                    <div class="toolbar-group">
                        <button type="button" class="btn btn-ghost btn-sm" data-preset="none">Tutto Nessuno</button>
                        <button type="button" class="btn btn-ghost btn-sm" data-preset="helper">Spesa + Pulizie</button>
                        <button type="button" class="btn btn-ghost btn-sm" data-preset="view_all">Tutto Vista</button>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Modulo</th>
                                <th>Livello accesso</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($assignableModules as $mKey => $mMeta): ?>
                                <?php $isModEnabledForHouse = !array_key_exists($mKey, $houseModulesState) || !empty($houseModulesState[$mKey]); ?>
                                <tr class="<?= $isModEnabledForHouse ? '' : 'perm-row-house-off' ?>">
                                    <td>
                                        <div class="perm-mod-title-line">
                                            <strong><?= domo_e($mMeta['label']) ?></strong>
                                            <?php if (!$isModEnabledForHouse): ?>
                                                <span class="badge badge-warning perm-badge-house-off">
                                                    <?= domo_e(domo_t('house_modules.disabled_for_house', 'Modulo disattivato per la casa')) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="muted" style="font-size:0.8rem;"><?= domo_e($mMeta['description']) ?></div>
                                    </td>
                                    <td style="min-width:170px;">
                                        <select class="select-inline perm-select" data-module="<?= domo_e($mKey) ?>" style="width:100%;">
                                            <option value="none">Nessuno (nascosto)</option>
                                            <option value="view">Sola vista</option>
                                            <option value="operate">Operativo (spunta/completa)</option>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Delega Familiare / Caregiver opzionale per Cura Persona -->
            <div id="pcDelegationSection" class="stack-sm" style="border-top:1px solid var(--border);padding-top:0.85rem;">
                <div>
                    <strong style="font-size:0.93rem;">Delega Familiare · Cura Persona (Caregiver)</strong>
                    <p class="muted" style="font-size:0.8rem;margin-top:0.15rem;">
                        Scegli di quali familiari questo utente puo gestire le voci <strong>condivise / non private</strong> (es. supporto a un genitore anziano o un figlio). Le voci marcate come <strong>&#128274; Private</strong> dall'interessato restano sempre inaccessibili a chiunque altro.
                    </p>
                </div>
                <div id="pcDelegationList" class="pc-delegation-grid"></div>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva utente</button>
            </div>
        </form>
    </div>
</div>

<!-- Modale Invito 1-Click per Familiari -->
<div class="modal-backdrop" id="inviteModal" hidden>
    <div class="modal" style="max-width:560px;" role="dialog" aria-modal="true" aria-labelledby="inviteModalTitle">
        <div class="modal-header">
            <h3 id="inviteModalTitle">Invia link dell'app</h3>
            <button type="button" class="icon-btn" data-modal-close aria-label="Chiudi">&times;</button>
        </div>

        <div class="stack-md">
            <p class="muted" id="inviteSubtitle" style="margin:0;font-size:0.88rem;"></p>

            <div class="field">
                <label for="inv_link">Link diretto all'app (con username precompilato)</label>
                <div class="toolbar-group" style="gap:0.4rem;flex-wrap:nowrap;">
                    <input type="text" id="inv_link" readonly style="flex:1;min-width:0;">
                    <button type="button" class="btn btn-soft btn-sm" id="btnInviteCopyLink">Copia link</button>
                </div>
            </div>

            <label class="checkbox-row" id="inv_include_pwd_row" hidden>
                <input type="checkbox" id="inv_include_pwd" checked>
                <span>Includi la password iniziale nel messaggio di invito</span>
            </label>

            <div class="field">
                <label for="inv_message">Messaggio pronto da inviare (puoi personalizzarlo)</label>
                <textarea id="inv_message" rows="6"></textarea>
            </div>

            <div class="stack-sm">
                <strong style="font-size:0.88rem;">Invia con un click</strong>
                <div class="toolbar-group" style="flex-wrap:wrap;gap:0.5rem;">
                    <button type="button" class="btn btn-primary" id="btnInviteNativeShare" hidden>Condividi (App / Smartphone)</button>
                    <a class="btn btn-primary" id="btnInviteWhatsApp" href="#" target="_blank" rel="noopener noreferrer">Invia su WhatsApp</a>
                    <a class="btn btn-soft" id="btnInviteTelegram" href="#" target="_blank" rel="noopener noreferrer">Invia su Telegram</a>
                    <button type="button" class="btn btn-soft" id="btnInviteCopyMsg">Copia messaggio</button>
                </div>
            </div>

            <div class="stack-sm" style="border-top:1px solid var(--border);padding-top:0.85rem;">
                <label for="inv_email" style="font-size:0.88rem;font-weight:600;">Oppure invia per Email</label>
                <div class="toolbar-group" style="gap:0.45rem;flex-wrap:wrap;">
                    <input type="email" id="inv_email" placeholder="familiare@esempio.it" style="flex:1;min-width:190px;">
                    <button type="button" class="btn btn-soft btn-sm" id="btnInviteSendEmail">Invia Email da Domo</button>
                    <a class="btn btn-ghost btn-sm" id="btnInviteMailto" href="#">Apri app Mail</a>
                </div>
                <div id="invEmailStatus" class="muted" style="font-size:0.82rem;" hidden></div>
            </div>

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Chiudi</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currentUserId = <?= (int) $currentUser['id'] ?>;
    const currentUserName = <?= json_encode((string) ($currentUser['display_name'] ?: $currentUser['username']), JSON_UNESCAPED_UNICODE) ?>;
    const appName = <?= json_encode((string) domo_config('app.name', 'Domo'), JSON_UNESCAPED_UNICODE) ?>;
    const modulesMeta = <?= json_encode($assignableModules, JSON_UNESCAPED_UNICODE) ?>;
    const houseModulesState = <?= json_encode($houseModulesState, JSON_UNESCAPED_UNICODE) ?>;
    const tbody = document.getElementById('usersTableBody');
    const roleSel = document.getElementById('uf_role');
    const permSection = document.getElementById('permMatrixSection');
    const userAvatarPicker = window.DomoAvatar
        ? window.DomoAvatar.createPicker(document.getElementById('userAvatarPicker'), { type: 'user' })
        : null;
    let usersCache = [];
    let allActiveUsersCache = [];
    let appBaseUrl = window.location.origin + (document.querySelector('meta[name="domo-base"]')?.getAttribute('content') || '');
    let activeInvite = null;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function roleBadge(role) {
        const map = { admin: ['Admin', 'badge-role-admin'], standard: ['Standard', 'badge-role-standard'], limited: ['Limitato', 'badge-role-limited'] };
        const p = map[role] || [role, 'badge-neutral'];
        return `<span class="badge ${p[1]}">${esc(p[0])}</span>`;
    }

    function permsSummary(u) {
        const delIds = Array.isArray(u.pc_delegated_owners) ? u.pc_delegated_owners : [];
        const delBadge = delIds.length
            ? `<span class="badge badge-mod-personal-care" title="Caregiver Cura Persona per ${delIds.length} familiari">Caregiver (${delIds.length})</span>`
            : '';
        if (u.role === 'admin') {
            return `<div style="display:flex;gap:0.3rem;flex-wrap:wrap;"><span class="badge badge-primary">Controllo totale</span>${delBadge}</div>`;
        }
        if (u.role === 'standard') {
            return `<div style="display:flex;gap:0.3rem;flex-wrap:wrap;"><span class="badge badge-info">Tutti i moduli + gestione limited</span>${delBadge}</div>`;
        }
        const perms = u.permissions || {};
        const badges = [];
        Object.keys(modulesMeta).forEach((k) => {
            const lvl = perms[k] || 'none';
            const houseOff = Object.prototype.hasOwnProperty.call(houseModulesState, k) && !houseModulesState[k];
            if (lvl === 'operate' || lvl === 'view') {
                if (houseOff) {
                    badges.push(`<span class="badge badge-neutral perm-badge-house-off" title="Modulo disattivato per la casa">${esc(modulesMeta[k].label)}: Disattivato casa</span>`);
                } else if (lvl === 'operate') {
                    badges.push(`<span class="badge badge-success">${esc(modulesMeta[k].label)}: Opera</span>`);
                } else {
                    badges.push(`<span class="badge badge-neutral">${esc(modulesMeta[k].label)}: Vista</span>`);
                }
            }
        });
        if (delBadge) badges.push(delBadge);
        return badges.length ? `<div style="display:flex;gap:0.3rem;flex-wrap:wrap;">${badges.join('')}</div>` : '<span class="muted">Nessun modulo abilitato</span>';
    }

    async function load() {
        try {
            const res = await Domo.api('api/users.php');
            usersCache = res.users || [];
            allActiveUsersCache = res.all_active_users || usersCache;
            if (res.app_base_url) {
                appBaseUrl = String(res.app_base_url).replace(/\/+$/, '');
            }
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    function buildInviteLink(username) {
        const base = String(appBaseUrl || '').replace(/\/+$/, '');
        return `${base}/login.php?u=${encodeURIComponent(username || '')}`;
    }

    function buildInviteText(inv, includePwd) {
        const link = buildInviteLink(inv.username);
        const lines = [
            `Ciao ${inv.display_name || inv.username}!`,
            `${currentUserName} ti ha invitato su ${appName}, la nostra app di casa.`,
            '',
            `Apri l'app da qui: ${link}`,
            `Username: ${inv.username}`,
        ];
        if (includePwd && inv.password) {
            lines.push(`Password iniziale: ${inv.password}`);
            if (inv.must_change_password) {
                lines.push('(Al primo accesso potrai cambiarla con una tua password personale)');
            }
        }
        lines.push('');
        lines.push(`Consiglio: sullo smartphone aprilo nel browser e scegli "Aggiungi a schermata Home" per usarlo come una vera app!`);
        return lines.join('\n');
    }

    function syncInviteActionLinks() {
        if (!activeInvite) return;
        const msgEl = document.getElementById('inv_message');
        const linkEl = document.getElementById('inv_link');
        const emailEl = document.getElementById('inv_email');
        const waBtn = document.getElementById('btnInviteWhatsApp');
        const tgBtn = document.getElementById('btnInviteTelegram');
        const mailtoBtn = document.getElementById('btnInviteMailto');

        const text = msgEl ? msgEl.value : '';
        const link = linkEl ? linkEl.value : buildInviteLink(activeInvite.username);
        const toEmail = emailEl ? emailEl.value.trim() : '';

        if (waBtn) {
            waBtn.setAttribute('href', `https://wa.me/?text=${encodeURIComponent(text)}`);
        }
        if (tgBtn) {
            tgBtn.setAttribute('href', `https://t.me/share/url?url=${encodeURIComponent(link)}&text=${encodeURIComponent(text)}`);
        }
        if (mailtoBtn) {
            const subj = `[${appName}] Il tuo link per accedere all'app di casa`;
            mailtoBtn.setAttribute('href', `mailto:${encodeURIComponent(toEmail)}?subject=${encodeURIComponent(subj)}&body=${encodeURIComponent(text)}`);
        }
    }

    function openInviteModal(inv) {
        activeInvite = inv;
        const link = buildInviteLink(inv.username);
        const hasPwd = Boolean(inv.password);

        document.getElementById('inviteModalTitle').textContent = `Invita ${inv.display_name || inv.username}`;
        document.getElementById('inviteSubtitle').textContent = inv.is_new
            ? 'Utente creato! Scegli come inviare subito il link di accesso con un click.'
            : 'Invia il link diretto di accesso all\'app al tuo familiare con un click.';
        document.getElementById('inv_link').value = link;

        const pwdRow = document.getElementById('inv_include_pwd_row');
        const pwdChk = document.getElementById('inv_include_pwd');
        pwdRow.hidden = !hasPwd;
        pwdChk.checked = hasPwd;

        document.getElementById('inv_message').value = buildInviteText(inv, hasPwd);
        document.getElementById('inv_email').value = inv.email || '';

        const statusEl = document.getElementById('invEmailStatus');
        statusEl.hidden = true;
        statusEl.textContent = '';

        const shareBtn = document.getElementById('btnInviteNativeShare');
        if (shareBtn) {
            shareBtn.hidden = !(typeof navigator !== 'undefined' && typeof navigator.share === 'function');
        }

        syncInviteActionLinks();
        Domo.openModal('inviteModal');
    }

    function render() {
        if (!usersCache.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="muted">Nessun utente trovato.</td></tr>';
            return;
        }
        tbody.innerHTML = usersCache.map((u) => {
            const last = u.last_login_at ? u.last_login_at.slice(0, 16).replace('T', ' ') : 'Mai';
            const actions = [];
            if (u.can_manage) {
                actions.push(`<button type="button" class="btn btn-soft btn-sm" data-invite="${u.id}">Invita</button>`);
                actions.push(`<button type="button" class="btn btn-ghost btn-sm" data-edit="${u.id}">Modifica</button>`);
                if (Number(u.id) !== currentUserId) {
                    actions.push(`<button type="button" class="btn btn-danger btn-sm" data-del="${u.id}">Elimina</button>`);
                }
            } else {
                actions.push('<span class="muted" style="font-size:0.8rem;">Sola lettura</span>');
            }
            const avHtml = window.DomoAvatar
                ? window.DomoAvatar.renderAvatar(u, { type: 'user', size: 'sm' })
                : '';
            return `
                <tr class="user-row">
                    <td class="user-cell-identity" data-label="Utente">
                        <div class="user-identity-wrap">
                            ${avHtml}
                            <div class="user-identity-meta">
                                <strong>${esc(u.display_name)}</strong>
                                <div class="muted user-identity-sub">@${esc(u.username)}${u.email ? ' · ' + esc(u.email) : ''}</div>
                            </div>
                        </div>
                    </td>
                    <td class="user-cell-role" data-label="Ruolo">${roleBadge(u.role)}</td>
                    <td class="user-cell-status" data-label="Stato"><span class="badge ${Number(u.is_active) === 1 ? 'badge-success' : 'badge-danger'}">${Number(u.is_active) === 1 ? 'Attivo' : 'Disattivato'}</span></td>
                    <td class="user-cell-perms" data-label="Permessi">${permsSummary(u)}</td>
                    <td class="user-cell-last muted" data-label="Ultimo accesso">${esc(last)}</td>
                    <td class="user-cell-actions" data-label="Azioni">
                        <div class="user-row-actions">${actions.join('')}</div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function syncPermSection() {
        permSection.hidden = roleSel.value !== 'limited';
    }

    function applyPreset(name) {
        document.querySelectorAll('.perm-select').forEach((sel) => {
            const mod = sel.getAttribute('data-module');
            if (name === 'none') {
                sel.value = 'none';
            } else if (name === 'view_all') {
                sel.value = 'view';
            } else if (name === 'helper') {
                sel.value = (mod === 'shopping' || mod === 'cleaning') ? 'operate' : (mod === 'dashboard' ? 'view' : 'none');
            }
        });
    }

    function openUserForm(u = null) {
        const isEdit = Boolean(u);
        document.getElementById('userModalTitle').textContent = isEdit ? `Modifica utente @${u.username}` : 'Nuovo utente';
        document.getElementById('uf_id').value = isEdit ? u.id : 0;
        const usernameInp = document.getElementById('uf_username');
        usernameInp.value = isEdit ? u.username : '';
        usernameInp.disabled = isEdit;

        document.getElementById('uf_display_name').value = isEdit ? u.display_name : '';
        document.getElementById('uf_email').value = isEdit ? (u.email || '') : '';
        roleSel.value = isEdit ? u.role : (roleSel.querySelector('option[value="limited"]') ? 'limited' : roleSel.options[0].value);
        document.getElementById('uf_active').value = isEdit ? String(u.is_active) : '1';
        document.getElementById('uf_must_change').checked = isEdit ? Number(u.must_change_password) === 1 : true;

        const pwdInp = document.getElementById('uf_password');
        const pwdLbl = document.getElementById('uf_password_label');
        pwdInp.value = '';
        pwdInp.type = 'password';
        pwdInp.required = !isEdit;
        pwdLbl.textContent = isEdit ? 'Nuova password (lascia vuoto per non cambiare)' : 'Password * (min. 8 caratteri)';

        const openInviteChk = document.getElementById('uf_open_invite');
        if (openInviteChk) {
            openInviteChk.checked = !isEdit;
        }

        const perms = isEdit && u.permissions ? u.permissions : {};
        document.querySelectorAll('.perm-select').forEach((sel) => {
            const mod = sel.getAttribute('data-module');
            sel.value = isEdit ? (perms[mod] || 'none') : (mod === 'dashboard' ? 'view' : 'none');
        });

        syncPermSection();
        const delListEl = document.getElementById('pcDelegationList');
        if (delListEl) {
            const targetUid = isEdit ? Number(u.id) : 0;
            const selectedSet = new Set((isEdit && Array.isArray(u.pc_delegated_owners) ? u.pc_delegated_owners : []).map(Number));
            const others = allActiveUsersCache.filter((x) => Number(x.id) !== targetUid);
            if (!others.length) {
                delListEl.innerHTML = '<span class="muted" style="font-size:0.8rem;">Nessun altro familiare attivo da delegare.</span>';
            } else {
                delListEl.innerHTML = others.map((x) => `
                    <label class="checkbox-row pc-delegation-item">
                        <input type="checkbox" class="pc-del-chk" value="${Number(x.id)}" ${selectedSet.has(Number(x.id)) ? 'checked' : ''}>
                        <span>Puo gestire voci condivise di <strong>${esc(x.display_name || x.username)}</strong></span>
                    </label>
                `).join('');
            }
        }
        if (userAvatarPicker) {
            userAvatarPicker.setEntity(u || {});
        }
        Domo.openModal('userModal');
    }

    document.getElementById('uf_display_name')?.addEventListener('input', (ev) => {
        if (userAvatarPicker) userAvatarPicker.updateLabel(ev.target.value);
    });

    document.getElementById('btnNewUser').addEventListener('click', () => openUserForm(null));
    roleSel.addEventListener('change', syncPermSection);

    const btnGenPwd = document.getElementById('btnGenUserPwd');
    if (btnGenPwd) {
        btnGenPwd.addEventListener('click', () => {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
            let rnd = '';
            const buf = new Uint32Array(8);
            if (window.crypto && window.crypto.getRandomValues) {
                window.crypto.getRandomValues(buf);
                for (let i = 0; i < buf.length; i++) rnd += chars[buf[i] % chars.length];
            } else {
                for (let i = 0; i < 8; i++) rnd += chars[Math.floor(Math.random() * chars.length)];
            }
            const pwdInp = document.getElementById('uf_password');
            pwdInp.value = `Domo-${rnd}!`;
            pwdInp.type = 'text';
            Domo.toast('Password sicura generata.', 'info');
        });
    }

    document.querySelectorAll('[data-preset]').forEach((btn) => {
        btn.addEventListener('click', () => applyPreset(btn.getAttribute('data-preset')));
    });

    document.getElementById('userForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const permissions = {};
        document.querySelectorAll('.perm-select').forEach((sel) => {
            permissions[sel.getAttribute('data-module')] = sel.value;
        });
        const pcDelegatedOwners = Array.from(document.querySelectorAll('.pc-del-chk:checked')).map((c) => Number(c.value));

        const isNew = Number(document.getElementById('uf_id').value || 0) === 0;
        const openInviteAfter = Boolean(document.getElementById('uf_open_invite')?.checked);

        const payload = {
            action: 'save',
            id: Number(document.getElementById('uf_id').value || 0),
            username: document.getElementById('uf_username').value.trim(),
            display_name: document.getElementById('uf_display_name').value.trim(),
            email: document.getElementById('uf_email').value.trim(),
            role: roleSel.value,
            password: document.getElementById('uf_password').value,
            is_active: Number(document.getElementById('uf_active').value),
            must_change_password: document.getElementById('uf_must_change').checked ? 1 : 0,
            permissions,
            pc_delegated_owners: pcDelegatedOwners,
        };

        try {
            const res = await Domo.api('api/users.php', { method: 'POST', body: payload });
            const savedUid = Number(res.id || payload.id || 0);
            if (userAvatarPicker && savedUid > 0) {
                try {
                    await userAvatarPicker.commitChanges(savedUid);
                } catch (avErr) {
                    Domo.toast('Utente salvato, ma errore avatar: ' + avErr.message, 'warning');
                }
            }
            Domo.closeModal('userModal');
            Domo.toast('Utente e permessi salvati con successo.', 'success');
            await load();
            if (openInviteAfter) {
                openInviteModal({
                    id: Number(res.id || payload.id || 0),
                    username: payload.username,
                    display_name: payload.display_name || payload.username,
                    email: payload.email,
                    password: payload.password,
                    must_change_password: payload.must_change_password === 1,
                    is_new: isNew,
                });
            }
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    // Eventi modale Invito 1-Click
    document.getElementById('inv_include_pwd')?.addEventListener('change', (ev) => {
        if (!activeInvite) return;
        document.getElementById('inv_message').value = buildInviteText(activeInvite, ev.target.checked);
        syncInviteActionLinks();
    });
    document.getElementById('inv_message')?.addEventListener('input', syncInviteActionLinks);
    document.getElementById('inv_email')?.addEventListener('input', syncInviteActionLinks);

    document.getElementById('btnInviteCopyLink')?.addEventListener('click', async () => {
        const val = document.getElementById('inv_link').value;
        try {
            await navigator.clipboard.writeText(val);
            Domo.toast('Link copiato negli appunti!', 'success');
        } catch (e) {
            window.prompt('Copia il link dell\'app:', val);
        }
    });

    document.getElementById('btnInviteCopyMsg')?.addEventListener('click', async () => {
        const val = document.getElementById('inv_message').value;
        try {
            await navigator.clipboard.writeText(val);
            Domo.toast('Messaggio di invito copiato!', 'success');
        } catch (e) {
            window.prompt('Copia il messaggio di invito:', val);
        }
    });

    document.getElementById('btnInviteNativeShare')?.addEventListener('click', async () => {
        if (!activeInvite || !navigator.share) return;
        try {
            await navigator.share({
                title: `${appName} - Invito accesso`,
                text: document.getElementById('inv_message').value,
            });
        } catch (err) {
            if (err && err.name !== 'AbortError') {
                Domo.toast('Condivisione non disponibile su questo dispositivo.', 'warning');
            }
        }
    });

    document.getElementById('btnInviteSendEmail')?.addEventListener('click', async () => {
        if (!activeInvite) return;
        const emailVal = document.getElementById('inv_email').value.trim();
        const statusEl = document.getElementById('invEmailStatus');
        const btn = document.getElementById('btnInviteSendEmail');
        if (!emailVal) {
            Domo.toast('Inserisci l\'indirizzo email del familiare.', 'warning');
            document.getElementById('inv_email').focus();
            return;
        }
        btn.disabled = true;
        statusEl.hidden = false;
        statusEl.className = 'muted';
        statusEl.textContent = 'Invio email in corso...';
        try {
            const res = await Domo.api('api/users.php', {
                method: 'POST',
                body: {
                    action: 'send_invite_email',
                    id: activeInvite.id,
                    email: emailVal,
                    message: document.getElementById('inv_message').value,
                },
            });
            statusEl.className = 'alert alert-success';
            statusEl.textContent = res.message || `Email inviata a ${emailVal}!`;
            Domo.toast(res.message || 'Email di invito inviata!', 'success');
        } catch (err) {
            statusEl.className = 'alert alert-danger';
            statusEl.textContent = err.message;
            Domo.toast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    tbody.addEventListener('click', async (ev) => {
        const btnInv = ev.target.closest('[data-invite]');
        if (btnInv) {
            const u = usersCache.find((x) => Number(x.id) === Number(btnInv.getAttribute('data-invite')));
            if (u) {
                openInviteModal({
                    id: Number(u.id),
                    username: u.username,
                    display_name: u.display_name,
                    email: u.email || '',
                    password: '',
                    must_change_password: Number(u.must_change_password) === 1,
                    is_new: false,
                });
            }
            return;
        }
        const btnEd = ev.target.closest('[data-edit]');
        if (btnEd) {
            const u = usersCache.find((x) => Number(x.id) === Number(btnEd.getAttribute('data-edit')));
            if (u) openUserForm(u);
            return;
        }
        const btnDel = ev.target.closest('[data-del]');
        if (btnDel) {
            const id = Number(btnDel.getAttribute('data-del'));
            if (!window.confirm('Eliminare definitivamente questo utente?')) return;
            try {
                await Domo.api('api/users.php', { method: 'POST', body: { action: 'delete', id } });
                Domo.toast('Utente eliminato.', 'success');
                load();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    load();
});
</script>
