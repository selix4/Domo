<?php
declare(strict_types=1);

/**
 * Domo - Libreria Modulare Avatar (Utenti e Animali Domestici).
 *
 * Gestisce:
 * - Galleria preset SVG inline (zero dipendenze esterne, 100% CSP 'self')
 *   con varianti distinte per specie (cani, gatti, conigli, uccelli, roditori, rettili, pesci)
 *   e per profili utente (iniziali + icone domestiche).
 * - Foto profilo caricate e servite in modo sicuro via api/avatar.php (uploads/avatars/).
 * - Helper riutilizzabile domo_render_avatar(...) / renderAvatar(...).
 */

/**
 * Percorso cartella blindata dove vengono salvati gli avatar caricati.
 */
function domo_avatars_dir(): string
{
    return DOMO_ROOT . '/uploads/avatars';
}

/**
 * Verifica in modo trasparente (e idempotente) che le colonne avatar_* esistano
 * sia su users sia su pets (supporta MySQL e SQLite).
 */
function domo_ensure_avatar_columns(?PDO $pdo = null): bool
{
    static $checked = false;
    static $ready = false;

    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $pdo ??= domo_db();
        $driver = domo_db_driver();

        foreach (['users' => 'initials', 'pets' => 'preset'] as $table => $defaultType) {
            $hasCol = false;
            if ($driver === 'sqlite') {
                $cols = $pdo->query("PRAGMA table_info({$table})")->fetchAll();
                foreach ($cols as $c) {
                    if (strtolower((string) ($c['name'] ?? '')) === 'avatar_type') {
                        $hasCol = true;
                        break;
                    }
                }
            } else {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = \'avatar_type\''
                );
                $stmt->execute([':tbl' => $table]);
                $hasCol = ((int) $stmt->fetchColumn()) > 0;
            }

            if (!$hasCol) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN avatar_type VARCHAR(16) NOT NULL DEFAULT '{$defaultType}'");
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN avatar_value VARCHAR(255) NULL DEFAULT NULL");
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN avatar_color VARCHAR(16) NULL DEFAULT NULL");
            }
        }
        $ready = true;
    } catch (Throwable $e) {
        // In caso di DB senza permessi ALTER, degrada elegantemente ai preset automatici
        $ready = false;
    }

    return $ready;
}

/**
 * Catalogo preset SVG dedicati per animali domestici e utenti.
 *
 * @return array<string, array{key: string, label: string, group: string, bg: string, fg: string, svg: string}>
 */
function domo_avatar_presets(string $type = 'pet'): array
{
    if ($type === 'user') {
        return [
            'initials' => [
                'key' => 'initials',
                'label' => 'Iniziali',
                'group' => 'Utente',
                'bg' => '#0f766e',
                'fg' => '#ffffff',
                'svg' => '',
            ],
            'user_smile' => [
                'key' => 'user_smile',
                'label' => 'Classico',
                'group' => 'Utente',
                'bg' => '#d9f3ef',
                'fg' => '#0f766e',
                'svg' => '<circle cx="32" cy="24" r="11" fill="#f7c8a0"/><path d="M14 54c2-11 9-16 18-16s16 5 18 16" fill="#0f766e"/><path d="M21 22c1-7 6-11 11-11s10 4 11 11c-3-3-7-4-11-4s-8 1-11 4Z" fill="#4a3728"/><circle cx="28" cy="24" r="1.5" fill="#261d17"/><circle cx="36" cy="24" r="1.5" fill="#261d17"/><path d="M28 29c2 2 6 2 8 0" stroke="#9a5233" stroke-width="1.8" stroke-linecap="round" fill="none"/>',
            ],
            'user_glasses' => [
                'key' => 'user_glasses',
                'label' => 'Occhiali',
                'group' => 'Utente',
                'bg' => '#dbeafe',
                'fg' => '#1d4ed8',
                'svg' => '<circle cx="32" cy="24" r="11" fill="#f5c6a5"/><path d="M14 54c2-11 9-16 18-16s16 5 18 16" fill="#2563eb"/><path d="M21 21c1-7 6-11 11-11s10 4 11 11c-4-2-7-3-11-3s-7 1-11 3Z" fill="#334155"/><rect x="23" y="21.5" width="7.5" height="5" rx="2" fill="none" stroke="#1e293b" stroke-width="1.8"/><rect x="33.5" y="21.5" width="7.5" height="5" rx="2" fill="none" stroke="#1e293b" stroke-width="1.8"/><line x1="30.5" y1="24" x2="33.5" y2="24" stroke="#1e293b" stroke-width="1.8"/><path d="M29 29.5c1.8 1.5 4.2 1.5 6 0" stroke="#9a5233" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
            ],
            'user_chef' => [
                'key' => 'user_chef',
                'label' => 'Chef',
                'group' => 'Casa',
                'bg' => '#ffedd5',
                'fg' => '#c2410c',
                'svg' => '<path d="M20 21c-3-1-4-5-1-7 2-2 5-1 6 0 2-3 12-3 14 0 1-1 4-2 6 0 3 2 2 6-1 7v3H20v-3Z" fill="#ffffff" stroke="#c2410c" stroke-width="1.8"/><circle cx="32" cy="31" r="9.5" fill="#f7c8a0"/><path d="M16 54c2-9 8-13 16-13s14 4 16 13" fill="#ea580c"/><circle cx="28.5" cy="30.5" r="1.4" fill="#261d17"/><circle cx="35.5" cy="30.5" r="1.4" fill="#261d17"/><path d="M29 35c1.8 1.4 4.2 1.4 6 0" stroke="#9a5233" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
            ],
            'user_garden' => [
                'key' => 'user_garden',
                'label' => 'Pollice verde',
                'group' => 'Casa',
                'bg' => '#dcfce7',
                'fg' => '#15803d',
                'svg' => '<path d="M32 50V29" stroke="#15803d" stroke-width="3.2" stroke-linecap="round"/><path d="M32 32C20 32 14 23 16 14c9-1 16 6 16 18Z" fill="#22c55e"/><path d="M32 36c12 0 18-9 16-18-9-1-16 6-16 18Z" fill="#15803d"/><ellipse cx="32" cy="51" rx="13" ry="4" fill="#92400e"/>',
            ],
            'user_home' => [
                'key' => 'user_home',
                'label' => 'Casa',
                'group' => 'Casa',
                'bg' => '#fef3c7',
                'fg' => '#b45309',
                'svg' => '<path d="M13 31 32 15l19 16" fill="none" stroke="#c2410c" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M18 30v19a2 2 0 0 0 2 2h24a2 2 0 0 0 2-2V30" fill="#f59e0b"/><rect x="27" y="37" width="10" height="14" rx="2" fill="#fffbeb"/><circle cx="34.5" cy="44" r="1.3" fill="#b45309"/>',
            ],
            'user_heart' => [
                'key' => 'user_heart',
                'label' => 'Famiglia',
                'group' => 'Casa',
                'bg' => '#fce7f3',
                'fg' => '#be185d',
                'svg' => '<path d="M32 50S14 39 14 26a10 10 0 0 1 18-6 10 10 0 0 1 18 6c0 13-18 24-18 24Z" fill="#ec4899"/><path d="M24 22a4 4 0 0 1 5-1" stroke="#fbcfe8" stroke-width="2.4" stroke-linecap="round" fill="none"/>',
            ],
            'user_star' => [
                'key' => 'user_star',
                'label' => 'Stella',
                'group' => 'Casa',
                'bg' => '#f3e8ff',
                'fg' => '#7e22ce',
                'svg' => '<path d="M32 12l5.6 11.4 12.6 1.8-9.1 8.9 2.2 12.5L32 40.7 20.7 46.6l2.2-12.5-9.1-8.9 12.6-1.8L32 12Z" fill="#9333ea" stroke="#7e22ce" stroke-width="1.5" stroke-linejoin="round"/>',
            ],
        ];
    }

    // 12 varianti dedicate per specie animale (cani, gatti, conigli, uccelli, criceti, tartarughe, pesci)
    return [
        'dog_golden' => [
            'key' => 'dog_golden',
            'label' => 'Cane Golden',
            'group' => 'Cane',
            'bg' => '#fef3c7',
            'fg' => '#b45309',
            'svg' => '<ellipse cx="16" cy="31" rx="7" ry="12" transform="rotate(14 16 31)" fill="#c98434"/><ellipse cx="48" cy="31" rx="7" ry="12" transform="rotate(-14 48 31)" fill="#c98434"/><circle cx="32" cy="34" r="16" fill="#eab354"/><ellipse cx="32" cy="40" rx="9" ry="7" fill="#fde68a"/><circle cx="25.5" cy="31" r="2.3" fill="#291d12"/><circle cx="38.5" cy="31" r="2.3" fill="#291d12"/><ellipse cx="32" cy="37" rx="4" ry="2.8" fill="#3b2616"/><path d="M28 42c1.5 2 6.5 2 8 0" stroke="#5c3a21" stroke-width="1.8" stroke-linecap="round" fill="none"/><path d="M30 43.2c0 2.5 4 2.5 4 0" fill="#fb7185"/>',
        ],
        'dog_shepherd' => [
            'key' => 'dog_shepherd',
            'label' => 'Cane Pastore',
            'group' => 'Cane',
            'bg' => '#ffedd5',
            'fg' => '#9a3412',
            'svg' => '<path d="M17 28 19 10l10 12Z" fill="#573926"/><path d="M47 28 45 10l-10 12Z" fill="#573926"/><path d="M20 25 21 15l6 7Z" fill="#d99a6c"/><path d="M44 25 43 15l-6 7Z" fill="#d99a6c"/><circle cx="32" cy="35" r="15.5" fill="#c68642"/><path d="M21 31c2-7 20-7 22 0 1 6-3 15-11 15s-12-9-11-15Z" fill="#3f2b1d" opacity="0.22"/><ellipse cx="32" cy="41" rx="8.5" ry="6.5" fill="#3b271a"/><circle cx="26" cy="32" r="2.2" fill="#1c140d"/><circle cx="38" cy="32" r="2.2" fill="#1c140d"/><ellipse cx="32" cy="38" rx="3.8" ry="2.5" fill="#111827"/><path d="M28.5 43c1.5 1.8 5.5 1.8 7 0" stroke="#f3d5b5" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        ],
        'dog_pug' => [
            'key' => 'dog_pug',
            'label' => 'Cane Piccolo',
            'group' => 'Cane',
            'bg' => '#f5ebe0',
            'fg' => '#7c2d12',
            'svg' => '<path d="M13 24c1-6 7-8 11-5l-4 11c-4 1-7-2-7-6Z" fill="#3e2c23"/><path d="M51 24c-1-6-7-8-11-5l4 11c4 1 7-2 7-6Z" fill="#3e2c23"/><ellipse cx="32" cy="35" rx="16.5" ry="14.5" fill="#e6ccb2"/><ellipse cx="32" cy="39" rx="9.5" ry="7.2" fill="#4a372d"/><circle cx="24.5" cy="32" r="3" fill="#1f1611"/><circle cx="39.5" cy="32" r="3" fill="#1f1611"/><circle cx="23.7" cy="31" r="1" fill="#ffffff"/><circle cx="38.7" cy="31" r="1" fill="#ffffff"/><ellipse cx="32" cy="37" rx="3.6" ry="2.4" fill="#111827"/><path d="M28 41.5c1.5 1.6 6.5 1.6 8 0" stroke="#d6ccc2" stroke-width="1.6" stroke-linecap="round" fill="none"/>',
        ],
        'cat_tabby' => [
            'key' => 'cat_tabby',
            'label' => 'Gatto Tigrato',
            'group' => 'Gatto',
            'bg' => '#ffedd5',
            'fg' => '#c2410c',
            'svg' => '<path d="M16 30 15 13l12 9Z" fill="#ea7c33"/><path d="M48 30 49 13l-12 9Z" fill="#ea7c33"/><path d="M18 26 17.5 17l7 5.5Z" fill="#fbcfe8"/><path d="M46 26 46.5 17l-7 5.5Z" fill="#fbcfe8"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#f59e42"/><path d="M29 22v5M32 21.5v6M35 22v5" stroke="#b45309" stroke-width="2" stroke-linecap="round"/><circle cx="25.5" cy="34" r="2.4" fill="#1f2937"/><circle cx="38.5" cy="34" r="2.4" fill="#1f2937"/><path d="M30 38.5h4l-2 2.4Z" fill="#f472b6"/><path d="M28 42.5c1.5 1.4 3 1.2 4-.3 1 1.5 2.5 1.7 4 .3" stroke="#7c2d12" stroke-width="1.6" stroke-linecap="round" fill="none"/><path d="M13 37h7M14 41h6M44 37h7M44 41h6" stroke="#9a3412" stroke-width="1.5" stroke-linecap="round"/>',
        ],
        'cat_black' => [
            'key' => 'cat_black',
            'label' => 'Gatto Nero',
            'group' => 'Gatto',
            'bg' => '#ede9fe',
            'fg' => '#6d28d9',
            'svg' => '<path d="M16 30 15 13l12 9Z" fill="#27272a"/><path d="M48 30 49 13l-12 9Z" fill="#27272a"/><path d="M18 26 17.5 17l7 5.5Z" fill="#a78bfa"/><path d="M46 26 46.5 17l-7 5.5Z" fill="#a78bfa"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#27272a"/><ellipse cx="25.5" cy="34" rx="3.2" ry="2.8" fill="#facc15"/><ellipse cx="38.5" cy="34" rx="3.2" ry="2.8" fill="#facc15"/><ellipse cx="25.5" cy="34" rx="1.2" ry="2.4" fill="#18181b"/><ellipse cx="38.5" cy="34" rx="1.2" ry="2.4" fill="#18181b"/><path d="M30 38.5h4l-2 2.2Z" fill="#f472b6"/><path d="M13 37h7M14 41h6M44 37h7M44 41h6" stroke="#71717a" stroke-width="1.5" stroke-linecap="round"/>',
        ],
        'cat_siamese' => [
            'key' => 'cat_siamese',
            'label' => 'Gatto Siamese',
            'group' => 'Gatto',
            'bg' => '#e0f2fe',
            'fg' => '#0369a1',
            'svg' => '<path d="M16 30 15 13l12 9Z" fill="#5c4033"/><path d="M48 30 49 13l-12 9Z" fill="#5c4033"/><ellipse cx="32" cy="36" rx="16.5" ry="14.5" fill="#f5ebe0"/><ellipse cx="32" cy="37" rx="10.5" ry="8" fill="#6b4f3f"/><circle cx="26" cy="34.5" r="2.6" fill="#38bdf8"/><circle cx="38" cy="34.5" r="2.6" fill="#38bdf8"/><circle cx="26" cy="34.5" r="1.2" fill="#0f172a"/><circle cx="38" cy="34.5" r="1.2" fill="#0f172a"/><path d="M30.2 38.5h3.6l-1.8 2Z" fill="#3b2618"/><path d="M14 37h6M15 41h5M44 37h6M44 41h5" stroke="#8d6e63" stroke-width="1.4" stroke-linecap="round"/>',
        ],
        'rabbit_white' => [
            'key' => 'rabbit_white',
            'label' => 'Coniglio Bianco',
            'group' => 'Coniglio',
            'bg' => '#fce7f3',
            'fg' => '#be185d',
            'svg' => '<ellipse cx="24" cy="18" rx="4.8" ry="12" transform="rotate(-8 24 18)" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><ellipse cx="40" cy="18" rx="4.8" ry="12" transform="rotate(8 40 18)" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><ellipse cx="24" cy="19" rx="2.3" ry="8" transform="rotate(-8 24 19)" fill="#f9a8d4"/><ellipse cx="40" cy="19" rx="2.3" ry="8" transform="rotate(8 40 19)" fill="#f9a8d4"/><ellipse cx="32" cy="39" rx="15.5" ry="13" fill="#ffffff" stroke="#e2d9d0" stroke-width="1.4"/><circle cx="26" cy="37" r="2.2" fill="#1f2937"/><circle cx="38" cy="37" r="2.2" fill="#1f2937"/><ellipse cx="22" cy="41.5" rx="3" ry="1.8" fill="#fbcfe8"/><ellipse cx="42" cy="41.5" rx="3" ry="1.8" fill="#fbcfe8"/><ellipse cx="32" cy="40.5" rx="2.6" ry="1.8" fill="#f472b6"/><path d="M29.5 44c1.2 1.2 2 1 2.5-.4.5 1.4 1.3 1.6 2.5.4" stroke="#9d174d" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        ],
        'rabbit_lop' => [
            'key' => 'rabbit_lop',
            'label' => 'Coniglio Ariete',
            'group' => 'Coniglio',
            'bg' => '#f5ebe0',
            'fg' => '#92400e',
            'svg' => '<ellipse cx="14.5" cy="38" rx="5.5" ry="12" transform="rotate(14 14.5 38)" fill="#b08968"/><ellipse cx="49.5" cy="38" rx="5.5" ry="12" transform="rotate(-14 49.5 38)" fill="#b08968"/><ellipse cx="32" cy="36" rx="15.5" ry="13.5" fill="#d4a373"/><ellipse cx="32" cy="42" rx="7.5" ry="5.2" fill="#faedcd"/><circle cx="26" cy="34" r="2.3" fill="#1f2937"/><circle cx="38" cy="34" r="2.3" fill="#1f2937"/><ellipse cx="32" cy="39.5" rx="2.7" ry="1.9" fill="#d97757"/><path d="M29.5 43c1.2 1.1 2 1 2.5-.3.5 1.3 1.3 1.4 2.5.3" stroke="#7f5539" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        ],
        'bird_parrot' => [
            'key' => 'bird_parrot',
            'label' => 'Uccello / Pappagallo',
            'group' => 'Altro',
            'bg' => '#dcfce7',
            'fg' => '#15803d',
            'svg' => '<path d="M26 14c4-4 10-3 12 2-3-1-6 0-8 2-2-2-3-3-4-4Z" fill="#ef4444"/><ellipse cx="32" cy="35" rx="15" ry="16" fill="#22c55e"/><ellipse cx="32" cy="34" rx="10" ry="8" fill="#fef9c3"/><circle cx="26" cy="32" r="2.3" fill="#111827"/><circle cx="38" cy="32" r="2.3" fill="#111827"/><path d="M28 36c2-2 6-2 8 0-1 4-2.5 7-4 8-1.5-1-3-4-4-8Z" fill="#f59e0b"/><path d="M18 40c2-5 5-6 6-3-1 5-3 9-6 10Z" fill="#0ea5e9"/><path d="M46 40c-2-5-5-6-6-3 1 5 3 9 6 10Z" fill="#0ea5e9"/>',
        ],
        'hamster' => [
            'key' => 'hamster',
            'label' => 'Criceto / Roditore',
            'group' => 'Altro',
            'bg' => '#fef3c7',
            'fg' => '#b45309',
            'svg' => '<circle cx="19" cy="21" r="6" fill="#d9985f"/><circle cx="45" cy="21" r="6" fill="#d9985f"/><circle cx="19" cy="21" r="3.2" fill="#fbcfe8"/><circle cx="45" cy="21" r="3.2" fill="#fbcfe8"/><ellipse cx="32" cy="36" rx="17" ry="14.5" fill="#e6aa68"/><ellipse cx="22" cy="40" rx="6.5" ry="5.5" fill="#fff7ed"/><ellipse cx="42" cy="40" rx="6.5" ry="5.5" fill="#fff7ed"/><circle cx="25.5" cy="33" r="2.3" fill="#1f2937"/><circle cx="38.5" cy="33" r="2.3" fill="#1f2937"/><ellipse cx="32" cy="37.5" rx="2.4" ry="1.8" fill="#fb7185"/><path d="M29.5 41c1.2 1.2 2 1 2.5-.3.5 1.3 1.3 1.5 2.5.3" stroke="#92400e" stroke-width="1.5" stroke-linecap="round" fill="none"/>',
        ],
        'turtle' => [
            'key' => 'turtle',
            'label' => 'Tartaruga / Rettile',
            'group' => 'Altro',
            'bg' => '#d1fae5',
            'fg' => '#047857',
            'svg' => '<ellipse cx="32" cy="41" rx="16" ry="10" fill="#15803d"/><path d="M20 38c3-7 21-7 24 0" fill="#16a34a"/><path d="M26 35h12l3 5-3 4H26l-3-4 3-5Z" fill="#22c55e" stroke="#14532d" stroke-width="1.4"/><circle cx="32" cy="22" r="8" fill="#65a30d"/><circle cx="29" cy="21" r="1.7" fill="#111827"/><circle cx="35" cy="21" r="1.7" fill="#111827"/><path d="M29.5 25c1.5 1.2 3.5 1.2 5 0" stroke="#14532d" stroke-width="1.5" stroke-linecap="round" fill="none"/><circle cx="19" cy="48" r="3.5" fill="#65a30d"/><circle cx="45" cy="48" r="3.5" fill="#65a30d"/>',
        ],
        'fish' => [
            'key' => 'fish',
            'label' => 'Pesce / Acquario',
            'group' => 'Altro',
            'bg' => '#cffafe',
            'fg' => '#0e7490',
            'svg' => '<path d="M44 33 54 22v22L44 33Z" fill="#f97316"/><ellipse cx="30" cy="33" rx="16" ry="11" fill="#fb923c"/><path d="M26 22.5c2 4 2 17 0 21M35 23.5c2 4 2 15 0 19" stroke="#ffffff" stroke-width="3" stroke-linecap="round"/><circle cx="21" cy="31" r="2.6" fill="#ffffff"/><circle cx="20.5" cy="31" r="1.4" fill="#0f172a"/><circle cx="12" cy="22" r="2" fill="#38bdf8"/><circle cx="16" cy="17" r="1.4" fill="#38bdf8"/>',
        ],
    ];
}

/**
 * Seleziona automaticamente il preset coerente con la specie/razza dell'animale
 * per evitare icone generiche o errate per specie.
 */
function domo_default_pet_preset(string $species, ?string $breed = null): string
{
    $sp = mb_strtolower(trim($species));
    $br = mb_strtolower(trim((string) $breed));
    $hay = $sp . ' ' . $br;

    if (str_contains($hay, 'gatto') || str_contains($hay, 'gatta') || str_contains($hay, 'micio') || str_contains($hay, 'cat')) {
        if (str_contains($hay, 'nero') || str_contains($hay, 'nera') || str_contains($hay, 'black')) {
            return 'cat_black';
        }
        if (str_contains($hay, 'siamese') || str_contains($hay, 'ragdoll') || str_contains($hay, 'birman')) {
            return 'cat_siamese';
        }
        return 'cat_tabby';
    }

    if (str_contains($hay, 'conigl') || str_contains($hay, 'rabbit') || str_contains($hay, 'bunny') || str_contains($hay, 'lepre')) {
        if (str_contains($hay, 'ariete') || str_contains($hay, 'lop') || str_contains($hay, 'marrone')) {
            return 'rabbit_lop';
        }
        return 'rabbit_white';
    }

    if (
        str_contains($hay, 'pappag') || str_contains($hay, 'canarin') || str_contains($hay, 'uccell')
        || str_contains($hay, 'cocorit') || str_contains($hay, 'inseparabil') || str_contains($hay, 'bird')
    ) {
        return 'bird_parrot';
    }

    if (
        str_contains($hay, 'cricet') || str_contains($hay, 'cavia') || str_contains($hay, 'porcellin')
        || str_contains($hay, 'furett') || str_contains($hay, 'cincill') || str_contains($hay, 'hamster')
        || str_contains($hay, 'roditor') || str_contains($hay, 'top')
    ) {
        return 'hamster';
    }

    if (
        str_contains($hay, 'tartarug') || str_contains($hay, 'geco') || str_contains($hay, 'iguan')
        || str_contains($hay, 'rettil') || str_contains($hay, 'serpent') || str_contains($hay, 'turtle')
    ) {
        return 'turtle';
    }

    if (str_contains($hay, 'pesc') || str_contains($hay, 'acquar') || str_contains($hay, 'betta') || str_contains($hay, 'fish')) {
        return 'fish';
    }

    // Cani e sottotipi
    if (
        str_contains($hay, 'pastore') || str_contains($hay, 'husky') || str_contains($hay, 'akita')
        || str_contains($hay, 'lup') || str_contains($hay, 'corgi') || str_contains($hay, 'border')
    ) {
        return 'dog_shepherd';
    }
    if (
        str_contains($hay, 'carlino') || str_contains($hay, 'pug') || str_contains($hay, 'bulldog')
        || str_contains($hay, 'chihuahua') || str_contains($hay, 'barbon') || str_contains($hay, 'maltes')
        || str_contains($hay, 'bassott')
    ) {
        return 'dog_pug';
    }

    return 'dog_golden';
}

/**
 * Restituisce l'URL protetto della foto avatar se caricata e presente su disco.
 */
function domo_avatar_url(string $type, int $id, ?string $storedName): ?string
{
    if ($id <= 0 || $storedName === null || trim($storedName) === '') {
        return null;
    }
    $safe = basename(trim($storedName));
    $path = domo_avatars_dir() . '/' . $safe;
    if (!is_file($path)) {
        return null;
    }
    $v = substr(md5($safe . '|' . (string) (@filemtime($path) ?: '1')), 0, 8);
    return domo_url('api/avatar.php?type=' . rawurlencode($type) . '&id=' . $id . '&v=' . $v);
}

/**
 * Normalizza i campi avatar di un record (pet o user) per risposte API JSON.
 *
 * @param array<string, mixed> $row
 * @return array{avatar_type: string, avatar_value: string, avatar_color: ?string, avatar_url: ?string}
 */
function domo_avatar_payload(string $type, array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $rawType = strtolower(trim((string) ($row['avatar_type'] ?? '')));
    $rawVal = trim((string) ($row['avatar_value'] ?? ''));
    $rawColor = trim((string) ($row['avatar_color'] ?? ''));
    if ($rawColor !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $rawColor)) {
        $rawColor = '';
    }

    if ($rawType === 'upload' && $rawVal !== '') {
        $url = domo_avatar_url($type, $id, $rawVal);
        if ($url !== null) {
            return [
                'avatar_type' => 'upload',
                'avatar_value' => basename($rawVal),
                'avatar_color' => $rawColor !== '' ? $rawColor : null,
                'avatar_url' => $url,
            ];
        }
    }

    $presets = domo_avatar_presets($type);
    if ($type === 'pet') {
        $presetKey = ($rawVal !== '' && isset($presets[$rawVal]))
            ? $rawVal
            : domo_default_pet_preset((string) ($row['species'] ?? ''), (string) ($row['breed'] ?? ''));
        return [
            'avatar_type' => 'preset',
            'avatar_value' => $presetKey,
            'avatar_color' => $rawColor !== '' ? $rawColor : null,
            'avatar_url' => null,
        ];
    }

    // Utente: preset scelto oppure iniziali
    if ($rawType === 'preset' && $rawVal !== '' && isset($presets[$rawVal]) && $rawVal !== 'initials') {
        return [
            'avatar_type' => 'preset',
            'avatar_value' => $rawVal,
            'avatar_color' => $rawColor !== '' ? $rawColor : null,
            'avatar_url' => null,
        ];
    }

    return [
        'avatar_type' => 'initials',
        'avatar_value' => 'initials',
        'avatar_color' => $rawColor !== '' ? $rawColor : null,
        'avatar_url' => null,
    ];
}

/**
 * Calcola le iniziali leggibili (1-2 lettere) per un utente/entita.
 */
function domo_avatar_initials(string $name): string
{
    $clean = trim($name);
    if ($clean === '') {
        return 'U';
    }
    $parts = preg_split('/\s+/u', $clean) ?: [];
    if (count($parts) >= 2) {
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    }
    return mb_strtoupper(mb_substr($clean, 0, 2));
}

/**
 * Helper riutilizzabile per renderizzare l'avatar circolare di un animale o utente.
 * Gestisce automaticamente foto caricata (<img>), preset SVG dedicato alla specie/utente,
 * iniziali colorate e badge numerico opzionale (visibile solo se > 0).
 *
 * @param array<string, mixed> $entity  Record pet o user (con id, name/display_name, species, avatar_*)
 * @param array<string, mixed> $options ['type' => 'pet'|'user', 'size' => 'xs'|'sm'|'md'|'lg'|'xl', 'class' => '', 'badge_count' => 0, 'badge_title' => '']
 */
function domo_render_avatar(array $entity, array $options = []): string
{
    $type = ($options['type'] ?? (isset($entity['species']) ? 'pet' : 'user')) === 'pet' ? 'pet' : 'user';
    $size = (string) ($options['size'] ?? 'md');
    if (!in_array($size, ['xs', 'sm', 'md', 'lg', 'xl'], true)) {
        $size = 'md';
    }
    $extraClass = trim((string) ($options['class'] ?? ''));
    $badgeCount = max(0, (int) ($options['badge_count'] ?? 0));
    $badgeTitle = trim((string) ($options['badge_title'] ?? ''));
    $label = trim((string) ($entity['name'] ?? $entity['display_name'] ?? $entity['username'] ?? ($type === 'pet' ? 'Animale' : 'Utente')));

    $meta = domo_avatar_payload($type, $entity);
    $classes = 'domo-avatar domo-avatar-' . $size . ' domo-avatar-' . $type . ($extraClass !== '' ? ' ' . $extraClass : '');

    $innerHtml = '';
    $inlineStyle = '';

    if ($meta['avatar_type'] === 'upload' && $meta['avatar_url'] !== null) {
        $innerHtml = '<img class="domo-avatar-img" src="' . domo_e($meta['avatar_url']) . '" alt="' . domo_e($label) . '" loading="lazy">';
    } elseif ($meta['avatar_type'] === 'preset') {
        $presets = domo_avatar_presets($type);
        $preset = $presets[$meta['avatar_value']] ?? reset($presets);
        $bg = $meta['avatar_color'] ?: ($preset['bg'] ?? '#f3e8ff');
        $fg = $preset['fg'] ?? '#7e22ce';
        $inlineStyle = ' style="background:' . domo_e($bg) . ';color:' . domo_e($fg) . ';"';
        $svgBody = (string) ($preset['svg'] ?? '');
        $innerHtml = '<svg class="domo-avatar-svg" viewBox="0 0 64 64" role="img" aria-label="' . domo_e($label) . '">' . $svgBody . '</svg>';
    } else {
        $bg = $meta['avatar_color'] ?: 'var(--domo-accent-primary-soft)';
        $fg = $meta['avatar_color'] ? '#ffffff' : 'var(--domo-accent-primary)';
        $inlineStyle = ' style="background:' . domo_e($bg) . ';color:' . domo_e($fg) . ';"';
        $innerHtml = '<span class="domo-avatar-initials" aria-label="' . domo_e($label) . '">' . domo_e(domo_avatar_initials($label)) . '</span>';
    }

    $badgeHtml = '';
    if ($badgeCount > 0) {
        $bText = $badgeCount > 99 ? '99+' : (string) $badgeCount;
        $bTitleAttr = $badgeTitle !== '' ? ' title="' . domo_e($badgeTitle) . '"' : '';
        $badgeHtml = '<span class="domo-avatar-badge"' . $bTitleAttr . ' aria-label="' . domo_e($bText . ' attivita da fare') . '">' . domo_e($bText) . '</span>';
    }

    return '<span class="' . domo_e($classes) . '"' . $inlineStyle . '>' . $innerHtml . $badgeHtml . '</span>';
}

/**
 * Alias compatto richiesto per uso diretto nei template PHP.
 *
 * @param array<string, mixed> $entity
 * @param array<string, mixed> $options
 */
function renderAvatar(array $entity, array $options = []): string
{
    return domo_render_avatar($entity, $options);
}
