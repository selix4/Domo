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
?>

<section class="card">
    <div class="toolbar">
        <div>
            <h3>Gestione utenze e permessi</h3>
            <p class="muted" style="font-size:0.88rem;">
                <?php if ($isAdmin): ?>
                    Come <strong>Amministratore</strong> puoi gestire tutti gli utenti (<code>admin</code>, <code>standard</code>, <code>limited</code>) e configurare i permessi granulari sui moduli.
                <?php else: ?>
                    Come utente <strong>Standard</strong> puoi creare e gestire utenti <code>limited</code>, scegliendo quali moduli abilitare (<code>Nessuno</code>, <code>Vista</code> o <code>Operativo</code>).
                <?php endif; ?>
            </p>
        </div>
        <div class="toolbar-group">
            <?php if ($isAdmin): ?>
                <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=settings&tab=system&bulk=users#import-massa')) ?>">
                    Importa CSV
                </a>
            <?php endif; ?>
            <button type="button" class="btn btn-primary" id="btnNewUser">
                <?= domo_icon('plus') ?> <?= $isAdmin ? 'Nuovo utente' : 'Nuovo utente limitato' ?>
            </button>
        </div>
    </div>
</section>

<section class="card">
    <div class="table-wrap">
        <table class="data-table">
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
                    <input type="password" id="uf_password" name="password" minlength="8" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="uf_active">Stato account</label>
                    <select id="uf_active" name="is_active">
                        <option value="1">Attivo</option>
                        <option value="0">Disattivato</option>
                    </select>
                </div>
            </div>

            <label class="checkbox-row">
                <input type="checkbox" id="uf_must_change" name="must_change_password" value="1">
                <span>Suggerisci cambio password al prossimo accesso</span>
            </label>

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
                                <tr>
                                    <td>
                                        <strong><?= domo_e($mMeta['label']) ?></strong>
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

            <div class="toolbar" style="justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" data-modal-close>Annulla</button>
                <button type="submit" class="btn btn-primary">Salva utente</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currentUserId = <?= (int) $currentUser['id'] ?>;
    const modulesMeta = <?= json_encode($assignableModules, JSON_UNESCAPED_UNICODE) ?>;
    const tbody = document.getElementById('usersTableBody');
    const roleSel = document.getElementById('uf_role');
    const permSection = document.getElementById('permMatrixSection');
    let usersCache = [];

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
        if (u.role === 'admin') return '<span class="badge badge-primary">Controllo totale</span>';
        if (u.role === 'standard') return '<span class="badge badge-info">Tutti i moduli + gestione limited</span>';
        const perms = u.permissions || {};
        const badges = [];
        Object.keys(modulesMeta).forEach((k) => {
            const lvl = perms[k] || 'none';
            if (lvl === 'operate') {
                badges.push(`<span class="badge badge-success">${esc(modulesMeta[k].label)}: Opera</span>`);
            } else if (lvl === 'view') {
                badges.push(`<span class="badge badge-neutral">${esc(modulesMeta[k].label)}: Vista</span>`);
            }
        });
        return badges.length ? `<div style="display:flex;gap:0.3rem;flex-wrap:wrap;">${badges.join('')}</div>` : '<span class="muted">Nessun modulo abilitato</span>';
    }

    async function load() {
        try {
            const res = await Domo.api('api/users.php');
            usersCache = res.users || [];
            render();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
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
                actions.push(`<button type="button" class="btn btn-ghost btn-sm" data-edit="${u.id}">Modifica</button>`);
                if (Number(u.id) !== currentUserId) {
                    actions.push(`<button type="button" class="btn btn-danger btn-sm" data-del="${u.id}">Elimina</button>`);
                }
            } else {
                actions.push('<span class="muted" style="font-size:0.8rem;">Sola lettura</span>');
            }
            return `
                <tr>
                    <td>
                        <strong>${esc(u.display_name)}</strong>
                        <div class="muted" style="font-size:0.82rem;">@${esc(u.username)}${u.email ? ' · ' + esc(u.email) : ''}</div>
                    </td>
                    <td>${roleBadge(u.role)}</td>
                    <td><span class="badge ${Number(u.is_active) === 1 ? 'badge-success' : 'badge-danger'}">${Number(u.is_active) === 1 ? 'Attivo' : 'Disattivato'}</span></td>
                    <td>${permsSummary(u)}</td>
                    <td style="white-space:nowrap;font-size:0.84rem;" class="muted">${esc(last)}</td>
                    <td style="text-align:right;white-space:nowrap;">
                        <div class="toolbar-group" style="justify-content:flex-end;">${actions.join('')}</div>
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
        pwdInp.required = !isEdit;
        pwdLbl.textContent = isEdit ? 'Nuova password (lascia vuoto per non cambiare)' : 'Password * (min. 8 caratteri)';

        const perms = isEdit && u.permissions ? u.permissions : {};
        document.querySelectorAll('.perm-select').forEach((sel) => {
            const mod = sel.getAttribute('data-module');
            sel.value = isEdit ? (perms[mod] || 'none') : (mod === 'dashboard' ? 'view' : 'none');
        });

        syncPermSection();
        Domo.openModal('userModal');
    }

    document.getElementById('btnNewUser').addEventListener('click', () => openUserForm(null));
    roleSel.addEventListener('change', syncPermSection);

    document.querySelectorAll('[data-preset]').forEach((btn) => {
        btn.addEventListener('click', () => applyPreset(btn.getAttribute('data-preset')));
    });

    document.getElementById('userForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const permissions = {};
        document.querySelectorAll('.perm-select').forEach((sel) => {
            permissions[sel.getAttribute('data-module')] = sel.value;
        });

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
        };

        try {
            await Domo.api('api/users.php', { method: 'POST', body: payload });
            Domo.closeModal('userModal');
            Domo.toast('Utente e permessi salvati con successo.', 'success');
            load();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    tbody.addEventListener('click', async (ev) => {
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
