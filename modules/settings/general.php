<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: Profilo Personale, Cambio Password e Feed Calendario (.ics).
 */
?>

<section class="card" id="password">
    <div class="card-header">
        <div>
            <h3>Profilo personale e sicurezza</h3>
            <p class="muted" style="font-size:0.86rem;">Aggiorna nome visualizzato, email personale e password di accesso.</p>
        </div>
        <span class="badge badge-role-<?= domo_e($currentUser['role']) ?>">@<?= domo_e($currentUser['username']) ?></span>
    </div>

    <form id="profileForm" class="stack-md">
        <div id="profileAvatarPicker"></div>
        <div class="form-grid">
            <div class="field">
                <label for="prof_name">Nome visualizzato *</label>
                <input type="text" id="prof_name" name="display_name" value="<?= domo_e($currentUser['display_name']) ?>" required maxlength="100">
            </div>
            <div class="field">
                <label for="prof_email">Email personale</label>
                <input type="email" id="prof_email" name="email" value="<?= domo_e($currentUser['email'] ?? '') ?>" maxlength="191">
            </div>
            <div class="field">
                <label for="prof_theme">Preferenza variante base</label>
                <select id="prof_theme" name="theme_preference">
                    <option value="system" <?= ($currentUser['theme_preference'] ?? '') === 'system' ? 'selected' : '' ?>>Automatico (sistema)</option>
                    <option value="light" <?= ($currentUser['theme_preference'] ?? '') === 'light' ? 'selected' : '' ?>>Chiaro</option>
                    <option value="dark" <?= ($currentUser['theme_preference'] ?? '') === 'dark' ? 'selected' : '' ?>>Scuro</option>
                </select>
            </div>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="prof_cur_pwd">Password attuale (solo per cambiarla)</label>
                <input type="password" id="prof_cur_pwd" name="current_password" autocomplete="current-password">
            </div>
            <div class="field">
                <label for="prof_new_pwd">Nuova password (min. 8 caratteri)</label>
                <input type="password" id="prof_new_pwd" name="new_password" minlength="8" autocomplete="new-password">
            </div>
        </div>

        <div class="toolbar" style="justify-content:space-between;">
            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=settings&tab=appearance')) ?>">
                <?= domo_icon('palette') ?> Scegli tema e colori
            </a>
            <button type="submit" class="btn btn-primary">Salva profilo</button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h3>Feed Calendario personale (.ics)</h3>
            <p class="muted" style="font-size:0.86rem;">
                Aggiungi questo link privato come <strong>Calendario da URL</strong> su Google Calendar, Apple Calendar o sullo smartphone per sincronizzare le scadenze dei moduli autorizzati.
            </p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#calendario')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.25rem;">
                <?= domo_icon('help') ?> Come sincronizzarlo su Google Calendar, iPhone o Outlook &#8599;
            </a>
        </div>
        <span class="badge badge-info">iCalendar</span>
    </div>

    <div class="toolbar-group" style="width:100%;">
        <input type="text" id="calendarFeedUrl" readonly class="input-inline" style="flex:1;min-width:220px;" value="Caricamento...">
        <button type="button" class="btn btn-soft btn-sm" id="btnCopyCalUrl">Copia link</button>
        <button type="button" class="btn btn-ghost btn-sm" id="btnRegenCalUrl">Rigenera token</button>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currentUserAvatarData = <?= json_encode(
        array_merge(
            [
                'id' => (int) $currentUser['id'],
                'display_name' => (string) ($currentUser['display_name'] ?: $currentUser['username']),
                'username' => (string) $currentUser['username'],
            ],
            domo_avatar_payload('user', $currentUser)
        ),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?>;

    const profileAvatarPicker = window.DomoAvatar
        ? window.DomoAvatar.createPicker(document.getElementById('profileAvatarPicker'), {
            type: 'user',
            autoSaveId: currentUserAvatarData.id,
        })
        : null;
    if (profileAvatarPicker) {
        profileAvatarPicker.setEntity(currentUserAvatarData);
    }

    document.getElementById('prof_name')?.addEventListener('input', (ev) => {
        if (profileAvatarPicker) profileAvatarPicker.updateLabel(ev.target.value);
    });

    document.getElementById('profileForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = Object.fromEntries(new FormData(ev.target).entries());
        payload.action = 'update_profile';
        try {
            const res = await Domo.api('api/users.php', { method: 'POST', body: payload });
            if (profileAvatarPicker) {
                try {
                    const avRes = await profileAvatarPicker.commitChanges(currentUserAvatarData.id);
                    if (avRes && window.DomoAvatar) {
                        const sidebarChip = document.querySelector('.sidebar-footer .user-chip .domo-avatar');
                        if (sidebarChip) {
                            const tmp = document.createElement('div');
                            tmp.innerHTML = window.DomoAvatar.renderAvatar(
                                Object.assign({}, currentUserAvatarData, { display_name: payload.display_name }, avRes),
                                { type: 'user', size: 'sm' }
                            );
                            if (tmp.firstElementChild) sidebarChip.replaceWith(tmp.firstElementChild);
                        }
                    }
                } catch (avErr) {
                    Domo.toast('Profilo salvato, ma errore avatar: ' + avErr.message, 'warning');
                }
            }
            Domo.applyTheme(payload.theme_preference);
            document.getElementById('prof_cur_pwd').value = '';
            document.getElementById('prof_new_pwd').value = '';
            Domo.toast(res.password_changed ? 'Profilo e password aggiornati con successo!' : 'Profilo salvato.', 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    async function loadCalendarUrl() {
        try {
            const res = await Domo.api('api/notifications.php');
            document.getElementById('calendarFeedUrl').value = res.calendar_url || '';
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    document.getElementById('btnCopyCalUrl').addEventListener('click', async () => {
        const inp = document.getElementById('calendarFeedUrl');
        try {
            await navigator.clipboard.writeText(inp.value);
            Domo.toast('Link calendario .ics copiato!', 'success');
        } catch (e) {
            inp.select();
            document.execCommand('copy');
            Domo.toast('Link copiato.', 'success');
        }
    });

    document.getElementById('btnRegenCalUrl').addEventListener('click', async () => {
        if (!window.confirm('Rigenerare il token del feed calendario? Il vecchio link smettera di funzionare.')) return;
        try {
            await Domo.api('api/notifications.php', { method: 'POST', body: { action: 'regenerate_calendar_token' } });
            Domo.toast('Nuovo token calendario generato.', 'success');
            loadCalendarUrl();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    loadCalendarUrl();
});
</script>
