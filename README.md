# Domo v1.0 — Organizzazione Domestica & Vita Quotidiana (Self-Hosted PWA)

**Domo v1.0** è una web app / PWA open source, leggera e senza dipendenze esterne (zero Composer, zero CDN, zero build step, CSP rigorosa `'self'`) progettata per organizzare tutta la vita domestica della famiglia su **desktop e smartphone**.

Funziona nativamente su **hosting condiviso Linux (Aruba, cPanel, Plesk)**, **VPS Apache/Nginx**, **PC locale (SQLite 3)** o **Docker**, con piena parità tra **MySQL 8 / MariaDB** e **SQLite 3**.

---

## Panoramica Moduli (Release v1.0)

- **Plancia Operativa Dashboard**: attività odierne in ordine cronologico con timer e spunta AJAX, *Scadenze in Avvicinamento* (nel periodo di preavviso), widget *Famiglia a 4 zampe* filtrato sugli animali con attività da fare oggi, *Pasti di Oggi*, note fissate della *Bacheca Famiglia*, *Calendario di Oggi*, *Briefing Domestico AI* e *Spesa & Dispensa*.
- **Calendario Unificato stile Google Calendar**: 5 viste (*Giorno*, *3 Giorni*, *Settimana*, *Settimana Feriale*, *Mese*), **Drag & Drop** giorno/ora (desktop + touch/swipe mobile), resize durata, serie ricorrenti con finestra 90 giorni e modifica/eliminazione granulare (*Solo questa occorrenza*, *Questa e le successive*, *Tutta la serie*).
- **Lista Spesa Offline (PWA), Dispensa & Scanner Barcode "Modalità Cassa"**:
  - Modalità supermercato offline con coda automatica (`offline-queue.js`).
  - Scanner EAN 100% locale (fotocamera + lettori USB/Bluetooth) con moltiplicatori `1×–6×`, conferma quantità rapida con `Invio` e scansione continua.
  - Ricerca prodotti sul catalogo privato e su **Open Food Facts / Open Products Facts** con miniature proxy CSP-safe.
  - **Mappatura configurabile Reparto Spesa → Ubicazione Dispensa** (*Impostazioni → La Mia Casa*), scadenze e riordino automatico sotto soglia.
- **Pulizie & Attività Casa + Timer Smart Countdown**: gestisce sia le pulizie per stanza sia le faccende ricorrenti (*lavatrice*, *stendere*, *asciugatrice*, *differenziata*) con orario opzionale, cronometro/countdown automatico basato sui tempi storici reali, conteggio tempo extra (`+00:00`), avviso acustico locale opzionale e ottimizzatore AI **"Ho N minuti"**.
- **Manutenzioni Casa & Scadenze Amministrative, Veicoli & Garanzie**: filtri dedicati tra *Tecniche casa* (caldaia, filtri, impianti) e *Amministrative / Veicoli / Garanzie* (bollo, assicurazione, revisione auto, utenze, contratti, garanzie elettrodomestici) con riferimento/targa/matricola, importo stimato opzionale (`€`), preset preavviso (`30 / 15 / 7 / 1 gg`), allegati protetti (polizze, ricevute, scontrini PDF/foto) e `VALARM` nel feed `.ics`.
- **Ricettario & Pianificatore Pasti**: archivio ricette con scala porzioni, confronto automatico con le giacenze in Dispensa (*Disponibile / Parziale / Mancante*), invio ingredienti mancanti in Lista Spesa, scarico Dispensa in 1 clic, importazione dal *Menu AI anti-spreco* e piano pasti settimanale integrato in Dashboard e Calendario.
- **Animali Domestici**: schede con avatar (foto caricata o icone preset), vaccini, visite, terapie, autonomia scorte, allegati protetti e badge contatore attività in Dashboard.
- **Cura della Persona (Privacy Granulare)**: terapie, farmaci, integratori, visite mediche, analisi e benessere **privati di default** (`is_private = 1`, invisibili agli altri familiari inclusi gli admin), condivisione esplicita per singola voce, delega caregiver opzionale, scarico dosi dall'armadietto farmaci in Dispensa, allegati protetti e *modalità discreta su schermata di blocco*.
- **Bacheca Famiglia, Liste Riutilizzabili & Rubrica Casa**: post-it/note condivise con colore, tag, scadenza e fissaggio in Dashboard; checklist ripetibili (*Partenza weekend*, *Chiusura casa vacanza*, *Preparazione ospiti*, *Pronto soccorso*) con pulsante **Resetta spunte**; rubrica contatti utili ed emergenze con link rapidi `tel:` / `mailto:` e allegati protetti.
- **Moduli Attivi della Casa, RBAC & La Mia Casa (`lookup_options`)**: l'admin può attivare/nascondere i moduli opzionali (Giardino, Animali, Manutenzioni/Scadenze, Cura Persona, Ricettario, Bacheca) senza perdere dati; ruoli `admin`, `standard`, `limited` (permessi granulari `none` / `view` / `operate`); invito familiari 1-clic e importazione di massa CSV/Excel.
- **Notifiche Multi-Canale, Web Push Interattive & Feed `.ics`**: Email (PHP `mail()` / SMTP), Telegram Bot, WhatsApp e Web Push con vibrazione, badge icona app e azioni rapide *Segna fatto* / *Rimanda 30 min* firmate HMAC; feed iCalendar privato per Google Calendar, Apple Calendar e Outlook.
- **5 Temi Modulari & Customizer Live**: `mint-breeze`, `warm-terracotta`, `nordic-light`, `deep-marine`, `forest-botanical` con accenti semantici distinti per ogni modulo, personalizzazione live ed export/import `.zip`.
- **Assistente AI Opzionale (BYOK & Context-Aware)**: funziona al 100% senza AI; se attivata con chiave personale o condivisa (Gemini, OpenAI, Anthropic o endpoint HTTPS compatibile, cifrata **AES-256-CBC**), supporta *Briefing Domestico*, *Ho N minuti*, *Piano Pulizie*, *Menu Anti-Spreco*, *Controlli Stagionali*, *Scheda Pre-Visita* e *Autonomia Scorte*.

---

## Requisiti Minimi

| Componente | Requisito |
| :--- | :--- |
| **PHP** | `8.1+` (consigliato `8.2` o `8.3`) |
| **Database** | **SQLite 3** (`pdo_sqlite`, zero configurazione) **oppure** **MySQL 8 / MariaDB 10.4+** (`pdo_mysql`) |
| **Estensioni PHP** | `pdo`, `curl`, `openssl`, `json`, `mbstring` *(opzionali consigliate: `fileinfo`, `zip`)* |
| **Web Server** | Apache (con `mod_rewrite` e `mod_headers`) **oppure** Nginx + PHP-FPM **oppure** PHP built-in server |

---

## Installazione Passo-Passo

### 1. Hosting Condiviso Linux (Aruba, cPanel, Plesk)

> **Deploy automatico da GitHub su Aruba (consigliato):** usa il workflow `.github/workflows/deploy-aruba.yml` seguendo **[docs/DEPLOY_ARUBA_GITHUB.md](docs/DEPLOY_ARUBA_GITHUB.md)**. Esclude automaticamente `config/config.php`, `config/install.lock`, `data/`, `uploads/` e `backups/`.

1. Carica i file nella cartella del tuo spazio web (es. `/domo` o root del dominio) via FTP/SFTP o GitHub Actions.
2. Verifica che `config/`, `data/` e `uploads/` siano scrivibili (`750` o `755`).
3. Crea un database MySQL dal pannello hosting (oppure scegli **SQLite** nel wizard).
4. Apri `https://tuodominio.it/domo/install.php`, seleziona il database, scegli opzionalmente **"Popola Domo con dati demo di esempio"** e crea l'account `admin`.
5. Al termine `install.php` crea `config/config.php` e `config/install.lock` (in produzione puoi rimuovere `install.php`).
6. In `.htaccess` abilita il redirect HTTPS se hai SSL attivo.

### 2. Server Linux / VPS (Apache o Nginx)

#### Apache 2
```bash
git clone https://github.com/<tuo-utente>/domo.git /var/www/domo
cd /var/www/domo
chown -R www-data:www-data config data uploads
chmod 750 config data uploads
```
Assicurati che il VirtualHost abbia `AllowOverride All`, quindi apri `https://tuodominio.it/install.php`.

#### Nginx + PHP-FPM
```nginx
location ~ ^/(config|data|uploads|sql|backups|cron)/ {
    deny all;
    return 403;
}
location ~ /\.(ht|git) {
    deny all;
}
location ~ \.php$ {
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
```

### 3. Avvio Locale Rapido (SQLite 3)

```bash
php -S localhost:8080
```
*(Su Windows, salva opzionalmente il bundle CA Mozilla in `config/cacert.pem` per le chiamate HTTPS esterne.)* Apri `http://localhost:8080/install.php` e scegli **SQLite 3**.

### 4. Docker / Docker Compose (Opzionale)

```bash
docker compose up -d --build
```
Apri `http://localhost:8080/install.php`. I volumi persistenti sono mappati su `./config`, `./data`, `./uploads` e `./backups`.

---

## Aggiornamento a Domo v1.0 (Aruba / MySQL / SQLite)

1. **Backup preventivo:** accedi come `admin` → *Impostazioni → Sistema & Backup* → **Scarica Backup JSON completo** (e/o Dump SQL). Per sicurezza, i backup escludono automaticamente API key AI, chiavi private VAPID e token/segreti di notifica.
2. **Aggiornamento file:** carica i nuovi file via FTP/Git/GitHub Actions preservando `config/config.php`, `config/install.lock`, `data/` e `uploads/`.
3. **Migrazioni database (`sql/migrations/001`..`015`):** apri *Impostazioni → Sistema & Backup → Migrazioni Database* e premi **Applica migrazioni in sospeso**. Il runner `migrate.php` adatta automaticamente la sintassi sia a MySQL 8/MariaDB sia a SQLite 3 (in aggiunta, i moduli eseguono verifiche idempotenti a runtime).
4. **Aggiornamento PWA:** ricarica la pagina su desktop e smartphone per attivare il Service Worker aggiornato (`domo-static-v36`).

---

## Configurazione Cron Job (Notifiche Automatiche)

Configura un Cron Job ogni ora (o 2 volte al giorno) per inviare promemoria e scadenze nel periodo di preavviso:

- **Via CLI (VPS / Aruba Cron CLI)**:
  ```
  0 * * * * php /percorso/assoluto/domo/cron/notify_runner.php
  ```
- **Via URL HTTP protetto (Aruba Pannello Cron / cron esterno)**:
  ```
  https://tuodominio.it/domo/cron/notify_runner.php?key=<security.cron_secret>
  ```
  *(URL pronto da copiare in **Impostazioni → Sistema & Backup**.)*

---

## Gestione Dati Demo & Modalità Demo Pubblica (`DEMO_MODE`)

- **Su installazione personale**: in *Impostazioni → Sistema → Gestione Dati Demo* (solo admin) puoi caricare o rimuovere in 1 clic i soli record demo (`is_demo = 1`) di tutti i moduli v1.0 senza toccare utenti né dati reali.
- **Demo Pubblica con Auto-Reset**: imposta `'demo_mode' => true` in `config/config.php` e pianifica `cron/demo_reset.php` ogni 6 ore (`0 */6 * * * php /percorso/domo/cron/demo_reset.php`).

---

## Sicurezza & Privacy

- **PDO Prepared Statements** (`ATTR_EMULATE_PREPARES => false`), protezione **CSRF** su tutte le mutazioni, **CSP `'self'`** senza CDN esterni, anti-brute-force login (`login_attempts`), protezione SSRF, allegati fuori webroot diretto (`uploads/` negato da `.htaccess` e servito solo tramite `api/download.php`).
- **Privacy Cura Persona**: le voci marcate `is_private = 1` non sono accessibili ad altri utenti (nemmeno agli amministratori) in modulo, Dashboard, Calendario, Storico Operativo, Export CSV, Notifiche Push, Feed `.ics` e Assistente AI.
- **Backup sicuri**: chiavi AI, chiavi private VAPID e token/segreti notifiche sono automaticamente esclusi o redatti negli export JSON/SQL.

---

## Licenza

Rilasciato sotto licenza **MIT** — vedi il file [LICENSE](LICENSE).
