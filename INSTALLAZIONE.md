# Domo — Guida all'Installazione e Configurazione

**Domo** è un'applicazione web modulare e PWA responsive per l'organizzazione quotidiana della casa, progettata per funzionare senza Docker o processi persistenti sia **in locale sul PC (SQLite)** sia su **hosting Linux condiviso Aruba (PHP 8.x + MySQL `utf8mb4`)**.

---

## 1. Requisiti di sistema

- **PHP 8.1 o superiore** (consigliato PHP 8.2 / 8.3)
- Estensioni PHP attive:
  - `pdo_mysql` (per produzione su Aruba) oppure `pdo_sqlite` (per uso locale sul PC)
  - `mbstring`
  - `curl` (lookup barcode esterni, Telegram, WhatsApp, Assistente AI BYOK)
  - `openssl` (cifratura `AES-256-CBC` delle API key AI)
- **Database:** MySQL 5.7+ / 8.0+ / MariaDB 10.3+ (`utf8mb4`) su Aruba, oppure SQLite 3 in locale
- **Web Server (produzione):** Apache con `mod_rewrite` e `mod_headers` (attivi di default su Hosting Linux Aruba)
- **HTTPS:** necessario in produzione per installare la PWA, accedere alla fotocamera del lettore codici a barre da smartphone e attivare le notifiche Web Push

---

## 2. Avvio rapido in locale sul PC (Windows + SQLite)

Questa modalità non richiede alcun server MySQL locale: Domo crea e inizializza automaticamente il database `data/domo.sqlite` al primo avvio.

### 2.1 Prepara il file di configurazione
1. Copia `config/config.example.php` in `config/config.php`.
2. Apri `config/config.php` e imposta nella sezione `'db'`:
   ```php
   'db' => [
       'driver' => 'sqlite',
       'sqlite_path' => dirname(__DIR__) . '/data/domo.sqlite',
       // i parametri host/name/user/pass sotto vengono ignorati in modalita sqlite
   ],
   ```
3. *(Opzionale in locale)* Puoi impostare `'debug' => true` in `'app'` per visualizzare eventuali errori dettagliati. Ricorda di rimetterlo a `false` in produzione.

### 2.2 Avvia il server PHP da Prompt dei comandi (CMD)
Apri **CMD** nella cartella del progetto (`c:\Eliana\GitHub\Domo`) ed esegui:

```cmd
set "PHPDIR="
for /f "delims=" %i in ('where php') do if not defined PHPDIR set "PHPDIR=%~dpi"
php -d extension_dir="%PHPDIR%ext" -d extension=pdo_sqlite -d extension=mbstring -d extension=curl -d extension=openssl -S localhost:8080
```

> **Per evitare i parametri `-d` ogni volta:** apri la cartella di PHP (la vedi con `echo %PHPDIR%`), copia `php.ini-development` in `php.ini` e rimuovi il `;` iniziale da:
> ```ini
> extension_dir = "ext"
> extension=pdo_sqlite
> extension=mbstring
> extension=curl
> extension=openssl
> ```
> Da quel momento sarà sufficiente eseguire `php -S localhost:8080`.

### 2.3 Apri Domo nel browser
Vai su `http://localhost:8080`: il database SQLite viene creato automaticamente e comparirà la schermata di configurazione della prima password dell'account `admin`.

---

## 3. Installazione su Hosting Linux Aruba (MySQL `utf8mb4`)

### 3.1 Prepara il database MySQL su Aruba
1. Accedi al pannello di gestione del tuo dominio Aruba e apri **phpMyAdmin** (credenziali MySQL ricevute all'attivazione del DB, es. database `Sql123456_1`, utente `Sql123456`, host `31.11.39.xxx`).
2. Seleziona il database già esistente nella colonna di sinistra (non creare un nuovo database via SQL).
3. Apri la scheda **Importa** e carica il file **`sql/schema.sql`**.
   - Lo schema crea tutte le 15 tabelle (`users`, `user_permissions`, `notification_settings`, `notification_logs`, `products`, `pantry_items`, `shopping_items`, `cleaning_tasks`, `maintenance_items`, `pets`, `pet_care_schedules`, `garden_tasks`, `operational_history`, `lookup_options`, `ai_settings`), le anagrafiche iniziali predefinite e l'utente `admin` in stato di primo avvio.

> **Aggiornamento da una versione precedente di Domo:** se avevi già importato una versione precedente di `schema.sql`, importa solo gli script incrementali necessari:
> - `sql/migration_lookups.sql` (aggiunge `lookup_options` e rimuove gli ENUM rigidi)
> - `sql/migration_ai.sql` (aggiunge `ai_settings` per l'Assistente AI BYOK)

### 3.2 Verifica la versione PHP su Aruba
Dal pannello Hosting Aruba (**Gestione Hosting Linux → Scelta versione PHP**), assicurati di avere selezionato **PHP 8.2** o **PHP 8.3** e che il certificato **SSL / HTTPS** sia attivo.

### 3.3 Configura `config/config.php` per produzione
Copia `config/config.example.php` in `config/config.php` e compila attentamente:

```php
'app' => [
    'name' => 'Domo',
    // Senza slash finale: es. 'https://tuodominio.it/domo' oppure 'https://domo.tuodominio.it'
    'base_url' => 'https://tuodominio.it/domo',
    // '' se installato nella root del dominio/sottodominio, oppure '/domo' se in sottocartella
    'base_path' => '/domo',
    'timezone' => 'Europe/Rome',
    'debug' => false, // SEMPRE false in produzione
    'allow_first_run_setup' => true, // imposta false dopo aver creato la password admin
],

'db' => [
    'driver' => 'mysql',
    'host' => '31.11.39.xxx', // Host MySQL indicato da Aruba
    'port' => 3306,
    'name' => 'Sql123456_1',
    'user' => 'Sql123456',
    'pass' => 'PASSWORD_DB_ARUBA',
    'charset' => 'utf8mb4',
],

'security' => [
    'session_name' => 'DOMO_SESSID',
    'session_lifetime' => 604800,
    'session_regenerate_interval' => 1800,
    'cookie_secure' => 'auto',
    'cookie_samesite' => 'Lax',
    // Sostituisci ENTRAMBE con stringhe casuali lunghe (almeno 48-64 caratteri)
    'cron_secret' => 'GENERA_UNA_CHIAVE_SEGRETA_CASUALE_LUNGA',
    'allow_http_cron' => true,
    'ai_encryption_key' => 'GENERA_UN_ALTRA_CHIAVE_CASUALE_64_CARATTERI',
],
```

> **Come generare due chiavi casuali sicure da terminale:**
> ```cmd
> php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
> ```
> Eseguilo due volte: una chiave per `cron_secret` e una diversa per `ai_encryption_key`.

### 3.4 Carica i file su Aruba via FTP / SFTP
Carica i file del progetto nella root del sito (o nella sottocartella scelta, es. `/domo/`), includendo il file nascosto **`.htaccess`**.

**Non caricare** su Aruba:
- `.git/` (se presente)
- `data/` (database SQLite locale)
- `backups/` (eventuali backup locali)

### 3.5 Attiva il redirect HTTPS e verifica la sicurezza
1. Apri `.htaccess` sul server e decommenta le 3 righe del redirect HTTPS:
   ```apache
   RewriteCond %{HTTPS} !=on
   RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]
   RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
   ```
2. **Test di sicurezza obbligatorio:** prova ad aprire dal browser:
   - `https://tuodominio.it/domo/config/config.php` → deve rispondere **403 Forbidden**
   - `https://tuodominio.it/domo/sql/schema.sql` → deve rispondere **403 Forbidden**

---

## 4. Primo accesso e configurazione iniziale di Domo

### 4.1 Prima password dell'account `admin`
1. Apri `https://tuodominio.it/domo/` (verrai reindirizzato a `login.php`).
2. Essendo il primo avvio, Domo mostra il modulo guidato **Configurazione iniziale amministratore**:
   - Imposta nome visualizzato, email (opzionale) e una password robusta (minimo 8 caratteri).
   - Premi **Attiva Domo e accedi**.
3. Dopo il primo accesso, per ulteriore hardening, puoi impostare `'allow_first_run_setup' => false` in `config/config.php`.

*(In alternativa, se preferisci impostare la password direttamente in SQL prima dell'accesso, genera l'hash con `php -r "echo password_hash('LaTuaPassword!', PASSWORD_DEFAULT);"` ed esegui `UPDATE users SET password_hash = '<HASH>', must_change_password = 0 WHERE username = 'admin';`.)*

### 4.2 Configura "La Mia Casa e Categorie"
Vai in **Impostazioni → La Mia Casa e Categorie** per adattare Domo alla tua abitazione reale:
- **La Mia Casa (Stanze / Zone):** inserisci le stanze esatte di casa (es. *Camera matrimoniale*, *Camera 2*, *Bagno principale*, *Bagno servizio*, *Cucina*, *Soggiorno*, *Terrazzo*).
- **Reparti / Categorie Spesa:** personalizza i reparti del supermercato.
- **Locali / Ubicazioni Dispensa:** personalizza *Frigorifero*, *Freezer*, *Dispensa cucina*, *Cantina*, *Garage*, ecc.
- **Tipi Attività / Cura Animali:** personalizza *Vaccini*, *Visite veterinarie*, *Farmaci*, *Terapie cicliche*, *Antiparassitari*, *Toelettatura*, ecc.

> Ogni volta che usi i form di Spesa, Dispensa, Prodotti, Pulizie, Manutenzioni o Animali, puoi anche premere il pulsante rapido **`+`** accanto alle tendine per creare una nuova voce al volo.

### 4.3 Crea gli utenti familiari e i profili limitati
Vai nella sezione **Utenti**:
- **`admin`**: controllo totale su moduli, utenti, backup e condivisione chiave AI.
- **`standard`**: accesso completo a tutti i moduli operativi, gestione di "La Mia Casa e Categorie" e possibilità di creare/gestire utenti `limited`.
- **`limited`**: vede esclusivamente i moduli abilitati per il proprio profilo, ciascuno impostabile su `Nessuno (nascosto)`, `Sola vista` oppure `Operativo` (es. spunta voci spesa o completamento pulizie).

---

## 5. Notifiche Multi-Canale, Cron Job e Calendario `.ics`

### 5.1 Configurazione canali in `Impostazioni → Notifiche`
- **Email:**
  - Su Aruba puoi usare `'transport' => 'mail'` in `config/config.php` (con `from_email` appartenente al tuo dominio) oppure `'transport' => 'smtp'` con `smtps.aruba.it`, porta `465`, cifratura `ssl` e credenziali della tua casella Aruba.
- **Telegram:**
  1. Crea un bot su Telegram scrivendo a `@BotFather` (`/newbot`) e copia il **Bot Token**.
  2. Invia almeno un messaggio `/start` al tuo nuovo bot e recupera il tuo **Chat ID** (es. tramite `@userinfobot`).
  3. Puoi inserire il Bot Token globalmente in `config/config.php` (`notifications.telegram.default_bot_token`) così ogni familiare inserisce solo il proprio Chat ID nelle proprie Impostazioni.
- **WhatsApp:** supporta **CallMeBot** (numero + API key), **WhatsApp Cloud API (Meta)** oppure un **Webhook POST JSON** personalizzato.
- **Web Push:** inserisci `vapid_public_key` e `vapid_private_key` in `config/config.php`, poi ogni utente può cliccare **Attiva su questo dispositivo** in Impostazioni.
- Usa i pulsanti **Invia test** in Impostazioni per verificare subito ciascun canale.

### 5.2 Attivazione Cron Job (invio automatico scadenze senza duplicati)
Lo script `cron/notify_runner.php` verifica le scadenze odierne/imminenti e registra ogni invio in `notification_logs`, evitando duplicati nella stessa giornata anche se viene eseguito più volte al giorno.

Scegli una delle due modalità:
1. **Cron Job HTTP (consigliato su shared hosting Aruba o servizi gratuiti come cron-job.org):**
   - Pianifica una richiesta GET ogni mattina (es. alle `08:00` e/o ogni 2–4 ore) verso:
     ```text
     https://tuodominio.it/domo/cron/notify_runner.php?key=LA_TUA_CRON_SECRET
     ```
2. **Cron Job CLI (da pannello Aruba se disponibile):**
   ```bash
   php /web/htdocs/www.tuodominio.it/home/domo/cron/notify_runner.php
   ```

### 5.3 Feed Calendario iCalendar (`.ics`)
1. Ogni utente trova il proprio URL privato in **Impostazioni → Feed Calendario personale (.ics)**.
2. Copialo e aggiungilo come **Calendario da URL / Sottoscrizione calendario** in Google Calendar, Apple Calendar o sul telefono.
3. Il feed esporta automaticamente solo i moduli autorizzati per quell'utente. In caso di necessità puoi cliccare **Rigenera token** per invalidare il vecchio link.

---

## 6. Assistente AI Opzionale (BYOK)

Domo funziona integralmente **senza alcuna API key**: finché non attivi un provider, nessun pulsante AI viene mostrato nell'interfaccia.

Per attivarlo:
1. Assicurati di aver impostato `security.ai_encryption_key` in `config/config.php`.
2. Apri **Impostazioni → Assistente AI (Opzionale · BYOK)**.
3. Scegli il provider (**Google Gemini**, **OpenAI**, **Anthropic Claude** oppure un endpoint **OpenAI-Compatible** come Groq, OpenRouter o Ollama locale).
4. Inserisci la tua API key personale (viene cifrata lato server con `AES-256-CBC + HMAC-SHA256` e mai restituita in chiaro).
5. Premi **Testa connessione API** e poi **Salva configurazione AI**.
6. Se sei `admin`, puoi attivare **Condividi questa configurazione AI con gli altri utenti della casa** per abilitare le funzioni smart anche ai familiari senza chiave propria.

---

## 7. Installazione PWA su Smartphone e Lettore Barcode

- **Android (Chrome / Edge):** apri Domo in HTTPS e tocca il pulsante **Installa app** nella barra superiore (oppure *Menu → Aggiungi a schermata Home*).
- **iPhone / iPad (Safari):** apri Domo in HTTPS, tocca **Condividi → Aggiungi alla schermata Home**.
- **Scanner Codici a Barre (EAN):** funziona direttamente dal browser della PWA (su smartphone richiede **HTTPS** per l'accesso alla fotocamera). I prodotti trovati tramite Open Food Facts, Open Products Facts o UPCitemdb vengono salvati automaticamente nel catalogo privato locale.

---

## 8. Backup, Export e Migrazione da Locale (SQLite) ad Aruba (MySQL)

Dalla sezione **Impostazioni → Backup, Esportazione e Importazione** (riservata ad `admin`):
- **Backup JSON completo:** esporta tutte le tabelle in un unico file strutturato portabile tra SQLite e MySQL.
- **Dump SQL:** esporta tutte le istruzioni `INSERT` senza richiedere `mysqldump`.
- **Export CSV (UTF-8 con BOM per Excel):** esportazione selettiva di Lista Spesa, Catalogo Prodotti, Dispensa e Storico Operativo.
- **Importazione da JSON:** carica il file, clicca **Analizza anteprima** per verificare record nuovi/esistenti tabella per tabella, scegli `Solo nuovi record` oppure `Aggiorna esistenti e inserisci nuovi` e conferma.

> **Suggerimento utile:** puoi configurare comodamente stanze, catalogo prodotti, animali e pulizie in locale sul tuo PC con SQLite, scaricare il **Backup JSON completo** e importarlo su Aruba MySQL con un clic.

---

## 9. Risoluzione problemi comuni

| Problema | Causa probabile | Soluzione |
|---|---|---|
| `Estensione PHP 'pdo_sqlite' non attiva` in locale | PHP Windows avviato senza `php.ini` o `extension=pdo_sqlite` | Usa i comandi CMD al punto 2.2 con `-d extension_dir=... -d extension=pdo_sqlite` oppure crea `php.ini`. |
| Fotocamera barcode non si avvia su smartphone | Accesso via `http://` invece di `https://` | Usa sempre `https://` (i browser mobili bloccano la fotocamera su HTTP non sicuro). |
| `403` sul Cron HTTP | `cron_secret` non personalizzato o parametro `?key=` errato | Imposta una chiave casuale in `config/config.php` (`security.cron_secret`) e passala esattamente in `?key=...`. |
| Invio Email fallito in locale | Su Windows locale `mail()` non ha un server SMTP configurato | Imposta `'transport' => 'smtp'` in `config/config.php` oppure testa l'invio email direttamente su Aruba. |
| Pulsanti AI non visibili dopo il salvataggio | Pagina non ricaricata dopo l'attivazione | Ricarica la pagina (`F5`) dopo aver salvato e abilitato la configurazione AI in Impostazioni. |
