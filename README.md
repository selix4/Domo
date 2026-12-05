# Domo — Organizzazione Domestica & Vita Quotidiana (Self-Hosted PWA)

**Domo** è una web app / PWA open source, leggera e senza dipendenze esterne (zero Composer, zero CDN, zero build step) progettata per organizzare la vita domestica di tutta la famiglia: **spesa condivisa offline**, **dispensa con scadenze e riordino automatico**, **scansione barcode EAN e ricerca prodotti online**, **pulizie ricorrenti**, **manutenzioni casa con allegati protetti**, **animali domestici**, **giardino**, **notifiche multi-canale**, **temi modulari** e **Assistente AI opzionale (BYOK)**.

Funziona nativamente su **hosting condiviso Linux (Aruba, cPanel, Plesk)**, **VPS Apache/Nginx**, **PC locale (SQLite)** o **Docker**.

---

## Funzionalità Principali

- **Lista Spesa & Modalità Supermercato Offline (PWA)**: raggruppata per reparti configurabili, con Service Worker e coda offline automatica (`offline-queue.js`) per spuntare i prodotti anche senza campo al supermercato.
- **Catalogo Prodotti, Barcode EAN & Ricerca per Nome/Marca**: lettore fotocamera 100% locale (zero CDN) + ricerca immediata sul catalogo privato e su **Open Food Facts / Open Products Facts** con miniature proxy CSP-safe e importazione in 1 clic.
- **Dispensa, Scadenze & Soglie Minime**: monitora frigorifero, freezer, dispensa e ripostiglio; avvisa prima della scadenza e aggiunge automaticamente in lista spesa i prodotti sotto soglia.
- **La Mia Casa 100% Configurabile (`lookup_options`)**: nessuna lista rigida nel codice — stanze, reparti spesa, ubicazioni dispensa e tipi di cura animali sono personalizzabili, riordinabili e aggiungibili al volo con il pulsante `+`.
- **Pulizie, Manutenzioni Casa, Animali & Giardino**: turni ricorrenti, scadenze impianti con allegati protetti (`uploads/` non accessibile direttamente), schede animali con vaccini/terapie/scorte, lavori stagionali del giardino e storico operativo.
- **Utenti & Permessi Granulari (RBAC)**: ruoli `admin`, `standard` e `limited` (con permessi modulo per modulo `none` / `view` / `operate`).
- **Notifiche Multi-Canale & Calendario `.ics`**: Email (PHP `mail()` o SMTP), Telegram Bot, Web Push PWA, WhatsApp e feed iCalendar privato compatibile con Google Calendar, Apple Calendar e Outlook.
- **Assistente AI Opzionale (BYOK & Context-Aware)**: funziona al 100% anche senza AI; se l'utente inserisce la propria chiave (Google Gemini, OpenAI, Anthropic o endpoint HTTPS compatibile, cifrata **AES-256-CBC**), genera piani pulizie calibrati sulle stanze e gli animali reali del DB, menu settimanali anti-spreco, controlli stagionali e briefing giornalieri.
- **Architettura a Temi Modulari & Customizer Live**: 4 temi inclusi (`nordic-light`, `deep-marine`, `forest-botanical`, `warm-terracotta`), Customizer colori/bordi/densità ed export/import `.zip` sicuro.
- **Sicurezza Enterprise-Ready**: PDO Prepared Statements, token CSRF, anti-brute-force sul login (`login_attempts`, 5 tentativi / 15 min), CSP rigorosa `'self'`, protezione SSRF, verifica certificati SSL centralizzata (`domo_curl_exec`) e Security Self-Check integrato.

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

> **Deploy automatico da GitHub su Aruba (consigliato):** se vuoi aggiornare automaticamente Domo sul tuo spazio Aruba ad ogni `git push` senza usare client FTP manuali e senza toccare `config.php`, `data/` e `uploads/`, segui la guida dedicata **[docs/DEPLOY_ARUBA_GITHUB.md](docs/DEPLOY_ARUBA_GITHUB.md)** (usa il workflow già pronto `.github/workflows/deploy-aruba.yml`).

1. Scarica o clona il repository e carica tutti i file nella cartella desiderata del tuo spazio web (es. `/domo` oppure nella root del dominio) via FTP/SFTP (oppure attiva il deploy automatico GitHub Actions qui sopra).
2. Verifica che le cartelle `config/`, `data/` e `uploads/` siano scrivibili (`750` o `755`).
3. Crea un database MySQL dal pannello del tuo hosting (su Aruba ricevi host `31.11.39.xxx`, nome DB, utente e password) — *oppure scegli **SQLite** nel wizard per partire senza server MySQL*.
4. Apri nel browser `https://tuodominio.it/domo/install.php`:
   - Scegli il motore database (**SQLite** oppure **MySQL / MariaDB**).
   - Facoltativamente, spunta **"Popola Domo con dati demo di esempio"** per esplorare subito l'app (potrai rimuovere i soli dati demo con 1 clic da *Impostazioni → Sistema*).
   - Crea l'account amministratore iniziale e completa l'installazione.
5. Al termine, `install.php` genera `config/config.php` con chiavi casuali sicure e si blocca automaticamente creando `config/install.lock` (in produzione puoi comunque eliminare `install.php`).
6. In `.htaccess` decommenta il redirect HTTPS se il dominio ha un certificato SSL attivo.

### 2. Server Linux / VPS (Apache o Nginx)

#### Apache 2
```bash
git clone https://github.com/<tuo-utente>/domo.git /var/www/domo
cd /var/www/domo
chown -R www-data:www-data config data uploads
chmod 750 config data uploads
```
Assicurati che il VirtualHost abbia `AllowOverride All` sulla root di Domo, quindi apri `https://tuodominio.it/install.php`.

#### Nginx + PHP-FPM
Poiché Nginx non legge i file `.htaccess`, aggiungi queste regole di protezione al tuo blocco `server {}`:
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
Poi apri `https://tuodominio.it/install.php`.

### 3. Avvio Locale Rapido (Windows / macOS / Linux con SQLite)

Nessun server MySQL necessario! Con PHP 8.1+ installato:
```bash
php -S localhost:8080
```
*(Su Windows senza `php.ini` configurato, avvia con `php -d extension_dir="%PHPDIR%ext" -d extension=pdo_sqlite -d extension=mbstring -d extension=curl -d extension=openssl -S localhost:8080` e salva opzionalmente il bundle CA Mozilla in `config/cacert.pem` per le chiamate HTTPS esterne.)*

Apri `http://localhost:8080/install.php`, seleziona **SQLite 3** e sei subito operativo.

### 4. Docker / Docker Compose (Opzionale)

```bash
docker compose up -d --build
```
Apri `http://localhost:8080/install.php`. I volumi persistenti sono mappati automaticamente su `./config`, `./data`, `./uploads` e `./backups`. Se preferisci MariaDB al posto di SQLite, decommenta il servizio `db` in `docker-compose.yml`.

---

## Configurazione Cron Job (Notifiche Automatiche)

Per inviare gli alert giornalieri (scadenze dispensa, pulizie, manutenzioni, vaccini animali e giardino) configura un Cron Job ogni ora (o 2 volte al giorno):

- **Via CLI (VPS / Aruba Cron CLI)**:
  ```bash
  0 8,18 * * * php /percorso/assoluto/domo/cron/notify_runner.php
  ```
- **Via URL HTTP protetto (Aruba Pannello Cron / cron esterno)**:
  ```
  https://tuodominio.it/domo/cron/notify_runner.php?key=<security.cron_secret>
  ```
  *(Trovi l'URL esatto già pronto da copiare in **Impostazioni → Sistema & Backup**.)*

---

## Gestione Dati Demo & Modalità Demo Pubblica (`DEMO_MODE`)

### Dati Demo su installazione personale
- Durante l'installazione (`install.php`) puoi scegliere se popolare Domo con un set completo di dati italiani di esempio (marcati con `is_demo = 1`).
- In **Impostazioni → Sistema → Gestione Dati Demo** (solo admin) puoi in qualsiasi momento **caricare i dati demo** o **rimuovere solo i dati demo (`is_demo = 1`)** senza toccare utenti né dati reali inseriti.

### Ospitare una Demo Pubblica con Auto-Reset
Per pubblicare una demo aperta sul tuo dominio:
1. Imposta in `config/config.php`:
   ```php
   'demo_mode' => true,
   'demo_reset_hours' => 6,
   'donation_url' => 'https://ko-fi.com/tuo-profilo', // opzionale
   ```
2. `login.php` mostrerà automaticamente i pulsanti 1-clic **"Entra come Admin Demo"** e **"Entra come Familiare Demo"**, apparirà la barra informativa in alto e verranno bloccate le modifiche critiche (utenti/password, chiavi AI, notifiche, upload, import backup/temi).
3. Pianifica il ripristino automatico ogni 6 ore con `cron/demo_reset.php`:
   ```bash
   0 */6 * * * php /percorso/assoluto/domo/cron/demo_reset.php
   ```
   *(Oppure via HTTP: `https://demo.tuodominio.it/cron/demo_reset.php?key=<security.cron_secret>`.)*

---

## Quick Start (English Summary)

**Domo** is a zero-dependency, privacy-first **PHP 8.1+ PWA** for household management (offline grocery shopping, pantry expiry tracking, barcode & Open Food Facts search, recurring chores, home maintenance with protected attachments, pets, garden, multi-channel notifications, modular themes, and optional BYOK AI).

1. **Docker**: run `docker compose up -d --build` and open `http://localhost:8080/install.php`.
2. **Shared Hosting / VPS / Local PHP**: upload files, ensure `config/`, `data/`, and `uploads/` are writable, and visit `/install.php`. Choose **SQLite** (instant zero-config setup) or **MySQL / MariaDB** (recommended for shared hosting and production).
3. **Optional Demo Data**: check *"Popola Domo con dati demo"* during setup or manage demo records (`is_demo = 1`) anytime under *Settings → System*.
4. **Public Demo Mode**: set `'demo_mode' => true` in `config/config.php` and schedule `cron/demo_reset.php`.

---

## Supporta il Progetto & Licenza

Se Domo ti aiuta a tenere organizzata la casa, puoi lasciare una stella su GitHub, contribuire con segnalazioni/PR o sostenere lo sviluppo tramite i link in `.github/FUNDING.yml` (o configurando `donation_url` in `config/config.php`).

Rilasciato sotto licenza **MIT** — vedi il file [LICENSE](LICENSE).
