<?php
declare(strict_types=1);

/**
 * Domo - API Moduli Attivi della Casa (garden, pets, maintenance).
 *
 * GET  : restituisce elenco e stato corrente dei moduli opzionali della casa (utente autenticato).
 * POST : aggiorna uno o piu moduli opzionali (riservato Admin, protetto CSRF).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    domo_require_auth(true);
    $catalog = domo_optional_house_modules();
    $state = domo_get_house_modules_state(true);

    $modules = [];
    foreach ($catalog as $key => $meta) {
        $modules[] = [
            'key' => $key,
            'label' => $meta['label'],
            'icon' => $meta['icon'],
            'description' => $meta['description'],
            'mod_class' => $meta['mod_class'],
            'enabled' => (bool) ($state[$key] ?? true),
        ];
    }

    domo_json_ok([
        'modules' => $modules,
        'state' => $state,
    ]);
}

if ($method === 'POST') {
    $actor = domo_require_admin(true);
    domo_require_csrf(true);
    domo_block_in_demo_mode('La configurazione dei moduli attivi della casa e bloccata nella Modalita Demo Pubblica.');

    $data = domo_request_data();
    $catalog = domo_optional_house_modules();
    $updates = [];

    if (isset($data['modules']) && is_array($data['modules'])) {
        foreach ($data['modules'] as $key => $val) {
            $k = trim((string) $key);
            if (isset($catalog[$k])) {
                $updates[$k] = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($updates[$k] === null) {
                    $updates[$k] = ((int) $val) === 1;
                }
            }
        }
    } elseif (isset($data['module_key'])) {
        $k = trim((string) $data['module_key']);
        if (!isset($catalog[$k])) {
            domo_json_error('Modulo opzionale non valido.', 422);
        }
        $raw = $data['enabled'] ?? 0;
        $boolVal = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $updates[$k] = $boolVal !== null ? $boolVal : (((int) $raw) === 1);
    }

    if (empty($updates)) {
        domo_json_error('Nessun modulo valido indicato da aggiornare.', 422);
    }

    foreach ($updates as $modKey => $isEnabled) {
        domo_set_app_setting($catalog[$modKey]['setting_key'], $isEnabled ? '1' : '0');
    }

    $newState = domo_get_house_modules_state(true);
    $modules = [];
    foreach ($catalog as $key => $meta) {
        $modules[] = [
            'key' => $key,
            'label' => $meta['label'],
            'icon' => $meta['icon'],
            'description' => $meta['description'],
            'mod_class' => $meta['mod_class'],
            'enabled' => (bool) ($newState[$key] ?? true),
        ];
    }

    domo_json_ok([
        'modules' => $modules,
        'state' => $newState,
        'updated_by' => (int) ($actor['id'] ?? 0),
    ]);
}

domo_json_error('Metodo HTTP non consentito.', 405);
