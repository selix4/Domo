<?php
declare(strict_types=1);

/**
 * Domo - Modulo Ricettario & Pianificatore Pasti (recipes):
 * - Auto-migrazione idempotente schema (MySQL 8 + SQLite 3) per recipes, recipe_ingredients, meal_plan_entries
 * - Motore di confronto ingredienti vs giacenze reali in Dispensa (con scaling porzioni e conversione unita)
 * - Invio ingredienti mancanti/parziali in Lista Spesa (raggruppati per reparto, senza duplicati)
 * - Preparazione piatto con scarico automatico Dispensa (+ riordino auto sotto soglia + Storico Operativo).
 */

/**
 * Assicura in modo idempotente tabelle e indici del modulo Ricettario & Pasti.
 */
function domo_ensure_recipes_schema(?PDO $pdo = null): bool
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

        if ($driver === 'sqlite') {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS recipes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    title TEXT NOT NULL,
                    course TEXT NOT NULL DEFAULT 'Piatto unico',
                    servings INTEGER NOT NULL DEFAULT 2,
                    prep_minutes INTEGER NULL DEFAULT NULL,
                    instructions TEXT NULL DEFAULT NULL,
                    notes TEXT NULL DEFAULT NULL,
                    source_type TEXT NOT NULL DEFAULT 'manual',
                    is_favorite INTEGER NOT NULL DEFAULT 0,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_recipes_active_course ON recipes (is_active, course, title)');

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS recipe_ingredients (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    recipe_id INTEGER NOT NULL,
                    ingredient_name TEXT NOT NULL,
                    quantity REAL NOT NULL DEFAULT 1,
                    unit TEXT NOT NULL DEFAULT 'pz',
                    category TEXT NOT NULL DEFAULT 'Dispensa e Pasta',
                    product_id INTEGER NULL DEFAULT NULL,
                    pantry_item_id INTEGER NULL DEFAULT NULL,
                    is_optional INTEGER NOT NULL DEFAULT 0,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    FOREIGN KEY (recipe_id) REFERENCES recipes(id) ON DELETE CASCADE
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_recipe_ing_recipe ON recipe_ingredients (recipe_id, sort_order)');

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS meal_plan_entries (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    plan_date TEXT NOT NULL,
                    meal_slot TEXT NOT NULL DEFAULT 'dinner',
                    recipe_id INTEGER NULL DEFAULT NULL,
                    custom_title TEXT NULL DEFAULT NULL,
                    servings INTEGER NOT NULL DEFAULT 2,
                    notes TEXT NULL DEFAULT NULL,
                    status TEXT NOT NULL DEFAULT 'planned',
                    cooked_at TEXT NULL DEFAULT NULL,
                    cooked_by INTEGER NULL DEFAULT NULL,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (recipe_id) REFERENCES recipes(id) ON DELETE SET NULL
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meal_plan_date_slot ON meal_plan_entries (plan_date, meal_slot)');
        } else {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `recipes` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `title` VARCHAR(191) NOT NULL,
                    `course` VARCHAR(60) NOT NULL DEFAULT 'Piatto unico',
                    `servings` SMALLINT UNSIGNED NOT NULL DEFAULT 2,
                    `prep_minutes` SMALLINT UNSIGNED NULL DEFAULT NULL,
                    `instructions` TEXT NULL DEFAULT NULL,
                    `notes` TEXT NULL DEFAULT NULL,
                    `source_type` VARCHAR(30) NOT NULL DEFAULT 'manual',
                    `is_favorite` TINYINT(1) NOT NULL DEFAULT 0,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_recipes_active_course` (`is_active`, `course`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `recipe_ingredients` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `recipe_id` INT UNSIGNED NOT NULL,
                    `ingredient_name` VARCHAR(191) NOT NULL,
                    `quantity` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
                    `unit` VARCHAR(30) NOT NULL DEFAULT 'pz',
                    `category` VARCHAR(80) NOT NULL DEFAULT 'Dispensa e Pasta',
                    `product_id` INT UNSIGNED NULL DEFAULT NULL,
                    `pantry_item_id` INT UNSIGNED NULL DEFAULT NULL,
                    `is_optional` TINYINT(1) NOT NULL DEFAULT 0,
                    `sort_order` INT NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    KEY `idx_recipe_ing_recipe` (`recipe_id`, `sort_order`),
                    CONSTRAINT `fk_recipe_ing_recipe` FOREIGN KEY (`recipe_id`) REFERENCES `recipes` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `meal_plan_entries` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `plan_date` DATE NOT NULL,
                    `meal_slot` VARCHAR(24) NOT NULL DEFAULT 'dinner',
                    `recipe_id` INT UNSIGNED NULL DEFAULT NULL,
                    `custom_title` VARCHAR(191) NULL DEFAULT NULL,
                    `servings` SMALLINT UNSIGNED NOT NULL DEFAULT 2,
                    `notes` TEXT NULL DEFAULT NULL,
                    `status` VARCHAR(20) NOT NULL DEFAULT 'planned',
                    `cooked_at` DATETIME NULL DEFAULT NULL,
                    `cooked_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_meal_plan_date_slot` (`plan_date`, `meal_slot`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        // Assicura che operational_history accetti anche domain = 'recipes' (via helper personal_care se ancora con CHECK/ENUM)
        if (function_exists('domo_ensure_personal_care_schema')) {
            domo_ensure_personal_care_schema($pdo);
        }

        $ready = true;
    } catch (Throwable $e) {
        error_log('[Domo Recipes Schema] ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Portate / categorie ricette standard.
 *
 * @return list<string>
 */
function domo_recipe_courses(): array
{
    return [
        'Primo',
        'Secondo',
        'Contorno',
        'Piatto unico',
        'Dolce / Colazione',
        'Snack',
    ];
}

/**
 * Momenti pasto supportati nell'agenda giornaliera/settimanale.
 *
 * @return array<string, array{label: string, time: string, sort: int, emoji: string}>
 */
function domo_meal_slots(): array
{
    return [
        'breakfast' => ['label' => 'Colazione', 'time' => '08:00', 'sort' => 1, 'emoji' => '☕'],
        'lunch' => ['label' => 'Pranzo', 'time' => '13:00', 'sort' => 2, 'emoji' => '🍝'],
        'snack' => ['label' => 'Merenda', 'time' => '16:30', 'sort' => 3, 'emoji' => '🍎'],
        'dinner' => ['label' => 'Cena', 'time' => '20:00', 'sort' => 4, 'emoji' => '🍲'],
    ];
}

/**
 * Normalizza un'unita di misura verso una famiglia convertibile (weight_g | volume_ml | raw).
 *
 * @return array{family: string, factor: float, raw: string}
 */
function domo_recipe_unit_info(string $unit): array
{
    $u = mb_strtolower(trim($unit));
    return match ($u) {
        'g', 'gr', 'grammi', 'grammo' => ['family' => 'mass', 'factor' => 1.0, 'raw' => $u],
        'hg', 'etti', 'etto' => ['family' => 'mass', 'factor' => 100.0, 'raw' => $u],
        'kg', 'chilo', 'chili', 'kilogrammi' => ['family' => 'mass', 'factor' => 1000.0, 'raw' => $u],
        'ml', 'millilitri' => ['family' => 'volume', 'factor' => 1.0, 'raw' => $u],
        'cl' => ['family' => 'volume', 'factor' => 10.0, 'raw' => $u],
        'dl' => ['family' => 'volume', 'factor' => 100.0, 'raw' => $u],
        'l', 'lt', 'litro', 'litri' => ['family' => 'volume', 'factor' => 1000.0, 'raw' => $u],
        'cucchiaio', 'cucchiai' => ['family' => 'volume', 'factor' => 15.0, 'raw' => $u],
        'cucchiaino', 'cucchiaini' => ['family' => 'volume', 'factor' => 5.0, 'raw' => $u],
        default => ['family' => 'other:' . ($u !== '' ? $u : 'pz'), 'factor' => 1.0, 'raw' => $u !== '' ? $u : 'pz'],
    };
}

/**
 * Converte $qty da $fromUnit a $toUnit se appartengono alla stessa famiglia, altrimenti null.
 */
function domo_recipe_convert_qty(float $qty, string $fromUnit, string $toUnit): ?float
{
    $a = domo_recipe_unit_info($fromUnit);
    $b = domo_recipe_unit_info($toUnit);
    if ($a['family'] !== $b['family']) {
        return null;
    }
    if ($b['factor'] <= 0.0) {
        return null;
    }
    return ($qty * $a['factor']) / $b['factor'];
}

/**
 * Normalizza un nome ingrediente/prodotto per matching flessibile con la Dispensa.
 */
function domo_recipe_norm_name(string $name): string
{
    $s = mb_strtolower(trim($name));
    $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

/**
 * Suggerisce un reparto spesa coerente per un ingrediente (se non impostato).
 */
function domo_recipe_guess_category(string $ingredientName, ?string $explicitCat = null): string
{
    $activeCats = domo_lookup_labels('shopping_category', true);
    $cleanExplicit = trim((string) ($explicitCat ?? ''));
    if ($cleanExplicit !== '') {
        foreach ($activeCats as $ac) {
            if (mb_strtolower($ac) === mb_strtolower($cleanExplicit)) {
                return $ac;
            }
        }
        return $cleanExplicit;
    }

    $pick = static function (array $candidates) use ($activeCats): ?string {
        foreach ($candidates as $cand) {
            foreach ($activeCats as $ac) {
                if (mb_strtolower($ac) === mb_strtolower($cand) || str_contains(mb_strtolower($ac), mb_strtolower($cand))) {
                    return $ac;
                }
            }
        }
        return null;
    };

    $t = mb_strtolower($ingredientName);
    if (preg_match('/(latte|yogurt|burro|formagg|parmigian|mozzarell|panna|ricott|uova|uovo)/u', $t)) {
        return $pick(['Latticini e Uova', 'Latticini e Frigo', 'Latticini']) ?? 'Latticini e Uova';
    }
    if (preg_match('/(pomodor|zucchin|carot|cipoll|aglio|patat|insalat|spinac|melanzan|peperon|basilic|prezzemol|limon|mel[ae]|banan|frutt|verdur|fung|broccol)/u', $t)) {
        return $pick(['Ortofrutta', 'Frutta e Verdura']) ?? 'Ortofrutta';
    }
    if (preg_match('/(pollo|manzo|maiale|vitello|tacchino|prosciutto|pancetta|salsicc|macinat|carne|bresaol|speck)/u', $t)) {
        return $pick(['Carne', 'Carne e Pesce']) ?? 'Carne';
    }
    if (preg_match('/(salmone|tonno|merluzzo|gamber|pesce|cozze|vongol|acciug|sgombr|orata|branzin)/u', $t)) {
        return $pick(['Pesce', 'Carne e Pesce']) ?? 'Pesce';
    }
    if (preg_match('/(surgelat|piselli surg|spinaci surg|gelat)/u', $t)) {
        return $pick(['Surgelati']) ?? 'Surgelati';
    }
    if (preg_match('/(pane|panin|focacc|pangrattat|piadin)/u', $t)) {
        return $pick(['Pane e Forno', 'Forno e Colazione']) ?? 'Pane e Forno';
    }
    if (preg_match('/(vino|birra|acqua|succo|brodo|latte veg|caffe|te)/u', $t)) {
        return $pick(['Bevande']) ?? 'Bevande';
    }

    return $pick(['Dispensa e Pasta', 'Dispensa e Conserve', 'Altro']) ?? domo_lookup_default_label('shopping_category', 'Altro');
}

/**
 * Carica tutte le giacenze attive della Dispensa per confronto rapido in memoria.
 *
 * @return list<array<string, mixed>>
 */
function domo_recipe_load_pantry_snapshot(PDO $pdo): array
{
    return $pdo->query(
        'SELECT pi.id, pi.product_id, pi.custom_name, pi.location, pi.quantity, pi.unit,
                pi.min_threshold, pi.auto_reorder, pi.expiry_date, p.category AS product_category
         FROM pantry_items pi
         LEFT JOIN products p ON p.id = pi.product_id
         WHERE pi.quantity > 0
         ORDER BY CASE WHEN pi.expiry_date IS NULL THEN 1 ELSE 0 END, pi.expiry_date ASC, pi.id ASC'
    )->fetchAll();
}

/**
 * Confronta tutti gli ingredienti di una ricetta con la Dispensa scalando per $targetServings.
 *
 * @param list<array<string, mixed>> $ingredients
 * @param list<array<string, mixed>> $pantrySnapshot
 * @return array{
 *   servings: int,
 *   base_servings: int,
 *   ratio: float,
 *   status: string,
 *   coverage_pct: int,
 *   available_count: int,
 *   partial_count: int,
 *   missing_count: int,
 *   required_count: int,
 *   ingredients: list<array<string, mixed>>
 * }
 */
function domo_recipe_evaluate_pantry(
    array $ingredients,
    int $baseServings,
    int $targetServings,
    array $pantrySnapshot
): array {
    $base = max(1, $baseServings);
    $target = max(1, $targetServings);
    $ratio = $target / $base;

    $evaluated = [];
    $reqCount = 0;
    $availCount = 0;
    $partialCount = 0;
    $missingCount = 0;

    foreach ($ingredients as $ing) {
        $reqQty = round(max(0.01, (float) ($ing['quantity'] ?? 1)) * $ratio, 2);
        $reqUnit = trim((string) ($ing['unit'] ?? 'pz')) ?: 'pz';
        $isOptional = ((int) ($ing['is_optional'] ?? 0)) === 1;
        $ingName = (string) ($ing['ingredient_name'] ?? '');
        $ingNorm = domo_recipe_norm_name($ingName);
        $explicitPantryId = !empty($ing['pantry_item_id']) ? (int) $ing['pantry_item_id'] : 0;
        $explicitProdId = !empty($ing['product_id']) ? (int) $ing['product_id'] : 0;

        // Trova tutti i lotti corrispondenti in Dispensa
        $matchedLots = [];
        if ($explicitPantryId > 0) {
            foreach ($pantrySnapshot as $lot) {
                if ((int) $lot['id'] === $explicitPantryId) {
                    $matchedLots[] = $lot;
                    break;
                }
            }
        }
        if (empty($matchedLots) && $explicitProdId > 0) {
            foreach ($pantrySnapshot as $lot) {
                if ((int) ($lot['product_id'] ?? 0) === $explicitProdId) {
                    $matchedLots[] = $lot;
                }
            }
        }
        if (empty($matchedLots) && $ingNorm !== '') {
            // Prima cerca corrispondenza esatta normalizzata, poi contenimento significativo (>= 3 car.)
            foreach ($pantrySnapshot as $lot) {
                $lotNorm = domo_recipe_norm_name((string) $lot['custom_name']);
                if ($lotNorm === $ingNorm) {
                    $matchedLots[] = $lot;
                }
            }
            if (empty($matchedLots) && mb_strlen($ingNorm) >= 3) {
                foreach ($pantrySnapshot as $lot) {
                    $lotNorm = domo_recipe_norm_name((string) $lot['custom_name']);
                    if ($lotNorm !== '' && (str_contains($lotNorm, $ingNorm) || (mb_strlen($lotNorm) >= 4 && str_contains($ingNorm, $lotNorm)))) {
                        $matchedLots[] = $lot;
                    }
                }
            }
        }

        // Calcola disponibilita convertita nell'unita richiesta dalla ricetta
        $availInReqUnit = 0.0;
        $unitCompatible = true;
        $matchedPantryNames = [];
        $matchedPantryIds = [];
        $matchedCategory = null;

        if (!empty($matchedLots)) {
            $compatibleFound = false;
            foreach ($matchedLots as $lot) {
                $matchedPantryIds[] = (int) $lot['id'];
                $matchedPantryNames[] = (string) $lot['custom_name'] . ' (' . domo_format_qty($lot['quantity']) . ' ' . $lot['unit'] . ')';
                if ($matchedCategory === null && !empty($lot['product_category'])) {
                    $matchedCategory = (string) $lot['product_category'];
                }
                $conv = domo_recipe_convert_qty((float) $lot['quantity'], (string) $lot['unit'], $reqUnit);
                if ($conv !== null) {
                    $availInReqUnit += $conv;
                    $compatibleFound = true;
                }
            }
            if (!$compatibleFound) {
                // Esiste in dispensa ma con unita diversa (es. ricetta chiede "g", dispensa ha "pz"):
                // consideriamo presente ma segnaliamo di verificare la quantita
                $unitCompatible = false;
                $availInReqUnit = $reqQty;
            }
        }

        $availInReqUnit = round($availInReqUnit, 2);
        $missingQty = max(0.0, round($reqQty - $availInReqUnit, 2));

        if (empty($matchedLots) || $availInReqUnit <= 0.0) {
            $status = 'missing';
        } elseif ($missingQty <= 0.01) {
            $status = 'available';
            $missingQty = 0.0;
        } else {
            $status = 'partial';
        }

        if (!$isOptional) {
            $reqCount++;
            if ($status === 'available') {
                $availCount++;
            } elseif ($status === 'partial') {
                $partialCount++;
            } else {
                $missingCount++;
            }
        }

        $evaluated[] = [
            'id' => (int) ($ing['id'] ?? 0),
            'ingredient_name' => $ingName,
            'base_quantity' => (float) ($ing['quantity'] ?? 1),
            'required_quantity' => $reqQty,
            'unit' => $reqUnit,
            'category' => domo_recipe_guess_category($ingName, $ing['category'] ?? $matchedCategory),
            'product_id' => $explicitProdId > 0 ? $explicitProdId : null,
            'pantry_item_id' => $explicitPantryId > 0 ? $explicitPantryId : (!empty($matchedPantryIds) ? $matchedPantryIds[0] : null),
            'matched_pantry_ids' => $matchedPantryIds,
            'matched_pantry_label' => !empty($matchedPantryNames) ? implode(', ', array_slice($matchedPantryNames, 0, 2)) : '',
            'available_quantity' => $availInReqUnit,
            'missing_quantity' => $missingQty,
            'unit_compatible' => $unitCompatible,
            'is_optional' => $isOptional ? 1 : 0,
            'status' => $status, // available | partial | missing
        ];
    }

    $coveragePct = $reqCount > 0
        ? (int) round((($availCount + ($partialCount * 0.5)) / $reqCount) * 100)
        : 100;

    $overallStatus = 'ready';
    if ($missingCount > 0 || $partialCount > 0) {
        $overallStatus = ($availCount === 0 && $partialCount === 0) ? 'missing' : 'partial';
    }

    return [
        'servings' => $target,
        'base_servings' => $base,
        'ratio' => round($ratio, 3),
        'status' => $overallStatus,
        'coverage_pct' => max(0, min(100, $coveragePct)),
        'available_count' => $availCount,
        'partial_count' => $partialCount,
        'missing_count' => $missingCount,
        'required_count' => $reqCount,
        'ingredients' => $evaluated,
    ];
}

/**
 * Aggiunge alla Lista della Spesa solo gli ingredienti mancanti o la differenza di quelli parziali.
 *
 * @param array<string, mixed> $recipe
 * @param list<array<string, mixed>> $evaluatedIngredients
 * @param array<string, mixed> $actor
 * @return array{added: int, skipped_existing: int, items: list<array<string, mixed>>}
 */
function domo_recipe_add_missing_to_shopping(
    PDO $pdo,
    array $recipe,
    array $evaluatedIngredients,
    int $servings,
    array $actor,
    bool $includeOptional = false
): array {
    $now = domo_now();
    $added = 0;
    $skipped = 0;
    $addedItems = [];

    $chkStmt = $pdo->prepare(
        "SELECT id, quantity FROM shopping_items
         WHERE status = 'pending' AND LOWER(item_name) = LOWER(:nm)
         LIMIT 1"
    );
    $insStmt = $pdo->prepare(
        "INSERT INTO shopping_items
            (product_id, pantry_item_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
         VALUES
            (:pid, :panid, :nm, :cat, :qty, :unit, 'normal', 'pending', 'manual', :notes, :uid, :c, :u)"
    );

    foreach ($evaluatedIngredients as $ing) {
        if ((int) ($ing['is_optional'] ?? 0) === 1 && !$includeOptional) {
            continue;
        }
        $status = (string) ($ing['status'] ?? 'available');
        $missQty = (float) ($ing['missing_quantity'] ?? 0);
        if ($status === 'available' || $missQty <= 0.0) {
            continue;
        }

        $name = trim((string) $ing['ingredient_name']);
        if ($name === '') {
            continue;
        }

        $chkStmt->execute([':nm' => $name]);
        if ($chkStmt->fetch()) {
            $skipped++;
            continue;
        }

        $cat = domo_recipe_guess_category($name, (string) ($ing['category'] ?? ''));
        $unit = trim((string) ($ing['unit'] ?? 'pz')) ?: 'pz';
        $note = 'Per ricetta: ' . (string) $recipe['title'] . " ({$servings} porz.)"
            . ($status === 'partial' ? ' · integrazione giacenza dispensa' : '');

        $insStmt->execute([
            ':pid' => !empty($ing['product_id']) ? (int) $ing['product_id'] : null,
            ':panid' => !empty($ing['pantry_item_id']) ? (int) $ing['pantry_item_id'] : null,
            ':nm' => mb_substr($name, 0, 191),
            ':cat' => mb_substr($cat, 0, 80),
            ':qty' => round(max(0.01, $missQty), 2),
            ':unit' => mb_substr($unit, 0, 30),
            ':notes' => mb_substr($note, 0, 255),
            ':uid' => (int) ($actor['id'] ?? 0) ?: null,
            ':c' => $now,
            ':u' => $now,
        ]);

        $added++;
        $addedItems[] = [
            'item_name' => $name,
            'quantity' => round(max(0.01, $missQty), 2),
            'unit' => $unit,
            'category' => $cat,
        ];
    }

    return [
        'added' => $added,
        'skipped_existing' => $skipped,
        'items' => $addedItems,
    ];
}

/**
 * Scala automaticamente dalla Dispensa gli ingredienti usati per preparare una ricetta,
 * attiva l'eventuale riordino automatico sotto soglia e registra lo Storico Operativo.
 *
 * @param array<string, mixed> $recipe
 * @param list<array<string, mixed>> $evaluatedIngredients
 * @param array<string, mixed> $actor
 * @return array{deducted_count: int, auto_reordered: int, details: list<string>}
 */
function domo_recipe_cook_and_deduct(
    PDO $pdo,
    array $recipe,
    array $evaluatedIngredients,
    int $servings,
    array $actor,
    ?int $mealPlanId = null
): array {
    $now = domo_now();
    $uid = (int) ($actor['id'] ?? 0);
    $deductedCount = 0;
    $autoReordered = 0;
    $details = [];

    foreach ($evaluatedIngredients as $ing) {
        $lotIds = is_array($ing['matched_pantry_ids'] ?? null) ? $ing['matched_pantry_ids'] : [];
        if (empty($lotIds)) {
            continue;
        }
        $needRemaining = max(0.0, (float) ($ing['required_quantity'] ?? 0));
        $reqUnit = (string) ($ing['unit'] ?? 'pz');
        if ($needRemaining <= 0.0) {
            continue;
        }

        foreach ($lotIds as $lotId) {
            if ($needRemaining <= 0.001) {
                break;
            }
            $st = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
            $st->execute([':id' => (int) $lotId]);
            $lot = $st->fetch();
            if (!$lot || (float) $lot['quantity'] <= 0.0) {
                continue;
            }

            $lotQty = (float) $lot['quantity'];
            $lotUnit = (string) ($lot['unit'] ?: 'pz');
            $needInLotUnit = domo_recipe_convert_qty($needRemaining, $reqUnit, $lotUnit);
            if ($needInLotUnit === null) {
                // Unita non direttamente convertibile (es. g vs pz): scala 1 unita simbolica solo se > 0, oppure salta
                continue;
            }

            $take = min($lotQty, $needInLotUnit);
            if ($take <= 0.0) {
                continue;
            }

            $newQty = max(0.0, round($lotQty - $take, 2));
            $pdo->prepare('UPDATE pantry_items SET quantity = :q, updated_by = :uid, updated_at = :now WHERE id = :id')
                ->execute([
                    ':q' => $newQty,
                    ':uid' => $uid > 0 ? $uid : null,
                    ':now' => $now,
                    ':id' => (int) $lot['id'],
                ]);

            $takenInReqUnit = domo_recipe_convert_qty($take, $lotUnit, $reqUnit) ?? $needRemaining;
            $needRemaining = max(0.0, round($needRemaining - $takenInReqUnit, 3));
            $deductedCount++;
            $details[] = $lot['custom_name'] . ' (-' . domo_format_qty($take) . ' ' . $lotUnit . ')';

            // Verifica riordino automatico sotto soglia se abilitato
            $minThr = (float) ($lot['min_threshold'] ?? 0);
            if ((int) ($lot['auto_reorder'] ?? 0) === 1 && ($newQty <= 0.0 || ($minThr > 0.0 && $newQty <= $minThr))) {
                $chk = $pdo->prepare(
                    "SELECT id FROM shopping_items WHERE status = 'pending' AND (pantry_item_id = :panid OR LOWER(item_name) = LOWER(:nm)) LIMIT 1"
                );
                $chk->execute([':panid' => (int) $lot['id'], ':nm' => (string) $lot['custom_name']]);
                if (!$chk->fetchColumn()) {
                    $cat = domo_recipe_guess_category((string) $lot['custom_name']);
                    $orderQty = $minThr > 0 ? max(1.0, ceil($minThr - $newQty) ?: $minThr) : 1.0;
                    $pdo->prepare(
                        "INSERT INTO shopping_items
                            (product_id, pantry_item_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
                         VALUES
                            (:pid, :panid, :nm, :cat, :qty, :unit, :prio, 'pending', 'auto_threshold', :notes, :uid, :c, :u)"
                    )->execute([
                        ':pid' => !empty($lot['product_id']) ? (int) $lot['product_id'] : null,
                        ':panid' => (int) $lot['id'],
                        ':nm' => mb_substr((string) $lot['custom_name'], 0, 191),
                        ':cat' => mb_substr($cat, 0, 80),
                        ':qty' => $orderQty,
                        ':unit' => mb_substr($lotUnit, 0, 30),
                        ':prio' => $newQty <= 0.0 ? 'high' : 'normal',
                        ':notes' => 'Sotto soglia dopo preparazione: ' . (string) $recipe['title'],
                        ':uid' => $uid > 0 ? $uid : null,
                        ':c' => $now,
                        ':u' => $now,
                    ]);
                    $autoReordered++;
                }
            }
        }
    }

    if ($mealPlanId !== null && $mealPlanId > 0) {
        $pdo->prepare("UPDATE meal_plan_entries SET status = 'cooked', cooked_at = :at, cooked_by = :by, updated_at = :u WHERE id = :id")
            ->execute([':at' => $now, ':by' => $uid > 0 ? $uid : null, ':u' => $now, ':id' => $mealPlanId]);
    }

    $histDet = "Porzioni: {$servings}"
        . (!empty($details) ? ' · Scalati: ' . implode(', ', array_slice($details, 0, 6)) : ' · Nessuna giacenza scalata')
        . ($autoReordered > 0 ? " · {$autoReordered} riordinati in Spesa" : '');

    domo_log_history(
        'recipes',
        'cooked',
        (int) $recipe['id'],
        'Preparato: ' . (string) $recipe['title'],
        $histDet,
        $actor
    );

    return [
        'deducted_count' => $deductedCount,
        'auto_reordered' => $autoReordered,
        'details' => $details,
    ];
}
