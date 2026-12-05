<?php
declare(strict_types=1);

/**
 * Domo - Impostazioni: Aspetto, Galleria Temi, Customizer Live & Import/Export .zip.
 */
?>

<section class="card" id="aspetto-temi">
    <div class="card-header">
        <div>
            <h3>Galleria Temi</h3>
            <p class="muted" style="font-size:0.86rem;">
                Scegli il tema visivo di Domo tra quelli installati in <code>themes/</code> oppure esporta un pacchetto <code>.zip</code>.
            </p>
            <a class="help-link-inline" href="<?= domo_e(domo_url('index.php?page=help#casa-temi')) ?>" target="_blank" rel="noopener noreferrer" style="margin-top:0.25rem;">
                <?= domo_icon('help') ?> Guida ai Temi e al Customizer &#8599;
            </a>
        </div>
        <span class="badge badge-primary" id="activeThemeBadge">Tema attivo</span>
    </div>

    <div class="theme-gallery" id="themeGalleryGrid">
        <p class="muted">Caricamento galleria temi...</p>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h3>Personalizzatore Tema (Customizer Live)</h3>
            <p class="muted" style="font-size:0.84rem;">Le modifiche si riflettono subito in anteprima live; premi "Salva personalizzazioni" per conservarle sul tuo profilo.</p>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" id="btnResetThemeOverrides">Ripristina predefiniti</button>
    </div>

    <form id="themeCustomizerForm" class="stack-md">
        <div class="form-grid">
            <div class="field">
                <label for="cust_accent_primary">Colore primario (accento)</label>
                <input type="color" id="cust_accent_primary" value="#0b6e7c" style="height:42px;padding:0.2rem;">
            </div>
            <div class="field">
                <label for="cust_accent_secondary">Colore secondario</label>
                <input type="color" id="cust_accent_secondary" value="#4f8a70" style="height:42px;padding:0.2rem;">
            </div>
            <div class="field">
                <label for="cust_bg_app">Sfondo pagina</label>
                <input type="color" id="cust_bg_app" value="#f3f6f8" style="height:42px;padding:0.2rem;">
            </div>
            <div class="field">
                <label for="cust_bg_surface">Sfondo card</label>
                <input type="color" id="cust_bg_surface" value="#ffffff" style="height:42px;padding:0.2rem;">
            </div>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="cust_radius">Arrotondamento bordi card (<span id="cust_radius_val">14</span> px)</label>
                <input type="range" id="cust_radius" min="0" max="24" step="1" value="14" style="min-height:auto;padding:0.4rem 0;">
            </div>
            <div class="field">
                <label for="cust_density">Densita spaziature</label>
                <select id="cust_density">
                    <option value="compact">Compatta (piu dati a schermo)</option>
                    <option value="normal" selected>Normale (bilanciata)</option>
                    <option value="spacious">Ariosa (respiro ampio)</option>
                </select>
            </div>
            <div class="field">
                <label for="cust_font">Font locale (zero CDN)</label>
                <select id="cust_font">
                    <option value="system">Sistema (pulito)</option>
                    <option value="humanist">Umanistico (leggibilita alta)</option>
                    <option value="editorial">Editoriale (titoli serif caldi)</option>
                    <option value="geometric">Geometrico (moderno)</option>
                </select>
            </div>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="cust_card_style">Stile card</label>
                <select id="cust_card_style">
                    <option value="bordered">Bordi sottili definiti</option>
                    <option value="elevated">Ombre morbide elevate</option>
                    <option value="soft">Minimal piatto</option>
                </select>
            </div>
            <div class="field">
                <label for="cust_sidebar_style">Stile sidebar desktop</label>
                <select id="cust_sidebar_style">
                    <option value="tinted">Tinta armonizzata del tema</option>
                    <option value="solid">Superficie card solida</option>
                    <option value="elevated">Superficie elevata con ombra</option>
                </select>
            </div>
        </div>

        <div class="toolbar" style="justify-content:flex-end;">
            <button type="submit" class="btn btn-primary">Salva personalizzazioni tema</button>
        </div>
    </form>
</section>

<?php if ($isAdmin): ?>
<section class="card">
    <div class="card-header">
        <div>
            <h3>Importa pacchetto tema custom (<code>.zip</code>)</h3>
            <p class="muted" style="font-size:0.84rem;">
                Ammessi esclusivamente file <code>.json</code>, <code>.css</code>, <code>.svg</code>, <code>.png</code> e <code>.woff2</code> (blocco totale di file <code>.php</code> e CDN esterni). Guida in <code>themes/README_CREARE_TEMI.md</code>.
            </p>
        </div>
        <span class="badge badge-role-admin">Solo Admin</span>
    </div>
    <form id="themeImportZipForm" class="toolbar-group">
        <input type="file" id="themeZipInput" accept=".zip,application/zip" class="input-inline" required>
        <button type="submit" class="btn btn-soft btn-sm" id="btnImportThemeZip">Importa tema .zip</button>
    </form>
</section>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
    const galleryEl = document.getElementById('themeGalleryGrid');
    const activeBadgeEl = document.getElementById('activeThemeBadge');
    const custForm = document.getElementById('themeCustomizerForm');

    const cPrim = document.getElementById('cust_accent_primary');
    const cSec = document.getElementById('cust_accent_secondary');
    const cBg = document.getElementById('cust_bg_app');
    const cSurf = document.getElementById('cust_bg_surface');
    const cRad = document.getElementById('cust_radius');
    const cRadVal = document.getElementById('cust_radius_val');
    const cDens = document.getElementById('cust_density');
    const cFont = document.getElementById('cust_font');
    const cCard = document.getElementById('cust_card_style');
    const cSide = document.getElementById('cust_sidebar_style');

    let themesData = [];
    let currentThemeSlug = '';
    let systemDefaultSlug = '';

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    const fontStacksClient = {
        system: ['system-ui, -apple-system, "Segoe UI", Roboto, sans-serif', 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'],
        humanist: ['"Segoe UI", "Calibri", system-ui, sans-serif', '"Segoe UI", "Calibri", system-ui, sans-serif'],
        editorial: ['Georgia, "Palatino Linotype", serif', '"Segoe UI", system-ui, sans-serif'],
        geometric: ['"Trebuchet MS", "Segoe UI", sans-serif', '"Segoe UI", system-ui, sans-serif'],
    };

    function clearLiveCssVars() {
        [
            '--accent-primary', '--domo-accent-primary', '--domo-accent-primary-hover', '--domo-accent-primary-soft',
            '--accent-secondary', '--domo-accent-secondary', '--bg-app', '--domo-bg-app',
            '--bg-surface', '--domo-bg-surface', '--radius-card', '--domo-radius-card',
            '--domo-radius-sm', '--domo-radius-lg', '--font-heading', '--font-body',
            '--domo-font-heading', '--domo-font-body',
        ].forEach((p) => document.documentElement.style.removeProperty(p));
    }

    function applyLiveCustomizerPreview() {
        const root = document.documentElement;
        root.style.setProperty('--accent-primary', cPrim.value);
        root.style.setProperty('--domo-accent-primary', cPrim.value);
        root.style.setProperty('--domo-accent-primary-hover', cPrim.value);
        root.style.setProperty('--accent-secondary', cSec.value);
        root.style.setProperty('--domo-accent-secondary', cSec.value);
        root.style.setProperty('--bg-app', cBg.value);
        root.style.setProperty('--domo-bg-app', cBg.value);
        root.style.setProperty('--bg-surface', cSurf.value);
        root.style.setProperty('--domo-bg-surface', cSurf.value);

        const r = Number(cRad.value || 14);
        cRadVal.textContent = String(r);
        root.style.setProperty('--radius-card', r + 'px');
        root.style.setProperty('--domo-radius-card', r + 'px');
        root.style.setProperty('--domo-radius-sm', Math.max(4, Math.round(r * 0.65)) + 'px');
        root.style.setProperty('--domo-radius-lg', Math.min(30, r + 4) + 'px');

        const f = fontStacksClient[cFont.value] || fontStacksClient.system;
        root.style.setProperty('--font-heading', f[0]);
        root.style.setProperty('--domo-font-heading', f[0]);
        root.style.setProperty('--font-body', f[1]);
        root.style.setProperty('--domo-font-body', f[1]);

        root.setAttribute('data-density', cDens.value);
        root.setAttribute('data-card-style', cCard.value);
        root.setAttribute('data-sidebar-style', cSide.value);
    }

    function populateCustomizerControls(themeObj, overrides) {
        const tok = (themeObj && themeObj.tokens) || {};
        const prev = (themeObj && themeObj.preview) || {};
        const ov = overrides || {};

        cPrim.value = ov.accent_primary || tok.accent_primary || prev.accent_primary || '#0b6e7c';
        cSec.value = ov.accent_secondary || tok.accent_secondary || prev.accent_secondary || '#4f8a70';
        cBg.value = ov.bg_app || tok.bg_app || prev.bg_app || '#f3f6f8';
        cSurf.value = ov.bg_surface || tok.bg_surface || prev.bg_surface || '#ffffff';
        cRad.value = ov.radius_card != null ? ov.radius_card : (tok.radius_card || 14);
        cRadVal.textContent = String(cRad.value);
        cDens.value = ov.density || tok.density || 'normal';
        cFont.value = ov.font_preset || tok.font_preset || 'system';
        cCard.value = ov.card_style || tok.card_style || 'bordered';
        cSide.value = ov.sidebar_style || tok.sidebar_style || 'tinted';
    }

    function renderThemeGallery() {
        galleryEl.innerHTML = themesData.map((t) => {
            const p = t.preview || {};
            const isAct = t.slug === currentThemeSlug;
            const isSysDef = t.slug === systemDefaultSlug;
            const bgApp = p.bg_app || '#f3f6f8';
            const bgSide = p.bg_sidebar || '#e9f0f4';
            const bgSurf = p.bg_surface || '#ffffff';
            const acc1 = p.accent_primary || '#0b6e7c';
            const acc2 = p.accent_secondary || '#4f8a70';

            return `
                <article class="theme-card${isAct ? ' is-active' : ''}">
                    <div class="theme-preview-box" style="background:${esc(bgApp)};">
                        <div class="theme-preview-side" style="background:${esc(bgSide)};">
                            <span class="theme-preview-bar" style="background:${esc(acc1)};width:85%;"></span>
                            <span class="theme-preview-bar" style="background:${esc(acc2)};opacity:0.55;width:65%;"></span>
                            <span class="theme-preview-bar" style="background:${esc(acc2)};opacity:0.35;width:55%;"></span>
                        </div>
                        <div class="theme-preview-main" style="background:${esc(bgSurf)};">
                            <div class="theme-preview-bar" style="background:${esc(acc1)};width:48%;"></div>
                            <div class="theme-swatches">
                                <span class="theme-swatch" style="background:${esc(acc1)};" title="Primario"></span>
                                <span class="theme-swatch" style="background:${esc(acc2)};" title="Secondario"></span>
                                <span class="theme-swatch" style="background:${esc(bgApp)};" title="Sfondo"></span>
                                <span class="theme-swatch" style="background:${esc(bgSurf)};" title="Card"></span>
                            </div>
                        </div>
                    </div>
                    <div class="theme-card-body">
                        <div class="toolbar">
                            <strong>${esc(t.name)}</strong>
                            <span class="badge ${t.variant === 'dark' ? 'badge-info' : 'badge-warning'}">${t.variant === 'dark' ? 'Scuro' : 'Chiaro'}</span>
                        </div>
                        <p class="muted" style="font-size:0.82rem;">${esc(t.description)}</p>
                        <div style="display:flex;gap:0.35rem;flex-wrap:wrap;">
                            ${isAct ? '<span class="badge badge-success">Attivo</span>' : ''}
                            ${isSysDef ? '<span class="badge badge-primary">Default casa</span>' : ''}
                            <span class="badge badge-neutral">v${esc(t.version)}</span>
                        </div>
                        <div class="theme-card-footer">
                            ${!isAct ? `<button type="button" class="btn btn-primary btn-sm" data-theme-activate="${esc(t.slug)}">Attiva</button>` : ''}
                            ${isAdmin && !isSysDef ? `<button type="button" class="btn btn-ghost btn-sm" data-theme-sysdef="${esc(t.slug)}">Default casa</button>` : ''}
                            <a class="btn btn-ghost btn-sm" href="${esc(Domo.url('api/themes.php?action=export&slug=' + encodeURIComponent(t.slug)))}">Esporta .zip</a>
                            ${isAdmin && !t.is_core ? `<button type="button" class="btn btn-danger btn-sm" data-theme-del="${esc(t.slug)}">Elimina</button>` : ''}
                        </div>
                    </div>
                </article>
            `;
        }).join('');
    }

    async function loadThemesGallery() {
        try {
            const res = await Domo.api('api/themes.php');
            themesData = res.themes || [];
            currentThemeSlug = res.active_slug || 'nordic-light';
            systemDefaultSlug = res.system_default_slug || 'nordic-light';
            if (activeBadgeEl && res.active_theme) {
                activeBadgeEl.textContent = 'Attivo: ' + res.active_theme.name;
            }
            populateCustomizerControls(res.active_theme, res.overrides);
            renderThemeGallery();
        } catch (err) {
            galleryEl.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    galleryEl.addEventListener('click', async (ev) => {
        const actBtn = ev.target.closest('[data-theme-activate]');
        if (actBtn) {
            const slug = actBtn.getAttribute('data-theme-activate');
            try {
                const res = await Domo.api('api/themes.php', {
                    method: 'POST',
                    body: { action: 'activate', slug, keep_overrides: 0 },
                });
                clearLiveCssVars();
                const link = document.getElementById('domoThemeCss');
                if (link) link.setAttribute('href', Domo.url(`themes/${slug}/theme.css?v=${Date.now()}`));
                const custLink = document.getElementById('domoCustomCss');
                if (custLink) custLink.setAttribute('href', Domo.url(`api/themes.php?action=custom_css&v=${Date.now()}`));
                document.documentElement.setAttribute('data-theme-slug', slug);
                if (res.theme) {
                    document.documentElement.setAttribute('data-theme', res.theme.variant || 'light');
                    const tok = res.theme.tokens || {};
                    document.documentElement.setAttribute('data-density', tok.density || 'normal');
                    document.documentElement.setAttribute('data-card-style', tok.card_style || 'bordered');
                    document.documentElement.setAttribute('data-sidebar-style', tok.sidebar_style || 'tinted');
                }
                Domo.toast(`Tema "${res.theme ? res.theme.name : slug}" attivato!`, 'success');
                loadThemesGallery();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }

        const defBtn = ev.target.closest('[data-theme-sysdef]');
        if (defBtn) {
            const slug = defBtn.getAttribute('data-theme-sysdef');
            try {
                await Domo.api('api/themes.php', { method: 'POST', body: { action: 'set_system_default', slug } });
                Domo.toast('Tema predefinito della casa aggiornato!', 'success');
                loadThemesGallery();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
            return;
        }

        const delBtn = ev.target.closest('[data-theme-del]');
        if (delBtn) {
            const slug = delBtn.getAttribute('data-theme-del');
            if (!window.confirm(`Eliminare il tema custom "${slug}"?`)) return;
            try {
                await Domo.api('api/themes.php', { method: 'POST', body: { action: 'delete_theme', slug } });
                Domo.toast('Tema custom eliminato.', 'success');
                loadThemesGallery();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            }
        }
    });

    [cPrim, cSec, cBg, cSurf, cRad, cDens, cFont, cCard, cSide].forEach((el) => {
        if (el) el.addEventListener('input', applyLiveCustomizerPreview);
        if (el) el.addEventListener('change', applyLiveCustomizerPreview);
    });

    custForm.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            await Domo.api('api/themes.php', {
                method: 'POST',
                body: {
                    action: 'save_overrides',
                    slug: currentThemeSlug,
                    overrides: {
                        accent_primary: cPrim.value,
                        accent_secondary: cSec.value,
                        bg_app: cBg.value,
                        bg_surface: cSurf.value,
                        radius_card: Number(cRad.value),
                        density: cDens.value,
                        font_preset: cFont.value,
                        card_style: cCard.value,
                        sidebar_style: cSide.value,
                    },
                },
            });
            const custLink = document.getElementById('domoCustomCss');
            if (custLink) custLink.setAttribute('href', Domo.url(`api/themes.php?action=custom_css&v=${Date.now()}`));
            Domo.toast('Personalizzazioni tema salvate!', 'success');
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    document.getElementById('btnResetThemeOverrides').addEventListener('click', async () => {
        try {
            await Domo.api('api/themes.php', { method: 'POST', body: { action: 'reset_overrides' } });
            clearLiveCssVars();
            const custLink = document.getElementById('domoCustomCss');
            if (custLink) custLink.setAttribute('href', Domo.url(`api/themes.php?action=custom_css&v=${Date.now()}`));
            Domo.toast('Predefiniti del tema ripristinati.', 'info');
            loadThemesGallery();
        } catch (err) {
            Domo.toast(err.message, 'danger');
        }
    });

    const zipForm = document.getElementById('themeImportZipForm');
    if (zipForm) {
        zipForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fileInp = document.getElementById('themeZipInput');
            if (!fileInp.files || !fileInp.files[0]) return;
            const fd = new FormData();
            fd.append('action', 'import_zip');
            fd.append('theme_zip', fileInp.files[0]);
            const btn = document.getElementById('btnImportThemeZip');
            btn.disabled = true;
            try {
                const res = await Domo.api('api/themes.php', { method: 'POST', body: fd });
                zipForm.reset();
                Domo.toast(`Tema "${res.name}" (${res.slug}) importato!`, 'success');
                loadThemesGallery();
            } catch (err) {
                Domo.toast(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });
    }

    loadThemesGallery();
});
</script>
