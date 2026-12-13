<?php
declare(strict_types=1);

/**
 * Domo - API Anagrafiche Dinamiche ("La Mia Casa" e Classificazioni: lookup_options).
 *
 * Domini supportati:
 * - shopping_category : Reparti / Categorie Spesa e Catalogo Prodotti
 * - pantry_location   : Locali / Ubicazioni Dispensa
 * - house_room        : Struttura della Casa / Stanze ("La Mia Casa")
 * - pet_care_type     : Tipi di Attivita / Cura Animali
 *
 * Permessi:
 * - GET  : qualsiasi utente autenticato (per popolare tendine e filtri)
 * - POST : solo utenti 'admin' e 'standard' (protetto da CSRF)
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_lookup_mapping_schema($pdo);

$validDomains = array_keys(domo_lookup_domains());

/**
 * Conta quanti record collegati utilizzano attualmente una voce lookup.
 */
function domo_lookup_usage_count(PDO $pdo, string $domain, string $label): int
{
    $count = 0;

    if ($domain === 'shopping_category') {
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM products WHERE category = :lbl');
        $s1->execute([':lbl' => $label]);
        $s2 = $pdo->prepare('SELECT COUNT(*) FROM shopping_items WHERE category = :lbl');
        $s2->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn() + (int) $s2->fetchColumn();
    } elseif ($domain === 'pantry_location') {
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM pantry_items WHERE location = :lbl');
        $s1->execute([':lbl' => $label]);
        $s2 = $pdo->prepare('SELECT COUNT(*) FROM products WHERE default_location = :lbl');
        $s2->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn() + (int) $s2->fetchColumn();
    } elseif ($domain === 'house_room') {
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM cleaning_tasks WHERE room = :lbl');
        $s1->execute([':lbl' => $label]);
        $s2 = $pdo->prepare('SELECT COUNT(*) FROM maintenance_items WHERE room = :lbl');
        $s2->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn() + (int) $s2->fetchColumn();
    } elseif ($domain === 'pet_care_type') {
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM pet_care_schedules WHERE care_type = :lbl');
        $s1->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn();
    } elseif ($domain === 'household_task_type') {
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM cleaning_tasks WHERE task_type = :lbl');
        $s1->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn();
    } elseif ($domain === 'personal_care_type') {
        domo_ensure_personal_care_schema($pdo);
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM personal_care_schedules WHERE care_type = :lbl');
        $s1->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn();
    } elseif ($domain === 'deadline_category') {
        domo_ensure_deadlines_schema($pdo);
        $s1 = $pdo->prepare('SELECT COUNT(*) FROM maintenance_items WHERE category = :lbl');
        $s1->execute([':lbl' => $label]);
        $count = (int) $s1->fetchColumn();
    }

    return $count;
}

/**
 * Propaga la rinomina di una voce lookup sui record collegati esistenti.
 */
function domo_lookup_propagate_rename(PDO $pdo, string $domain, string $oldLabel, string $newLabel): void
{
    if ($oldLabel === $newLabel) {
        return;
    }

    if ($domain === 'shopping_category') {
        $pdo->prepare('UPDATE products SET category = :n WHERE category = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
        $pdo->prepare('UPDATE shopping_items SET category = :n WHERE category = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'pantry_location') {
        $pdo->prepare('UPDATE pantry_items SET location = :n WHERE location = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
        $pdo->prepare('UPDATE products SET default_location = :n WHERE default_location = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
        $pdo->prepare("UPDATE lookup_options SET default_target_label = :n WHERE domain = 'shopping_category' AND default_target_label = :o")
            ->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'house_room') {
        $pdo->prepare('UPDATE cleaning_tasks SET room = :n WHERE room = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
        $pdo->prepare('UPDATE maintenance_items SET room = :n WHERE room = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'pet_care_type') {
        $pdo->prepare('UPDATE pet_care_schedules SET care_type = :n WHERE care_type = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'household_task_type') {
        $pdo->prepare('UPDATE cleaning_tasks SET task_type = :n WHERE task_type = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'personal_care_type') {
        domo_ensure_personal_care_schema($pdo);
        $pdo->prepare('UPDATE personal_care_schedules SET care_type = :n WHERE care_type = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    } elseif ($domain === 'deadline_category') {
        domo_ensure_deadlines_schema($pdo);
        $pdo->prepare('UPDATE maintenance_items SET category = :n WHERE category = :o')->execute([':n' => $newLabel, ':o' => $oldLabel]);
    }
}

// ----------------------------------------------------------------------------
// GET: Elenco opzioni per dominio singolo o tutti i domini
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $domain = trim((string) ($_GET['domain'] ?? ''));
    $includeInactive = (int) ($_GET['include_inactive'] ?? 0) === 1;
    $withUsage = (int) ($_GET['with_usage'] ?? 0) === 1 && domo_is_standard_or_admin($currentUser);

    if ($domain !== '') {
        if (!in_array($domain, $validDomains, true)) {
            domo_json_error('Dominio anagrafico non valido.', 422);
        }
        $items = domo_get_lookups($domain, !$includeInactive);
        if ($withUsage) {
            foreach ($items as &$it) {
                $it['usage_count'] = domo_lookup_usage_count($pdo, $domain, (string) $it['label']);
            }
            unset($it);
        }
        domo_json_ok([
            'domain' => $domain,
            'items' => $items,
            'pantry_locations' => $domain === 'shopping_category' ? domo_lookup_labels('pantry_location', true) : [],
        ]);
    }

    $grouped = [];
    foreach ($validDomains as $d) {
        $rows = domo_get_lookups($d, !$includeInactive);
        if ($withUsage) {
            foreach ($rows as &$it) {
                $it['usage_count'] = domo_lookup_usage_count($pdo, $d, (string) $it['label']);
            }
            unset($it);
        }
        $grouped[$d] = $rows;
    }

    domo_json_ok([
        'domains' => domo_lookup_domains(),
        'lookups' => $grouped,
    ]);
}

// ----------------------------------------------------------------------------
// POST: CRUD e riordino anagrafiche (admin e standard)
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);

    if (!domo_is_standard_or_admin($currentUser)) {
        domo_json_error('Solo utenti admin o standard possono modificare le classificazioni di Domo.', 403);
    }

    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'create');

    if ($action === 'create') {
        $domain = trim((string) ($data['domain'] ?? ''));
        $label = trim((string) ($data['label'] ?? ''));
        $iconOrColor = trim((string) ($data['icon_or_color'] ?? ''));
        $targetLabel = trim((string) ($data['default_target_label'] ?? ''));

        if (!in_array($domain, $validDomains, true)) {
            domo_json_error('Dominio non valido.', 422);
        }
        if ($label === '') {
            domo_json_error('Inserisci un nome valido.', 422);
        }
        $label = mb_substr($label, 0, 100);
        $iconOrColor = $iconOrColor !== '' ? mb_substr($iconOrColor, 0, 40) : null;
        $targetLabelClean = ($domain === 'shopping_category' && $targetLabel !== '') ? mb_substr($targetLabel, 0, 100) : null;

        // Se esiste gia (case-insensitive), riattivala se era disattivata oppure restituiscila
        $chk = $pdo->prepare('SELECT * FROM lookup_options WHERE domain = :d AND LOWER(label) = LOWER(:lbl) LIMIT 1');
        $chk->execute([':d' => $domain, ':lbl' => $label]);
        $existing = $chk->fetch();

        $now = domo_now();
        if ($existing) {
            if ((int) $existing['is_active'] === 0) {
                $upd = $pdo->prepare(
                    'UPDATE lookup_options SET is_active = 1, icon_or_color = COALESCE(:ic, icon_or_color), default_target_label = COALESCE(:tgt, default_target_label), updated_at = :now WHERE id = :id'
                );
                $upd->execute([':ic' => $iconOrColor, ':tgt' => $targetLabelClean, ':now' => $now, ':id' => (int) $existing['id']]);
                $existing['is_active'] = 1;
                if ($targetLabelClean !== null) {
                    $existing['default_target_label'] = $targetLabelClean;
                }
                domo_json_ok(['item' => $existing, 'reactivated' => true]);
            }
            domo_json_error('Questa voce esiste gia in questo elenco.', 409, ['item' => $existing]);
        }

        $maxSortStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM lookup_options WHERE domain = :d');
        $maxSortStmt->execute([':d' => $domain]);
        $sortOrder = isset($data['sort_order']) && $data['sort_order'] !== ''
            ? (int) $data['sort_order']
            : ((int) $maxSortStmt->fetchColumn() + 10);

        $ins = $pdo->prepare(
            'INSERT INTO lookup_options (domain, label, icon_or_color, default_target_label, sort_order, is_active, created_at, updated_at)
             VALUES (:domain, :label, :icon_or_color, :target_label, :sort_order, 1, :created_at, :updated_at)'
        );
        $ins->execute([
            ':domain' => $domain,
            ':label' => $label,
            ':icon_or_color' => $iconOrColor,
            ':target_label' => $targetLabelClean,
            ':sort_order' => $sortOrder,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        $newId = (int) $pdo->lastInsertId();
        $stmtNew = $pdo->prepare('SELECT * FROM lookup_options WHERE id = :id LIMIT 1');
        $stmtNew->execute([':id' => $newId]);

        domo_json_ok(['item' => $stmtNew->fetch()], 201);
    }

    if ($action === 'set_target_mapping') {
        $id = (int) ($data['id'] ?? 0);
        $targetLabel = trim((string) ($data['default_target_label'] ?? ''));
        if ($id <= 0) {
            domo_json_error('ID voce non valido.', 422);
        }
        $stmt = $pdo->prepare('SELECT id, domain, label FROM lookup_options WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $current = $stmt->fetch();
        if (!$current || (string) $current['domain'] !== 'shopping_category') {
            domo_json_error('Mappatura disponibile solo per i reparti/categorie spesa.', 422);
        }
        $cleanTarget = $targetLabel !== '' ? mb_substr($targetLabel, 0, 100) : null;
        $upd = $pdo->prepare('UPDATE lookup_options SET default_target_label = :tgt, updated_at = :now WHERE id = :id');
        $upd->execute([':tgt' => $cleanTarget, ':now' => domo_now(), ':id' => $id]);
        domo_json_ok([
            'updated' => true,
            'id' => $id,
            'default_target_label' => $cleanTarget,
            'message' => $cleanTarget !== null
                ? ($current['label'] . ' → ' . $cleanTarget)
                : ($current['label'] . ' → Automatica (' . domo_default_pantry_location() . ')'),
        ]);
    }

    if ($action === 'update') {
        $id = (int) ($data['id'] ?? 0);
        $label = trim((string) ($data['label'] ?? ''));
        $iconOrColor = trim((string) ($data['icon_or_color'] ?? ''));
        $isActive = isset($data['is_active']) ? ((int) $data['is_active'] === 1 ? 1 : 0) : null;
        $hasTargetParam = array_key_exists('default_target_label', $data);
        $targetRaw = $hasTargetParam ? trim((string) ($data['default_target_label'] ?? '')) : null;

        if ($id <= 0 || $label === '') {
            domo_json_error('Dati voce non validi.', 422);
        }

        $stmt = $pdo->prepare('SELECT * FROM lookup_options WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $current = $stmt->fetch();
        if (!$current) {
            domo_json_error('Voce non trovata.', 404);
        }

        $label = mb_substr($label, 0, 100);
        $domain = (string) $current['domain'];

        $chk = $pdo->prepare(
            'SELECT id FROM lookup_options WHERE domain = :d AND LOWER(label) = LOWER(:lbl) AND id <> :id LIMIT 1'
        );
        $chk->execute([':d' => $domain, ':lbl' => $label, ':id' => $id]);
        if ($chk->fetchColumn()) {
            domo_json_error('Esiste gia un\'altra voce con questo nome nello stesso elenco.', 409);
        }

        $pdo->beginTransaction();
        try {
            $nextTarget = $domain === 'shopping_category'
                ? ($hasTargetParam ? ($targetRaw !== '' ? mb_substr($targetRaw, 0, 100) : null) : ($current['default_target_label'] ?? null))
                : ($current['default_target_label'] ?? null);
            $upd = $pdo->prepare(
                'UPDATE lookup_options
                 SET label = :label,
                     icon_or_color = :ic,
                     default_target_label = :tgt,
                     sort_order = :sort,
                     is_active = :active,
                     updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':label' => $label,
                ':ic' => $iconOrColor !== '' ? mb_substr($iconOrColor, 0, 40) : null,
                ':tgt' => $nextTarget,
                ':sort' => isset($data['sort_order']) ? (int) $data['sort_order'] : (int) $current['sort_order'],
                ':active' => $isActive ?? (int) $current['is_active'],
                ':now' => domo_now(),
                ':id' => $id,
            ]);

            if ((string) $current['label'] !== $label) {
                domo_lookup_propagate_rename($pdo, $domain, (string) $current['label'], $label);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        domo_json_ok(['updated' => true]);
    }

    if ($action === 'reorder') {
        $domain = trim((string) ($data['domain'] ?? ''));
        $orderedIds = $data['ordered_ids'] ?? null;

        if (!in_array($domain, $validDomains, true)) {
            domo_json_error('Dominio non valido.', 422);
        }

        // Supporta sia lista completa ordered_ids sia spostamento singolo (id + direction up/down)
        if (is_array($orderedIds) && !empty($orderedIds)) {
            $pdo->beginTransaction();
            try {
                $upd = $pdo->prepare('UPDATE lookup_options SET sort_order = :ord, updated_at = :now WHERE id = :id AND domain = :d');
                $now = domo_now();
                $pos = 10;
                foreach ($orderedIds as $rid) {
                    $upd->execute([
                        ':ord' => $pos,
                        ':now' => $now,
                        ':id' => (int) $rid,
                        ':d' => $domain,
                    ]);
                    $pos += 10;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            domo_json_ok(['reordered' => true]);
        }

        $id = (int) ($data['id'] ?? 0);
        $direction = (string) ($data['direction'] ?? '');
        if ($id <= 0 || !in_array($direction, ['up', 'down'], true)) {
            domo_json_error('Parametri di riordino non validi.', 422);
        }

        $rows = domo_get_lookups($domain, false);
        $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $idx = array_search($id, $ids, true);
        if ($idx === false) {
            domo_json_error('Voce non trovata.', 404);
        }
        $swapIdx = $direction === 'up' ? $idx - 1 : $idx + 1;
        if ($swapIdx >= 0 && $swapIdx < count($ids)) {
            $tmp = $ids[$idx];
            $ids[$idx] = $ids[$swapIdx];
            $ids[$swapIdx] = $tmp;

            $pdo->beginTransaction();
            try {
                $upd = $pdo->prepare('UPDATE lookup_options SET sort_order = :ord, updated_at = :now WHERE id = :id AND domain = :d');
                $now = domo_now();
                $pos = 10;
                foreach ($ids as $rid) {
                    $upd->execute([':ord' => $pos, ':now' => $now, ':id' => $rid, ':d' => $domain]);
                    $pos += 10;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        domo_json_ok(['reordered' => true]);
    }

    if ($action === 'toggle_active') {
        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, is_active FROM lookup_options WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            domo_json_error('Voce non trovata.', 404);
        }
        $next = (int) $row['is_active'] === 1 ? 0 : 1;
        $upd = $pdo->prepare('UPDATE lookup_options SET is_active = :a, updated_at = :now WHERE id = :id');
        $upd->execute([':a' => $next, ':now' => domo_now(), ':id' => $id]);
        domo_json_ok(['is_active' => $next]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM lookup_options WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            domo_json_error('Voce non trovata.', 404);
        }

        $usage = domo_lookup_usage_count($pdo, (string) $row['domain'], (string) $row['label']);
        if ($usage > 0) {
            // Soft-delete per preservare integralmente i record e lo storico collegati
            $upd = $pdo->prepare('UPDATE lookup_options SET is_active = 0, updated_at = :now WHERE id = :id');
            $upd->execute([':now' => domo_now(), ':id' => $id]);
            domo_json_ok([
                'soft_deleted' => true,
                'usage_count' => $usage,
                'message' => "Voce usata in {$usage} record esistenti: e stata disattivata (soft-delete) per non perdere i dati collegati.",
            ]);
        }

        $del = $pdo->prepare('DELETE FROM lookup_options WHERE id = :id');
        $del->execute([':id' => $id]);
        domo_json_ok([
            'deleted' => true,
            'soft_deleted' => false,
            'message' => 'Voce eliminata definitivamente.',
        ]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
