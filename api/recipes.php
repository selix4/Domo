<?php
declare(strict_types=1);

/**
 * Domo - API Modulo Ricettario & Pianificatore Pasti (recipes).
 *
 * GET:
 * - ?action=list&course=...&filter=all|ready|favorites&q=...
 * - ?action=detail&id=N&servings=S
 * - ?action=meal_plan&start=YYYY-MM-DD&end=YYYY-MM-DD
 *
 * POST (CSRF richiesto):
 * - action=save                   : crea/aggiorna ricetta + ingredienti
 * - action=delete                 : elimina ricetta
 * - action=toggle_favorite        : preferito ON/OFF
 * - action=import_from_ai         : importa uno o piu piatti dal Menu AI (+ piano pasti opzionale)
 * - action=add_missing_to_shopping: invia mancanti/parziali in Lista Spesa per N porzioni
 * - action=cook_and_deduct        : prepara e scala Dispensa (+ auto-riordino + storico)
 * - action=save_meal_plan         : crea/aggiorna voce piano pasti
 * - action=delete_meal_plan       : elimina voce piano pasti
 * - action=toggle_meal_cooked     : segna pasto cucinato / pianificato
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_recipes_schema($pdo);

/**
 * Carica ingredienti per un insieme di recipe_id.
 *
 * @param list<int> $recipeIds
 * @return array<int, list<array<string, mixed>>>
 */
function domo_recipes_load_ingredients_map(PDO $pdo, array $recipeIds): array
{
    if (empty($recipeIds)) {
        return [];
    }
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $recipeIds), static fn (int $v): bool => $v > 0)));
    if (empty($cleanIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT * FROM recipe_ingredients WHERE recipe_id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC"
    );
    $stmt->execute($cleanIds);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $rid = (int) $row['recipe_id'];
        $map[$rid][] = $row;
    }
    return $map;
}

// ----------------------------------------------------------------------------
// GET: Elenco ricette, dettaglio con verifica Dispensa, piano pasti
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $currentUser = domo_require_permission('recipes', 'view', true);
    $action = trim((string) ($_GET['action'] ?? 'list'));
    $canViewPantry = domo_can_view('pantry', $currentUser);

    if ($action === 'detail') {
        $id = (int) ($_GET['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID ricetta non valido.', 422);
        }
        $st = $pdo->prepare('SELECT * FROM recipes WHERE id = :id AND is_active = 1 LIMIT 1');
        $st->execute([':id' => $id]);
        $recipe = $st->fetch();
        if (!$recipe) {
            domo_json_error('Ricetta non trovata.', 404);
        }

        $ings = domo_recipes_load_ingredients_map($pdo, [$id])[$id] ?? [];
        $servings = max(1, min(30, (int) ($_GET['servings'] ?? $recipe['servings'] ?? 2)));
        $pantrySnap = $canViewPantry ? domo_recipe_load_pantry_snapshot($pdo) : [];
        $eval = domo_recipe_evaluate_pantry($ings, (int) ($recipe['servings'] ?? 2), $servings, $pantrySnap);

        domo_json_ok([
            'recipe' => $recipe,
            'ingredients' => $ings,
            'evaluation' => $eval,
        ]);
    }

    if ($action === 'meal_plan') {
        $start = trim((string) ($_GET['start'] ?? date('Y-m-d', strtotime('monday this week'))));
        $end = trim((string) ($_GET['end'] ?? date('Y-m-d', strtotime('sunday this week'))));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            $start = date('Y-m-d', strtotime('monday this week'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
            $end = date('Y-m-d', strtotime($start . ' +6 days'));
        }

        $st = $pdo->prepare(
            "SELECT mp.*, r.title AS recipe_title, r.course AS recipe_course, r.servings AS recipe_base_servings, r.prep_minutes AS recipe_prep_minutes
             FROM meal_plan_entries mp
             LEFT JOIN recipes r ON r.id = mp.recipe_id
             WHERE mp.plan_date BETWEEN :s AND :e
             ORDER BY mp.plan_date ASC,
                      CASE mp.meal_slot
                          WHEN 'breakfast' THEN 1
                          WHEN 'lunch' THEN 2
                          WHEN 'snack' THEN 3
                          ELSE 4
                      END ASC,
                      mp.id ASC"
        );
        $st->execute([':s' => $start, ':e' => $end]);
        $entries = $st->fetchAll();

        $recipeIds = [];
        foreach ($entries as $e) {
            if (!empty($e['recipe_id'])) {
                $recipeIds[] = (int) $e['recipe_id'];
            }
        }
        $ingMap = domo_recipes_load_ingredients_map($pdo, $recipeIds);
        $pantrySnap = $canViewPantry ? domo_recipe_load_pantry_snapshot($pdo) : [];
        $slotsMeta = domo_meal_slots();

        foreach ($entries as &$e) {
            $slotKey = (string) ($e['meal_slot'] ?? 'dinner');
            $e['slot_meta'] = $slotsMeta[$slotKey] ?? $slotsMeta['dinner'];
            $e['display_title'] = trim((string) ($e['recipe_title'] ?: $e['custom_title'] ?: 'Pasto'));
            $rid = !empty($e['recipe_id']) ? (int) $e['recipe_id'] : 0;
            if ($rid > 0 && isset($ingMap[$rid]) && $canViewPantry) {
                $ev = domo_recipe_evaluate_pantry(
                    $ingMap[$rid],
                    max(1, (int) ($e['recipe_base_servings'] ?? 2)),
                    max(1, (int) ($e['servings'] ?? 2)),
                    $pantrySnap
                );
                $e['pantry_summary'] = [
                    'status' => $ev['status'],
                    'coverage_pct' => $ev['coverage_pct'],
                    'missing_count' => $ev['missing_count'],
                    'partial_count' => $ev['partial_count'],
                ];
            } else {
                $e['pantry_summary'] = null;
            }
        }
        unset($e);

        domo_json_ok([
            'start' => $start,
            'end' => $end,
            'slots' => $slotsMeta,
            'entries' => $entries,
        ]);
    }

    // Default: action === 'list'
    $course = trim((string) ($_GET['course'] ?? ''));
    $filter = trim((string) ($_GET['filter'] ?? 'all')); // all | ready | favorites
    $q = trim((string) ($_GET['q'] ?? ''));

    $where = ['is_active = 1'];
    $params = [];
    if ($course !== '') {
        $where[] = 'course = :course';
        $params[':course'] = $course;
    }
    if ($filter === 'favorites') {
        $where[] = 'is_favorite = 1';
    }

    $sql = 'SELECT * FROM recipes WHERE ' . implode(' AND ', $where) . ' ORDER BY is_favorite DESC, title ASC LIMIT 300';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $recipes = $st->fetchAll();

    $ids = array_map(static fn (array $r): int => (int) $r['id'], $recipes);
    $ingMap = domo_recipes_load_ingredients_map($pdo, $ids);
    $pantrySnap = $canViewPantry ? domo_recipe_load_pantry_snapshot($pdo) : [];
    $qLow = mb_strtolower($q);

    $out = [];
    $readyCount = 0;
    foreach ($recipes as $r) {
        $rid = (int) $r['id'];
        $ings = $ingMap[$rid] ?? [];

        if ($qLow !== '') {
            $hay = mb_strtolower((string) $r['title'] . ' ' . (string) ($r['course'] ?? '') . ' ' . (string) ($r['notes'] ?? ''));
            foreach ($ings as $ing) {
                $hay .= ' ' . mb_strtolower((string) $ing['ingredient_name']);
            }
            if (!str_contains($hay, $qLow)) {
                continue;
            }
        }

        $eval = domo_recipe_evaluate_pantry($ings, (int) ($r['servings'] ?? 2), (int) ($r['servings'] ?? 2), $pantrySnap);
        if ($eval['status'] === 'ready') {
            $readyCount++;
        }
        if ($filter === 'ready' && $eval['status'] !== 'ready') {
            continue;
        }

        $r['ingredients'] = $ings;
        $r['ingredients_count'] = count($ings);
        $r['evaluation'] = [
            'status' => $eval['status'],
            'coverage_pct' => $eval['coverage_pct'],
            'available_count' => $eval['available_count'],
            'partial_count' => $eval['partial_count'],
            'missing_count' => $eval['missing_count'],
            'required_count' => $eval['required_count'],
        ];
        $out[] = $r;
    }

    domo_json_ok([
        'items' => $out,
        'courses' => domo_recipe_courses(),
        'summary' => [
            'total' => count($recipes),
            'ready' => $readyCount,
        ],
    ]);
}

// ----------------------------------------------------------------------------
// POST: CRUD Ricette, Import AI, Mancanti -> Spesa, Prepara -> Dispensa, Piano Pasti
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('recipes', 'operate', true);
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? 'save'));
    $uid = (int) $currentUser['id'];
    $now = domo_now();

    // 1. Crea / Aggiorna ricetta + ingredienti
    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            domo_json_error('Inserisci il titolo della ricetta.', 422);
        }
        $course = trim((string) ($data['course'] ?? 'Piatto unico')) ?: 'Piatto unico';
        $servings = max(1, min(30, (int) ($data['servings'] ?? 2)));
        $prepMin = isset($data['prep_minutes']) && $data['prep_minutes'] !== ''
            ? max(1, min(600, (int) $data['prep_minutes']))
            : null;
        $instructions = trim((string) ($data['instructions'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        $isFav = (int) ($data['is_favorite'] ?? 0) === 1 ? 1 : 0;
        $rawIngs = is_array($data['ingredients'] ?? null) ? $data['ingredients'] : [];

        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $pdo->prepare(
                    'UPDATE recipes
                     SET title = :t, course = :c, servings = :s, prep_minutes = :pm,
                         instructions = :inst, notes = :n, is_favorite = :fav, updated_at = :u
                     WHERE id = :id'
                )->execute([
                    ':t' => mb_substr($title, 0, 191),
                    ':c' => mb_substr($course, 0, 60),
                    ':s' => $servings,
                    ':pm' => $prepMin,
                    ':inst' => $instructions !== '' ? $instructions : null,
                    ':n' => $notes !== '' ? $notes : null,
                    ':fav' => $isFav,
                    ':u' => $now,
                    ':id' => $id,
                ]);
                $pdo->prepare('DELETE FROM recipe_ingredients WHERE recipe_id = :rid')->execute([':rid' => $id]);
                $recipeId = $id;
            } else {
                $pdo->prepare(
                    'INSERT INTO recipes
                        (title, course, servings, prep_minutes, instructions, notes, source_type, is_favorite, is_active, created_by, created_at, updated_at)
                     VALUES
                        (:t, :c, :s, :pm, :inst, :n, :src, :fav, 1, :cb, :ca, :ua)'
                )->execute([
                    ':t' => mb_substr($title, 0, 191),
                    ':c' => mb_substr($course, 0, 60),
                    ':s' => $servings,
                    ':pm' => $prepMin,
                    ':inst' => $instructions !== '' ? $instructions : null,
                    ':n' => $notes !== '' ? $notes : null,
                    ':src' => 'manual',
                    ':fav' => $isFav,
                    ':cb' => $uid,
                    ':ca' => $now,
                    ':ua' => $now,
                ]);
                $recipeId = (int) $pdo->lastInsertId();
            }

            $insIng = $pdo->prepare(
                'INSERT INTO recipe_ingredients
                    (recipe_id, ingredient_name, quantity, unit, category, product_id, pantry_item_id, is_optional, sort_order)
                 VALUES
                    (:rid, :nm, :qty, :unit, :cat, :pid, :panid, :opt, :ord)'
            );
            $ord = 10;
            foreach ($rawIngs as $ing) {
                if (!is_array($ing)) {
                    continue;
                }
                $nm = trim((string) ($ing['ingredient_name'] ?? $ing['name'] ?? ''));
                if ($nm === '') {
                    continue;
                }
                $qty = max(0.01, (float) str_replace(',', '.', (string) ($ing['quantity'] ?? '1')));
                $unit = trim((string) ($ing['unit'] ?? 'pz')) ?: 'pz';
                $cat = domo_recipe_guess_category($nm, isset($ing['category']) ? (string) $ing['category'] : null);
                $pid = !empty($ing['product_id']) ? (int) $ing['product_id'] : null;
                $panId = !empty($ing['pantry_item_id']) ? (int) $ing['pantry_item_id'] : null;
                $opt = !empty($ing['is_optional']) ? 1 : 0;

                $insIng->execute([
                    ':rid' => $recipeId,
                    ':nm' => mb_substr($nm, 0, 191),
                    ':qty' => round($qty, 2),
                    ':unit' => mb_substr($unit, 0, 30),
                    ':cat' => mb_substr($cat, 0, 80),
                    ':pid' => $pid,
                    ':panid' => $panId,
                    ':opt' => $opt,
                    ':ord' => $ord,
                ]);
                $ord += 10;
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore salvataggio ricetta: ' . $e->getMessage(), 500);
        }

        domo_json_ok(['saved' => true, 'id' => $recipeId]);
    }

    // 2. Elimina ricetta
    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID ricetta non valido.', 422);
        }
        $st = $pdo->prepare('SELECT title FROM recipes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $r = $st->fetch();
        if (!$r) {
            domo_json_error('Ricetta non trovata.', 404);
        }
        $pdo->beginTransaction();
        try {
            // Preserva il titolo testuale su eventuali voci passate/future del piano pasti
            $pdo->prepare('UPDATE meal_plan_entries SET custom_title = COALESCE(NULLIF(custom_title, \'\'), :t), recipe_id = NULL WHERE recipe_id = :id')
                ->execute([':t' => (string) $r['title'], ':id' => $id]);
            $pdo->prepare('DELETE FROM recipe_ingredients WHERE recipe_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM recipes WHERE id = :id')->execute([':id' => $id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore eliminazione ricetta: ' . $e->getMessage(), 500);
        }
        domo_json_ok(['deleted' => true]);
    }

    // 3. Preferito ON/OFF
    if ($action === 'toggle_favorite') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT is_favorite FROM recipes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            domo_json_error('Ricetta non trovata.', 404);
        }
        $next = ((int) $cur === 1) ? 0 : 1;
        $pdo->prepare('UPDATE recipes SET is_favorite = :f, updated_at = :u WHERE id = :id')
            ->execute([':f' => $next, ':u' => $now, ':id' => $id]);
        domo_json_ok(['is_favorite' => $next]);
    }

    // 4. Importa 1 o piu piatti dal Menu settimanale anti-spreco AI (+ eventuale inserimento in Piano Pasti)
    if ($action === 'import_from_ai') {
        $meals = is_array($data['meals'] ?? null) ? $data['meals'] : [];
        if (empty($meals) && !empty($data['meal']) && is_array($data['meal'])) {
            $meals = [$data['meal']];
        }
        if (empty($meals)) {
            domo_json_error('Nessun piatto da importare.', 422);
        }

        $addToPlan = !empty($data['add_to_plan']);
        $startDate = trim((string) ($data['start_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $startDate = date('Y-m-d');
        }
        $defaultServings = max(1, min(20, (int) ($data['servings'] ?? 2)));

        $importedRecipes = 0;
        $reusedRecipes = 0;
        $plannedCount = 0;
        $createdIds = [];

        $pdo->beginTransaction();
        try {
            $findByTitle = $pdo->prepare('SELECT id FROM recipes WHERE is_active = 1 AND LOWER(title) = LOWER(:t) LIMIT 1');
            $insRecipe = $pdo->prepare(
                'INSERT INTO recipes
                    (title, course, servings, prep_minutes, instructions, notes, source_type, is_favorite, is_active, created_by, created_at, updated_at)
                 VALUES
                    (:t, :c, :s, :pm, :inst, :n, \'ai_menu\', 0, 1, :cb, :ca, :ua)'
            );
            $insIng = $pdo->prepare(
                'INSERT INTO recipe_ingredients
                    (recipe_id, ingredient_name, quantity, unit, category, product_id, pantry_item_id, is_optional, sort_order)
                 VALUES
                    (:rid, :nm, :qty, :unit, :cat, NULL, NULL, 0, :ord)'
            );
            $insPlan = $pdo->prepare(
                'INSERT INTO meal_plan_entries
                    (plan_date, meal_slot, recipe_id, custom_title, servings, notes, status, created_by, created_at, updated_at)
                 VALUES
                    (:dt, :slot, :rid, :title, :serv, :notes, \'planned\', :cb, :ca, :ua)'
            );

            $dayOffset = 0;
            foreach ($meals as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $title = trim((string) ($m['meal_name'] ?? $m['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $course = trim((string) ($m['course'] ?? 'Piatto unico')) ?: 'Piatto unico';
                $servings = max(1, min(20, (int) ($m['servings'] ?? $defaultServings)));
                $prepMin = isset($m['prep_minutes']) && (int) $m['prep_minutes'] > 0 ? (int) $m['prep_minutes'] : 30;
                $notes = trim((string) ($m['notes'] ?? ''));
                $usesExp = is_array($m['uses_expiring'] ?? null) ? array_filter(array_map('trim', $m['uses_expiring'])) : [];
                $fullNotes = $notes;
                if (!empty($usesExp)) {
                    $fullNotes .= ($fullNotes !== '' ? "\n" : '') . 'Usa in scadenza: ' . implode(', ', $usesExp);
                }

                $findByTitle->execute([':t' => $title]);
                $existingId = $findByTitle->fetchColumn();
                if ($existingId) {
                    $rid = (int) $existingId;
                    $reusedRecipes++;
                } else {
                    $insRecipe->execute([
                        ':t' => mb_substr($title, 0, 191),
                        ':c' => mb_substr($course, 0, 60),
                        ':s' => $servings,
                        ':pm' => $prepMin,
                        ':inst' => $notes !== '' ? $notes : null,
                        ':n' => $fullNotes !== '' ? $fullNotes : null,
                        ':cb' => $uid,
                        ':ca' => $now,
                        ':ua' => $now,
                    ]);
                    $rid = (int) $pdo->lastInsertId();
                    $importedRecipes++;

                    // Salva ingredienti strutturati (o ricava da uses_expiring se l'AI non ha passato ingredients)
                    $ingsList = is_array($m['ingredients'] ?? null) ? $m['ingredients'] : [];
                    if (empty($ingsList) && !empty($usesExp)) {
                        foreach ($usesExp as $uName) {
                            $ingsList[] = ['name' => $uName, 'quantity' => 1, 'unit' => 'pz'];
                        }
                    }
                    $ord = 10;
                    foreach ($ingsList as $ing) {
                        if (is_string($ing)) {
                            $ing = ['name' => $ing, 'quantity' => 1, 'unit' => 'pz'];
                        }
                        if (!is_array($ing)) {
                            continue;
                        }
                        $nm = trim((string) ($ing['name'] ?? $ing['ingredient_name'] ?? ''));
                        if ($nm === '') {
                            continue;
                        }
                        $qty = max(0.01, (float) str_replace(',', '.', (string) ($ing['quantity'] ?? '1')));
                        $unit = trim((string) ($ing['unit'] ?? 'pz')) ?: 'pz';
                        $cat = domo_recipe_guess_category($nm, isset($ing['category']) ? (string) $ing['category'] : null);
                        $insIng->execute([
                            ':rid' => $rid,
                            ':nm' => mb_substr($nm, 0, 191),
                            ':qty' => round($qty, 2),
                            ':unit' => mb_substr($unit, 0, 30),
                            ':cat' => mb_substr($cat, 0, 80),
                            ':ord' => $ord,
                        ]);
                        $ord += 10;
                    }
                }
                $createdIds[] = $rid;

                if ($addToPlan) {
                    $planDate = date('Y-m-d', strtotime($startDate . " +{$dayOffset} days"));
                    $slot = trim((string) ($m['meal_slot'] ?? 'dinner'));
                    if (!array_key_exists($slot, domo_meal_slots())) {
                        $dayStr = mb_strtolower((string) ($m['day'] ?? ''));
                        $slot = str_contains($dayStr, 'pranz') ? 'lunch' : (str_contains($dayStr, 'colaz') ? 'breakfast' : 'dinner');
                    }
                    $insPlan->execute([
                        ':dt' => $planDate,
                        ':slot' => $slot,
                        ':rid' => $rid,
                        ':title' => mb_substr($title, 0, 191),
                        ':serv' => $servings,
                        ':notes' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
                        ':cb' => $uid,
                        ':ca' => $now,
                        ':ua' => $now,
                    ]);
                    $plannedCount++;
                    $dayOffset++;
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore importazione da AI: ' . $e->getMessage(), 500);
        }

        domo_json_ok([
            'imported_recipes' => $importedRecipes,
            'reused_recipes' => $reusedRecipes,
            'planned_count' => $plannedCount,
            'recipe_ids' => $createdIds,
            'message' => ($importedRecipes > 0 ? "{$importedRecipes} ricette salvate nel Ricettario" : 'Ricetta gia presente nel Ricettario')
                . ($plannedCount > 0 ? " e {$plannedCount} inserite nel Piano Pasti." : '.'),
        ]);
    }

    // 5. Invia ingredienti mancanti / parziali alla Lista Spesa
    if ($action === 'add_missing_to_shopping') {
        if (!domo_can_operate('shopping', $currentUser)) {
            domo_json_error('Non hai i permessi per modificare la Lista della Spesa.', 403);
        }
        $recipeId = (int) ($data['recipe_id'] ?? $data['id'] ?? 0);
        if ($recipeId <= 0) {
            domo_json_error('Ricetta non valida.', 422);
        }
        $st = $pdo->prepare('SELECT * FROM recipes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $recipeId]);
        $recipe = $st->fetch();
        if (!$recipe) {
            domo_json_error('Ricetta non trovata.', 404);
        }

        $servings = max(1, min(30, (int) ($data['servings'] ?? $recipe['servings'] ?? 2)));
        $includeOptional = !empty($data['include_optional']);
        $ings = domo_recipes_load_ingredients_map($pdo, [$recipeId])[$recipeId] ?? [];
        $pantrySnap = domo_can_view('pantry', $currentUser) ? domo_recipe_load_pantry_snapshot($pdo) : [];
        $eval = domo_recipe_evaluate_pantry($ings, (int) ($recipe['servings'] ?? 2), $servings, $pantrySnap);

        $res = domo_recipe_add_missing_to_shopping($pdo, $recipe, $eval['ingredients'], $servings, $currentUser, $includeOptional);
        $msg = $res['added'] > 0
            ? "{$res['added']} ingredienti aggiunti alla Lista della Spesa" . ($res['skipped_existing'] > 0 ? " ({$res['skipped_existing']} gia in lista)." : '.')
            : ($res['skipped_existing'] > 0
                ? 'Tutti gli ingredienti mancanti sono gia nella Lista della Spesa.'
                : 'Hai gia tutti gli ingredienti necessari in Dispensa!');

        domo_json_ok($res + ['message' => $msg]);
    }

    // 6. Prepara piatto e scala Dispensa (+ riordino auto + Storico Operativo)
    if ($action === 'cook_and_deduct') {
        if (!domo_can_operate('pantry', $currentUser)) {
            domo_json_error('Non hai i permessi per scaricare la Dispensa.', 403);
        }
        $recipeId = (int) ($data['recipe_id'] ?? $data['id'] ?? 0);
        $mealPlanId = !empty($data['meal_plan_id']) ? (int) $data['meal_plan_id'] : null;
        if ($recipeId <= 0) {
            domo_json_error('Ricetta non valida.', 422);
        }
        $st = $pdo->prepare('SELECT * FROM recipes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $recipeId]);
        $recipe = $st->fetch();
        if (!$recipe) {
            domo_json_error('Ricetta non trovata.', 404);
        }

        $servings = max(1, min(30, (int) ($data['servings'] ?? $recipe['servings'] ?? 2)));
        $ings = domo_recipes_load_ingredients_map($pdo, [$recipeId])[$recipeId] ?? [];
        $pantrySnap = domo_recipe_load_pantry_snapshot($pdo);
        $eval = domo_recipe_evaluate_pantry($ings, (int) ($recipe['servings'] ?? 2), $servings, $pantrySnap);

        $pdo->beginTransaction();
        try {
            $res = domo_recipe_cook_and_deduct($pdo, $recipe, $eval['ingredients'], $servings, $currentUser, $mealPlanId);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore durante lo scarico Dispensa: ' . $e->getMessage(), 500);
        }

        $msg = 'Piatto preparato! '
            . ($res['deducted_count'] > 0 ? "{$res['deducted_count']} lotti scalati dalla Dispensa" : 'Nessun lotto compatibile scalato')
            . ($res['auto_reordered'] > 0 ? " · {$res['auto_reordered']} riordinati in Lista Spesa." : '.');

        domo_json_ok($res + ['message' => $msg]);
    }

    // 7. Crea / Aggiorna voce Piano Pasti
    if ($action === 'save_meal_plan') {
        $id = (int) ($data['id'] ?? 0);
        $planDate = trim((string) ($data['plan_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $planDate)) {
            domo_json_error('Data del pasto non valida.', 422);
        }
        $slot = trim((string) ($data['meal_slot'] ?? 'dinner'));
        if (!array_key_exists($slot, domo_meal_slots())) {
            $slot = 'dinner';
        }
        $recipeId = !empty($data['recipe_id']) ? (int) $data['recipe_id'] : null;
        $customTitle = trim((string) ($data['custom_title'] ?? ''));
        $servings = max(1, min(30, (int) ($data['servings'] ?? 2)));
        $notes = trim((string) ($data['notes'] ?? ''));

        if ($recipeId !== null) {
            $rs = $pdo->prepare('SELECT title FROM recipes WHERE id = :id LIMIT 1');
            $rs->execute([':id' => $recipeId]);
            $rTitle = $rs->fetchColumn();
            if ($rTitle === false) {
                $recipeId = null;
            } elseif ($customTitle === '') {
                $customTitle = (string) $rTitle;
            }
        }
        if ($recipeId === null && $customTitle === '') {
            domo_json_error('Seleziona una ricetta oppure scrivi il nome del piatto.', 422);
        }

        if ($id > 0) {
            $pdo->prepare(
                'UPDATE meal_plan_entries
                 SET plan_date = :dt, meal_slot = :slot, recipe_id = :rid, custom_title = :t, servings = :s, notes = :n, updated_at = :u
                 WHERE id = :id'
            )->execute([
                ':dt' => $planDate,
                ':slot' => $slot,
                ':rid' => $recipeId,
                ':t' => mb_substr($customTitle, 0, 191),
                ':s' => $servings,
                ':n' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
                ':u' => $now,
                ':id' => $id,
            ]);
            domo_json_ok(['saved' => true, 'id' => $id]);
        }

        $pdo->prepare(
            "INSERT INTO meal_plan_entries
                (plan_date, meal_slot, recipe_id, custom_title, servings, notes, status, created_by, created_at, updated_at)
             VALUES
                (:dt, :slot, :rid, :t, :s, :n, 'planned', :cb, :ca, :ua)"
        )->execute([
            ':dt' => $planDate,
            ':slot' => $slot,
            ':rid' => $recipeId,
            ':t' => mb_substr($customTitle, 0, 191),
            ':s' => $servings,
            ':n' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
            ':cb' => $uid,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        domo_json_ok(['saved' => true, 'id' => (int) $pdo->lastInsertId()]);
    }

    // 8. Elimina voce Piano Pasti
    if ($action === 'delete_meal_plan') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('Voce piano pasti non valida.', 422);
        }
        $pdo->prepare('DELETE FROM meal_plan_entries WHERE id = :id')->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    // 9. Segna pasto cucinato / pianificato
    if ($action === 'toggle_meal_cooked') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM meal_plan_entries WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $entry = $st->fetch();
        if (!$entry) {
            domo_json_error('Pasto non trovato.', 404);
        }
        $nextStatus = ((string) $entry['status'] === 'cooked') ? 'planned' : 'cooked';
        $pdo->prepare('UPDATE meal_plan_entries SET status = :st, cooked_at = :ca, cooked_by = :cb, updated_at = :u WHERE id = :id')
            ->execute([
                ':st' => $nextStatus,
                ':ca' => $nextStatus === 'cooked' ? $now : null,
                ':cb' => $nextStatus === 'cooked' ? $uid : null,
                ':u' => $now,
                ':id' => $id,
            ]);
        domo_json_ok(['status' => $nextStatus]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
