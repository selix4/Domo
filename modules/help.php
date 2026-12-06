<?php
declare(strict_types=1);

/**
 * Domo - Centro Guide Integrate ("Guida & Aiuto").
 * Guide passo-passo ricercabili ed espandibili in italiano per tutte le configurazioni.
 */
?>

<section class="card">
    <div class="toolbar">
        <div>
            <h2>Guida &amp; Aiuto di Domo</h2>
            <p class="muted" style="font-size:0.88rem;">Istruzioni pratiche passo-passo per configurare AI, notifiche, calendario, spesa offline, casa e temi.</p>
        </div>
        <input type="search" id="helpSearchInput" class="input-inline" style="min-width:240px;" placeholder="Cerca nelle guide (es. Telegram, Gemini, Cron, .ics)...">
    </div>

    <div class="pill-bar" style="margin-top:0.85rem;">
        <a class="pill" href="#ai">Assistente AI (BYOK)</a>
        <a class="pill" href="#notifiche">Notifiche &amp; Cron Aruba</a>
        <a class="pill" href="#calendario">Calendario (.ics)</a>
        <a class="pill" href="#spesa-dispensa">Barcode, Dispensa &amp; Offline</a>
        <a class="pill" href="#casa-temi">La Mia Casa &amp; Temi</a>
        <a class="pill" href="#deploy-aruba">Deploy Automatico Aruba</a>
    </div>
</section>

<div class="stack-md" id="helpTopicsWrap">
    <!-- 1. GUIDA AI BYOK -->
    <details class="help-accordion" id="ai" open>
        <summary>
            <span>1. Come configurare l'Intelligenza Artificiale (Chiavi API BYOK)</span>
            <span class="badge badge-primary">Gemini · OpenAI · Claude</span>
        </summary>
        <div class="help-accordion-body">
            <p>
                Domo usa il modello <strong>BYOK (Bring Your Own Key)</strong>: non paghi alcun abbonamento mensile a Domo, e l'app funziona al 100% anche senza AI. Se vuoi attivare menu anti-spreco, inserimento spesa da frase naturale, piano pulizie su misura, controlli scorte animali e Briefing Domestico, puoi ottenere una tua chiave API in 2 minuti.
            </p>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>Opzione A — Google Gemini (Consigliata per iniziare gratis)</strong>
                <ol>
                    <li>Apri <strong>Google AI Studio</strong> su <code>aistudio.google.com</code> e accedi con il tuo account Google.</li>
                    <li>Nel menu a sinistra clicca <strong>Get API key</strong> → <strong>Create API key</strong> e copia la chiave (inizia con <code>AIza...</code>).</li>
                    <li>In Domo vai su <a href="<?= domo_e(domo_url('index.php?page=settings&tab=ai')) ?>">Impostazioni → Assistente AI</a>, scegli provider <strong>Google Gemini</strong> e modello <strong><code>gemini-3.5-flash-lite</code></strong> (veloce, preciso e disponibile nel piano gratuito con limiti giornalieri generosi).</li>
                </ol>
            </div>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>Opzione B — OpenAI (A consumo, pochi centesimi al mese)</strong>
                <ol>
                    <li>Accedi a <code>platform.openai.com</code>, vai in <strong>Billing</strong> e carica un piccolo credito prepagato (es. 5 € durano molti mesi per uso domestico).</li>
                    <li>Vai in <strong>API keys → Create new secret key</strong> e copia la chiave (inizia con <code>sk-...</code>).</li>
                    <li>In Domo seleziona <strong>OpenAI</strong> e modello consigliato <strong><code>gpt-4o-mini</code></strong> (economico e velocissimo).</li>
                </ol>
            </div>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>Opzione C — Anthropic Claude (A consumo)</strong>
                <ol>
                    <li>Accedi a <code>console.anthropic.com</code>, aggiungi un piccolo credito prepagato in <strong>Billing</strong> e crea una chiave in <strong>API Keys</strong> (<code>sk-ant-...</code>).</li>
                    <li>In Domo seleziona <strong>Anthropic Claude</strong> e modello consigliato <strong><code>claude-3-5-haiku-latest</code></strong>.</li>
                </ol>
            </div>

            <div>
                <strong>Attivazione, sicurezza e condivisione famiglia:</strong>
                <ul>
                    <li>Incolla la chiave in <a href="<?= domo_e(domo_url('index.php?page=settings&tab=ai')) ?>">Impostazioni → Assistente AI</a>, spunta <strong>Attiva le funzioni AI nei moduli di Domo</strong> e premi <strong>Testa connessione API</strong> per verificare subito che risponda correttamente.</li>
                    <li>La tua chiave viene cifrata sul server con <strong>AES-256-CBC</strong> e non viene mai rinviata in chiaro al browser.</li>
                    <li>Se sei <strong>Amministratore</strong>, puoi spuntare <strong>Condividi questa configurazione AI con gli altri utenti della casa</strong> così anche i familiari potranno usare le funzioni smart senza creare una propria chiave.</li>
                </ul>
            </div>
        </div>
    </details>

    <!-- 2. NOTIFICHE & CRON ARUBA -->
    <details class="help-accordion" id="notifiche">
        <summary>
            <span>2. Come attivare le Notifiche (Telegram, Email, Web Push, WhatsApp) e il Cron Job su Aruba</span>
            <span class="badge badge-info">Alert automatici</span>
        </summary>
        <div class="help-accordion-body">
            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>A. Creare un Bot Telegram gratuito e trovare il proprio Chat ID</strong>
                <ol>
                    <li>Apri Telegram, cerca <strong><code>@BotFather</code></strong> (con spunta blu) e invia il comando <code>/newbot</code>.</li>
                    <li>Scegli un nome (es. <em>Domo Casa</em>) e uno username che finisca per <code>bot</code> (es. <em>domo_rossi_bot</em>).</li>
                    <li><code>@BotFather</code> ti restituirà il <strong>Bot Token</strong> (es. <code>123456789:AAH...</code>): copialo.</li>
                    <li>Apri il link del tuo nuovo bot e premi <strong>Avvia (<code>/start</code>)</strong>: è fondamentale affinché il bot possa scriverti.</li>
                    <li>Per ricavare il tuo <strong>Chat ID</strong> numerico, cerca su Telegram <strong><code>@userinfobot</code></strong> e premi Avvia: ti mostrerà subito il numero <code>Id</code> (es. <code>987654321</code>).</li>
                    <li>Inserisci Bot Token e Chat ID in <a href="<?= domo_e(domo_url('index.php?page=settings&tab=notifications')) ?>">Impostazioni → Alert &amp; Notifiche</a>, salva e clicca <strong>Invia test Telegram</strong>.</li>
                </ol>
            </div>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>B. Notifiche Web Push sullo smartphone (PWA) e come generare le chiavi VAPID</strong>
                <p style="font-size:0.86rem;">
                    Le <strong>chiavi VAPID</strong> sono una coppia gratuita di chiavi crittografiche (una <em>Pubblica</em> e una <em>Privata</em>) che identificano la tua installazione Domo presso Chrome, Firefox e Safari senza abbonamenti né servizi esterni. Si generano una sola volta.
                </p>
                <ol>
                    <li>
                        <strong>Genera la coppia di chiavi VAPID</strong> scegliendo il metodo più comodo per te:
                        <ul>
                            <li><strong>Metodo 1 — Senza terminale (più veloce):</strong> apri <a href="https://vapidkeys.com" target="_blank" rel="noopener noreferrer"><code>vapidkeys.com</code> &#8599;</a> e clicca <em>Generate Keys</em>: otterrai subito <strong>Public Key</strong> e <strong>Private Key</strong> (stringhe lunghe di lettere e numeri).</li>
                            <li><strong>Metodo 2 — In locale offline con PHP (incluso in Domo):</strong> apri il terminale nella cartella di Domo ed esegui <code>php scripts/generate_vapid.php</code> — stampa direttamente il blocco pronto da copiare.</li>
                            <li><strong>Metodo 3 — Se usi Node.js:</strong> esegui <code>npx web-push generate-vapid-keys</code>.</li>
                        </ul>
                    </li>
                    <li>
                        <strong>Incolla le chiavi in <code>config/config.php</code></strong> (sezione <code>notifications → webpush</code>):
                        <pre style="margin:0.4rem 0;padding:0.6rem 0.75rem;border-radius:8px;background:var(--domo-bg-surface);border:1px solid var(--domo-border-color);overflow-x:auto;font-size:0.8rem;">'webpush' =&gt; [
    'vapid_subject'     =&gt; 'mailto:tua-email@tuodominio.it',
    'vapid_public_key'  =&gt; 'INCOLLA_QUI_LA_PUBLIC_KEY',
    'vapid_private_key' =&gt; 'INCOLLA_QUI_LA_PRIVATE_KEY',
],</pre>
                        <small class="muted">Non condividere mai la <code>vapid_private_key</code> e non caricare <code>config/config.php</code> su GitHub.</small>
                    </li>
                    <li>
                        <strong>Installa Domo in HTTPS sullo smartphone:</strong> il Web Push funziona solo su <strong>HTTPS</strong>. Su Android premi <em>Installa app</em>; su <strong>iPhone / iPad</strong> (iOS 16.4+) tocca <em>Condividi → Aggiungi a schermata Home</em> e apri Domo dall'icona Home.
                    </li>
                    <li>
                        <strong>Attiva il dispositivo:</strong> apri <a href="<?= domo_e(domo_url('index.php?page=settings&tab=notifications')) ?>">Impostazioni → Alert &amp; Notifiche</a>, clicca <strong>Attiva dispositivo</strong>, consenti le notifiche quando richiesto dal browser e verifica con <strong>Invia test</strong>.
                    </li>
                </ol>
                <p class="muted" style="font-size:0.84rem;">
                    <strong>Consiglio pratico:</strong> se non vuoi modificare <code>config/config.php</code>, il canale <strong>Telegram (punto A qui sopra)</strong> offre notifiche push immediate su smartphone e si configura interamente dall'interfaccia web in 2 minuti.
                </p>
            </div>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>C. Email e WhatsApp</strong>
                <ul>
                    <li><strong>Email:</strong> abilita il canale in <em>Alert &amp; Notifiche</em>. Su Aruba funziona sia con <code>mail()</code> nativo sia via SMTP autenticato (<code>smtps.aruba.it</code>, porta <code>465</code>, SSL) impostabile in <code>config/config.php</code>.</li>
                    <li><strong>WhatsApp:</strong> puoi collegare <strong>CallMeBot</strong> (gratuito per uso personale), <strong>WhatsApp Cloud API (Meta)</strong> oppure un <strong>Webhook</strong> personalizzato.</li>
                </ul>
            </div>

            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>D. Configurare il Cron Job su Aruba (invio automatico scadenze)</strong>
                <ol>
                    <li>Come <strong>Admin</strong>, apri <a href="<?= domo_e(domo_url('index.php?page=settings&tab=system')) ?>">Impostazioni → Sistema &amp; Backup</a> e premi <strong>Copia URL Cron</strong> (ha forma <code>https://tuodominio.it/.../cron/notify_runner.php?key=...</code>).</li>
                    <li>Nel pannello Hosting Linux Aruba (oppure su un servizio gratuito come <code>cron-job.org</code>) crea un'operazione pianificata ogni mattina alle 08:00 (o ogni 2–4 ore) che richiama quell'URL.</li>
                    <li>Domo salva ogni invio in <code>notification_logs</code>: anche se il Cron gira più volte al giorno, non riceverai mai notifiche duplicate nella stessa giornata.</li>
                </ol>
            </div>
        </div>
    </details>

    <!-- 3. CALENDARIO ICS -->
    <details class="help-accordion" id="calendario">
        <summary>
            <span>3. Come sincronizzare il Calendario (.ics) su Smartphone, Google o Apple Calendar</span>
            <span class="badge badge-success">Sincronizzazione</span>
        </summary>
        <div class="help-accordion-body">
            <p>
                Ogni utente ha un link calendario privato (protetto da token casuale) che esporta automaticamente solo le scadenze dei propri moduli autorizzati (pulizie, manutenzioni, vaccini/terapie animali, giardino e scadenze dispensa).
            </p>
            <ol>
                <li>Vai in <a href="<?= domo_e(domo_url('index.php?page=settings&tab=general')) ?>">Impostazioni → Profilo &amp; Calendario</a> e premi <strong>Copia link</strong>.</li>
                <li><strong>Su Google Calendar (da PC):</strong> nella colonna sinistra clicca <strong>+</strong> accanto ad <em>Altri calendari</em> → <strong>Da URL</strong> → incolla il link → <strong>Aggiungi calendario</strong>. Apparirà automaticamente anche sull'app Google Calendar del telefono.</li>
                <li><strong>Su iPhone / iPad (Apple Calendar):</strong> apri <em>Impostazioni → Calendario → Account → Aggiungi account → Altro → Aggiungi calendario a cui sei iscritto</em>, incolla l'URL e salva.</li>
                <li><strong>Su Outlook:</strong> vai in <em>Calendario → Aggiungi calendario → Sottoscrivi dal Web</em> e incolla l'URL.</li>
            </ol>
            <p class="muted" style="font-size:0.84rem;">
                Se pensi che il link sia stato condiviso per errore, usa il pulsante <strong>Rigenera token</strong>: il vecchio link smetterà subito di funzionare.
            </p>
        </div>
    </details>

    <!-- 4. BARCODE, RICERCA ONLINE, DISPENSA, SOGLIE & OFFLINE -->
    <details class="help-accordion" id="spesa-dispensa">
        <summary>
            <span>4. Come usare Scanner Barcode, Ricerca Online, Dispensa, Soglie Automatiche e Modalità Offline</span>
            <span class="badge badge-warning">Uso quotidiano</span>
        </summary>
        <div class="help-accordion-body">
            <div>
                <strong>Scansione Barcode (EAN) e Ricerca per Nome/Marca:</strong>
                <ul>
                    <li>Puoi aggiungere prodotti in 3 modi: <strong>Scansiona EAN</strong> con la fotocamera (su smartphone richiede HTTPS), <strong>digitando 3+ lettere</strong> nel campo prodotto per trovare subito ciò che è già nel catalogo locale privato, oppure premendo <strong>Cerca nei database online</strong> (interroga Open Food Facts per alimentari e Open Products Facts per casa/animali).</li>
                    <li>Appena importi un prodotto trovato online o via barcode, Domo lo salva nel tuo <strong>Catalogo Prodotti privato</strong> così tutte le ricerche future saranno istantanee e indipendenti da Internet.</li>
                </ul>
            </div>

            <div>
                <strong>Dispensa, Scadenze e Riordino Automatico da Soglia:</strong>
                <ul>
                    <li>Per ogni lotto in <a href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">Dispensa</a> puoi indicare ubicazione (Frigorifero, Freezer, Dispensa cucina, ecc.), quantità, data di scadenza e <strong>soglia minima</strong>.</li>
                    <li>Quando riduci la quantità con <strong>−</strong> oppure premi <strong>Terminato</strong> e il prodotto scende sotto/uguale alla soglia minima, Domo lo aggiunge automaticamente alla <strong>Lista della Spesa</strong> (evitando duplicati se è già presente).</li>
                    <li>Quando completi la spesa, premi <strong>Sposta in Dispensa</strong> (singolo o tutti insieme) per ricaricare subito le giacenze!</li>
                </ul>
            </div>

            <div>
                <strong>Modalità Offline "Supermercato":</strong>
                <ul>
                    <li>Apri la <a href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">Lista della Spesa</a> prima di entrare al supermercato: il Service Worker salva automaticamente in cache l'ultima lista.</li>
                    <li>Se dentro il supermercato perdi il segnale, continua tranquillamente a <strong>spuntare gli articoli acquistati</strong> o aggiungere voci: vedrai il badge <strong>Offline — modifiche in coda</strong>. Appena torna la connessione, Domo sincronizza tutto da sola!</li>
                </ul>
            </div>
        </div>
    </details>

    <!-- 5. LA MIA CASA & TEMI -->
    <details class="help-accordion" id="casa-temi">
        <summary>
            <span>5. Come personalizzare "La Mia Casa", Categorie e Temi Visivi</span>
            <span class="badge badge-secondary">Personalizzazione</span>
        </summary>
        <div class="help-accordion-body">
            <div>
                <strong>Configurare Stanze, Reparti, Ubicazioni e Tipi Cura Animali:</strong>
                <ul>
                    <li>In <a href="<?= domo_e(domo_url('index.php?page=settings&tab=house')) ?>">Impostazioni → La Mia Casa &amp; Categorie</a> (accessibile ad <code>admin</code> e <code>standard</code>) puoi aggiungere, rinominare, colorare, riordinare o disattivare tutte le voci delle 4 classificazioni.</li>
                    <li>In tutti i form (Spesa, Dispensa, Prodotti, Pulizie, Manutenzioni, Animali) trovi anche il pulsante rapido <strong><code>+</code></strong> accanto alle tendine per creare una nuova voce al volo senza uscire dalla schermata.</li>
                    <li>Se elimini una voce già usata in record esistenti, Domo applica automaticamente un <strong>soft-delete</strong> (la nasconde dalle nuove tendine ma preserva integro lo storico).</li>
                </ul>
            </div>

            <div>
                <strong>Cambiare Tema, usare il Customizer Live e importare Temi <code>.zip</code>:</strong>
                <ul>
                    <li>In <a href="<?= domo_e(domo_url('index.php?page=settings&tab=appearance')) ?>">Impostazioni → Aspetto &amp; Temi</a> puoi scegliere tra i 4 temi curati (<strong>Nordic Daylight</strong>, <strong>Deep Marine</strong>, <strong>Forest Botanical</strong>, <strong>Warm Terracotta</strong>) e personalizzare in anteprima live colori, raggio bordi, densità spaziature, font locale e stile sidebar/card.</li>
                    <li>Gli amministratori possono esportare un tema in <code>.zip</code> come base per crearne uno personalizzato (seguendo <code>themes/README_CREARE_TEMI.md</code>) e reimportarlo in sicurezza (ammessi solo <code>.json</code>, <code>.css</code>, <code>.svg</code>, <code>.png</code>, <code>.woff2</code>; blocco totale di file <code>.php</code>).</li>
                </ul>
            </div>
        </div>
    </details>

    <!-- 6. DEPLOY AUTOMATICO GITHUB -> ARUBA -->
    <details class="help-accordion" id="deploy-aruba">
        <summary>
            <span>6. Deploy automatico da GitHub su Hosting Linux Aruba (FTP, senza Docker)</span>
            <span class="badge badge-primary">GitHub Actions</span>
        </summary>
        <div class="help-accordion-body">
            <p>
                Puoi aggiornare automaticamente Domo sul tuo spazio web <strong>Aruba</strong> ad ogni <code>git push</code> sul branch <code>main</code> (o con avvio manuale dalla scheda <em>Actions</em>), senza client FTP manuali e senza Docker.
            </p>
            <div class="lookup-result stack-sm" style="margin-top:0;">
                <strong>Configurazione rapida in 3 passi:</strong>
                <ol>
                    <li><strong>Su Aruba (`admin.aruba.it` → Hosting Linux → Filtro Accessi FTP):</strong> disattiva il filtro IP/geografico FTP per consentire l'accesso ai runner di GitHub Actions (evita errore <code>530</code>).</li>
                    <li><strong>Su GitHub (Settings → Secrets and variables → Actions → New repository secret):</strong> aggiungi i 4 secret <code>ARUBA_FTP_SERVER</code> (<code>ftp.tuodominio.it</code>), <code>ARUBA_FTP_USER</code> (<code>12345678@aruba.it</code>), <code>ARUBA_FTP_PASS</code> e <code>ARUBA_FTP_DIR</code> (<code>/www.tuodominio.it/domo/</code>, con <code>/</code> iniziale e finale).</li>
                    <li>Il workflow <code>.github/workflows/deploy-aruba.yml</code> usa <strong>FTP porta 21</strong>, carica solo i file modificati ed esclude sempre <code>config/config.php</code>, <code>config/install.lock</code>, <code>data/</code>, <code>uploads/</code> e <code>backups/</code>.</li>
                </ol>
            </div>
            <p class="muted" style="font-size:0.86rem;">
                Trovi la guida passo-passo completa (Filtro Accessi FTP, permessi 755/644, PHP 8.2/8.3 e Cron Job) nel file <code>docs/DEPLOY_ARUBA_GITHUB.md</code> del repository.
            </p>
        </div>
    </details>
</div>

<?php if (domo_donation_url() !== ''): ?>
<section class="card" style="margin-top:1rem;">
    <div class="toolbar">
        <div>
            <strong>Ti piace Domo? Supporta il progetto Open Source</strong>
            <p class="muted" style="font-size:0.84rem;">
                Domo e gratuito, senza pubblicita e rispettoso della privacy familiare. Una piccola donazione facoltativa aiuta a mantenerlo aggiornato e libero per tutti.
            </p>
        </div>
        <?= domo_donation_link_html('Supporta Domo · Dona ora', 'btn btn-soft btn-sm') ?>
    </div>
</section>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const searchInp = document.getElementById('helpSearchInput');
    const accordions = Array.from(document.querySelectorAll('#helpTopicsWrap .help-accordion'));

    function openHashSection() {
        const hash = (window.location.hash || '').replace(/^#/, '');
        if (!hash) return;
        const target = document.getElementById(hash);
        if (target && target.tagName === 'DETAILS') {
            accordions.forEach((d) => { d.open = (d === target); });
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    openHashSection();
    window.addEventListener('hashchange', openHashSection);

    searchInp.addEventListener('input', () => {
        const q = searchInp.value.trim().toLowerCase();
        accordions.forEach((d) => {
            const match = q === '' || (d.textContent || '').toLowerCase().includes(q);
            d.hidden = !match;
            if (q !== '' && match) {
                d.open = true;
            }
        });
    });
});
</script>
