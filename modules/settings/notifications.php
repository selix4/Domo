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
        <button type="submit" form="notifForm" class="btn btn-primary btn-sm" id="btnSaveNotifTop">Salva impostazioni</button>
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
                <label class="checkbox-row"><input type="checkbox" id="ns_personal_care" value="1" checked> Cura Persona (terapie e visite)</label>
            </div>
        </div>

        <div class="pc-privacy-box" style="margin:0;">
            <label class="checkbox-row" style="font-weight:600;">
                <input type="checkbox" id="ns_discreet_lockscreen" value="1">
                <span>&#128274; Modalit&agrave; discreta su schermata di blocco (Cura Persona)</span>
            </label>
            <p class="muted" style="font-size:0.81rem;margin:0.25rem 0 0 1.55rem;">
                Se attiva, le notifiche push per terapie e visite personali mostrano <strong>&ldquo;Promemoria personale su Domo&rdquo;</strong> invece del nome del farmaco o della visita (mantenendo il pulsante rapido <strong>&#10003; Preso</strong>).
            </p>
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
                    <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;">
                        <strong>Web Push (Browser / Smartphone PWA)</strong>
                        <span class="badge badge-neutral" id="vapidStatusBadge">Verifica...</span>
                    </div>
                    <p class="muted" id="webPushStatus" style="font-size:0.82rem;margin-top:0.15rem;">Verifica supporto browser...</p>
                    <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#notifiche-suono')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.2rem;font-size:0.8rem;">
                        <?= domo_icon('help') ?> Come personalizzare suono e pop-up su Android e iPhone &#8599;
                    </a>
                </div>
                <div class="toolbar-group">
                    <button type="button" class="btn btn-soft btn-sm" id="btnEnableWebPush">Attiva dispositivo</button>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnDisableWebPush" hidden>Disattiva</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-test-channel="webpush">Invia test</button>
                </div>
            </div>

            <?php if ($isAdmin): ?>
                <details id="vapidAdminPanel" style="margin-top:0.45rem;padding-top:0.65rem;border-top:1px solid var(--domo-border-color);">
                    <summary style="cursor:pointer;font-size:0.86rem;font-weight:600;color:var(--domo-accent-primary);">
                        Configurazione chiavi VAPID (Solo Admin — nessun file da modificare)
                    </summary>
                    <div class="stack-sm" style="margin-top:0.7rem;">
                        <div class="toolbar">
                            <p class="muted" style="font-size:0.82rem;">
                                Genera automaticamente le chiavi VAPID sul server con 1 clic oppure incollale manualmente qui sotto.
                            </p>
                            <button type="button" class="btn btn-soft btn-sm" id="btnGenerateVapid">&#10024; Genera chiavi VAPID (1 clic)</button>
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="vp_subject">Contatto VAPID (mailto: o https://)</label>
                                <input type="text" id="vp_subject" placeholder="mailto:admin@tuodominio.it">
                            </div>
                            <div class="field">
                                <label for="vp_pub">Chiave Pubblica VAPID</label>
                                <input type="text" id="vp_pub" placeholder="BEl62iUYgU...">
                            </div>
                            <div class="field">
                                <label for="vp_priv">
                                    Chiave Privata VAPID
                                    <span id="vpPrivHint" class="badge badge-success" style="margin-left:0.35rem;" hidden></span>
                                </label>
                                <input type="password" id="vp_priv" autocomplete="off" placeholder="Lascia vuoto per mantenere quella salvata">
                            </div>
                        </div>
                        <div class="toolbar" style="justify-content:flex-end;">
                            <button type="button" class="btn btn-primary btn-sm" id="btnSaveVapid">Salva chiavi VAPID</button>
                        </div>
                    </div>
                </details>
            <?php endif; ?>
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
            const pcEl = document.getElementById('ns_personal_care');
            if (pcEl) pcEl.checked = s.notify_personal_care === undefined || s.notify_personal_care === null ? true : Number(s.notify_personal_care) === 1;
            const dlEl = document.getElementById('ns_discreet_lockscreen');
            if (dlEl) dlEl.checked = Number(s.discreet_lockscreen || 0) === 1;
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
            const wpBadge = document.getElementById('vapidStatusBadge');
            const btnDis = document.getElementById('btnDisableWebPush');
            const vapidOk = Boolean(cap.vapid_configured);
            const vapidSrc = cap.vapid_source || 'none';

            if (wpBadge) {
                if (vapidOk) {
                    wpBadge.className = 'badge badge-success';
                    wpBadge.textContent = vapidSrc === 'database' ? 'Chiavi attive (Pannello)' : 'Chiavi attive (config.php)';
                } else {
                    wpBadge.className = 'badge badge-warning';
                    wpBadge.textContent = 'Chiavi da configurare';
                }
            }

            // Popola pannello VAPID admin (se presente)
            const vpSubj = document.getElementById('vp_subject');
            const vpPub = document.getElementById('vp_pub');
            const vpPriv = document.getElementById('vp_priv');
            const vpPrivHint = document.getElementById('vpPrivHint');
            const vpDetails = document.getElementById('vapidAdminPanel');
            if (vpSubj && vpPub) {
                vpSubj.value = cap.vapid_subject || '';
                vpPub.value = vapidPublicKey;
                if (vpPriv) vpPriv.value = '';
                if (vpPrivHint) {
                    if (cap.vapid_private_hint) {
                        vpPrivHint.hidden = false;
                        vpPrivHint.textContent = `Salvata (${cap.vapid_private_hint})`;
                    } else {
                        vpPrivHint.hidden = true;
                    }
                }
                if (vpDetails && !vapidOk) {
                    vpDetails.open = true;
                }
            }

            if (res.webpush_sub_token && window.DomoPush) {
                window.DomoPush.persistSubToken(res.webpush_sub_token);
            }
            if (typeof res.badge_count === 'number' && window.DomoPush) {
                window.DomoPush.applyAppBadge(res.badge_count);
            }

            if (Number(s.webpush_enabled) === 1 && s.webpush_subscription) {
                wpStatus.textContent = 'Web Push attivo su questo account.';
                btnDis.hidden = false;
            } else if (!vapidOk) {
                wpStatus.textContent = 'Chiavi VAPID non ancora configurate: l\'amministratore puo generarle in 1 clic qui sotto.';
                btnDis.hidden = true;
            } else {
                wpStatus.textContent = 'Chiavi pronte! Premi "Attiva dispositivo" per abilitare questo browser/smartphone.';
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

    function collectNotifPayload() {
        return {
            action: 'save',
            notify_pantry_expiry: document.getElementById('ns_pantry_exp').checked ? 1 : 0,
            notify_pantry_low_stock: document.getElementById('ns_pantry_low').checked ? 1 : 0,
            notify_cleaning: document.getElementById('ns_cleaning').checked ? 1 : 0,
            notify_maintenance: document.getElementById('ns_maintenance').checked ? 1 : 0,
            notify_pets: document.getElementById('ns_pets').checked ? 1 : 0,
            notify_garden: document.getElementById('ns_garden').checked ? 1 : 0,
            notify_personal_care: document.getElementById('ns_personal_care')?.checked ? 1 : 0,
            discreet_lockscreen: document.getElementById('ns_discreet_lockscreen')?.checked ? 1 : 0,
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
    }

    async function saveNotifications(showToast = true) {
        await Domo.api('api/notifications.php', { method: 'POST', body: collectNotifPayload() });
        if (showToast) {
            Domo.toast('Impostazioni notifiche salvate!', 'success');
        }
    }

    document.getElementById('notifForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await saveNotifications(true);
            loadNotifications();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.querySelectorAll('[data-test-channel]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const ch = btn.getAttribute('data-test-channel');
            btn.disabled = true;
            try {
                // Salva automaticamente i campi modificati (es. email, chat ID, WhatsApp) prima di inviare il test
                if (ch !== 'webpush') {
                    await saveNotifications(false);
                }
                const testRes = await Domo.api('api/notifications.php', { method: 'POST', body: { action: 'test_channel', channel: ch } });
                if (ch === 'webpush') {
                    if (testRes && testRes.server_push_ok) {
                        Domo.toast('Notifica Web Push inviata! Controlla il banner sullo smartphone (vibrazione e azioni rapide).', 'success', 4800);
                    } else if (testRes && testRes.preview_payload && window.DomoPush) {
                        const shown = await window.DomoPush.showLocalRichNotification(testRes.preview_payload);
                        if (shown) {
                            Domo.toast('Notifica di test mostrata tramite Service Worker locale (canale Android registrato).', 'success', 4800);
                        } else {
                            Domo.toast(testRes.push_warning || 'Attiva prima i permessi notifiche del browser.', 'warning', 5000);
                        }
                    } else {
                        Domo.toast('Test Web Push inviato.', 'success');
                    }
                } else {
                    Domo.toast(`Impostazioni salvate e notifica di test inviata su ${ch}!`, 'success');
                }
                loadNotifications();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });
    });

    const btnGenVapid = document.getElementById('btnGenerateVapid');
    if (btnGenVapid) {
        btnGenVapid.addEventListener('click', async () => {
            if (vapidPublicKey && !window.confirm('Esistono gia delle chiavi VAPID configurate. Rigenerarle richiedera di riattivare Web Push sui dispositivi gia iscritti. Continuare?')) {
                return;
            }
            btnGenVapid.disabled = true;
            try {
                await Domo.api('api/notifications.php', {
                    method: 'POST',
                    body: {
                        action: 'generate_vapid',
                        vapid_subject: (document.getElementById('vp_subject') || {}).value || '',
                    },
                });
                Domo.toast('Chiavi VAPID generate e salvate con successo! Ora puoi premere "Attiva dispositivo".', 'success', 5000);
                loadNotifications();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btnGenVapid.disabled = false;
            }
        });
    }

    const btnSaveVapid = document.getElementById('btnSaveVapid');
    if (btnSaveVapid) {
        btnSaveVapid.addEventListener('click', async () => {
            btnSaveVapid.disabled = true;
            try {
                await Domo.api('api/notifications.php', {
                    method: 'POST',
                    body: {
                        action: 'save_vapid',
                        vapid_subject: (document.getElementById('vp_subject') || {}).value.trim(),
                        vapid_public_key: (document.getElementById('vp_pub') || {}).value.trim(),
                        vapid_private_key: (document.getElementById('vp_priv') || {}).value.trim(),
                    },
                });
                Domo.toast('Chiavi VAPID salvate nel database!', 'success');
                loadNotifications();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btnSaveVapid.disabled = false;
            }
        });
    }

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
