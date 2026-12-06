/**
 * Domo - Componente Riutilizzabile Avatar (Animali Domestici & Utenti).
 *
 * Espone window.DomoAvatar:
 * - renderAvatar(entity, options) : genera l'HTML uniforme per foto caricata, preset SVG o iniziali + badge numerico opzionale.
 * - createPicker(container, cfg)  : selettore interattivo 1-clic per galleria preset + upload foto con ritaglio circolare canvas.
 * - defaultPetPreset(species, br) : abbina automaticamente la specie/razza al preset dedicato.
 *
 * Zero dipendenze esterne, 100% compatibile CSP 'self' e Mobile PWA.
 */
(function () {
    'use strict';

    const PET_PRESETS = {
        dog_golden: {
            label: 'Cane Golden',
            bg: '#fef3c7',
            fg: '#b45309',
            svg: '<ellipse cx="16" cy="31" rx="7" ry="12" transform="rotate(14 16 31)" fill="#c98434"/><ellipse cx="48" cy="31" rx="7" ry="12" transform="rotate(-14 48 31)" fill="#c98434"/><circle cx="32" cy="34" r="16" fill="#eab354"/><ellipse cx="32" cy="40" rx="9" ry="7" fill="#fde68a"/><circle cx="25.5" cy="31" r="2.3" fill="#291d12"/><circle cx="38.5" cy="31" r="2.3" fill="#291d12"/><ellipse cx="32" cy="37" rx="4" ry="2.8" fill="#3b2616"/><path d="M28 42c1.5 2 6.5 2 8 0" stroke="#5c3a21" stroke-width="1.8" stroke-linecap="round" fill="none"/><path d="M30 43.2c0 2.5 4 2.5 4 0" fill="#fb7185"/>',
        },
        dog_shepherd: {
            label: 'Cane Pastore',
            bg: '#ffedd5',
            fg: '#9a3412',
            svg: '<path d="M17 28 19 10l10 12Z" fill="#573926"/><path d="M47 28 45 10l-10 12Z" fill="#573926"/><path d="M20 25 21 15l6 7Z" fill="#d99a6c"/><path d="M44 25 43 15l-6 7Z" fill="#d99a6c"/><circle cx="32" cy="35" r="15.5" fill="#c68642"/><path d="M21 31c2-7 20-7 22 0 1 6-3 15-11 15s-12-9-11-15Z" fill="#3f2b1d" opacity="0.22"/><ellipse cx="32" cy="41" rx="8.5" ry="6.5" fill="#3b271a"/><circle cx="26" cy="32" r="2.2" fill="#1c140d"/><circle cx="38" cy="32" r="2.2" fill="#1c140d"/><ellipse cx="32" cy="38" rx="3.8" ry="2.5" fill="#111827"/><path d="M28.5 43c1.5 1.8 5.5 1.8 7 0" stroke="#f3d5b5" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        },
        dog_pug: {
            label: 'Cane Piccolo',
            bg: '#f5ebe0',
            fg: '#7c2d12',
            svg: '<path d="M13 24c1-6 7-8 11-5l-4 11c-4 1-7-2-7-6Z" fill="#3e2c23"/><path d="M51 24c-1-6-7-8-11-5l4 11c4 1 7-2 7-6Z" fill="#3e2c23"/><ellipse cx="32" cy="35" rx="16.5" ry="14.5" fill="#e6ccb2"/><ellipse cx="32" cy="39" rx="9.5" ry="7.2" fill="#4a372d"/><circle cx="24.5" cy="32" r="3" fill="#1f1611"/><circle cx="39.5" cy="32" r="3" fill="#1f1611"/><circle cx="23.7" cy="31" r="1" fill="#ffffff"/><circle cx="38.7" cy="31" r="1" fill="#ffffff"/><ellipse cx="32" cy="37" rx="3.6" ry="2.4" fill="#111827"/><path d="M28 41.5c1.5 1.6 6.5 1.6 8 0" stroke="#d6ccc2" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        },
        cat_tabby: {
            label: 'Gatto Tigrato',
            bg: '#ffedd5',
            fg: '#c2410c',
            svg: '<path d="M16 30 15 13l12 9Z" fill="#ea7c33"/><path d="M48 30 49 13l-12 9Z" fill="#ea7c33"/><path d="M18 26 17.5 17l7 5.5Z" fill="#fbcfe8"/><path d="M46 26 46.5 17l-7 5.5Z" fill="#fbcfe8"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#f59e42"/><path d="M29 22v5M32 21.5v6M35 22v5" stroke="#b45309" stroke-width="2" stroke-linecap="round"/><circle cx="25.5" cy="34" r="2.4" fill="#1f2937"/><circle cx="38.5" cy="34" r="2.4" fill="#1f2937"/><path d="M30 38.5h4l-2 2.4Z" fill="#f472b6"/><path d="M28 42.5c1.5 1.4 3 1.2 4-.3 1 1.5 2.5 1.7 4 .3" stroke="#7c2d12" stroke-width="1.6" stroke-linecap="round" fill="none"/><path d="M13 37h7M14 41h6M44 37h7M44 41h6" stroke="#9a3412" stroke-width="1.5" stroke-linecap="round"/>',
        },
        cat_black: {
            label: 'Gatto Nero',
            bg: '#ede9fe',
            fg: '#6d28d9',
            svg: '<path d="M16 30 15 13l12 9Z" fill="#27272a"/><path d="M48 30 49 13l-12 9Z" fill="#27272a"/><path d="M18 26 17.5 17l7 5.5Z" fill="#a78bfa"/><path d="M46 26 46.5 17l-7 5.5Z" fill="#a78bfa"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#27272a"/><ellipse cx="25.5" cy="34" rx="3.2" ry="2.8" fill="#facc15"/><ellipse cx="38.5" cy="34" rx="3.2" ry="2.8" fill="#facc15"/><ellipse cx="25.5" cy="34" rx="1.2" ry="2.4" fill="#18181b"/><ellipse cx="38.5" cy="34" rx="1.2" ry="2.4" fill="#18181b"/><path d="M30 38.5h4l-2 2.2Z" fill="#f472b6"/><path d="M13 37h7M14 41h6M44 37h7M44 41h6" stroke="#71717a" stroke-width="1.5" stroke-linecap="round"/>',
        },
        cat_siamese: {
            label: 'Gatto Siamese',
            bg: '#e0f2fe',
            fg: '#0369a1',
            svg: '<path d="M16 30 15 13l12 9Z" fill="#5c4033"/><path d="M48 30 49 13l-12 9Z" fill="#5c4033"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#f5ebe0"/><ellipse cx="32" cy="37" rx="10.5" ry="8" fill="#6b4f3f"/><circle cx="26" cy="34.5" r="2.6" fill="#38bdf8"/><circle cx="38" cy="34.5" r="2.6" fill="#38bdf8"/><circle cx="26" cy="34.5" r="1.2" fill="#0f172a"/><circle cx="38" cy="34.5" r="1.2" fill="#0f172a"/><path d="M30.2 38.5h3.6l-1.8 2Z" fill="#3b2618"/><path d="M14 37h6M15 41h5M44 37h6M44 41h5" stroke="#8d6e63" stroke-width="1.4" stroke-linecap="round"/>',
        },
        rabbit_white: {
            label: 'Coniglio Bianco',
            bg: '#fce7f3',
            fg: '#be185d',
            svg: '<ellipse cx="24" cy="18" rx="4.8" ry="12" transform="rotate(-8 24 18)" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><ellipse cx="40" cy="18" rx="4.8" ry="12" transform="rotate(8 40 18)" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><ellipse cx="24" cy="19" rx="2.3" ry="8" transform="rotate(-8 24 19)" fill="#f9a8d4"/><ellipse cx="40" cy="19" rx="2.3" ry="8" transform="rotate(8 40 19)" fill="#f9a8d4"/><ellipse cx="32" cy="39" rx="15.5" ry="13" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><circle cx="26" cy="37" r="2.2" fill="#1f2937"/><circle cx="38" cy="37" r="2.2" fill="#1f2937"/><ellipse cx="22" cy="41.5" rx="3" ry="1.8" fill="#fbcfe8"/><ellipse cx="42" cy="41.5" rx="3" ry="1.8" fill="#fbcfe8"/><ellipse cx="32" cy="40.5" rx="2.6" ry="1.8" fill="#f472b6"/><path d="M29.5 44c1.2 1.2 2 1 2.5-.4.5 1.4 1.3 1.6 2.5.4" stroke="#9d174d" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        },
        rabbit_lop: {
            label: 'Coniglio Ariete',
            bg: '#f5ebe0',
            fg: '#92400e',
            svg: '<ellipse cx="14.5" cy="38" rx="5.5" ry="12" transform="rotate(14 14.5 38)" fill="#b08968"/><ellipse cx="49.5" cy="38" rx="5.5" ry="12" transform="rotate(-14 49.5 38)" fill="#b08968"/><ellipse cx="32" cy="36" rx="15.5" ry="13.5" fill="#d4a373"/><ellipse cx="32" cy="42" rx="7.5" ry="5.2" fill="#faedcd"/><circle cx="26" cy="34" r="2.3" fill="#1f2937"/><circle cx="38" cy="34" r="2.3" fill="#1f2937"/><ellipse cx="32" cy="39.5" rx="2.7" ry="1.9" fill="#d97757"/><path d="M29.5 43c1.2 1.1 2 1 2.5-.3.5 1.3 1.3 1.4 2.5.3" stroke="#7f5539" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        },
        bird_parrot: {
            label: 'Pappagallo',
            bg: '#dcfce7',
            fg: '#15803d',
            svg: '<path d="M26 14c4-4 10-3 12 2-3-1-6 0-8 2-2-2-3-3-4-4Z" fill="#ef4444"/><ellipse cx="32" cy="35" rx="15" ry="16" fill="#22c55e"/><ellipse cx="32" cy="34" rx="10" ry="8" fill="#fef9c3"/><circle cx="26" cy="32" r="2.3" fill="#111827"/><circle cx="38" cy="32" r="2.3" fill="#111827"/><path d="M28 36c2-2 6-2 8 0-1 4-2.5 7-4 8-1.5-1-3-4-4-8Z" fill="#f59e0b"/><path d="M18 40c2-5 5-6 6-3-1 5-3 9-6 10Z" fill="#0ea5e9"/><path d="M46 40c-2-5-5-6-6-3 1 5 3 9 6 10Z" fill="#0ea5e9"/>',
        },
        hamster: {
            label: 'Criceto',
            bg: '#fef3c7',
            fg: '#b45309',
            svg: '<circle cx="19" cy="21" r="6" fill="#d9985f"/><circle cx="45" cy="21" r="6" fill="#d9985f"/><circle cx="19" cy="21" r="3.2" fill="#fbcfe8"/><circle cx="45" cy="21" r="3.2" fill="#fbcfe8"/><ellipse cx="32" cy="36" rx="17" ry="14.5" fill="#e6aa68"/><ellipse cx="22" cy="40" rx="6.5" ry="5.5" fill="#fff7ed"/><ellipse cx="42" cy="40" rx="6.5" ry="5.5" fill="#fff7ed"/><circle cx="25.5" cy="33" r="2.3" fill="#1f2937"/><circle cx="38.5" cy="33" r="2.3" fill="#1f2937"/><ellipse cx="32" cy="37.5" rx="2.4" ry="1.8" fill="#fb7185"/><path d="M29.5 41c1.2 1.2 2 1 2.5-.3.5 1.3 1.3 1.5 2.5.3" stroke="#92400e" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        },
        turtle: {
            label: 'Tartaruga',
            bg: '#d1fae5',
            fg: '#047857',
            svg: '<ellipse cx="32" cy="41" rx="16" ry="10" fill="#15803d"/><path d="M20 38c3-7 21-7 24 0" fill="#16a34a"/><path d="M26 35h12l3 5-3 4H26l-3-4 3-5Z" fill="#22c55e" stroke="#14532d" stroke-width="1.4"/><circle cx="32" cy="22" r="8" fill="#65a30d"/><circle cx="29" cy="21" r="1.7" fill="#111827"/><circle cx="35" cy="21" r="1.7" fill="#111827"/><path d="M29.5 25c1.5 1.2 3.5 1.2 5 0" stroke="#14532d" stroke-width="1.5" stroke-linecap="round" fill="none"/><circle cx="19" cy="48" r="3.5" fill="#65a30d"/><circle cx="45" cy="48" r="3.5" fill="#65a30d"/>',
        },
        fish: {
            label: 'Pesce',
            bg: '#cffafe',
            fg: '#0e7490',
            svg: '<path d="M44 33 54 22v22L44 33Z" fill="#f97316"/><ellipse cx="30" cy="33" rx="16" ry="11" fill="#fb923c"/><path d="M26 22.5c2 4 2 17 0 21M35 23.5c2 4 2 15 0 19" stroke="#ffffff" stroke-width="3" stroke-linecap="round"/><circle cx="21" cy="31" r="2.6" fill="#ffffff"/><circle cx="20.5" cy="31" r="1.4" fill="#0f172a"/><circle cx="12" cy="22" r="2" fill="#38bdf8"/><circle cx="16" cy="17" r="1.4" fill="#38bdf8"/>',
        },
    };

    const USER_PRESETS = {
        initials: { label: 'Iniziali', bg: '#0f766e', fg: '#ffffff', svg: '' },
        user_smile: {
            label: 'Classico',
            bg: '#d9f3ef',
            fg: '#0f766e',
            svg: '<circle cx="32" cy="24" r="11" fill="#f7c8a0"/><path d="M14 54c2-11 9-16 18-16s16 5 18 16" fill="#0f766e"/><path d="M21 22c1-7 6-11 11-11s10 4 11 11c-3-3-7-4-11-4s-8 1-11 4Z" fill="#4a3728"/><circle cx="28" cy="24" r="1.5" fill="#261d17"/><circle cx="36" cy="24" r="1.5" fill="#261d17"/><path d="M28 29c2 2 6 2 8 0" stroke="#9a5233" stroke-width="1.8" stroke-linecap="round" fill="none"/>',
        },
        user_glasses: {
            label: 'Occhiali',
            bg: '#dbeafe',
            fg: '#1d4ed8',
            svg: '<circle cx="32" cy="24" r="11" fill="#f5c6a5"/><path d="M14 54c2-11 9-16 18-16s16 5 18 16" fill="#2563eb"/><path d="M21 21c1-7 6-11 11-11s10 4 11 11c-4-2-7-3-11-3s-7 1-11 3Z" fill="#334155"/><rect x="23" y="21.5" width="7.5" height="5" rx="2" fill="none" stroke="#1e293b" stroke-width="1.8"/><rect x="33.5" y="21.5" width="7.5" height="5" rx="2" fill="none" stroke="#1e293b" stroke-width="1.8"/><line x1="30.5" y1="24" x2="33.5" y2="24" stroke="#1e293b" stroke-width="1.8"/><path d="M29 29.5c1.8 1.5 4.2 1.5 6 0" stroke="#9a5233" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        },
        user_chef: {
            label: 'Chef',
            bg: '#ffedd5',
            fg: '#c2410c',
            svg: '<path d="M20 21c-3-1-4-5-1-7 2-2 5-1 6 0 2-3 12-3 14 0 1-1 4-2 6 0 3 2 2 6-1 7v3H20v-3Z" fill="#ffffff" stroke="#c2410c" stroke-width="1.8"/><circle cx="32" cy="31" r="9.5" fill="#f7c8a0"/><path d="M16 54c2-9 8-13 16-13s14 4 16 13" fill="#ea580c"/><circle cx="28.5" cy="30.5" r="1.4" fill="#261d17"/><circle cx="35.5" cy="30.5" r="1.4" fill="#261d17"/><path d="M29 35c1.8 1.4 4.2 1.4 6 0" stroke="#9a5233" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        },
        user_garden: {
            label: 'Pollice verde',
            bg: '#dcfce7',
            fg: '#15803d',
            svg: '<path d="M32 50V29" stroke="#15803d" stroke-width="3.2" stroke-linecap="round"/><path d="M32 32C20 32 14 23 16 14c9-1 16 6 16 18Z" fill="#22c55e"/><path d="M32 36c12 0 18-9 16-18-9-1-16 6-16 18Z" fill="#15803d"/><ellipse cx="32" cy="51" rx="13" ry="4" fill="#92400e"/>',
        },
        user_home: {
            label: 'Casa',
            bg: '#fef3c7',
            fg: '#b45309',
            svg: '<path d="M13 31 32 15l19 16" fill="none" stroke="#c2410c" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M18 30v19a2 2 0 0 0 2 2h24a2 2 0 0 0 2-2V30" fill="#f59e0b"/><rect x="27" y="37" width="10" height="14" rx="2" fill="#fffbeb"/><circle cx="34.5" cy="44" r="1.3" fill="#b45309"/>',
        },
        user_heart: {
            label: 'Famiglia',
            bg: '#fce7f3',
            fg: '#be185d',
            svg: '<path d="M32 50S14 39 14 26a10 10 0 0 1 18-6 10 10 0 0 1 18 6c0 13-18 24-18 24Z" fill="#ec4899"/><path d="M24 22a4 4 0 0 1 5-1" stroke="#fbcfe8" stroke-width="2.4" stroke-linecap="round" fill="none"/>',
        },
        user_star: {
            label: 'Stella',
            bg: '#f3e8ff',
            fg: '#7e22ce',
            svg: '<path d="M32 12l5.6 11.4 12.6 1.8-9.1 8.9 2.2 12.5L32 40.7 20.7 46.6l2.2-12.5-9.1-8.9 12.6-1.8L32 12Z" fill="#9333ea" stroke="#7e22ce" stroke-width="1.5" stroke-linejoin="round"/>',
        },
    };

    const USER_COLORS = ['#0f766e', '#c2410c', '#2563eb', '#7e22ce', '#15803d', '#d97706', '#be185d'];

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function initials(name) {
        const clean = String(name || '').trim();
        if (!clean) return 'U';
        const parts = clean.split(/\s+/);
        if (parts.length >= 2) {
            return (parts[0][0] + parts[1][0]).toUpperCase();
        }
        return clean.slice(0, 2).toUpperCase();
    }

    function defaultPetPreset(species, breed) {
        const hay = `${species || ''} ${breed || ''}`.toLowerCase();
        if (hay.includes('gatto') || hay.includes('gatta') || hay.includes('micio') || hay.includes('cat')) {
            if (hay.includes('nero') || hay.includes('nera') || hay.includes('black')) return 'cat_black';
            if (hay.includes('siamese') || hay.includes('ragdoll') || hay.includes('birman')) return 'cat_siamese';
            return 'cat_tabby';
        }
        if (hay.includes('conigl') || hay.includes('rabbit') || hay.includes('bunny') || hay.includes('lepre')) {
            if (hay.includes('ariete') || hay.includes('lop') || hay.includes('marrone')) return 'rabbit_lop';
            return 'rabbit_white';
        }
        if (hay.includes('pappag') || hay.includes('canarin') || hay.includes('uccell') || hay.includes('cocorit') || hay.includes('bird')) {
            return 'bird_parrot';
        }
        if (hay.includes('cricet') || hay.includes('cavia') || hay.includes('porcellin') || hay.includes('furett') || hay.includes('hamster') || hay.includes('roditor')) {
            return 'hamster';
        }
        if (hay.includes('tartarug') || hay.includes('geco') || hay.includes('iguan') || hay.includes('rettil') || hay.includes('turtle')) {
            return 'turtle';
        }
        if (hay.includes('pesc') || hay.includes('acquar') || hay.includes('betta') || hay.includes('fish')) {
            return 'fish';
        }
        if (hay.includes('pastore') || hay.includes('husky') || hay.includes('akita') || hay.includes('corgi') || hay.includes('border')) {
            return 'dog_shepherd';
        }
        if (hay.includes('carlino') || hay.includes('pug') || hay.includes('bulldog') || hay.includes('chihuahua') || hay.includes('barbon') || hay.includes('maltes') || hay.includes('bassott')) {
            return 'dog_pug';
        }
        return 'dog_golden';
    }

    function renderAvatar(entity, options = {}) {
        const e = entity || {};
        const type = options.type || (e.species != null ? 'pet' : 'user');
        const size = ['xs', 'sm', 'md', 'lg', 'xl'].includes(options.size) ? options.size : 'md';
        const extraClass = options.class ? ' ' + options.class : '';
        const badgeCount = Math.max(0, Number(options.badge_count || 0));
        const badgeTitle = options.badge_title || '';
        const label = e.name || e.display_name || e.username || (type === 'pet' ? 'Animale' : 'Utente');

        const presets = type === 'pet' ? PET_PRESETS : USER_PRESETS;
        let inner = '';
        let style = '';

        if (e.avatar_type === 'upload' && e.avatar_url) {
            inner = `<img class="domo-avatar-img" src="${esc(e.avatar_url)}" alt="${esc(label)}" loading="lazy">`;
        } else if (type === 'pet' || (e.avatar_type === 'preset' && e.avatar_value && presets[e.avatar_value] && e.avatar_value !== 'initials')) {
            const key = e.avatar_value && presets[e.avatar_value]
                ? e.avatar_value
                : (type === 'pet' ? defaultPetPreset(e.species, e.breed) : 'user_smile');
            const p = presets[key] || Object.values(presets)[0];
            const bg = e.avatar_color || p.bg || '#f3e8ff';
            style = ` style="background:${esc(bg)};color:${esc(p.fg || '#7e22ce')};"`;
            inner = `<svg class="domo-avatar-svg" viewBox="0 0 64 64" role="img" aria-label="${esc(label)}">${p.svg}</svg>`;
        } else {
            const bg = e.avatar_color || 'var(--domo-accent-primary-soft)';
            const fg = e.avatar_color ? '#ffffff' : 'var(--domo-accent-primary)';
            style = ` style="background:${esc(bg)};color:${esc(fg)};"`;
            inner = `<span class="domo-avatar-initials" aria-label="${esc(label)}">${esc(initials(label))}</span>`;
        }

        let badgeHtml = '';
        if (badgeCount > 0) {
            const bText = badgeCount > 99 ? '99+' : String(badgeCount);
            const titleAttr = badgeTitle ? ` title="${esc(badgeTitle)}"` : '';
            badgeHtml = `<span class="domo-avatar-badge"${titleAttr} aria-label="${esc(bText + ' attivita da fare')}">${esc(bText)}</span>`;
        }

        return `<span class="domo-avatar domo-avatar-${size} domo-avatar-${type}${extraClass}"${style}>${inner}${badgeHtml}</span>`;
    }

    /**
     * Crea un Avatar Picker riutilizzabile (Icone preset + Upload foto con ritaglio circolare canvas).
     *
     * @param {HTMLElement} container
     * @param {{ type: 'pet'|'user', autoSaveId?: number, onSaved?: (payload: object) => void }} cfg
     */
    function createPicker(container, cfg) {
        if (!container) return null;
        const type = cfg.type === 'pet' ? 'pet' : 'user';
        const presets = type === 'pet' ? PET_PRESETS : USER_PRESETS;
        const autoSaveId = Number(cfg.autoSaveId || 0);
        const onSaved = typeof cfg.onSaved === 'function' ? cfg.onSaved : null;

        let state = {
            entityId: autoSaveId,
            label: type === 'pet' ? 'Animale' : 'Utente',
            species: '',
            breed: '',
            avatar_type: type === 'pet' ? 'preset' : 'initials',
            avatar_value: type === 'pet' ? 'dog_golden' : 'initials',
            avatar_color: '',
            avatar_url: null,
            manualPresetPicked: false,
            dirty: false,
            mode: 'preset', // 'preset' | 'upload'
            cropImg: null,
            zoom: 1,
            offsetX: 0,
            offsetY: 0,
            hasPendingFile: false,
            removeExistingPhoto: false,
        };

        const uid = 'ap_' + Math.random().toString(36).slice(2, 8);

        container.innerHTML = `
            <div class="avatar-picker">
                <div class="avatar-picker-top">
                    <div class="avatar-picker-preview" id="${uid}_preview"></div>
                    <div class="stack-sm" style="flex:1;min-width:180px;">
                        <strong style="font-size:0.88rem;">Avatar ${type === 'pet' ? 'animale' : 'profilo'}</strong>
                        <div class="pill-bar">
                            <button type="button" class="pill is-active" data-ap-mode="preset">Icone preset</button>
                            <button type="button" class="pill" data-ap-mode="upload">Carica foto</button>
                        </div>
                        <div class="toolbar-group" style="gap:0.4rem;">
                            <button type="button" class="btn btn-ghost btn-sm" id="${uid}_removePhoto" hidden>Rimuovi foto</button>
                        </div>
                    </div>
                </div>

                <div id="${uid}_presetPane" class="stack-sm">
                    <div class="avatar-preset-grid" id="${uid}_presetGrid"></div>
                    ${type === 'user' ? `
                        <div class="toolbar-group" id="${uid}_colorRow" style="gap:0.45rem;align-items:center;">
                            <small class="muted">Colore iniziali:</small>
                            ${USER_COLORS.map((hex) => `<button type="button" class="avatar-color-dot" data-ap-color="${hex}" style="background:${hex};" aria-label="Colore ${hex}"></button>`).join('')}
                        </div>
                    ` : ''}
                </div>

                <div id="${uid}_uploadPane" class="stack-sm" hidden>
                    <input type="file" id="${uid}_file" accept="image/jpeg,image/png,image/webp">
                    <small class="muted">JPG, PNG o WEBP (max 3 MB). Trascina l'immagine o regola lo zoom per centrare il ritaglio circolare.</small>
                    <div id="${uid}_cropWrap" class="avatar-crop-wrap" hidden>
                        <div class="avatar-crop-stage">
                            <canvas id="${uid}_canvas" width="220" height="220"></canvas>
                            <div class="avatar-crop-ring" aria-hidden="true"></div>
                        </div>
                        <div class="field" style="width:220px;">
                            <label for="${uid}_zoom" style="font-size:0.78rem;">Zoom ritaglio</label>
                            <input type="range" id="${uid}_zoom" min="1" max="3" step="0.05" value="1">
                        </div>
                    </div>
                </div>
            </div>
        `;

        const previewEl = document.getElementById(`${uid}_preview`);
        const presetPane = document.getElementById(`${uid}_presetPane`);
        const uploadPane = document.getElementById(`${uid}_uploadPane`);
        const presetGrid = document.getElementById(`${uid}_presetGrid`);
        const colorRow = document.getElementById(`${uid}_colorRow`);
        const fileInput = document.getElementById(`${uid}_file`);
        const cropWrap = document.getElementById(`${uid}_cropWrap`);
        const canvas = document.getElementById(`${uid}_canvas`);
        const zoomInput = document.getElementById(`${uid}_zoom`);
        const removeBtn = document.getElementById(`${uid}_removePhoto`);
        const ctx = canvas ? canvas.getContext('2d') : null;

        function renderPreview() {
            if (state.hasPendingFile && state.cropImg && canvas) {
                const dataUrl = canvas.toDataURL('image/png');
                previewEl.innerHTML = renderAvatar({
                    name: state.label,
                    display_name: state.label,
                    avatar_type: 'upload',
                    avatar_url: dataUrl,
                }, { type, size: 'xl' });
            } else {
                previewEl.innerHTML = renderAvatar({
                    name: state.label,
                    display_name: state.label,
                    species: state.species,
                    breed: state.breed,
                    avatar_type: state.avatar_type,
                    avatar_value: state.avatar_value,
                    avatar_color: state.avatar_color,
                    avatar_url: state.removeExistingPhoto ? null : state.avatar_url,
                }, { type, size: 'xl' });
            }

            if (removeBtn) {
                const showingPhoto = state.hasPendingFile || (!state.removeExistingPhoto && state.avatar_type === 'upload' && state.avatar_url);
                removeBtn.hidden = !showingPhoto;
            }
            if (colorRow) {
                colorRow.hidden = !(state.avatar_type === 'initials' || state.avatar_value === 'initials');
                colorRow.querySelectorAll('[data-ap-color]').forEach((dot) => {
                    dot.classList.toggle('is-selected', dot.getAttribute('data-ap-color') === state.avatar_color);
                });
            }
        }

        function renderPresets() {
            presetGrid.innerHTML = Object.entries(presets).map(([key, p]) => {
                const isSelected = !state.hasPendingFile
                    && (state.avatar_type !== 'upload' || state.removeExistingPhoto)
                    && state.avatar_value === key;
                const miniAvatar = renderAvatar({
                    name: state.label,
                    display_name: state.label,
                    avatar_type: key === 'initials' ? 'initials' : 'preset',
                    avatar_value: key,
                    avatar_color: key === 'initials' ? (state.avatar_color || '#0f766e') : '',
                }, { type, size: 'sm' });
                return `
                    <button type="button" class="avatar-preset-btn${isSelected ? ' is-selected' : ''}" data-ap-preset="${esc(key)}" title="${esc(p.label)}">
                        ${miniAvatar}
                        <span>${esc(p.label)}</span>
                    </button>
                `;
            }).join('');
        }

        function setMode(mode) {
            state.mode = mode === 'upload' ? 'upload' : 'preset';
            container.querySelectorAll('[data-ap-mode]').forEach((b) => {
                b.classList.toggle('is-active', b.getAttribute('data-ap-mode') === state.mode);
            });
            presetPane.hidden = state.mode !== 'preset';
            uploadPane.hidden = state.mode !== 'upload';
        }

        function drawCrop() {
            if (!ctx || !canvas || !state.cropImg) return;
            const size = canvas.width;
            const img = state.cropImg;
            const baseScale = Math.max(size / img.width, size / img.height);
            const scale = baseScale * state.zoom;
            const drawW = img.width * scale;
            const drawH = img.height * scale;

            const maxX = Math.max(0, (drawW - size) / 2);
            const maxY = Math.max(0, (drawH - size) / 2);
            state.offsetX = Math.max(-maxX, Math.min(maxX, state.offsetX));
            state.offsetY = Math.max(-maxY, Math.min(maxY, state.offsetY));

            const x = (size - drawW) / 2 + state.offsetX;
            const y = (size - drawH) / 2 + state.offsetY;

            ctx.clearRect(0, 0, size, size);
            ctx.drawImage(img, x, y, drawW, drawH);
            renderPreview();
        }

        function exportCroppedBlob() {
            return new Promise((resolve) => {
                if (!state.cropImg) {
                    resolve(null);
                    return;
                }
                const out = document.createElement('canvas');
                out.width = 384;
                out.height = 384;
                const octx = out.getContext('2d');
                const img = state.cropImg;
                const ratio = 384 / canvas.width;
                const baseScale = Math.max(canvas.width / img.width, canvas.height / img.height);
                const scale = baseScale * state.zoom * ratio;
                const drawW = img.width * scale;
                const drawH = img.height * scale;
                const x = (384 - drawW) / 2 + state.offsetX * ratio;
                const y = (384 - drawH) / 2 + state.offsetY * ratio;

                octx.clearRect(0, 0, 384, 384);
                octx.drawImage(img, x, y, drawW, drawH);
                out.toBlob((blob) => resolve(blob), 'image/webp', 0.88);
            });
        }

        // Drag pan su canvas (mouse + touch)
        let dragging = false;
        let lastX = 0;
        let lastY = 0;
        if (canvas) {
            canvas.addEventListener('pointerdown', (ev) => {
                if (!state.cropImg) return;
                dragging = true;
                lastX = ev.clientX;
                lastY = ev.clientY;
                canvas.setPointerCapture(ev.pointerId);
            });
            canvas.addEventListener('pointermove', (ev) => {
                if (!dragging) return;
                state.offsetX += ev.clientX - lastX;
                state.offsetY += ev.clientY - lastY;
                lastX = ev.clientX;
                lastY = ev.clientY;
                drawCrop();
            });
            const endDrag = () => { dragging = false; };
            canvas.addEventListener('pointerup', endDrag);
            canvas.addEventListener('pointercancel', endDrag);
        }

        if (zoomInput) {
            zoomInput.addEventListener('input', () => {
                state.zoom = Number(zoomInput.value || 1);
                drawCrop();
            });
        }

        if (fileInput) {
            fileInput.addEventListener('change', () => {
                const f = fileInput.files && fileInput.files[0];
                if (!f) return;
                if (f.size > 3 * 1024 * 1024) {
                    Domo.toast('L\'immagine supera i 3 MB consentiti.', 'warning');
                    fileInput.value = '';
                    return;
                }
                const reader = new FileReader();
                reader.onload = () => {
                    const img = new Image();
                    img.onload = () => {
                        state.cropImg = img;
                        state.zoom = 1;
                        state.offsetX = 0;
                        state.offsetY = 0;
                        state.hasPendingFile = true;
                        state.removeExistingPhoto = false;
                        if (zoomInput) zoomInput.value = '1';
                        cropWrap.hidden = false;
                        drawCrop();
                        renderPresets();
                    };
                    img.onerror = () => {
                        Domo.toast('File immagine non leggibile.', 'danger');
                    };
                    img.src = String(reader.result || '');
                };
                reader.readAsDataURL(f);
            });
        }

        container.addEventListener('click', (ev) => {
            const modeBtn = ev.target.closest('[data-ap-mode]');
            if (modeBtn) {
                setMode(modeBtn.getAttribute('data-ap-mode'));
                return;
            }
            const presetBtn = ev.target.closest('[data-ap-preset]');
            if (presetBtn) {
                const key = presetBtn.getAttribute('data-ap-preset');
                state.avatar_type = (type === 'user' && key === 'initials') ? 'initials' : 'preset';
                state.avatar_value = key;
                state.manualPresetPicked = true;
                state.dirty = true;
                state.hasPendingFile = false;
                state.cropImg = null;
                state.removeExistingPhoto = true;
                if (fileInput) fileInput.value = '';
                if (cropWrap) cropWrap.hidden = true;
                renderPresets();
                renderPreview();
                return;
            }
            const colorBtn = ev.target.closest('[data-ap-color]');
            if (colorBtn) {
                state.avatar_color = colorBtn.getAttribute('data-ap-color') || '';
                state.avatar_type = 'initials';
                state.avatar_value = 'initials';
                state.dirty = true;
                state.hasPendingFile = false;
                state.removeExistingPhoto = true;
                renderPresets();
                renderPreview();
            }
        });

        if (removeBtn) {
            removeBtn.addEventListener('click', () => {
                state.hasPendingFile = false;
                state.cropImg = null;
                state.removeExistingPhoto = true;
                state.dirty = true;
                state.avatar_type = type === 'pet' ? 'preset' : 'initials';
                state.avatar_value = type === 'pet' ? defaultPetPreset(state.species, state.breed) : 'initials';
                if (fileInput) fileInput.value = '';
                if (cropWrap) cropWrap.hidden = true;
                setMode('preset');
                renderPresets();
                renderPreview();
            });
        }

        function setEntity(entity) {
            const e = entity || {};
            state.entityId = Number(e.id || autoSaveId || 0);
            state.label = e.name || e.display_name || e.username || (type === 'pet' ? 'Animale' : 'Utente');
            state.species = e.species || '';
            state.breed = e.breed || '';
            state.avatar_type = e.avatar_type || (type === 'pet' ? 'preset' : 'initials');
            state.avatar_value = e.avatar_value || (type === 'pet' ? defaultPetPreset(state.species, state.breed) : 'initials');
            state.avatar_color = e.avatar_color || '';
            state.avatar_url = e.avatar_url || null;
            state.manualPresetPicked = Boolean(e.id && e.avatar_type !== 'upload' && e.avatar_value);
            state.dirty = !e.id;
            state.hasPendingFile = false;
            state.cropImg = null;
            state.removeExistingPhoto = false;
            if (fileInput) fileInput.value = '';
            if (cropWrap) cropWrap.hidden = true;
            setMode('preset');
            renderPresets();
            renderPreview();
        }

        function suggestForSpecies(species, breed) {
            state.species = species || '';
            state.breed = breed || '';
            if (type === 'pet' && !state.manualPresetPicked && !state.hasPendingFile && state.avatar_type !== 'upload') {
                state.avatar_value = defaultPetPreset(state.species, state.breed);
                renderPresets();
                renderPreview();
            }
        }

        function updateLabel(lbl) {
            state.label = lbl || (type === 'pet' ? 'Animale' : 'Utente');
            renderPreview();
            if (type === 'user') renderPresets();
        }

        function getFormValues() {
            return {
                avatar_type: state.hasPendingFile ? state.avatar_type : (state.removeExistingPhoto ? state.avatar_type : state.avatar_type),
                avatar_value: state.avatar_value,
                avatar_color: state.avatar_color || '',
                avatar_remove_photo: state.removeExistingPhoto ? 1 : 0,
            };
        }

        async function commitChanges(targetId) {
            const eid = Number(targetId || state.entityId || 0);
            if (eid <= 0) return null;
            state.entityId = eid;

            if (state.hasPendingFile && state.cropImg) {
                const blob = await exportCroppedBlob();
                if (!blob) return null;
                const fd = new FormData();
                fd.append('action', 'upload');
                fd.append('type', type);
                fd.append('id', String(eid));
                fd.append('file', blob, `${type}_${eid}.webp`);
                const res = await Domo.api('api/avatar.php', { method: 'POST', body: fd });
                state.hasPendingFile = false;
                state.cropImg = null;
                state.avatar_type = res.avatar_type;
                state.avatar_value = res.avatar_value;
                state.avatar_url = res.avatar_url;
                state.removeExistingPhoto = false;
                if (onSaved) onSaved(res);
                renderPreview();
                return res;
            }

            if (state.dirty) {
                const res = await Domo.api('api/avatar.php', {
                    method: 'POST',
                    body: {
                        action: 'set_preset',
                        type,
                        id: eid,
                        preset: state.avatar_value || (type === 'pet' ? defaultPetPreset(state.species, state.breed) : 'initials'),
                        color: state.avatar_color || '',
                    },
                });
                state.avatar_type = res.avatar_type;
                state.avatar_value = res.avatar_value;
                state.avatar_color = res.avatar_color || '';
                state.avatar_url = res.avatar_url || null;
                state.removeExistingPhoto = false;
                state.dirty = false;
                if (onSaved) onSaved(res);
                renderPreview();
                return res;
            }

            return null;
        }

        setEntity({});
        return {
            setEntity,
            suggestForSpecies,
            updateLabel,
            getFormValues,
            commitChanges,
            hasPendingUpload: () => Boolean(state.hasPendingFile && state.cropImg),
        };
    }

    window.DomoAvatar = {
        PET_PRESETS,
        USER_PRESETS,
        defaultPetPreset,
        renderAvatar,
        createPicker,
    };
})();
