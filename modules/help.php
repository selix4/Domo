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
        <input type="search" id="helpSearchInput" class="input-inline" style="min-width:240px;" placeholder="Cerca nelle guide (es. Telegram, Suono Android, iPhone, Cron, .ics)...">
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
                <strong>B. Notifiche Web Push sullo smartphone (PWA) e chiavi VAPID</strong>
                <p style="font-size:0.86rem;">
                    Le <strong>chiavi VAPID</strong> sono una coppia gratuita di chiavi crittografiche (<em>Pubblica</em> e <em>Privata</em>) che identificano la tua installazione Domo presso Chrome, Firefox e Safari senza abbonamenti. Si configurano una sola volta.
                </p>
                <ol>
                    <li>
                        <strong>Configura le chiavi VAPID direttamente dal pannello Admin (consigliato, nessun file da toccare):</strong>
                        apri <a href="<?= domo_e(domo_url('index.php?page=settings&tab=notifications')) ?>">Impostazioni → Alert &amp; Notifiche</a>, espandi <strong>Configurazione chiavi VAPID (Solo Admin)</strong> e premi <strong>✨ Genera chiavi VAPID (1 clic)</strong>. Domo le genera e le salva automaticamente nel database!
                        <br><small class="muted">In alternativa, se preferisci incollarle manualmente, puoi generarle su <a href="https://vapidkeys.com" target="_blank" rel="noopener noreferrer"><code>vapidkeys.com</code> &#8599;</a> oppure in locale con <code>php scripts/generate_vapid.php</code> e incollarle nello stesso riquadro (o in <code>config/config.php</code> dentro <code>notifications → webpush</code>).</small>
                    </li>
                    <li>
                        <strong>Installa Domo in HTTPS sullo smartphone:</strong> il Web Push funziona solo su <strong>HTTPS</strong>. Su Android premi <em>Installa app</em>; su <strong>iPhone / iPad</strong> (iOS 16.4+) tocca <em>Condividi → Aggiungi a schermata Home</em> e apri Domo dall'icona Home.
                    </li>
                    <li>
                        <strong>Attiva il dispositivo:</strong> nella stessa schermata premi <strong>Attiva dispositivo</strong>, consenti le notifiche quando richiesto dal browser e verifica con <strong>Invia test</strong>.
                    </li>
                </ol>
                <p class="muted" style="font-size:0.84rem;">
                    <strong>Consiglio pratico:</strong> in alternativa al Web Push puoi attivare <strong>Telegram (punto A qui sopra)</strong>, che funziona subito su qualunque telefono in 2 minuti.
                </p>
            </div>

            <div class="lookup-result stack-sm" id="notifiche-suono" style="margin-top:0;border-left:4px solid var(--domo-accent-primary);">
                <strong>🔔 Notifiche Sonore su Smartphone (Android e iPhone) — Suoneria dedicata, Vibrazione e Azioni Rapide</strong>
                <p style="font-size:0.86rem;">
                    <strong>PWA vs App Nativa:</strong> <em>non serve installare un'app da Google Play o App Store</em> per ricevere avvisi sonori. La PWA di Domo utilizza il <strong>suono di notifica di sistema</strong> dello smartphone anche ad <strong>app chiusa o schermo spento</strong>, con pattern di vibrazione distintivo (più intenso per terapie animali e scadenze critiche), badge numerico sull'icona Home e pulsanti rapidi (<strong>✓ Segna fatto / Somministrato</strong> e <strong>⏰ Rimanda 30 min</strong>) eseguibili direttamente dalla tendina notifiche.
                </p>

                <div style="margin-top:0.25rem;">
                    <strong>Procedura su Android (Suoneria personalizzata dedicata a Domo):</strong>
                    <ol>
                        <li>Apri Domo con <strong>Google Chrome</strong>, tocca il menu <code>⋮</code> e scegli <strong>Installa app / Aggiungi a schermata Home</strong> (non salvarla come semplice segnalibro). Poi vai in <a href="<?= domo_e(domo_url('index.php?page=settings&tab=notifications')) ?>">Impostazioni → Alert &amp; Notifiche</a> e premi <strong>Attiva dispositivo</strong> nella sezione Web Push.</li>
                        <li>Premi <strong>Invia test</strong> per ricevere la prima notifica e registrare automaticamente il canale di notifica di Domo su Android.</li>
                        <li>Torna alla schermata Home, <strong>tieni premuto sull'icona di Domo</strong> → tocca <strong><code>(i)</code> Informazioni app</strong> → <strong>Notifiche</strong> → tocca il canale notifiche del sito → <strong>Suono</strong> e scegli una suoneria dedicata (es. più forte o ben riconoscibile rispetto alle chat), impostando l'importanza su <strong>Urgente / Pop-up su schermo</strong>.</li>
                    </ol>
                </div>

                <div style="margin-top:0.25rem;">
                    <strong>Procedura su iPhone / iPad (iOS 16.4+):</strong>
                    <ol>
                        <li>Apri Domo in <strong>Safari</strong>, tocca l'icona <strong>Condividi</strong> (quadrato con freccia verso l'alto) e seleziona <strong>Aggiungi alla schermata Home</strong>.</li>
                        <li>Apri Domo <strong>toccando l'icona appena creata sulla schermata Home</strong> (non dalla normale scheda di Safari) e attiva le notifiche Push in <a href="<?= domo_e(domo_url('index.php?page=settings&tab=notifications')) ?>">Impostazioni → Alert &amp; Notifiche</a>.</li>
                        <li>Per personalizzare volume, suoni, badge sull'icona e stile banner vai in <strong>Impostazioni iOS → Notifiche → Domo</strong>.</li>
                    </ol>
                </div>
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

    <!-- 10. Panoramica Domo v1.0 & Aggiornamento sicuro -->
    <details class="help-accordion" id="novita-v1">
        <summary>
            <span>Panoramica completa Domo v1.0 e guida all'aggiornamento</span>
            <span class="badge badge-success">Release v1.0</span>
        </summary>
        <div class="help-accordion-body">
            <p>
                <strong>Domo v1.0</strong> riunisce tutti i moduli operativi della casa in una singola PWA senza dipendenze esterne, compatibile con <strong>MySQL 8 / MariaDB (Aruba)</strong> e <strong>SQLite 3</strong>:
            </p>
            <ul>
                <li><strong>Dashboard &amp; Calendario Unificato:</strong> plancia giornaliera compatta, calendario a 5 viste stile Google Calendar (Giorno, 3 Giorni, Settimana, Feriale, Mese) con Drag &amp; Drop, serie ricorrenti e modifica/eliminazione granulare (<em>Solo questa</em>, <em>Questa e successive</em>, <em>Tutta la serie</em>).</li>
                <li><strong>Lista Spesa Offline, Dispensa &amp; Scanner "Modalita Cassa":</strong> moltiplicatori rapidi <code>1×–6×</code>, conferma quantita con Invio, scansione continua e mappatura automatica <em>Reparto Spesa → Ubicazione Dispensa</em> configurabile in <em>Impostazioni → La Mia Casa</em>.</li>
                <li><strong>Pulizie &amp; Attivita Casa + Timer Smart Countdown:</strong> pulizie stanze, lavatrice, stendere, asciugatrice e differenziata con orario opzionale, cronometro/countdown basato sui tempi storici reali, overtime <code>+00:00</code> e pianificatore AI <em>"Ho N minuti"</em>.</li>
                <li><strong>Manutenzioni &amp; Scadenze Amministrative / Veicoli / Garanzie:</strong> filtro separato tra interventi tecnici casa e scadenze amministrative (bollo, assicurazione, revisione auto, utenze, contratti, garanzie) con targa/matricola, importo stimato opzionale, preavviso configurabile (30/15/7/1 gg), allegati PDF/foto protetti e <code>VALARM</code> nel feed <code>.ics</code>.</li>
                <li><strong>Ricettario &amp; Pianificatore Pasti:</strong> verifica ingredienti contro la Dispensa, invio mancanti in Lista Spesa, scarico Dispensa in 1 clic, importazione dal Menu AI e pasti giornalieri in Dashboard/Calendario.</li>
                <li><strong>Cura della Persona (Privacy Granulare):</strong> terapie, farmaci, visite ed esami privati di default (<code>is_private = 1</code>, invisibili anche agli admin), delega caregiver opzionale, collegamento scorte armadietto farmaci e modalita discreta sulla schermata di blocco.</li>
                <li><strong>Bacheca Famiglia, Checklist &amp; Rubrica Casa:</strong> note condivise fissabili in Dashboard, liste riutilizzabili con pulsante <em>Resetta spunte</em> e rubrica contatti utili/emergenza con link rapidi <code>tel:</code> e allegati protetti.</li>
                <li><strong>Moduli Attivi della Casa:</strong> l'amministratore puo nascondere i moduli opzionali non pertinenti (Giardino, Animali, Manutenzioni/Scadenze, Cura Persona, Ricettario, Bacheca) da <em>Impostazioni → La Mia Casa</em> senza perdere alcun dato.</li>
            </ul>
            <div class="lookup-result stack-sm" style="margin-top:0.5rem;">
                <strong>Passaggi consigliati per aggiornare Domo (Aruba / MySQL / SQLite):</strong>
                <ol>
                    <li>Esegui un backup preventivo da <em>Impostazioni → Sistema &amp; Backup → Scarica Backup JSON completo</em> (i backup escludono automaticamente API key AI e token/segreti notifiche).</li>
                    <li>Carica i file aggiornati (o esegui <code>git push</code> con il workflow Aruba), preservando sempre <code>config/config.php</code>, <code>data/</code> e <code>uploads/</code>.</li>
                    <li>Apri <em>Impostazioni → Sistema &amp; Backup → Migrazioni Database</em> e clicca <strong>Applica migrazioni in sospeso</strong> (tutti i moduli includono anche auto-allineamento sicuro a runtime).</li>
                    <li>Ricarica l'app una volta su desktop e smartphone per attivare l'ultima cache del Service Worker PWA.</li>
                </ol>
            </div>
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
        if (!target) return;
        const accordion = target.tagName === 'DETAILS' ? target : target.closest('details.help-accordion');
        if (accordion) {
            accordions.forEach((d) => { d.open = (d === accordion); });
        }
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
