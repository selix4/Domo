# Deploy Automatico di Domo da GitHub su Hosting Linux Aruba (FTPS)

Questa guida spiega passo-passo come pubblicare e aggiornare automaticamente **Domo** sul tuo spazio web **Hosting Linux Aruba** direttamente da **GitHub**, senza usare Docker, senza scaricare file ZIP e senza dover aprire ogni volta FileZilla o altri client FTP.

---

## 1. Come funziona il meccanismo (senza Docker!)

Su un hosting condiviso Linux Aruba **non gira Docker** (e non serve). Il meccanismo è molto più semplice e leggero:

1. Tu lavori o aggiorni il codice nel tuo repository **GitHub** (branch `main`).
2. Ad ogni `git push` su `main` (oppure quando premi tu il pulsante manuale **Run workflow**), i server cloud gratuiti di **GitHub Actions** eseguono il file `.github/workflows/deploy-aruba.yml`.
3. Il workflow usa **`SamKirkland/FTP-Deploy-Action@v4.3.5`** in modalità **FTPS cifrata (TLS)**: confronta i file di GitHub con lo stato remoto su Aruba e **trasferisce solo i file PHP, CSS e JS nuovi o modificati** (deploy incrementale, solitamente 10–25 secondi).
4. I tuoi file reali di produzione su Aruba (`config/config.php`, `config/install.lock`, database `data/`, allegati `uploads/`, `backups/`) sono **rigorosamente esclusi**: non vengono mai sovrascritti né cancellati dagli aggiornamenti futuri.

```text
[Tuo PC / GitHub main] ──(git push)──▶ [GitHub Actions (FTPS)] ──▶ [Aruba /www.tuodominio.it/domo/]
                                         (carica solo file PHP/CSS/JS modificati;
                                          NON tocca config.php, data/, uploads/)
```

---

## 2. Dove trovare i dati FTP su Aruba

Tutti i parametri FTP di Aruba li trovi nell'email di attivazione dell'Hosting Linux oppure nel **Pannello di Controllo Aruba (`admin.aruba.it`)**:

| Dato richiesto | Dove trovarlo su Aruba | Esempio reale |
| :--- | :--- | :--- |
| **Host FTP** | Email attivazione Hosting Linux / Pannello Aruba → *Gestione Spazio Web* | `ftp.tuodominio.it` *(es. `ftp.elixlab.it`)* |
| **Utente FTP** | Identificativo account Aruba | `12345678@aruba.it` |
| **Password FTP** | Password associata all'account `@aruba.it` (puoi reimpostarla da *Area Clienti Aruba*) | `LaTuaPasswordAruba` |
| **Cartella di destinazione** | Percorso visto accedendo via FTP (comincia sempre con `/www.tuodominio.it/` e termina con `/`) | `/www.tuodominio.it/domo/` *(oppure `/www.tuodominio.it/` se installi nella root)* |

> **Attenzione al percorso Aruba:** via FTP la root pubblica del dominio su Aruba Linux si chiama **`/www.tuodominio.it/`** (non `/public_html/` e non `/web/htdocs/...`).  
> - Se vuoi Domo su `https://www.tuodominio.it/domo/`, imposta `ARUBA_FTP_DIR` = `/www.tuodominio.it/domo/`
> - Se vuoi Domo sulla demo `https://www.tuodominio.it/domo-demo/`, imposta `ARUBA_FTP_DIR` = `/www.tuodominio.it/domo-demo/`
> - Se vuoi Domo nella root `https://www.tuodominio.it/`, imposta `ARUBA_FTP_DIR` = `/www.tuodominio.it/`

---

## 3. Come inserire i Secrets su GitHub (1 volta sola)

Le credenziali FTP non vanno **mai** scritte dentro i file del codice: vanno salvate nei **GitHub Repository Secrets** (cifrati da GitHub e iniettati solo durante l'esecuzione del workflow).

1. Apri il tuo repository Domo su **GitHub**.
2. Nel menu in alto clicca su **Settings** *(Impostazioni del repository)*.
3. Nella barra laterale sinistra espandi **Secrets and variables** e clicca su **Actions**.
4. Nella sezione **Repository secrets**, clicca **New repository secret** e aggiungi uno alla volta questi **4 Secret**:

| Nome esatto del Secret | Valore da inserire (esempio) |
| :--- | :--- |
| `ARUBA_FTP_SERVER` | `ftp.tuodominio.it` |
| `ARUBA_FTP_USER` | `12345678@aruba.it` |
| `ARUBA_FTP_PASS` | *(la tua password FTP Aruba)* |
| `ARUBA_FTP_DIR` | `/www.tuodominio.it/domo/` |

> **Tip:** se vuoi fare prima una prova "a vuoto" senza scrivere alcun file su Aruba, vai nella scheda **Actions** di GitHub → **Deploy automatico Domo su Aruba (FTPS)** → **Run workflow** → spunta **`dry_run`** e premi **Run workflow**. Vedrai nei log esattamente quali file verrebbero caricati!

---

## 4. Primo avvio e sicurezza dopo il deploy

### A. Avvia il primo deploy
- Esegui un `git push origin main` (oppure avvia manualmente il workflow dalla scheda **Actions** di GitHub).
- Attendi la spunta verde sul job **Carica aggiornamenti su Hosting Linux Aruba via FTPS**.

### B. Completa il wizard `install.php` (solo la prima volta)
1. Dal pannello Aruba assicurati che la versione PHP attiva per il dominio sia **PHP 8.2** o **PHP 8.3** (vedi sezione 5).
2. Apri nel browser `https://www.tuodominio.it/domo/install.php`.
3. Scegli il motore database (**MySQL / MariaDB** di Aruba oppure **SQLite 3** per avvio immediato senza server DB).
4. Scegli se spuntare *"Popola Domo con dati demo di esempio"*, imposta l'account **admin** e completa l'installazione.
5. `install.php` crea `config/config.php` e blocca sé stesso creando `config/install.lock`.

### C. Verifica che i dati restino intatti ai push successivi
Nel file `.github/workflows/deploy-aruba.yml` sono configurati:
- `dangerous-clean-slate: false` (non cancella mai la cartella remota)
- Esclusioni rigorose (`exclude`):
  - `config/config.php`, `config/cacert.pem`, `config/install.lock`
  - `data/**` (database SQLite, heartbeat cron, cache)
  - `uploads/**` (ricevute, libretto veterinario e allegati caricati dagli utenti)
  - `backups/**`, `**/.git*`, `**/.github/**`, `Dockerfile`, `docker-compose.yml`

Quindi ad ogni futuro `git push` su `main`, verranno aggiornati **solo** i file applicativi (PHP, CSS, JS, temi core, migrazioni SQL), mentre configurazione, database e allegati su Aruba rimarranno sempre intatti.  
Se un aggiornamento introduce una nuova migrazione in `sql/migrations/`, dopo il push ti basterà aprire **Impostazioni → Sistema & Backup** in Domo e cliccare **Applica migrazioni in sospeso**.

### D. Configurare i Cron Job nel pannello Aruba
Dal **Pannello di Controllo Hosting Aruba → Strumenti e Impostazioni → Operazioni pianificate (Cron Job)** aggiungi:

1. **Notifiche giornaliere (scadenze dispensa, pulizie, manutenzioni, animali, giardino)** — es. ogni ora o alle 08:00 e 18:00:
   ```text
   https://www.tuodominio.it/domo/cron/notify_runner.php?key=LA_TUA_CRON_SECRET
   ```
   *(Puoi copiare l'URL esatto già pronto da **Impostazioni → Sistema & Backup** in Domo.)*

2. **Solo se hai attivato la Modalità Demo Pubblica (`'demo_mode' => true`)** — ogni 6 ore:
   ```text
   https://www.tuodominio.it/domo-demo/cron/demo_reset.php?key=LA_TUA_CRON_SECRET
   ```

---

## 5. Risoluzione problemi comuni su Aruba

### 1. Errore certificato FTPS (`Hostname/IP does not match certificate's altnames`)
Su molti server condivisi Aruba, la connessione FTPS a `ftp.tuodominio.it` presenta un certificato TLS wildcard rilasciato per `*.aruba.it`.
- Il workflow di Domo usa già `protocol: ftps` con `security: loose`, che **mantiene cifrata via TLS l'intera connessione e le credenziali** evitando il falso blocco del nome host.
- Se Aruba dovesse rifiutare la porta `21` in FTPS sul tuo specifico server, verifica nel pannello Aruba che l'accesso FTP non sia ristretto per indirizzo IP (eventualmente disattiva il filtro IP FTP su Aruba perché i runner GitHub usano IP dinamici).

### 2. Permessi cartelle (`755`) e file (`644`)
- Su Hosting Linux Aruba le cartelle devono avere permessi **`755`** (o `750`) e i file PHP/CSS/JS **`644`**.
- Se dopo il primo deploy `install.php` segnala che `config/`, `data/` o `uploads/` non sono scrivibili, verifica i permessi dal File Manager Aruba o imposta `755` sulle tre cartelle (e clicca eventualmente **Ripristina permessi** dal pannello Aruba → *Strumenti e Impostazioni*).

### 3. Errore PHP (`unexpected '=>'` oppure `must be an instance of mixed`)
Significa che lo spazio web Aruba sta ancora usando **PHP 7.x**, mentre Domo richiede **PHP 8.1+**:
1. Entra in `admin.aruba.it` → **Hosting Linux → Strumenti e Impostazioni → Scegli versione PHP**.
2. Imposta **PHP 8.2** o **PHP 8.3** e salva.
3. Attendi **5–15 minuti** la propagazione su tutti i nodi del bilanciatore Aruba e fai un hard refresh (`Ctrl + Shift + R`) nel browser.
4. Controlla che nel `.htaccess` della root del dominio (se esiste un sito principale sopra la sottocartella di Domo) non ci siano vecchie direttive `AddHandler ... php7`.

### 4. File caricati nella cartella sbagliata (`ARUBA_FTP_DIR`)
- Verifica che `ARUBA_FTP_DIR` inizi con `/` e corrisponda esattamente al nome della cartella che vedi collegandoti via FTP (es. `/www.tuodominio.it/domo/`). Il workflow aggiunge comunque automaticamente lo `/` finale se dimenticato.
- La cartella `ARUBA_FTP_DIR` deve esistere (o avere permessi di creazione nella cartella padre `/www.tuodominio.it/`).

### 5. Cache del browser / Service Worker dopo un aggiornamento
- Quando rilasci modifiche a CSS o JS, il Service Worker (`sw.js`) aggiorna la cache automaticamente al cambio versione; per vedere subito la novità senza attendere il riavvio della PWA premi `Ctrl + Shift + R` su desktop o chiudi e riapri l'app su smartphone.
