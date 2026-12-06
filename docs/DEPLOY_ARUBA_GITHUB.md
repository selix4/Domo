# Deploy Automatico di Domo da GitHub su Hosting Linux Aruba (FTP)

Questa guida spiega passo-passo come pubblicare e aggiornare automaticamente **Domo** sul tuo spazio web **Hosting Linux Aruba** direttamente da **GitHub**, senza usare Docker, senza scaricare file ZIP e senza dover aprire ogni volta FileZilla o altri client FTP.

---

## 1. Prerequisito OBBLIGATORIO su Aruba: Filtro Accessi FTP (evita errore `530`)

Prima di configurare GitHub Actions, esegui questo passaggio sul pannello Aruba (è la causa più frequente dell'errore `530 Login authentication failed` o connessione rifiutata):

1. Accedi al **Pannello di Controllo Hosting Aruba** su `admin.aruba.it` con le credenziali del dominio (`12345678@aruba.it`).
2. Nel menu laterale apri **Hosting Linux → Filtro Accessi FTP** *(o Sicurezza / Gestione Accessi FTP)*.
3. Poiché i server gratuiti di **GitHub Actions** si collegano con indirizzi IP dinamici situati **fuori dall'Italia**, imposta il filtro su **Disabilitato** *(oppure consenti accessi dall'estero/tutti gli IP)* e **salva**.
4. Attendi 2–3 minuti che Aruba applichi la modifica prima di avviare il deploy.

---

## 2. Come funziona il meccanismo (senza Docker!)

Su un hosting condiviso Linux Aruba **non gira Docker** (e non serve). Il meccanismo è leggero e immediato:

1. Tu aggiorni il codice nel tuo repository **GitHub** (branch `main`).
2. Ad ogni `git push` su `main` (oppure quando premi tu il pulsante manuale **Run workflow**), i server cloud gratuiti di **GitHub Actions** eseguono `.github/workflows/deploy-aruba.yml`.
3. Il workflow usa **`SamKirkland/FTP-Deploy-Action@v4.3.5`** con **`protocol: ftp`** e **`port: 21`** (piena compatibilità con l'hosting condiviso Linux Aruba): confronta i file di GitHub con lo stato remoto e **carica solo i file PHP, CSS e JS nuovi o modificati** (deploy incrementale in ~10–25 secondi).
4. I tuoi file reali di produzione su Aruba (`config/config.php`, `config/install.lock`, database `data/`, allegati `uploads/`, `backups/`) sono **rigorosamente esclusi**: non vengono mai sovrascritti né cancellati dagli aggiornamenti futuri.

```text
[Tuo PC / GitHub main] ──(git push)──▶ [GitHub Actions (FTP:21)] ──▶ [Aruba /www.tuodominio.it/domo/]
                                         (carica solo file PHP/CSS/JS modificati;
                                          NON tocca config.php, data/, uploads/)
```

---

## 3. Dove trovare i dati FTP su Aruba e formato esatto dei Secrets

Trovi i dati FTP nell'email di attivazione Hosting Linux oppure su `admin.aruba.it`:

| Nome esatto del Secret | Formato obbligatorio | Esempio reale | Note importanti |
| :--- | :--- | :--- | :--- |
| `ARUBA_FTP_SERVER` | `ftp.tuodominio.it` | `ftp.elixlab.it` | Senza `ftp://` e senza `/` finale |
| `ARUBA_FTP_USER` | `12345678@aruba.it` | `12345678@aruba.it` | Lo username completo `@aruba.it` |
| `ARUBA_FTP_PASS` | *(password FTP Aruba)* | `LaTuaPassword` | La password dell'account `@aruba.it` |
| `ARUBA_FTP_DIR` | `/www.tuodominio.it/.../` | `/www.elixlab.it/domo/` | **Deve iniziare E terminare con `/`** |

> **Attenzione al percorso Aruba (`ARUBA_FTP_DIR`):** via FTP la root pubblica del dominio su Aruba Linux si chiama **`/www.tuodominio.it/`** (non `/public_html/` e non `/web/htdocs/...`):
> - Domo in sottocartella (`https://www.tuodominio.it/domo/`): `/www.tuodominio.it/domo/`
> - Demo pubblica (`https://www.tuodominio.it/domo-demo/`): `/www.tuodominio.it/domo-demo/`
> - Domo nella root (`https://www.tuodominio.it/`): `/www.tuodominio.it/`

---

## 4. Come inserire i Secrets su GitHub (una volta sola)

Le credenziali FTP non vanno **mai** scritte nei file del codice: si salvano cifrate nei **GitHub Repository Secrets**.

1. Apri il tuo repository Domo su **GitHub**.
2. Nel menu in alto clicca su **Settings** *(Impostazioni del repository)*.
3. Nella barra laterale sinistra espandi **Secrets and variables** → clicca **Actions**.
4. Nella sezione **Repository secrets**, clicca **New repository secret** e inserisci uno alla volta:
   - `ARUBA_FTP_SERVER`
   - `ARUBA_FTP_USER`
   - `ARUBA_FTP_PASS`
   - `ARUBA_FTP_DIR`

> **Tip (prova sicura):** nella scheda **Actions** di GitHub → **Deploy automatico Domo su Aruba (FTP)** → **Run workflow**, puoi spuntare **`dry_run`** per simulare il deploy e controllare nei log quali file verrebbero trasferiti senza scrivere nulla su Aruba.

---

## 5. Primo avvio e sicurezza dopo il deploy

### A. Avvia il primo deploy
- Esegui `git push origin main` (oppure clicca **Run workflow** dalla scheda **Actions** di GitHub).
- Attendi la spunta verde sul job **Carica aggiornamenti su Hosting Linux Aruba via FTP**.

### B. Completa `install.php` (solo la prima volta)
1. Dal pannello Aruba verifica che sia attivo **PHP 8.2** o **PHP 8.3** (vedi sezione 6).
2. Apri `https://www.tuodominio.it/domo/install.php`.
3. Scegli il motore database (**MySQL / MariaDB** di Aruba oppure **SQLite 3** per avvio immediato).
4. Scegli se spuntare *"Popola Domo con dati demo di esempio"*, crea l'account **admin** e completa l'installazione.
5. `install.php` genera `config/config.php` e si blocca automaticamente creando `config/install.lock`.

### C. Garanzia protezione dati ai push successivi
Il file `.github/workflows/deploy-aruba.yml` imposta `dangerous-clean-slate: false` ed esclude sempre:
- `config/config.php`, `config/cacert.pem`, `config/install.lock`
- `data/**` (database SQLite, heartbeat cron, cache)
- `uploads/**` (allegati e ricevute caricate dagli utenti)
- `backups/**`, `scripts/**`, `**/.git*`, `**/.github/**`, `Dockerfile`, `docker-compose.yml`

Ad ogni push futuro verranno aggiornati **solo** i file applicativi, senza mai toccare configurazione, database o allegati reali su Aruba.

### D. Cron Job nel pannello Aruba
In `admin.aruba.it` → **Hosting Linux → Operazioni pianificate (Cron Job)** configura:

1. **Notifiche giornaliere & pulizia automatica log** (es. 1–2 volte al giorno — elimina anche `notification_logs > 90 gg` e `login_attempts > 30 gg`):
   ```text
   https://www.tuodominio.it/domo/cron/notify_runner.php?key=LA_TUA_CRON_SECRET
   ```
   *(Trovi l'URL esatto già pronto da copiare in **Impostazioni → Sistema & Backup**.)*

2. **Solo se usi la Modalità Demo Pubblica (`'demo_mode' => true`)** — ogni 6 ore:
   ```text
   https://www.tuodominio.it/domo-demo/cron/demo_reset.php?key=LA_TUA_CRON_SECRET
   ```

---

## 6. Risoluzione problemi comuni su Aruba

### 1. Errore `530 Login authentication failed` o accesso FTP bloccato
- **Causa #1:** il **Filtro Accessi FTP** su Aruba è attivo (blocca gli IP esteri dei runner GitHub Actions). Disattivalo in `admin.aruba.it` → **Hosting Linux → Filtro Accessi FTP** (vedi sezione 1).
- **Causa #2:** `ARUBA_FTP_USER` senza `@aruba.it` oppure password errata/con spazi involontari.

### 2. Errore `550 Can't change directory` (`ARUBA_FTP_DIR`)
- Verifica che `ARUBA_FTP_DIR` inizi e termini con `/` (es. `/www.tuodominio.it/domo/`) e che la cartella di destinazione esista sullo spazio Aruba (oppure abbia permessi di creazione nella directory padre).

### 3. Permessi cartelle (`755`) e file (`644`)
- Su Hosting Linux Aruba le cartelle devono avere permessi **`755`** e i file **`644`**.
- Se `install.php` o il Security Self-Check segnalano cartelle non scrivibili (`config/`, `data/`, `uploads/`), imposta `755` dal File Manager oppure clicca **Ripristina permessi** dal pannello Aruba.

### 4. Errori PHP (`unexpected '=>'` oppure `must be an instance of mixed`)
Domo richiede **PHP 8.1+** (consigliato **8.2** o **8.3**):
1. Entra in `admin.aruba.it` → **Hosting Linux → Strumenti e Impostazioni → Scegli versione PHP**.
2. Imposta **PHP 8.2** o **PHP 8.3**, salva e attendi **5–15 minuti** la propagazione sui nodi Aruba.
3. Controlla che nel `.htaccess` della root del dominio (se esiste un altro sito sopra la cartella di Domo) non ci siano vecchie righe `AddHandler ... php7`.
