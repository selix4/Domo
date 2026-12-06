# Domo — Guida alla Creazione di Temi Personalizzati (`themes/`)

L'interfaccia di **Domo** utilizza un'architettura modulare a temi leggera (stile CMS), basata esclusivamente su **CSS Custom Properties (`--domo-*`)**, **zero dipendenze esterne** e compatibilità totale con la **Content-Security-Policy (`'self'`)**, Desktop (`>= 992px`), Mobile PWA (`< 992px`) e modalità offline.

---

## 1. Come creare un nuovo tema duplicandone uno esistente (passo-passo)

1. Apri la cartella `themes/` del progetto.
2. Duplica una cartella esistente simile al risultato desiderato:
   - Per un tema **chiaro**: duplica `themes/nordic-light/` oppure `themes/warm-terracotta/`.
   - Per un tema **scuro**: duplica `themes/deep-marine/` oppure `themes/forest-botanical/`.
3. Rinomina la nuova cartella usando uno **slug valido** (solo lettere minuscole `a-z`, numeri `0-9` e trattini `-`, da 2 a 50 caratteri), ad esempio:
   ```text
   themes/lavender-mist/
   ├── theme.json
   ├── theme.css
   └── assets/          (opzionale: solo .svg, .png, .woff2)
   ```
4. Aggiorna `slug`, `name`, `description`, `variant` (`light` o `dark`), `preview` e `tokens` in `theme.json`.
5. Personalizza le variabili CSS in `theme.css`.
6. Ricarica **Impostazioni → Aspetto, Temi e Personalizzazione**: Domo rileva automaticamente il nuovo tema nella galleria!

> **Distribuzione / Importazione via `.zip`:** puoi comprimere la cartella del tuo tema in un file `.zip` e importarlo da **Impostazioni → Aspetto → Importa pacchetto tema (.zip)** (riservato agli `admin`).

---

## 2. Struttura esatta di `theme.json`

```json
{
  "slug": "lavender-mist",
  "name": "Lavender Mist",
  "description": "Tema chiaro delicato con accenti lavanda e prugna, ideale su tablet e smartphone.",
  "author": "Il Tuo Nome",
  "version": "1.0.0",
  "variant": "light",
  "preview": {
    "bg_app": "#f5f4f9",
    "bg_sidebar": "#eceaf4",
    "bg_surface": "#ffffff",
    "accent_primary": "#6d4aff",
    "accent_secondary": "#0f766e",
    "text_primary": "#1b182c"
  },
  "tokens": {
    "bg_app": "#f5f4f9",
    "bg_surface": "#ffffff",
    "accent_primary": "#6d4aff",
    "accent_secondary": "#0f766e",
    "radius_card": "14",
    "density": "normal",
    "font_preset": "humanist",
    "card_style": "bordered",
    "sidebar_style": "tinted"
  }
}
```

### Campi obbligatori e opzionali
- `slug` *(obbligatorio)*: deve corrispondere esattamente al nome della cartella (`^[a-z0-9-]{2,50}$`) e non può sovrascrivere i 4 temi core (`nordic-light`, `deep-marine`, `forest-botanical`, `warm-terracotta`).
- `name` *(obbligatorio)*: nome visualizzato nella galleria.
- `variant` *(obbligatorio)*: `"light"` oppure `"dark"` (determina il comportamento dello switch rapido giorno/notte).
- `preview`: i 6 colori esadecimali (`#RRGGBB`) mostrati nella card di anteprima della galleria.
- `tokens`: valori iniziali mostrati nel **Personalizzatore Tema (Customizer)**:
  - `density`: `"compact"` | `"normal"` | `"spacious"`
  - `font_preset`: `"system"` | `"humanist"` | `"editorial"` | `"geometric"`
  - `card_style`: `"bordered"` | `"elevated"` | `"soft"`
  - `sidebar_style`: `"tinted"` | `"solid"` | `"elevated"`

---

## 3. Lista completa delle variabili CSS (`--domo-*`) supportate

Tutti i componenti di Domo (`assets/css/app.css`) leggono queste CSS Custom Properties definite dentro `:root { ... }` in `theme.css`. Per comodità sono supportati anche gli alias brevi standard (`--bg-app`, `--bg-surface`, ecc.).

### Superfici e Layout
| Variabile `--domo-*` | Alias breve | Descrizione | Esempio chiaro | Esempio scuro |
|---|---|---|---|---|
| `--domo-bg-app` | `--bg-app` | Sfondo principale dell'applicazione | `#f3f6f8` | `#081221` |
| `--domo-bg-surface` | `--bg-surface` | Sfondo di card, modali, campi form e bottom-bar | `#ffffff` | `#112038` |
| `--domo-bg-subtle` | — | Sfondo secondario (intestazioni tabella, pillole, hover) | `#edf3f6` | `#162947` |
| `--domo-bg-sidebar` | `--bg-sidebar` | Sfondo della sidebar desktop (e drawer mobile) | `#eaf0f4` | `#0c182b` |
| `--domo-bg-topbar` | — | Sfondo traslucido della topbar sticky | `rgba(255,255,255,0.86)` | `rgba(12,24,43,0.86)` |

### Tipografia e Testi
| Variabile `--domo-*` | Alias breve | Descrizione |
|---|---|---|
| `--domo-text-primary` | `--text-primary` | Colore del testo principale e dei titoli |
| `--domo-text-muted` | `--text-muted` | Testo secondario, didascalie, date e placeholder |
| `--domo-font-heading` | `--font-heading` | Famiglia font per titoli `h1..h4` e valori KPI (solo font locali/di sistema o `.woff2` inclusi nel tema) |
| `--domo-font-body` | `--font-body` | Famiglia font per tutto il corpo interfaccia |
| `--domo-font-size-base` | `--font-size-base` | Dimensione minima del testo base: **mai inferiore a `16px`** (protetto da `max(16px, ...)` per prevenire zoom involontari e garantire leggibilità su smartphone) |

### Accenti e Interazioni
| Variabile `--domo-*` | Alias breve | Descrizione |
|---|---|---|
| `--domo-accent-primary` | `--accent-primary` | Colore principale (bottoni CTA, link, voce attiva, checkbox) |
| `--domo-accent-primary-hover` | — | Stato hover del colore primario |
| `--domo-accent-primary-soft` | — | Sfondo tenue del primario (badge, voce attiva sidebar, `btn-soft`) |
| `--domo-accent-primary-text` | — | Colore del testo sopra `--domo-accent-primary` (`#ffffff` su scuro, `#08151d` su accenti molto chiari) |
| `--domo-accent-secondary` | `--accent-secondary` | Colore di accento secondario (badge secondari, dettagli grafici, pulsanti AI) |
| `--domo-accent-secondary-soft` | — | Sfondo tenue del colore secondario |

### Bordi, Raggi e Ombre
| Variabile `--domo-*` | Alias breve | Descrizione |
|---|---|---|
| `--domo-border-color` | `--border-color` | Bordi standard di card, divisori e tabelle |
| `--domo-border-strong` | — | Bordi di campi input, select e checkbox |
| `--domo-radius-sm` | — | Arrotondamento bottoni, input e righe lista (es. `9px`) |
| `--domo-radius-card` | `--radius-card` | Arrotondamento card e KPI (es. `14px`) |
| `--domo-radius-lg` | — | Arrotondamento modali e card auth (es. `18px`) |
| `--domo-shadow-card` | `--shadow-card` | Ombra standard delle card |
| `--domo-shadow-elevated` | — | Ombra modali, hover KPI e card elevate |

### Stati Semantici (Obbligatori per leggibilità scadenze e urgenze)
| Variabile `--domo-*` | Significato in Domo |
|---|---|
| `--domo-danger` / `--domo-danger-soft` | **Scaduto / In ritardo / Urgente** (rosso) |
| `--domo-warning` / `--domo-warning-soft` | **In scadenza entro 3 gg / Sotto soglia / Offline** (ambra/arancio) |
| `--domo-success` / `--domo-success-soft` | **Regolare / Completato / Attivo** (verde) |
| `--domo-info` / `--domo-info-soft` | **Informativo / Prossimi 7 giorni** (blu/azzurro) |

### Accenti Cromatici per Modulo Domestico (`--mod-*`)
Ogni modulo operativo di Domo dispone di un proprio set di token per colorare in modo coordinato le **card KPI della Dashboard**, le **voci attive della sidebar e bottom-bar**, l'**icona nella topbar** e i **badge di dominio nello Storico Operativo** (`.badge-mod-*`). Per ciascun modulo sono disponibili 5 variabili (`-strong`, `-soft`, `-border`, `-ink` per il colore del simbolo sopra lo sfondo pieno):

| Modulo | Variabile principale | Tinta / Bordo / Contrasto | Palette Light predefinita | Palette Dark consigliata |
|---|---|---|---|---|
| **Lista Spesa** | `--mod-shopping` | `--mod-shopping-strong`, `-soft`, `-border`, `-ink` | Verde salvia / menta (`#4f772d` / `#65a30d`) | Lime luminoso (`#a3e635`, ink scuro `#07190c`) |
| **Dispensa** | `--mod-pantry` | `--mod-pantry-strong`, `-soft`, `-border`, `-ink` | Terracotta / corallo (`#c2410c` / `#ea580c`) | Corallo caldo (`#fb923c`, ink scuro `#220e02`) |
| **Pulizie** | `--mod-cleaning` | `--mod-cleaning-strong`, `-soft`, `-border`, `-ink` | Giallo ocra / ambra (`#d97706` / `#f59e0b`) | Ambra solare (`#fbbf24`, ink scuro `#221602`) |
| **Manutenzioni** | `--mod-maintenance` | `--mod-maintenance-strong`, `-soft`, `-border`, `-ink` | Verde petrolio / abete (`#0f766e` / `#115e59`) | Turchese brillante (`#2dd4bf`, ink scuro `#031d1a`) |
| **Animali Domestici** | `--mod-pets` | `--mod-pets-strong`, `-soft`, `-border`, `-ink` | Prugna / viola caldo (`#7e22ce` / `#86198f`) | Lavanda/viola chiaro (`#d8b4fe`, ink scuro `#1e0836`) |
| **Giardino & Piante** | `--mod-garden` | `--mod-garden-strong`, `-soft`, `-border`, `-ink` | Verde bosco / smeraldo (`#15803d` / `#166534`) | Smeraldo luminoso (`#4ade80`, ink scuro `#041d0f`) |

### Superficie Briefing Domestico (Dashboard AI)
| Variabile `--domo-*` | Descrizione |
|---|---|
| `--domo-briefing-bg` | Gradiente caldo di sfondo del riquadro **Briefing Domestico** |
| `--domo-briefing-border` | Bordo accentato del riquadro **Briefing Domestico** |
| `--domo-briefing-pattern` | Colore della texture botanica/geometrica SVG inline sullo sfondo del briefing |

---

## 4. Esempio pratico di `theme.css` minimale

```css
:root {
    --bg-app: #f5f4f9;
    --bg-surface: #ffffff;
    --bg-sidebar: #eceaf4;
    --text-primary: #1b182c;
    --text-muted: #5d5876;
    --accent-primary: #6d4aff;
    --accent-secondary: #0f766e;
    --border-color: #dcd7ec;
    --radius-card: 14px;
    --shadow-card: 0 3px 12px rgba(27, 24, 44, 0.06);
    --font-heading: "Segoe UI", system-ui, sans-serif;
    --font-body: "Segoe UI", system-ui, sans-serif;

    --domo-bg-app: var(--bg-app);
    --domo-bg-surface: var(--bg-surface);
    --domo-bg-subtle: #efedf8;
    --domo-bg-sidebar: var(--bg-sidebar);
    --domo-bg-topbar: rgba(255, 255, 255, 0.88);
    --domo-text-primary: var(--text-primary);
    --domo-text-muted: var(--text-muted);
    --domo-accent-primary: var(--accent-primary);
    --domo-accent-primary-hover: #5835eb;
    --domo-accent-primary-soft: rgba(109, 74, 255, 0.12);
    --domo-accent-primary-text: #ffffff;
    --domo-accent-secondary: var(--accent-secondary);
    --domo-accent-secondary-soft: rgba(15, 118, 110, 0.12);
    --domo-border-color: var(--border-color);
    --domo-border-strong: #c5bddf;
    --domo-radius-sm: 9px;
    --domo-radius-card: var(--radius-card);
    --domo-radius-lg: 18px;
    --domo-shadow-card: var(--shadow-card);
    --domo-shadow-elevated: 0 14px 32px rgba(27, 24, 44, 0.12);
    --domo-font-heading: var(--font-heading);
    --domo-font-body: var(--font-body);
}
```

### Come includere un font custom locale (`.woff2`) rispettando la CSP
Non usare mai `@import url('https://fonts.googleapis.com/...')` (bloccato dalla CSP e dall'importatore `.zip`). Metti invece i file `.woff2` dentro `themes/<slug>/fonts/` e dichiarali con percorso relativo:

```css
@font-face {
    font-family: "MioFontLocale";
    src: url("./fonts/mio-font.woff2") format("woff2");
    font-weight: 400 700;
    font-display: swap;
}
```

---

## 5. Regole di Accessibilità, Contrasto e Compatibilità Mobile/Desktop

1. **Contrasto minimo WCAG AA:**
   - `--domo-text-primary` su `--domo-bg-surface` e `--domo-bg-app`: rapporto di contrasto **>= 7:1** (minimo 4.5:1).
   - `--domo-text-muted` su `--domo-bg-surface`: almeno **4.5:1** per garantire leggibilità anche al supermercato con riflessi sullo schermo.
   - `--domo-accent-primary-text` su `--domo-accent-primary`: scegli `#ffffff` per accenti scuri/medi, oppure un colore scuro (`#061a24`) se usi accenti molto luminosi (come ciano o giallo/oro).
2. **Stati semantici sempre riconoscibili:** non sostituire rosso (`--domo-danger`) e ambra (`--domo-warning`) con colori simili al primario neutro: gli utenti si affidano a quei colori per individuare a colpo d'occhio prodotti scaduti, pulizie arretrate e stato offline.
3. **Desktop (`>= 992px`) e Mobile PWA (`< 992px`):**
   - **Regola dei `16px` minimi su mobile:** non impostare mai `--font-size-base` sotto `16px` (`1rem`) e non ridurre i campi `<input>`, `<select>` e `<textarea>` sotto `16px` su smartphone (su Safari iOS valori inferiori a `16px` attivano lo zoom automatico indesiderato al tocco).
   - Evita di sovrascrivere le media query strutturali di `.sidebar`, `.app-main`, `.bottom-nav`, `.data-table` (card verticali su `<= 768px`) e `.modal` (bottom-sheet su `< 640px`) in `theme.css`.
   - Mantieni le altezze touch minime dei controlli (`>= 44px–48px` per bottoni, input, spunte lista spesa e voci bottom-bar, con etichette `>= 12px`).
4. **Regole di sicurezza per i pacchetti `.zip` importabili:**
   - Estensioni ammesse: **solo** `.json`, `.css`, `.svg`, `.png`, `.woff2` (max 3 MB, max 30 file).
   - Qualsiasi file `.php`, `.js`, `.html`, `.htaccess`, riferimento URL esterno in CSS o `<script>` / attributo `on*=` dentro un `.svg` causa il rifiuto immediato del pacchetto.
   - L'eventuale file opzionale `layout.php` è consentito solo nei temi core installati manualmente sul server dall'amministratore e non viene mai importato tramite `.zip`.
