<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: Alert & Notifiche Multi-Canale (Web Push, Email, Telegram, WhatsApp).
 */
?>

<section class="card">
    <div class="card-header">
        <div>
            <h3>Alert e Canali di Notifica</h3>
            <p class="muted" style="font-size:0.86rem;">Scegli quali avvisi ricevere e su quali canali, con deduplicazione automatica giornaliera.</p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#notifiche')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.25rem;">
                <?= domo_icon('help') ?> Guida passo-passo Telegram (@BotFather), Web Push &amp; Cron Aruba &#8599;
            </a>
        </div>
        <span class="badge badge-neutral">Multi-Canale</span>
    </div>

    <form id="notifForm" class="stack-md">
        <div>
            <strong style="font-size:0.9rem;">Eventi da notificare</strong>
            <div class="form-grid" style="margin-top:0.5rem;">
                <label class="checkbox-row"><input type="checkbox" id="ns_pantry_exp" value="1"> Scadenze dispensa/frigo</label>
                <label class="checkbox-row"><input type="checkbox" id="ns_pantry_low" value="1"> Prodotti sotto soglia</label>
                <label class="checkbox-row"><input type="checkbox" id="ns_cleaning" value="1"> Pulizie e turni</label>
                <label class="checkbox-row"><input type="checkbox" id="ns_maintenance" value="1"> Manutenzioni casa</label>
                <label class="checkbox-row"><input type="checkbox" id="ns_pets" value="1"> Cure e vaccini animali</label>
                <label class="checkbox-row"><input type="checkbox" id="ns_garden" value="1"> Giardino e piante</label>
            </div>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="ns_exp_days">Preavviso scadenze dispensa (giorni)</label>
                <input type="number" id="ns_exp_days" min="0" max="60" value="3">
            </div>
            <div class="field">
                <label for="ns_q_start">Non disturbare dalle (opzionale)</label>
                <input type="time" id="ns_q_start">
            </div>
            <div class="field">
                <label for="ns_q_end">Non disturbare fino alle</label>
                <input type="time" id="ns_q_end">
            </div>
        </div>

        <!-- Web Push -->
        <div class="stack-sm" style="padding:0.85rem;border:1px solid var(--domo-border-color);border-radius:var(--domo-radius-sm);">
            <div class="toolbar">
                <div>
                    <strong>Web Push (Browser / Smartphone PWA)</strong>
                    <p class="muted" id="webPushStatus" style="font-size:0.82rem;">Verifica supporto browser...</p>
                </div>
                <div class="toolbar-group">
                    <button type="button" class="btn btn-soft btn-sm" id="btnEnableWebPush">Attiva dispositivo</button>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnDisableWebPush" hidden>Disattiva</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-test-channel="webpush">Invia test</button>
                </div>
            </div>
        </div>

        <!-- Email -->
        <div class="stack-sm" style="padding:0.85rem;border:1px solid var(--domo-border-color);border-radius:var(--domo-radius-sm);">
            <div class="toolbar">
                <label class="checkbox-row">
                    <input type="checkbox" id="ns_email_en" value="1">
                    <strong>Email</strong>
                </label>
                <button type="button" class="btn btn-ghost btn-sm" data-test-channel="email">Invia test Email</button>
            </div>
            <div class="field">
                <label for="ns_email_addr">Email destinatario (se vuota usa quella del profilo)</label>
                <input type="email" id="ns_email_addr" placeholder="nome@esempio.it">
            </div>
        </div>

        <!-- Telegram -->
        <div class="stack-sm" style="padding:0.85rem;border:1px solid var(--domo-border-color);border-radius:var(--domo-radius-sm);">
            <div class="toolbar">
                <label class="checkbox-row">
                    <input type="checkbox" id="ns_tg_en" value="1">
                    <strong>Telegram Bot</strong>
                </label>
                <button type="button" class="btn btn-ghost btn-sm" data-test-channel="telegram">Invia test Telegram</button>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="ns_tg_chat">Chat ID</label>
                    <input type="text" id="ns_tg_chat" placeholder="es. 123456789">
                </div>
                <div class="field">
                    <label for="ns_tg_tok">Bot Token (opzionale se globale in config.php)</label>
                    <input type="text" id="ns_tg_tok" placeholder="123456:ABC-DEF...">
                </div>
            </div>
        </div>

        <!-- WhatsApp -->
        <div class="stack-sm" style="padding:0.85rem;border:1px solid var(--domo-border-color);border-radius:var(--domo-radius-sm);">
            <div class="toolbar">
                <label class="checkbox-row">
                    <input type="checkbox" id="ns_wa_en" value="1">
                    <strong>WhatsApp (CallMeBot / Cloud API / Webhook)</strong>
                </label>
                <button type="button" class="btn btn-ghost btn-sm" data-test-channel="whatsapp">Invia test WhatsApp</button>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="ns_wa_prov">Provider</label>
                    <select id="ns_wa_prov">
                        <option value="none">Nessuno</option>
                        <option value="callmebot">CallMeBot</option>
                        <option value="cloud_api">WhatsApp Cloud API (Meta)</option>
                        <option value="webhook">Webhook personalizzato (POST JSON)</option>
                    </select>
                </div>
                <div class="field">
                    <label for="ns_wa_rec">Numero telefono (es. +393331234567)</label>
                    <input type="text" id="ns_wa_rec" placeholder="+393331234567">
                </div>
                <div class="field">
                    <label for="ns_wa_key">API Key / Bearer Token</label>
                    <input type="text" id="ns_wa_key">
                </div>
                <div class="field">
                    <label for="ns_wa_url">Webhook URL (solo provider Webhook)</label>
                    <input type="url" id="ns_wa_url" placeholder="https://...">
                </div>
            </div>
        </div>

        <div class="toolbar" style="justify-content:flex-end;">
            <button type="submit" class="btn btn-primary">Salva impostazioni notifiche</button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-header">
        <h3>Ultimi invii registrati</h3>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Data</th>
                    <th>Canale</th>
                    <th>Evento</th>
                    <th>Esito</th>
                </tr>
            </thead>
            <tbody id="notifLogsBody">
                <tr><td colspan="4" class="muted">Caricamento log invii...</td></tr>
            </tbody>
        </table>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', () => {
    let vapidPublicKey = '';

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    async function loadNotifications() {
        try {
            const res = await Domo.api('api/notifications.php');
            const s = res.settings || {};
            const cap = res.server_capabilities || {};
            vapidPublicKey = cap.vapid_public_key || '';

            document.getElementById('ns_pantry_exp').checked = Number(s.notify_pantry_expiry) === 1;
            document.getElementById('ns_pantry_low').checked = Number(s.notify_pantry_low_stock) === 1;
            document.getElementById('ns_cleaning').checked = Number(s.notify_cleaning) === 1;
            document.getElementById('ns_maintenance').checked = Number(s.notify_maintenance) === 1;
            document.getElementById('ns_pets').checked = Number(s.notify_pets) === 1;
            document.getElementById('ns_garden').checked = Number(s.notify_garden) === 1;
            document.getElementById('ns_exp_days').value = s.pantry_expiry_days_before ?? 3;
            document.getElementById('ns_q_start').value = s.quiet_hours_start ? s.quiet_hours_start.slice(0, 5) : '';
            document.getElementById('ns_q_end').value = s.quiet_hours_end ? s.quiet_hours_end.slice(0, 5) : '';

            document.getElementById('ns_email_en').checked = Number(s.email_enabled) === 1;
            document.getElementById('ns_email_addr').value = s.email_address || '';
            document.getElementById('ns_tg_en').checked = Number(s.telegram_enabled) === 1;
            document.getElementById('ns_tg_chat').value = s.telegram_chat_id || '';
            document.getElementById('ns_tg_tok').value = s.telegram_bot_token || '';
            document.getElementById('ns_wa_en').checked = Number(s.whatsapp_enabled) === 1;
            document.getElementById('ns_wa_prov').value = s.whatsapp_provider || 'none';
            document.getElementById('ns_wa_rec').value = s.whatsapp_recipient || '';
            document.getElementById('ns_wa_key').value = s.whatsapp_api_key || '';
            document.getElementById('ns_wa_url').value = s.whatsapp_webhook_url || '';

            const wpStatus = document.getElementById('webPushStatus');
            const btnDis = document.getElementById('btnDisableWebPush');
            if (Number(s.webpush_enabled) === 1 && s.webpush_subscription) {
                wpStatus.textContent = 'Web Push attivo su questo account.';
                btnDis.hidden = false;
            } else if (!vapidPublicKey) {
                wpStatus.textContent = 'Configura vapid_public_key e vapid_private_key in config/config.php per attivare Web Push.';
                btnDis.hidden = true;
            } else {
                wpStatus.textContent = 'Pronto per l\'attivazione su questo browser.';
                btnDis.hidden = true;
            }

            const logs = res.logs || [];
            const logsBody = document.getElementById('notifLogsBody');
            if (!logs.length) {
                logsBody.innerHTML = '<tr><td colspan="4" class="muted">Nessun invio registrato finora.</td></tr>';
            } else {
                logsBody.innerHTML = logs.map((l) => `
                    <tr>
                        <td style="white-space:nowrap;">${esc(l.sent_date)}</td>
                        <td><span class="badge badge-neutral">${esc(l.channel)}</span></td>
                        <td>
                            <strong>${esc(l.title)}</strong>
                            ${l.error_message ? `<div style="font-size:0.8rem;color:var(--domo-danger);">${esc(l.error_message)}</div>` : ''}
                        </td>
                        <td><span class="badge ${l.status === 'sent' ? 'badge-success' : 'badge-danger'}">${esc(l.status)}</span></td>
                    </tr>
                `).join('');
            }
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    document.getElementById('notifForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const payload = {
            action: 'save',
            notify_pantry_expiry: document.getElementById('ns_pantry_exp').checked ? 1 : 0,
            notify_pantry_low_stock: document.getElementById('ns_pantry_low').checked ? 1 : 0,
            notify_cleaning: document.getElementById('ns_cleaning').checked ? 1 : 0,
            notify_maintenance: document.getElementById('ns_maintenance').checked ? 1 : 0,
            notify_pets: document.getElementById('ns_pets').checked ? 1 : 0,
            notify_garden: document.getElementById('ns_garden').checked ? 1 : 0,
            pantry_expiry_days_before: Number(document.getElementById('ns_exp_days').value || 3),
            quiet_hours_start: document.getElementById('ns_q_start').value,
            quiet_hours_end: document.getElementById('ns_q_end').value,
            email_enabled: document.getElementById('ns_email_en').checked ? 1 : 0,
            email_address: document.getElementById('ns_email_addr').value.trim(),
            telegram_enabled: document.getElementById('ns_tg_en').checked ? 1 : 0,
            telegram_chat_id: document.getElementById('ns_tg_chat').value.trim(),
            telegram_bot_token: document.getElementById('ns_tg_tok').value.trim(),
            whatsapp_enabled: document.getElementById('ns_wa_en').checked ? 1 : 0,
            whatsapp_provider: document.getElementById('ns_wa_prov').value,
            whatsapp_recipient: document.getElementById('ns_wa_rec').value.trim(),
            whatsapp_api_key: document.getElementById('ns_wa_key').value.trim(),
            whatsapp_webhook_url: document.getElementById('ns_wa_url').value.trim(),
        };
        try {
            await Domo.api('api/notifications.php', { method: 'POST', body: payload });
            Domo.toast('Impostazioni notifiche salvate!', 'success');
            loadNotifications();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.querySelectorAll('[data-test-channel]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const ch = btn.getAttribute('data-test-channel');
            try {
                await Domo.api('api/notifications.php', { method: 'POST', body: { action: 'test_channel', channel: ch } });
                Domo.toast(`Notifica di test inviata su ${ch}!`, 'success');
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        });
    });

    document.getElementById('btnEnableWebPush').addEventListener('click', async () => {
        if (!window.DomoPush) return;
        try {
            await window.DomoPush.subscribe(vapidPublicKey);
            Domo.toast('Web Push attivato su questo dispositivo!', 'success');
            loadNotifications();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.getElementById('btnDisableWebPush').addEventListener('click', async () => {
        if (!window.DomoPush) return;
        try {
            await window.DomoPush.unsubscribe();
            Domo.toast('Web Push disattivato.', 'info');
            loadNotifications();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    loadNotifications();
});
</script>
