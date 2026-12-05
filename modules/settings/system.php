<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: Sistema, Diagnostica Aruba, Security Self-Check, Migrazioni DB e Backup (SOLO ADMIN).
 */

if (!$isAdmin) {
    echo '<section class="card"><p>Sezione riservata agli amministratori.</p></section>';
    return;
}
?>

<!-- 1. Stato Sistema, Cron Job Aruba & Security Self-Check -->
<section class="card" id="diagnostica-sistema">
    <div class="card-header">
        <div>
            <h3>Stato Sistema &amp; Diagnostica Aruba</h3>
            <p class="muted" style="font-size:0.86rem;">
                Stato ambiente PHP, ultima esecuzione del cron notifiche, URL esatto per Aruba Cron Job e test singolo dei canali.
            </p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#notifiche')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.25rem;">
                <?= domo_icon('help') ?> Come configurare il Cron Job su Aruba &#8599;
            </a>
        </div>
        <span class="badge badge-role-admin">Solo Admin</span>
    </div>

    <div class="stack-md" id="diagPanelBody">
        <p class="muted">Caricamento diagnostica di sistema...</p>
    </div>

    <div style="margin-top:1rem;padding-top:0.9rem;border-top:1px solid var(--domo-border-color);">
        <strong style="font-size:0.9rem;">Verifica immediata canali di notifica</strong>
        <div class="toolbar-group" style="margin-top:0.5rem;">
            <button type="button" class="btn btn-soft btn-sm" data-test-channel="email">Invia test Email</button>
            <button type="button" class="btn btn-soft btn-sm" data-test-channel="telegram">Invia test Telegram</button>
            <button type="button" class="btn btn-soft btn-sm" data-test-channel="webpush">Invia test Web Push</button>
            <button type="button" class="btn btn-soft btn-sm" data-test-channel="whatsapp">Invia test WhatsApp</button>
        </div>
    </div>

    <div style="margin-top:1rem;padding-top:0.9rem;border-top:1px solid var(--domo-border-color);" class="stack-sm">
        <div class="toolbar">
            <strong style="font-size:0.92rem;">Security Self-Check automatico</strong>
            <span class="badge badge-neutral" id="secCheckSummary">Verifica...</span>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Controllo di sicurezza</th>
                        <th>Dettaglio</th>
                        <th style="text-align:right;">Esito</th>
                    </tr>
                </thead>
                <tbody id="secCheckBody">
                    <tr><td colspan="3" class="muted">Caricamento controlli...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- 2. Gestione Dati Demo -->
<section class="card" id="gestione-dati-demo">
    <div class="card-header">
        <div>
            <h3>Gestione Dati Demo</h3>
            <p class="muted" style="font-size:0.84rem;">
                Carica un dataset italiano completo per esplorare o mostrare Domo, oppure rimuovi in sicurezza solo i record demo (<code>is_demo = 1</code>) preservando utenti e dati reali.
            </p>
        </div>
        <span class="badge badge-neutral" id="demoStatsBadge">Verifica...</span>
    </div>

    <div class="stack-md">
        <div id="demoStatsSummary" class="muted" style="font-size:0.86rem;">Caricamento stato dati demo...</div>

        <div class="toolbar-group">
            <button type="button" class="btn btn-soft btn-sm" id="btnLoadDemoData">Carica dati demo</button>
            <button type="button" class="btn btn-danger btn-sm" id="btnRemoveDemoData">Rimuovi dati demo</button>
        </div>

        <details style="margin-top:0.25rem;padding-top:0.65rem;border-top:1px solid var(--domo-border-color);">
            <summary class="muted" style="cursor:pointer;font-size:0.84rem;font-weight:600;">
                Opzione avanzata: ripulisci tutti i dati operativi e riparti da zero
            </summary>
            <div class="stack-sm" style="margin-top:0.65rem;">
                <p class="muted" style="font-size:0.82rem;">
                    Elimina tutti i dati di prodotti, dispensa, spesa, pulizie, manutenzioni, animali, giardino e storico (sia demo sia reali). Mantiene intatti <strong>utenti, permessi, temi e categorie "La Mia Casa"</strong>.
                </p>
                <div class="toolbar-group">
                    <input type="text" id="wipeConfirmInput" class="input-inline" placeholder="Digita AZZERA per abilitare" style="max-width:220px;">
                    <button type="button" class="btn btn-danger btn-sm" id="btnWipeAllData">Pulisci tutto e riparti da zero</button>
                </div>
            </div>
        </details>
    </div>
</section>

<!-- 3. Migrazioni Database -->
<section class="card">
    <div class="card-header">
        <div>
            <h3>Migrazioni Database (<code>sql/migrations/</code>)</h3>
            <p class="muted" style="font-size:0.84rem;">Applica aggiornamenti incrementali dello schema in transazione senza toccare i dati esistenti.</p>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="btnApplyMigrations" hidden>Applica migrazioni in sospeso</button>
    </div>
    <div id="migrationsBox" class="stack-sm">
        <p class="muted">Controllo versione schema...</p>
    </div>
</section>

<!-- 3. Backup, Esportazione e Importazione -->
<section class="card">
    <div class="card-header">
        <div>
            <h3>Backup, Esportazione e Importazione</h3>
            <p class="muted" style="font-size:0.84rem;">Esporta tutto in JSON o SQL, scarica CSV per Excel oppure importa un backup JSON con anteprima.</p>
        </div>
        <span class="badge badge-role-admin">Modulo I</span>
    </div>

    <div class="stack-md">
        <div>
            <strong style="font-size:0.9rem;">Backup completo</strong>
            <div class="toolbar-group" style="margin-top:0.45rem;">
                <a class="btn btn-primary btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=json')) ?>">Scarica Backup JSON completo</a>
                <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=sql')) ?>">Scarica Dump SQL</a>
            </div>
        </div>

        <div>
            <strong style="font-size:0.9rem;">Esportazione selettiva CSV (compatibile Excel)</strong>
            <div class="toolbar-group" style="margin-top:0.45rem;">
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=csv&entity=shopping')) ?>">CSV Lista Spesa</a>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=csv&entity=products')) ?>">CSV Catalogo Prodotti</a>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=csv&entity=pantry')) ?>">CSV Dispensa</a>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('api/backup.php?format=csv&entity=history')) ?>">CSV Storico Operativo</a>
            </div>
        </div>

        <hr style="border:none;border-top:1px solid var(--domo-border-color);width:100%;">

        <div class="stack-sm">
            <strong style="font-size:0.9rem;">Importazione da Backup JSON (con anteprima e validazione)</strong>
            <div class="toolbar-group">
                <input type="file" id="importJsonFile" accept="application/json,.json" class="input-inline">
                <select id="importMode" class="select-inline">
                    <option value="insert_only">Solo nuovi record (ignora ID gia esistenti)</option>
                    <option value="upsert">Aggiorna esistenti e inserisci nuovi</option>
                </select>
                <button type="button" class="btn btn-soft btn-sm" id="btnPreviewImport">Analizza anteprima</button>
                <button type="button" class="btn btn-primary btn-sm" id="btnRunImport" hidden>Conferma e importa</button>
            </div>
            <div id="importPreviewBox" class="lookup-result" hidden></div>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', () => {
    let parsedBackupJson = null;

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    async function loadDiagnostics() {
        try {
            const res = await Domo.api('api/notifications.php');
            const diagEl = document.getElementById('diagPanelBody');
            const d = res.diagnostics;
            if (!diagEl || !d) return;

            const lr = d.cron_last_run;
            const lastRunHtml = lr
                ? `<strong>${esc(lr.ran_at)}</strong> <span class="badge badge-success">${esc(lr.mode || 'cron')}</span>` +
                  (lr.stats ? ` <small class="muted">(inviate: ${lr.stats.sent || 0}, fallite: ${lr.stats.failed || 0}, saltate: ${lr.stats.skipped || 0})</small>` : '')
                : '<span class="badge badge-warning">Mai eseguito finora</span>';
            const okBadge = (ok) => `<span class="badge ${ok ? 'badge-success' : 'badge-danger'}">${ok ? 'OK' : 'Assente'}</span>`;

            diagEl.innerHTML = `
                <div class="form-grid">
                    <div class="lookup-result" style="margin-top:0;">
                        <small class="muted">Ambiente Runtime</small>
                        <div style="margin-top:0.25rem;display:flex;gap:0.4rem;flex-wrap:wrap;">
                            <span class="badge badge-primary">PHP ${esc(d.php_version)}</span>
                            <span class="badge badge-info">DB ${esc(d.db_driver)}</span>
                            <span class="badge ${d.https_active ? 'badge-success' : 'badge-warning'}">${d.https_active ? 'HTTPS attivo' : 'HTTP locale'}</span>
                        </div>
                    </div>
                    <div class="lookup-result" style="margin-top:0;">
                        <small class="muted">Estensioni &amp; Cartelle</small>
                        <div style="margin-top:0.25rem;display:flex;gap:0.35rem;flex-wrap:wrap;font-size:0.8rem;">
                            cURL ${okBadge(d.extensions.curl)}
                            OpenSSL ${okBadge(d.extensions.openssl)}
                            SSL CA ${d.ssl_ca ? `<span class="badge ${d.ssl_ca.status === 'ok' ? 'badge-success' : (d.ssl_ca.status === 'warn' ? 'badge-warning' : 'badge-danger')}">${d.ssl_ca.status === 'ok' ? 'OK' : (d.ssl_ca.status === 'warn' ? 'Avviso' : 'Errore')}</span>` : ''}
                            fileinfo ${okBadge(d.extensions.fileinfo)}
                            uploads/ ${okBadge(d.writable.uploads)}
                        </div>
                    </div>
                </div>
                <div class="lookup-result" style="margin-top:0;">
                    <div class="stack-sm">
                        <div><strong>Ultima esecuzione <code>cron/notify_runner.php</code>:</strong> ${lastRunHtml}</div>
                        <div>
                            <strong>URL esatto per Cron Job Aruba (HTTP):</strong>
                            <div class="toolbar-group" style="margin-top:0.35rem;">
                                <input type="text" id="diagCronUrlInput" readonly class="input-inline" style="flex:1;min-width:220px;" value="${esc(d.cron_url)}">
                                <button type="button" class="btn btn-soft btn-sm" id="btnCopyCronUrl">Copia URL Cron</button>
                            </div>
                        </div>
                        <small class="muted">Comando CLI alternativo: <code>${esc(d.cron_cli)}</code></small>
                    </div>
                </div>
            `;

            const btnCopyCron = document.getElementById('btnCopyCronUrl');
            if (btnCopyCron) {
                btnCopyCron.addEventListener('click', async () => {
                    const val = document.getElementById('diagCronUrlInput').value;
                    try {
                        await navigator.clipboard.writeText(val);
                        Domo.toast('URL Cron copiato!', 'success');
                    } catch (e) {
                        document.getElementById('diagCronUrlInput').select();
                        document.execCommand('copy');
                        Domo.toast('URL Cron copiato.', 'success');
                    }
                });
            }

            const secBody = document.getElementById('secCheckBody');
            const secSum = document.getElementById('secCheckSummary');
            const checks = Array.isArray(d.security_checks) ? d.security_checks : [];
            if (secBody && checks.length) {
                const failCount = checks.filter((c) => c.status === 'fail').length;
                const warnCount = checks.filter((c) => c.status === 'warn').length;
                secSum.className = 'badge ' + (failCount > 0 ? 'badge-danger' : (warnCount > 0 ? 'badge-warning' : 'badge-success'));
                secSum.textContent = failCount > 0 ? `${failCount} critici` : (warnCount > 0 ? `${warnCount} avvisi` : 'Tutto OK');
                secBody.innerHTML = checks.map((c) => {
                    const cls = c.status === 'ok' ? 'badge-success' : (c.status === 'warn' ? 'badge-warning' : 'badge-danger');
                    const lbl = c.status === 'ok' ? 'OK' : (c.status === 'warn' ? 'Avviso' : 'Critico');
                    return `<tr><td><strong>${esc(c.label)}</strong></td><td class="muted" style="font-size:0.84rem;">${esc(c.detail)}</td><td style="text-align:right;"><span class="badge ${cls}">${lbl}</span></td></tr>`;
                }).join('');
            }
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    }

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

    // Migrazioni DB
    const migBox = document.getElementById('migrationsBox');
    const btnApplyMig = document.getElementById('btnApplyMigrations');

    async function loadMigrations() {
        try {
            const res = await Domo.api('migrate.php');
            const applied = res.applied || [];
            const pending = res.pending || [];
            btnApplyMig.hidden = pending.length === 0;

            const parts = [];
            if (pending.length) {
                parts.push(`
                    <div class="alert alert-warning">
                        <strong>${pending.length} migrazioni in sospeso:</strong>
                        ${pending.map((p) => `<code>${esc(p.filename)}</code> (${esc(p.description)})`).join(', ')}
                    </div>
                `);
            } else {
                parts.push('<div class="alert alert-success">Schema database aggiornato: nessuna migrazione in sospeso.</div>');
            }

            if (applied.length) {
                parts.push(`
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Versione</th><th>Descrizione</th><th>Applicata il</th></tr></thead>
                            <tbody>
                                ${applied.map((a) => `<tr><td><code>${esc(a.version)}</code></td><td>${esc(a.description)}</td><td class="muted">${esc(a.applied_at)}</td></tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                `);
            }
            migBox.innerHTML = parts.join('');
        } catch (err) {
            migBox.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    btnApplyMig.addEventListener('click', async () => {
        if (!window.confirm('Applicare tutte le migrazioni database in sospeso? I dati esistenti verranno preservati.')) return;
        btnApplyMig.disabled = true;
        try {
            const res = await Domo.api('migrate.php', { method: 'POST', body: { action: 'apply_all' } });
            Domo.toast(res.message || 'Migrazioni applicate!', 'success');
            loadMigrations();
            loadDiagnostics();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        } finally {
            btnApplyMig.disabled = false;
        }
    });

    // Backup & Import JSON
    const fileInput = document.getElementById('importJsonFile');
    const btnPreview = document.getElementById('btnPreviewImport');
    const btnRun = document.getElementById('btnRunImport');
    const previewBox = document.getElementById('importPreviewBox');

    btnPreview.addEventListener('click', async () => {
        const file = fileInput.files && fileInput.files[0];
        if (!file) {
            Domo.toast('Seleziona prima un file di backup JSON di Domo.', 'warning');
            return;
        }
        try {
            const text = await file.text();
            parsedBackupJson = JSON.parse(text);
            const res = await Domo.api('api/backup.php', {
                method: 'POST',
                body: { action: 'preview_import', backup: parsedBackupJson },
            });
            const rowsHtml = (res.tables || []).map((t) =>
                `<tr><td><code>${esc(t.table)}</code></td><td>${t.total}</td><td>${t.new_records}</td><td>${t.existing_records}</td></tr>`
            ).join('');
            previewBox.hidden = false;
            previewBox.innerHTML = `
                <p style="margin-bottom:0.5rem;">
                    <strong>Anteprima valida</strong> · Export del ${esc(res.meta.exported_at)} (driver: ${esc(res.meta.driver)}) · Totale record: <strong>${res.total_rows}</strong>
                </p>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Tabella</th><th>Nel file</th><th>Nuovi</th><th>Gia presenti</th></tr></thead>
                        <tbody>${rowsHtml}</tbody>
                    </table>
                </div>
            `;
            btnRun.hidden = false;
        } catch (err) {
            parsedBackupJson = null;
            btnRun.hidden = true;
            Domo.toast(err.message || 'File JSON non valido.', 'danger');
        }
    });

    btnRun.addEventListener('click', async () => {
        if (!parsedBackupJson) return;
        const mode = document.getElementById('importMode').value;
        if (!window.confirm('Confermi l\'importazione dei dati nel database corrente?')) return;
        try {
            const res = await Domo.api('api/backup.php', {
                method: 'POST',
                body: { action: 'execute_import', mode, backup: parsedBackupJson },
            });
            Domo.toast(`Import completato: ${res.inserted} inseriti, ${res.updated} aggiornati, ${res.skipped} saltati.`, 'success', 5000);
            btnRun.hidden = true;
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    // Gestione Dati Demo
    async function loadDemoStats() {
        const badge = document.getElementById('demoStatsBadge');
        const sumEl = document.getElementById('demoStatsSummary');
        const btnRemove = document.getElementById('btnRemoveDemoData');
        if (!badge || !sumEl) return;
        try {
            const res = await Domo.api('api/demo_data.php');
            const st = res.stats || { total_demo: 0, total_real: 0 };
            badge.className = 'badge ' + (st.total_demo > 0 ? 'badge-info' : 'badge-neutral');
            badge.textContent = st.total_demo > 0 ? `${st.total_demo} record demo` : 'Nessun dato demo';
            sumEl.innerHTML = `Record dimostrativi (<code>is_demo = 1</code>): <strong>${st.total_demo}</strong> · Record reali utente (<code>is_demo = 0</code>): <strong>${st.total_real}</strong>`;
            if (btnRemove) btnRemove.disabled = st.total_demo === 0;
        } catch (err) {
            sumEl.textContent = err.message;
        }
    }

    const btnLoadDemo = document.getElementById('btnLoadDemoData');
    if (btnLoadDemo) {
        btnLoadDemo.addEventListener('click', async () => {
            if (!window.confirm('Caricare il dataset dimostrativo italiano completo in Domo?')) return;
            if (!window.confirm('Conferma definitiva: i record demo verranno aggiunti con flag is_demo=1 (potrai rimuoverli in qualsiasi momento senza toccare i tuoi dati reali).')) return;
            btnLoadDemo.disabled = true;
            try {
                const res = await Domo.api('api/demo_data.php', { method: 'POST', body: { action: 'load' } });
                Domo.toast(res.message || 'Dati demo caricati!', 'success', 5000);
                loadDemoStats();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btnLoadDemo.disabled = false;
            }
        });
    }

    const btnRemoveDemo = document.getElementById('btnRemoveDemoData');
    if (btnRemoveDemo) {
        btnRemoveDemo.addEventListener('click', async () => {
            if (!window.confirm('Rimuovere tutti i dati demo (is_demo = 1) dal database?')) return;
            if (!window.confirm('Conferma definitiva: verranno eliminati SOLO i dati demo. Utenti, impostazioni e dati reali resteranno intatti.')) return;
            btnRemoveDemo.disabled = true;
            try {
                const res = await Domo.api('api/demo_data.php', { method: 'POST', body: { action: 'remove' } });
                Domo.toast(res.message || 'Dati demo rimossi!', 'success', 5000);
                loadDemoStats();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btnRemoveDemo.disabled = false;
            }
        });
    }

    const btnWipeAll = document.getElementById('btnWipeAllData');
    if (btnWipeAll) {
        btnWipeAll.addEventListener('click', async () => {
            const phrase = (document.getElementById('wipeConfirmInput') || {}).value || '';
            if (phrase.trim().toUpperCase() !== 'AZZERA') {
                Domo.toast('Digita esattamente AZZERA nel campo di conferma.', 'warning');
                return;
            }
            if (!window.confirm('ATTENZIONE: questa azione elimina TUTTI i dati operativi (sia demo sia reali) mantenendo solo utenti e categorie. Continuare?')) return;
            btnWipeAll.disabled = true;
            try {
                const res = await Domo.api('api/demo_data.php', { method: 'POST', body: { action: 'wipe_all', confirm_phrase: 'AZZERA' } });
                document.getElementById('wipeConfirmInput').value = '';
                Domo.toast(res.message || 'Database operativo azzerato.', 'success', 5000);
                loadDemoStats();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btnWipeAll.disabled = false;
            }
        });
    }

    loadDiagnostics();
    loadDemoStats();
    loadMigrations();
});
</script>
