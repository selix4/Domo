<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: Assistente AI Opzionale (BYOK — Gemini, OpenAI, Anthropic, OpenAI-Compatible).
 */
?>

<section class="card" id="assistente-ai">
    <div class="card-header">
        <div>
            <h3>Assistente AI (Opzionale · BYOK)</h3>
            <p class="muted" style="font-size:0.86rem;">
                Domo funziona al 100% senza AI. Inserendo la tua API key personale (cifrata AES-256-CBC lato server, mai restituita in chiaro), attivi menu anti-spreco, inserimento spesa da testo naturale, piano pulizie, controlli scorte e briefing domestico.
            </p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#ai')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.3rem;">
                <?= domo_icon('help') ?> Non sai come ottenere la chiave API? Leggi la guida rapida &#8599;
            </a>
        </div>
        <span class="badge badge-neutral" id="aiStatusBadge">Disattivato</span>
    </div>

    <?php if (domo_is_demo_mode()): ?>
        <div class="alert alert-warning" style="margin-bottom:0.85rem;">
            <div><strong>Modalita Demo Pubblica attiva:</strong> il salvataggio delle chiavi API e delle impostazioni AI e disabilitato per sicurezza sull'istanza demo.</div>
        </div>
    <?php endif; ?>

    <div id="aiSharedNotice" class="alert alert-info" style="margin-bottom:0.85rem;" hidden></div>
    <div id="aiKeyWarning" class="alert alert-warning" style="margin-bottom:0.85rem;" hidden></div>

    <form id="aiSettingsForm" class="stack-md" novalidate>
        <div class="form-grid">
            <div class="field">
                <label for="ai_provider">Provider AI</label>
                <select id="ai_provider" name="provider">
                    <option value="none">Disattivato (nessun provider)</option>
                    <option value="gemini">Google Gemini</option>
                    <option value="openai">OpenAI</option>
                    <option value="anthropic">Anthropic Claude</option>
                    <option value="openai_compatible">OpenAI-Compatible (Endpoint HTTPS custom / Groq / OpenRouter)</option>
                </select>
            </div>
            <div class="field">
                <label for="ai_model_select">Modello</label>
                <select id="ai_model_select"></select>
                <input type="text" id="ai_model" name="model_name" placeholder="es. gemini-3.5-flash-lite" maxlength="120" hidden style="margin-top:0.35rem;">
            </div>
        </div>

        <div class="field" id="ai_endpoint_wrap" hidden>
            <label for="ai_endpoint">Endpoint custom HTTPS (protezione anti-SSRF attiva)</label>
            <input type="url" id="ai_endpoint" name="custom_endpoint" placeholder="https://api.groq.com/openai/v1/chat/completions">
        </div>

        <div class="field">
            <label for="ai_api_key">
                API Key personale
                <span id="aiSavedKeyHint" class="badge badge-success" style="margin-left:0.4rem;" hidden></span>
            </label>
            <div class="toolbar-group" style="width:100%;">
                <input type="password" id="ai_api_key" name="api_key" autocomplete="off"
                       placeholder="Incolla la tua API key (lascia vuoto per mantenere quella gia salvata)" style="flex:1;">
                <button type="button" class="btn btn-ghost btn-sm" id="btnClearAiKey" hidden>Rimuovi chiave</button>
            </div>
        </div>

        <div class="stack-sm">
            <label class="checkbox-row">
                <input type="checkbox" id="ai_enabled" name="is_enabled" value="1">
                <span><strong>Attiva le funzioni AI nei moduli di Domo</strong></span>
            </label>
            <?php if ($isAdmin): ?>
                <label class="checkbox-row">
                    <input type="checkbox" id="ai_shared" name="is_shared_with_family" value="1">
                    <span>Condividi questa configurazione AI con gli altri utenti della casa (familiari senza chiave propria)</span>
                </label>
            <?php endif; ?>
        </div>

        <div class="toolbar" style="justify-content:space-between;">
            <button type="button" class="btn btn-soft btn-sm" id="btnTestAi">Testa connessione API</button>
            <button type="submit" class="btn btn-primary">Salva configurazione AI</button>
        </div>
        <div id="aiTestOutput" class="alert" hidden></div>
    </form>
</section>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
    let aiProvidersCatalog = {};

    const aiProviderSel = document.getElementById('ai_provider');
    const aiModelSel = document.getElementById('ai_model_select');
    const aiModelInp = document.getElementById('ai_model');
    const aiEndpointWrap = document.getElementById('ai_endpoint_wrap');
    const aiEndpointInp = document.getElementById('ai_endpoint');
    const aiKeyInp = document.getElementById('ai_api_key');
    const aiSavedHint = document.getElementById('aiSavedKeyHint');
    const aiEnabledChk = document.getElementById('ai_enabled');
    const aiSharedChk = document.getElementById('ai_shared');
    const btnClearAiKey = document.getElementById('btnClearAiKey');
    const aiTestOutput = document.getElementById('aiTestOutput');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function getSelectedModelValue() {
        if (aiModelSel.value === '__custom__') {
            return aiModelInp.value.trim();
        }
        return aiModelSel.value.trim();
    }

    function syncCustomModelVisibility() {
        const isCustom = aiModelSel.value === '__custom__';
        aiModelInp.hidden = !isCustom;
        if (!isCustom) {
            aiModelInp.value = aiModelSel.value;
        }
    }

    function syncAiProviderUi(keepCurrentModel = true) {
        const prov = aiProviderSel.value;
        const meta = aiProvidersCatalog[prov] || { default_model: '', models: [] };
        const models = Array.isArray(meta.models) ? meta.models : [];
        aiEndpointWrap.hidden = prov !== 'openai_compatible';

        if (prov === 'none') {
            aiModelSel.innerHTML = '<option value="">— Nessun modello —</option>';
            aiModelSel.disabled = true;
            aiModelInp.hidden = true;
            aiModelInp.value = '';
            return;
        }

        aiModelSel.disabled = false;
        const currentVal = keepCurrentModel ? aiModelInp.value.trim() : (meta.default_model || '');
        aiModelSel.innerHTML = models.map((m, idx) =>
            `<option value="${esc(m)}">${esc(m)}${idx === 0 ? ' (Consigliato)' : ''}</option>`
        ).join('') + '<option value="__custom__">Altro modello (inserimento manuale)...</option>';

        if (currentVal && models.includes(currentVal)) {
            aiModelSel.value = currentVal;
            aiModelInp.value = currentVal;
            aiModelInp.hidden = true;
        } else if (currentVal) {
            aiModelSel.value = '__custom__';
            aiModelInp.value = currentVal;
            aiModelInp.hidden = false;
        } else {
            aiModelSel.value = meta.default_model || (models[0] || '__custom__');
            syncCustomModelVisibility();
        }
        aiModelInp.placeholder = meta.default_model ? `es. ${meta.default_model}` : 'Nome modello';
    }

    async function loadAiSettings() {
        try {
            const res = await Domo.api('api/ai.php');
            aiProvidersCatalog = res.providers || {};
            const s = res.settings || {};
            const eff = res.effective || {};

            aiProviderSel.value = s.provider || 'none';
            aiModelInp.value = s.model_name || '';
            aiEndpointInp.value = s.custom_endpoint || '';
            aiEnabledChk.checked = Boolean(s.is_enabled);
            if (aiSharedChk) aiSharedChk.checked = Boolean(s.is_shared_with_family);
            aiKeyInp.value = '';

            if (s.has_api_key) {
                aiSavedHint.hidden = false;
                aiSavedHint.textContent = `Chiave salvata (${s.api_key_hint || 'cifrata'})`;
                btnClearAiKey.hidden = false;
            } else {
                aiSavedHint.hidden = true;
                btnClearAiKey.hidden = true;
            }

            const statusBadge = document.getElementById('aiStatusBadge');
            if (eff.available) {
                statusBadge.className = 'badge badge-success';
                statusBadge.textContent = eff.source === 'family_shared'
                    ? `Attivo (condiviso: ${eff.provider})`
                    : `Attivo (${eff.provider})`;
            } else {
                statusBadge.className = 'badge badge-neutral';
                statusBadge.textContent = 'Disattivato';
            }

            const sharedNotice = document.getElementById('aiSharedNotice');
            if (eff.available && eff.source === 'family_shared' && !s.is_enabled) {
                sharedNotice.hidden = false;
                sharedNotice.innerHTML = `<div>Stai gia usando la chiave AI condivisa dall'amministratore (<strong>${esc(eff.provider)}</strong> · <code>${esc(eff.model_name)}</code>). Puoi comunque impostare una tua chiave personale qui sotto.</div>`;
            } else {
                sharedNotice.hidden = true;
            }

            const keyWarn = document.getElementById('aiKeyWarning');
            if (isAdmin && !res.has_dedicated_encryption_key) {
                keyWarn.hidden = false;
                keyWarn.innerHTML = '<div><strong>Nota sicurezza produzione:</strong> imposta una chiave casuale dedicata in <code>security.ai_encryption_key</code> dentro <code>config/config.php</code> prima del deploy su Aruba.</div>';
            } else {
                keyWarn.hidden = true;
            }

            syncAiProviderUi(true);
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

    aiProviderSel.addEventListener('change', () => syncAiProviderUi(false));
    aiModelSel.addEventListener('change', () => {
        syncCustomModelVisibility();
        if (aiModelSel.value === '__custom__') aiModelInp.focus();
    });
    // Se l'utente incolla una nuova API key con provider selezionato, spunta automaticamente "Attiva"
    aiKeyInp.addEventListener('input', () => {
        if (aiKeyInp.value.trim().length > 8 && aiProviderSel.value !== 'none') {
            aiEnabledChk.checked = true;
        }
    });

    document.getElementById('aiSettingsForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const saveBtn = ev.target.querySelector('button[type="submit"]');
        const origBtnText = saveBtn ? saveBtn.textContent : '';
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = 'Salvataggio...';
        }
        aiTestOutput.hidden = true;

        const payload = {
            action: 'save_settings',
            provider: aiProviderSel.value,
            model_name: getSelectedModelValue(),
            custom_endpoint: aiEndpointInp.value.trim(),
            api_key: aiKeyInp.value.trim(),
            is_enabled: aiEnabledChk.checked ? 1 : 0,
            is_shared_with_family: aiSharedChk && aiSharedChk.checked ? 1 : 0,
        };
        try {
            const res = await Domo.api('api/ai.php', { method: 'POST', body: payload });
            Domo.toast('Configurazione Assistente AI salvata!', 'success');
            aiTestOutput.hidden = false;
            aiTestOutput.className = 'alert alert-success';
            aiTestOutput.textContent = res.is_enabled
                ? `Configurazione salvata e attiva (${payload.provider} · ${payload.model_name || 'default'}).`
                : 'Configurazione salvata (Assistente AI attualmente disattivato: spunta "Attiva le funzioni AI" per abilitare i pulsanti nei moduli).';
            await loadAiSettings();
            // Aggiorna anche il badge "Attiva / Off" nella barra laterale delle Impostazioni
            const aiTabBadge = document.querySelector('.settings-nav a[href*="tab=ai"] .settings-tab-badge');
            if (aiTabBadge) {
                aiTabBadge.className = 'settings-tab-badge ' + (res.is_enabled ? 'badge-success' : 'badge-neutral');
                aiTabBadge.textContent = res.is_enabled ? 'Attiva' : 'Off';
            }
        } catch (err) {
            Domo.toast(err.message, 'danger');
            aiTestOutput.hidden = false;
            aiTestOutput.className = 'alert alert-danger';
            aiTestOutput.textContent = 'Salvataggio non riuscito: ' + (err.message || 'errore sconosciuto');
        } finally {
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = origBtnText || 'Salva configurazione AI';
            }
        }
    });

    btnClearAiKey.addEventListener('click', async () => {
        if (!window.confirm('Rimuovere la API key cifrata e disattivare la configurazione AI personale?')) return;
        try {
            await Domo.api('api/ai.php', { method: 'POST', body: { action: 'save_settings', provider: 'none', clear_key: 1, is_enabled: 0 } });
            Domo.toast('API key rimossa.', 'info');
            loadAiSettings();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.getElementById('btnTestAi').addEventListener('click', async () => {
        aiTestOutput.hidden = false;
        aiTestOutput.className = 'alert alert-info';
        aiTestOutput.textContent = 'Test connessione in corso...';
        try {
            const res = await Domo.api('api/ai.php', {
                method: 'POST',
                body: {
                    action: 'test_connection',
                    provider: aiProviderSel.value,
                    model_name: getSelectedModelValue(),
                    custom_endpoint: aiEndpointInp.value.trim(),
                    api_key: aiKeyInp.value.trim(),
                },
            });
            aiTestOutput.className = 'alert alert-success';
            aiTestOutput.textContent = `Connessione riuscita (${res.latency_ms} ms): ${res.reply}`;
        } catch (err) {
            aiTestOutput.className = 'alert alert-danger';
            aiTestOutput.textContent = err.message;
        }
    });

    loadAiSettings();
});
</script>
