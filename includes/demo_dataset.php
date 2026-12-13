<?php
declare(strict_types=1);

/**
 * Domo - Motore condiviso per il Dataset Demo Italiano (is_demo = 1).
 *
 * Utilizzato da:
 * - install.php (opzione "Popola Domo con dati demo di esempio")
 * - api/demo_data.php (pulsanti "Carica dati demo" / "Rimuovi dati demo" in Impostazioni -> Sistema)
 * - cron/demo_reset.php (auto-reset periodico della Modalita Demo Pubblica)
 *
 * Tutte le date sono calcolate dinamicamente rispetto a oggi cosi scadenze,
 * soglie minime, pulizie e terapie risultano sempre vive e realistiche.
 */

/**
 * Elenco ordinato delle tabelle operative con flag is_demo (ordine sicuro per FK in cancellazione).
 *
 * @return list<string>
 */
function domo_demo_tables(): array
{
    return [
        'shopping_items',
        'pantry_items',
        'pet_care_schedules',
        'pets',
        'cleaning_tasks',
        'maintenance_items',
        'garden_tasks',
        'personal_care_schedules',
        'meal_plan_entries',
        'recipes',
        'household_notes',
        'reusable_checklists',
        'household_contacts',
        'operational_history',
        'products',
    ];
}

/**
 * Restituisce il conteggio dei record demo (is_demo = 1) e reali (is_demo = 0).
 *
 * @return array{total_demo: int, total_real: int, by_table: array<string, array{demo: int, real: int}>}
 */
function domo_demo_stats(PDO $pdo, ?string $driver = null): array
{
    if (function_exists('domo_ensure_is_demo_columns')) {
        domo_ensure_is_demo_columns($pdo, $driver);
    }

    $totalDemo = 0;
    $totalReal = 0;
    $byTable = [];

    foreach (domo_demo_tables() as $tbl) {
        try {
            $demo = (int) $pdo->query("SELECT COUNT(*) FROM {$tbl} WHERE is_demo = 1")->fetchColumn();
            $real = (int) $pdo->query("SELECT COUNT(*) FROM {$tbl} WHERE is_demo = 0")->fetchColumn();
            $byTable[$tbl] = ['demo' => $demo, 'real' => $real];
            $totalDemo += $demo;
            $totalReal += $real;
        } catch (Throwable $e) {
            $byTable[$tbl] = ['demo' => 0, 'real' => 0];
        }
    }

    return [
        'total_demo' => $totalDemo,
        'total_real' => $totalReal,
        'by_table' => $byTable,
    ];
}

/**
 * Elimina ESCLUSIVAMENTE i record marcati is_demo = 1 senza toccare utenti,
 * configurazioni, lookup_options ne i dati reali inseriti dall'utente (is_demo = 0).
 *
 * @return array{removed_total: int, by_table: array<string, int>}
 */
function domo_demo_remove(PDO $pdo, ?string $driver = null): array
{
    if (function_exists('domo_ensure_personal_care_schema')) {
        domo_ensure_personal_care_schema($pdo);
    }
    if (function_exists('domo_ensure_recipes_schema')) {
        domo_ensure_recipes_schema($pdo);
    }
    if (function_exists('domo_ensure_household_board_schema')) {
        domo_ensure_household_board_schema($pdo);
    }
    if (function_exists('domo_ensure_deadlines_schema')) {
        domo_ensure_deadlines_schema($pdo);
    }
    if (function_exists('domo_ensure_is_demo_columns')) {
        domo_ensure_is_demo_columns($pdo, $driver);
    }

    $removed = 0;
    $byTable = [];
    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }

    try {
        // Rimuove prima eventuali figlie senza cascade esplicito o occorrenze collegate a serie demo
        try {
            $pdo->exec("DELETE FROM recipe_ingredients WHERE recipe_id IN (SELECT id FROM recipes WHERE is_demo = 1)");
            $pdo->exec("DELETE FROM reusable_checklist_items WHERE checklist_id IN (SELECT id FROM reusable_checklists WHERE is_demo = 1)");
            $pdo->exec("DELETE FROM task_occurrences WHERE (domain = 'cleaning' AND series_id IN (SELECT id FROM cleaning_tasks WHERE is_demo = 1)) OR (domain = 'maintenance' AND series_id IN (SELECT id FROM maintenance_items WHERE is_demo = 1)) OR (domain = 'garden' AND series_id IN (SELECT id FROM garden_tasks WHERE is_demo = 1)) OR (domain = 'personal_care' AND series_id IN (SELECT id FROM personal_care_schedules WHERE is_demo = 1))");
        } catch (Throwable $e) {
            // Ignora se tabella opzionale non ancora presente
        }

        foreach (domo_demo_tables() as $tbl) {
            try {
                $stmt = $pdo->prepare("DELETE FROM {$tbl} WHERE is_demo = 1");
                $stmt->execute();
                $cnt = $stmt->rowCount();
                $byTable[$tbl] = $cnt;
                $removed += $cnt;
            } catch (Throwable $e) {
                $byTable[$tbl] = 0;
            }
        }
        if (!$inTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if (!$inTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'removed_total' => $removed,
        'by_table' => $byTable,
    ];
}

/**
 * Carica il dataset dimostrativo italiano completo contrassegnato con is_demo = 1.
 * Se esistono gia record demo, li rimuove prima per evitare duplicati (idempotente).
 *
 * @return array{inserted_total: int, summary: array<string, int>}
 */
function domo_demo_load(PDO $pdo, ?int $actorUserId = null, string $actorName = 'Famiglia Demo', ?string $driver = null): array
{
    if (function_exists('domo_ensure_schedule_schema')) {
        domo_ensure_schedule_schema($pdo);
    }
    if (function_exists('domo_ensure_lookup_mapping_schema')) {
        domo_ensure_lookup_mapping_schema($pdo);
    }
    if (function_exists('domo_ensure_recurrence_schema')) {
        domo_ensure_recurrence_schema($pdo);
    }
    if (function_exists('domo_ensure_personal_care_schema')) {
        domo_ensure_personal_care_schema($pdo);
    }
    if (function_exists('domo_ensure_recipes_schema')) {
        domo_ensure_recipes_schema($pdo);
    }
    if (function_exists('domo_ensure_household_board_schema')) {
        domo_ensure_household_board_schema($pdo);
    }
    if (function_exists('domo_ensure_deadlines_schema')) {
        domo_ensure_deadlines_schema($pdo);
    }
    if (function_exists('domo_ensure_is_demo_columns')) {
        domo_ensure_is_demo_columns($pdo, $driver);
    }

    // Rimuove eventuali record demo precedenti per garantire idempotenza
    domo_demo_remove($pdo, $driver);

    $now = date('Y-m-d H:i:s');
    $day = static fn (int $offsetDays): string => date('Y-m-d', strtotime(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' days'));
    $dt = static fn (int $offsetDays, string $time = '09:00:00'): string => $day($offsetDays) . ' ' . $time;

    $summary = [];
    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }

    try {
        // 1. CATALOGO PRODOTTI (12 prodotti realistici italiani)
        $productsDef = [
            ['ean' => '8000430133409', 'name' => 'Latte Intero Fresco Alta Qualita', 'brand' => 'Granarolo', 'category' => 'Latticini e Uova', 'is_food' => 1, 'unit' => 'L', 'min' => 2, 'loc' => 'Frigorifero', 'notes' => 'Bottiglia 1 L'],
            ['ean' => '8001665127585', 'name' => 'Mozzarella di Bufala Campana', 'brand' => 'Mandara', 'category' => 'Latticini e Uova', 'is_food' => 1, 'unit' => 'conf', 'min' => 1, 'loc' => 'Frigorifero', 'notes' => '250 g'],
            ['ean' => '8076802085738', 'name' => 'Penne Rigate n. 73', 'brand' => 'Barilla', 'category' => 'Dispensa e Pasta', 'is_food' => 1, 'unit' => 'conf', 'min' => 2, 'loc' => 'Dispensa cucina', 'notes' => '500 g'],
            ['ean' => '8005110000105', 'name' => 'Passata di Pomodoro Classica', 'brand' => 'Mutti', 'category' => 'Dispensa e Pasta', 'is_food' => 1, 'unit' => 'bott', 'min' => 3, 'loc' => 'Dispensa cucina', 'notes' => '700 g'],
            ['ean' => '8000920400013', 'name' => 'Olio Extra Vergine di Oliva 100% Italiano', 'brand' => 'Monini', 'category' => 'Dispensa e Pasta', 'is_food' => 1, 'unit' => 'bott', 'min' => 1, 'loc' => 'Dispensa cucina', 'notes' => '1 L'],
            ['ean' => '8002580010207', 'name' => 'Uova Biologiche Allevate a Terra (6 pz)', 'brand' => 'Le Naturelle', 'category' => 'Latticini e Uova', 'is_food' => 1, 'unit' => 'conf', 'min' => 1, 'loc' => 'Frigorifero', 'notes' => 'Confezione da 6'],
            ['ean' => '8001090603517', 'name' => 'Detersivo Piatti al Limone', 'brand' => 'Svelto', 'category' => 'Detersivi e Pulizia', 'is_food' => 0, 'unit' => 'flac', 'min' => 1, 'loc' => 'Ripostiglio', 'notes' => '980 ml'],
            ['ean' => '8004260120102', 'name' => 'Carta Igienica 3 Veli (12 rotoli)', 'brand' => 'Regina', 'category' => 'Igiene Persona', 'is_food' => 0, 'unit' => 'conf', 'min' => 1, 'loc' => 'Ripostiglio', 'notes' => 'Scorta famiglia'],
            ['ean' => '8009470007207', 'name' => 'Croccantini Cane Adulto Pollo e Riso', 'brand' => 'Monge', 'category' => 'Animali', 'is_food' => 0, 'unit' => 'sacco', 'min' => 1, 'loc' => 'Ripostiglio', 'notes' => 'Sacco 12 kg per Luna'],
            ['ean' => '8009470055109', 'name' => 'Lettiera Agglomerante Naturale Gatto', 'brand' => 'Sanicat', 'category' => 'Animali', 'is_food' => 0, 'unit' => 'sacco', 'min' => 2, 'loc' => 'Lavanderia', 'notes' => '10 L per Milo'],
            ['ean' => '4008239251206', 'name' => 'Fieno Naturale di Montagna per Conigli', 'brand' => 'Vitakraft', 'category' => 'Animali', 'is_food' => 0, 'unit' => 'conf', 'min' => 2, 'loc' => 'Ripostiglio', 'notes' => '1 kg per Fiocco'],
            ['ean' => '8015187001104', 'name' => 'Terriccio Universale Biologico 20 L', 'brand' => 'Vigorplant', 'category' => 'Giardino', 'is_food' => 0, 'unit' => 'sacco', 'min' => 1, 'loc' => 'Garage', 'notes' => 'Per rinvasi terrazzo'],
        ];

        $insProd = $pdo->prepare(
            'INSERT INTO products
                (ean, name, brand, category, is_food, default_unit, default_min_threshold,
                 default_location, lookup_source, notes, is_archived, is_demo, created_by, created_at, updated_at)
             VALUES
                (:ean, :name, :brand, :cat, :food, :unit, :min, :loc, \'manual\', :notes, 0, 1, :uid, :c, :u)'
        );
        $findEan = $pdo->prepare('SELECT id FROM products WHERE ean = :ean LIMIT 1');

        $prodIds = [];
        $prodInserted = 0;
        foreach ($productsDef as $idx => $p) {
            $findEan->execute([':ean' => $p['ean']]);
            $existingId = (int) $findEan->fetchColumn();
            if ($existingId > 0) {
                // EAN gia presente come dato reale utente: riutilizza senza conflitto UNIQUE
                $prodIds[$idx] = $existingId;
                continue;
            }
            $insProd->execute([
                ':ean' => $p['ean'],
                ':name' => $p['name'],
                ':brand' => $p['brand'],
                ':cat' => $p['category'],
                ':food' => $p['is_food'],
                ':unit' => $p['unit'],
                ':min' => $p['min'],
                ':loc' => $p['loc'],
                ':notes' => $p['notes'],
                ':uid' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
            $prodIds[$idx] = (int) $pdo->lastInsertId();
            $prodInserted++;
        }
        $summary['products'] = $prodInserted;

        // 2. GIACENZE DISPENSA (9 voci: alcune in scadenza entro 2 gg, altre sotto soglia)
        $pantryDef = [
            [$prodIds[0], 'Latte Intero Fresco Alta Qualita', 'Frigorifero', 1, 'L', 2, 1, $day(2), 'Quasi finito e in scadenza'],
            [$prodIds[1], 'Mozzarella di Bufala Campana', 'Frigorifero', 1, 'conf', 1, 0, $day(1), 'Consumare entro domani'],
            [$prodIds[5], 'Uova Biologiche (6 pz)', 'Frigorifero', 1, 'conf', 2, 1, $day(6), 'Sotto soglia minima'],
            [$prodIds[3], 'Passata di Pomodoro Classica', 'Dispensa cucina', 2, 'bott', 3, 1, $day(180), 'Sotto soglia: riordinare'],
            [$prodIds[2], 'Penne Rigate n. 73', 'Dispensa cucina', 4, 'conf', 2, 1, $day(240), 'Scorta regolare'],
            [$prodIds[4], 'Olio Extra Vergine di Oliva', 'Dispensa cucina', 2, 'bott', 1, 1, $day(300), 'Scorta regolare'],
            [$prodIds[6], 'Detersivo Piatti al Limone', 'Ripostiglio', 0.5, 'flac', 1, 1, null, 'Flacone quasi vuoto'],
            [$prodIds[8], 'Croccantini Cane Adulto (Luna)', 'Ripostiglio', 0.5, 'sacco', 1, 1, $day(90), 'Autonomia circa 7 giorni'],
            [$prodIds[10], 'Fieno Naturale di Montagna (Fiocco)', 'Ripostiglio', 1, 'conf', 2, 1, $day(120), 'Sotto soglia minima'],
        ];

        $insPan = $pdo->prepare(
            'INSERT INTO pantry_items
                (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                 expiry_date, notes, is_demo, updated_by, created_at, updated_at)
             VALUES
                (:pid, :name, :loc, :qty, :unit, :min, :auto, :exp, :notes, 1, :uid, :c, :u)'
        );
        $pantryIds = [];
        foreach ($pantryDef as $idx => $pi) {
            $insPan->execute([
                ':pid' => $pi[0],
                ':name' => $pi[1],
                ':loc' => $pi[2],
                ':qty' => $pi[3],
                ':unit' => $pi[4],
                ':min' => $pi[5],
                ':auto' => $pi[6],
                ':exp' => $pi[7],
                ':notes' => $pi[8],
                ':uid' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
            $pantryIds[$idx] = (int) $pdo->lastInsertId();
        }
        $summary['pantry_items'] = count($pantryDef);

        // 3. LISTA DELLA SPESA (6 articoli pronti per il supermercato)
        $shopDef = [
            [$prodIds[0], $pantryIds[0], 'Latte Intero Fresco Alta Qualita', 'Latticini e Uova', 2, 'L', 'high', 'auto_threshold', 'Sotto soglia in frigo'],
            [$prodIds[3], $pantryIds[3], 'Passata di Pomodoro Classica', 'Dispensa e Pasta', 3, 'bott', 'normal', 'auto_threshold', 'Per scorta dispensa'],
            [null, null, 'Mele Golden biologiche', 'Ortofrutta', 1.5, 'kg', 'normal', 'manual', 'Preferibilmente croccanti'],
            [null, null, 'Pane integrale fresco', 'Pane e Forno', 1, 'pz', 'normal', 'manual', 'Dal fornaio'],
            [$prodIds[6], $pantryIds[6], 'Detersivo Piatti al Limone', 'Detersivi e Pulizia', 2, 'flac', 'high', 'auto_threshold', 'Quasi terminato'],
            [$prodIds[8], $pantryIds[7], 'Croccantini Cane Adulto Pollo e Riso', 'Animali', 1, 'sacco', 'high', 'pet_supply', 'Sacco 12 kg per Luna'],
        ];

        $insShop = $pdo->prepare(
            'INSERT INTO shopping_items
                (product_id, pantry_item_id, item_name, category, quantity, unit, priority, status,
                 source_type, notes, is_demo, added_by, created_at, updated_at)
             VALUES
                (:pid, :pan, :name, :cat, :qty, :unit, :prio, \'pending\', :src, :notes, 1, :uid, :c, :u)'
        );
        foreach ($shopDef as $si) {
            $insShop->execute([
                ':pid' => $si[0],
                ':pan' => $si[1],
                ':name' => $si[2],
                ':cat' => $si[3],
                ':qty' => $si[4],
                ':unit' => $si[5],
                ':prio' => $si[6],
                ':src' => $si[7],
                ':notes' => $si[8],
                ':uid' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
        }
        $summary['shopping_items'] = count($shopDef);

        // 4. PULIZIE RICORRENTI PER STANZA (8 attivita)
        $cleanDef = [
            ['Igienizzare piano cottura e lavello', 'Cucina', 'daily', 1, $day(0), 'Sgrassatore delicato dopo cena'],
            ['Passare aspirapolvere (peli animali)', 'Soggiorno', 'custom_days', 2, $day(0), 'Insistere su divano e tappeti'],
            ['Pulizia completa sanitari e doccia', 'Bagno principale', 'weekly', 7, $day(-1), 'Anticalcare su box doccia e rubinetteria'],
            ['Cambio lenzuola e aerazione materasso', 'Camera matrimoniale', 'weekly', 7, $day(2), 'Lavaggio a 60 gradi'],
            ['Lavare pavimenti zona giorno', 'Ingresso / Corridoio', 'weekly', 7, $day(1), 'Detergente neutro pet-safe'],
            ['Pulizia lettiera e tappetino ingresso', 'Lavanderia / Ripostiglio', 'custom_days', 3, $day(0), 'Cambio completo sabbia ogni 10 gg'],
            ['Spazzare e lavare pavimentazione', 'Balcone / Terrazzo', 'monthly', 30, $day(5), 'Controllare anche scarichi acqua piovana'],
            ['Pulizia profonda frigorifero e guarnizioni', 'Cucina', 'monthly', 30, $day(10), 'Acqua tiepida e bicarbonato'],
        ];

        $insClean = $pdo->prepare(
            'INSERT INTO cleaning_tasks
                (title, room, description, frequency_type, interval_days, assigned_user_id,
                 next_due_at, remind_days_before, is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:title, :room, :desc, :freq, :days, :uid1, :due, 0, 1, 1, :uid2, :c, :u)'
        );
        foreach ($cleanDef as $cl) {
            $insClean->execute([
                ':title' => $cl[0],
                ':room' => $cl[1],
                ':desc' => $cl[5],
                ':freq' => $cl[2],
                ':days' => $cl[3],
                ':uid1' => $actorUserId,
                ':due' => $cl[4],
                ':uid2' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
        }
        $summary['cleaning_tasks'] = count($cleanDef);

        // 5. MANUTENZIONI CASA & SCADENZE AMMINISTRATIVE / VEICOLI / GARANZIE (7 voci)
        $maintDef = [
            ['Revisione annuale caldaia e controllo fumi', 'Impianti e Caldaia', 'technical', 'Lavanderia / Ripostiglio', $day(12), 14, 1, 'months', 12, 'pending', 'Termoidraulica Rossi · 02 123456', 'CALD-2021-884', 110.00, 'Prenotare tecnico autorizzato'],
            ['Pulizia e sanificazione filtri condizionatori', 'Filtri e Elettrodomestici', 'technical', 'Soggiorno', $day(25), 14, 1, 'months', 6, 'pending', 'Fai da te', null, 15.00, 'Spray igienizzante split'],
            ['Pulizia filtro lavatrice e ciclo anticalcare', 'Filtri e Elettrodomestici', 'technical', 'Lavanderia / Ripostiglio', $day(3), 5, 1, 'months', 3, 'pending', 'Fai da te', null, 5.00, 'Ciclo a vuoto 60 gradi'],
            ['Assicurazione RCA Auto Famiglia', 'Bollo / Assicurazione / Revisione auto', 'admin', null, $day(18), 30, 1, 'years', 1, 'pending', 'Assicurazioni Verdi', 'Targa AB123CD · Pol. 99421', 420.00, 'Verificare preventivo rinnovo e allegare certificato'],
            ['Scadenza Garanzia Lavatrice (24 mesi)', 'Garanzie elettrodomestici', 'admin', 'Lavanderia / Ripostiglio', $day(22), 30, 0, 'none', 0, 'pending', 'ElettroStore Milano', 'Matricola WAU28T · Scontrino #412', 0.00, 'Controllare funzionamento prima della fine garanzia'],
            ['Verifica batterie rilevatore fumo e gas', 'Interventi Casa', 'technical', 'Cucina', $day(45), 15, 1, 'months', 6, 'pending', 'Fai da te', null, 8.00, 'Test acustico pulsante verifica'],
            ['Controllo bracci e tessuto tenda da sole', 'Interventi Casa', 'technical', 'Balcone / Terrazzo', $day(-20), 14, 1, 'years', 1, 'completed', 'Tendaggi Bianchi', null, 0.00, 'Controllata e lubrificata con successo'],
        ];

        $insMaint = $pdo->prepare(
            'INSERT INTO maintenance_items
                (title, category, item_kind, room, description, due_date, remind_days_before, is_recurring,
                 recurrence_unit, recurrence_value, status, assigned_user_id, vendor_contact, reference_code,
                 estimated_cost, last_completed_at, last_completed_by, is_demo, created_by, created_at, updated_at)
             VALUES
                (:title, :cat, :kind, :room, :desc, :due, :rem, :rec, :runit, :rval, :st, :uid1, :vend, :ref,
                 :cost, :lc, :lcb, 1, :uid2, :c, :u)'
        );
        foreach ($maintDef as $mt) {
            $isDone = $mt[9] === 'completed';
            $insMaint->execute([
                ':title' => $mt[0],
                ':cat' => $mt[1],
                ':kind' => $mt[2],
                ':room' => $mt[3],
                ':desc' => $mt[13],
                ':due' => $mt[4],
                ':rem' => $mt[5],
                ':rec' => $mt[6],
                ':runit' => $mt[7],
                ':rval' => $mt[8],
                ':st' => $mt[9],
                ':uid1' => $actorUserId,
                ':vend' => $mt[10],
                ':ref' => $mt[11],
                ':cost' => $mt[12],
                ':lc' => $isDone ? $dt(-20, '11:30:00') : null,
                ':lcb' => $isDone ? $actorUserId : null,
                ':uid2' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
        }
        $summary['maintenance_items'] = count($maintDef);

        // 6. ANIMALI DOMESTICI (3 animali: Luna cane, Milo gatto, Fiocco coniglio)
        $petsDef = [
            ['Luna', 'Cane', 'Golden Retriever', '2021-04-15', 28.4, '380260000123456', 'Clinica Vet San Marco · Dr. Verdi', 'Molto socievole, sensibile ai pollini in primavera.'],
            ['Milo', 'Gatto', 'Europeo', '2020-09-02', 4.6, '380260000654321', 'Clinica Vet San Marco · Dr. Verdi', 'Vive in casa + terrazzo protetto, sterilizzato.'],
            ['Fiocco', 'Coniglio', 'Ariete Nano', '2023-02-10', 1.8, null, 'Amb. Esotici Dr.ssa Neri', 'Dieta a base di fieno illimitato e verdure fresche.'],
        ];

        $insPet = $pdo->prepare(
            'INSERT INTO pets
                (name, species, breed, birth_date, weight_kg, microchip, vet_info, notes,
                 is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:name, :sp, :breed, :bdate, :kg, :chip, :vet, :notes, 1, 1, :uid, :c, :u)'
        );
        $petIds = [];
        foreach ($petsDef as $idx => $pt) {
            $insPet->execute([
                ':name' => $pt[0],
                ':sp' => $pt[1],
                ':breed' => $pt[2],
                ':bdate' => $pt[3],
                ':kg' => $pt[4],
                ':chip' => $pt[5],
                ':vet' => $pt[6],
                ':notes' => $pt[7],
                ':uid' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
            $petIds[$idx] = (int) $pdo->lastInsertId();
        }
        $summary['pets'] = count($petsDef);

        // 7. CURE, VACCINI E SCORTE ANIMALI (6 piani attivi)
        $careDef = [
            [$petIds[0], 'Antiparassitari', 'Antiparassitario mensile (pipetta/compressa)', '1 compressa masticabile con il pasto', null, 1, 'months', 1, $dt(2, '19:00:00'), 3],
            [$petIds[0], 'Vaccini', 'Richiamo vaccino polivalente annuale', 'Portare libretto sanitario dal Dr. Verdi', null, 1, 'years', 1, $dt(18, '10:30:00'), 14],
            [$petIds[1], 'Antiparassitari', 'Pipetta antiparassitaria spot-on', 'Applicare tra le scapole', null, 1, 'months', 1, $dt(4, '20:00:00'), 3],
            [$petIds[1], 'Visite veterinarie', 'Controllo annuale e pesatura', 'Verifica denti e mantello', null, 1, 'years', 1, $dt(35, '16:00:00'), 10],
            [$petIds[2], 'Vaccini', 'Vaccino MEV / Mixomatosi (esotici)', 'Controllo annuale Dr.ssa Neri', null, 1, 'years', 1, $dt(28, '15:00:00'), 14],
            [$petIds[2], 'Scorte dedicate', 'Controllo scorta fieno e taglio unghie', 'Verificare 2 sacchi di fieno di riserva', $prodIds[10], 1, 'weeks', 3, $dt(1, '18:00:00'), 2],
        ];

        $insCare = $pdo->prepare(
            'INSERT INTO pet_care_schedules
                (pet_id, care_type, title, dosage_or_notes, product_id, is_recurring,
                 recurrence_unit, recurrence_value, next_due_at, remind_days_before,
                 is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:pet, :type, :title, :dose, :prod, :rec, :unit, :val, :due, :rem, 1, 1, :uid, :c, :u)'
        );
        foreach ($careDef as $cs) {
            $insCare->execute([
                ':pet' => $cs[0],
                ':type' => $cs[1],
                ':title' => $cs[2],
                ':dose' => $cs[3],
                ':prod' => $cs[4],
                ':rec' => $cs[5],
                ':unit' => $cs[6],
                ':val' => $cs[7],
                ':due' => $cs[8],
                ':rem' => $cs[9],
                ':uid' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
        }
        $summary['pet_care_schedules'] = count($careDef);

        // 8. GIARDINO E PIANTE (5 attivita)
        $gardenDef = [
            ['Irrigazione erbe aromatiche (basilico, rosmarino, salvia)', 'Balcone / Terrazzo', 'watering', 'interval_days', 2, 'spring,summer,autumn', $day(0), 'Annaffiare la sera evitando ristagni nei sottovasi'],
            ['Concimazione biologica limone in vaso', 'Limone terrazzo', 'fertilizing', 'seasonal', 30, 'spring,summer', $day(5), 'Concime liquido bio per agrumi (sicuro con animali)'],
            ['Potatura leggera rose e rimozione fiori secchi', 'Aiuola Rose', 'pruning', 'seasonal', 21, 'spring,summer,autumn', $day(9), 'Forbici disinfettate, tagli obliqui sopra gemma esterna'],
            ['Nebulizzazione foglie e controllo terriccio', 'Piante d\'appartamento (Monstera, Pothos)', 'watering', 'interval_days', 7, 'spring,summer,autumn,winter', $day(2), 'Acqua decantata a temperatura ambiente'],
            ['Controllo preventivo parassiti con olio di neem', 'Orto in vaso', 'treatment', 'seasonal', 15, 'spring,summer', $day(14), 'Trattamento naturale pet-safe al tramonto'],
        ];

        $insGarden = $pdo->prepare(
            'INSERT INTO garden_tasks
                (title, zone_or_plant, activity_type, description, schedule_mode, interval_days,
                 active_seasons, assigned_user_id, next_due_at, remind_days_before,
                 is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:title, :zone, :type, :desc, :mode, :days, :seasons, :uid1, :due, 0, 1, 1, :uid2, :c, :u)'
        );
        foreach ($gardenDef as $gt) {
            $insGarden->execute([
                ':title' => $gt[0],
                ':zone' => $gt[1],
                ':type' => $gt[2],
                ':desc' => $gt[7],
                ':mode' => $gt[3],
                ':days' => $gt[4],
                ':seasons' => $gt[5],
                ':uid1' => $actorUserId,
                ':due' => $gt[6],
                ':uid2' => $actorUserId,
                ':c' => $now,
                ':u' => $now,
            ]);
        }
        $summary['garden_tasks'] = count($gardenDef);

        // 9. STORICO OPERATIVO RECENTE (7 eventi dimostrativi)
        $histDef = [
            ['shopping', 'purchased', 'Completata spesa settimanale (8 articoli)', 'Acquistati alimentari freschi e detersivi', $dt(-1, '18:20:00')],
            ['pantry', 'stock_in', 'Caricato Olio EVO e Penne Rigate in Dispensa cucina', 'Giacenze aggiornate da lista spesa', $dt(-1, '18:45:00')],
            ['cleaning', 'completed', 'Passare aspirapolvere (peli animali) · Soggiorno', 'Completato turno ricorrente', $dt(-2, '10:15:00')],
            ['pets', 'care_done', 'Pesatura mensile Luna (28,4 kg) e Milo (4,6 kg)', 'Valori nella norma', $dt(-3, '17:30:00')],
            ['garden', 'completed', 'Irrigazione erbe aromatiche · Balcone / Terrazzo', 'Aggiunto pacciame leggero', $dt(-2, '19:40:00')],
            ['maintenance', 'completed', 'Controllo bracci e tessuto tenda da sole', 'Lubrificazione snodi eseguita', $dt(-5, '11:30:00')],
            ['pantry', 'stock_out', 'Consumata confezione Uova Biologiche', 'Attivato riordino automatico sotto soglia', $dt(0, '08:15:00')],
        ];

        $insHist = $pdo->prepare(
            'INSERT INTO operational_history
                (domain, action_type, entity_id, title, details, performed_by, performed_by_name, performed_at, is_demo, created_at)
             VALUES
                (:dom, :act, NULL, :title, :det, :uid, :uname, :pat, 1, :c)'
        );
        foreach ($histDef as $h) {
            $insHist->execute([
                ':dom' => $h[0],
                ':act' => $h[1],
                ':title' => $h[2],
                ':det' => $h[3],
                ':uid' => $actorUserId,
                ':uname' => $actorName,
                ':pat' => $h[4],
                ':c' => $now,
            ]);
        }
        $summary['operational_history'] = count($histDef);

        // 10. CURA DELLA PERSONA (2 promemoria demo per l'utente attivo: 1 privato + 1 condiviso)
        if ($actorUserId !== null && $actorUserId > 0) {
            $insPc = $pdo->prepare(
                'INSERT INTO personal_care_schedules
                    (owner_user_id, care_type, title, dosage_or_notes, doctor_or_location, is_private,
                     is_recurring, recurrence_unit, recurrence_value, next_due_at, due_time,
                     remind_days_before, is_active, is_demo, created_by, created_at, updated_at)
                 VALUES
                    (:own, :ct, :title, :notes, :doc, :priv, :rec, :ru, :rv, :due, :tm, :rem, 1, 1, :cb, :ca, :ua)'
            );
            $pcDef = [
                ['Integratori', 'Vitamina D3 (mattina)', '1 capsula a colazione', null, 1, 1, 'days', 1, $dt(0, '08:30:00'), '08:30', 0],
                ['Dentista / Prevenzione', 'Igiene dentale semestrale', 'Portare tessera sanitaria', 'Studio Dentistico Centro', 0, 1, 'months', 6, $dt(14, '17:00:00'), '17:00', 7],
            ];
            foreach ($pcDef as $pc) {
                $insPc->execute([
                    ':own' => $actorUserId,
                    ':ct' => $pc[0],
                    ':title' => $pc[1],
                    ':notes' => $pc[2],
                    ':doc' => $pc[3],
                    ':priv' => $pc[4],
                    ':rec' => $pc[5],
                    ':ru' => $pc[6],
                    ':rv' => $pc[7],
                    ':due' => $pc[8],
                    ':tm' => $pc[9],
                    ':rem' => $pc[10],
                    ':cb' => $actorUserId,
                    ':ca' => $now,
                    ':ua' => $now,
                ]);
            }
            $summary['personal_care_schedules'] = count($pcDef);
        }

        // 11. RICETTARIO & PIANIFICATORE PASTI (2 ricette collegate alla dispensa + pasti di oggi)
        $insRec = $pdo->prepare(
            'INSERT INTO recipes
                (title, category, servings, prep_minutes, instructions, source_type, is_favorite, is_demo, created_by, created_at, updated_at)
             VALUES
                (:t, :cat, :srv, :pm, :inst, \'manual\', :fav, 1, :cb, :ca, :ua)'
        );
        $insIng = $pdo->prepare(
            'INSERT INTO recipe_ingredients
                (recipe_id, ingredient_name, quantity, unit, product_id, pantry_item_id, is_optional, sort_order)
             VALUES
                (:rid, :nm, :qty, :unit, :pid, :pan, :opt, :so)'
        );
        $insRec->execute([
            ':t' => 'Penne al Pomodoro e Mozzarella Filante',
            ':cat' => 'Primo',
            ':srv' => 4,
            ':pm' => 25,
            ':inst' => "1. Cuoci la pasta al dente in acqua salata.\n2. Scalda la passata con un filo di olio EVO e basilico.\n3. Scola la pasta, manteca con la passata e aggiungi la mozzarella a cubetti.",
            ':fav' => 1,
            ':cb' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $rec1Id = (int) $pdo->lastInsertId();
        $insIng->execute([':rid' => $rec1Id, ':nm' => 'Penne Rigate n. 73', ':qty' => 1, ':unit' => 'conf', ':pid' => $prodIds[2] ?? null, ':pan' => $pantryIds[4] ?? null, ':opt' => 0, ':so' => 10]);
        $insIng->execute([':rid' => $rec1Id, ':nm' => 'Passata di Pomodoro Classica', ':qty' => 1, ':unit' => 'bott', ':pid' => $prodIds[3] ?? null, ':pan' => $pantryIds[3] ?? null, ':opt' => 0, ':so' => 20]);
        $insIng->execute([':rid' => $rec1Id, ':nm' => 'Mozzarella di Bufala Campana', ':qty' => 1, ':unit' => 'conf', ':pid' => $prodIds[1] ?? null, ':pan' => $pantryIds[1] ?? null, ':opt' => 0, ':so' => 30]);
        $insIng->execute([':rid' => $rec1Id, ':nm' => 'Basilico fresco', ':qty' => 1, ':unit' => 'mazzetto', ':pid' => null, ':pan' => null, ':opt' => 1, ':so' => 40]);

        $insRec->execute([
            ':t' => 'Frittata Soffice di Uova Bio',
            ':cat' => 'Secondo',
            ':srv' => 2,
            ':pm' => 15,
            ':inst' => "1. Sbatti le uova con un cucchiaio di latte e un pizzico di sale.\n2. Cuoci in padella antiaderente con olio EVO 4 minuti per lato.",
            ':fav' => 0,
            ':cb' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $rec2Id = (int) $pdo->lastInsertId();
        $insIng->execute([':rid' => $rec2Id, ':nm' => 'Uova Biologiche (6 pz)', ':qty' => 1, ':unit' => 'conf', ':pid' => $prodIds[5] ?? null, ':pan' => $pantryIds[2] ?? null, ':opt' => 0, ':so' => 10]);
        $insIng->execute([':rid' => $rec2Id, ':nm' => 'Olio Extra Vergine di Oliva', ':qty' => 0.1, ':unit' => 'bott', ':pid' => $prodIds[4] ?? null, ':pan' => $pantryIds[5] ?? null, ':opt' => 0, ':so' => 20]);
        $summary['recipes'] = 2;

        $insMp = $pdo->prepare(
            'INSERT INTO meal_plan_entries
                (plan_date, meal_slot, recipe_id, custom_title, servings, status, is_demo, created_by, created_at, updated_at)
             VALUES
                (:pd, :sl, :rid, :ct, :srv, \'planned\', 1, :cb, :ca, :ua)'
        );
        $insMp->execute([':pd' => $day(0), ':sl' => 'lunch', ':rid' => $rec1Id, ':ct' => null, ':srv' => 4, ':cb' => $actorUserId, ':ca' => $now, ':ua' => $now]);
        $insMp->execute([':pd' => $day(0), ':sl' => 'dinner', ':rid' => $rec2Id, ':ct' => null, ':srv' => 2, ':cb' => $actorUserId, ':ca' => $now, ':ua' => $now]);
        $summary['meal_plan_entries'] = 2;

        // 12. BACHECA FAMIGLIA, CHECKLIST RIUTILIZZABILE E RUBRICA CONTATTI
        $insNote = $pdo->prepare(
            'INSERT INTO household_notes
                (title, content, tag, color, expires_at, is_pinned, is_archived, is_demo, created_by, updated_by, created_at, updated_at)
             VALUES
                (:t, :c, :tag, :col, :exp, :pin, 0, 1, :cb, :ub, :ca, :ua)'
        );
        $insNote->execute([
            ':t' => 'Wi-Fi Ospiti Casa',
            ':c' => "Rete: Casa_Ospiti_5G\nPassword: BenvenutiInDomo2026",
            ':tag' => 'Wi-Fi',
            ':col' => '#0284c7',
            ':exp' => null,
            ':pin' => 1,
            ':cb' => $actorUserId,
            ':ub' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $insNote->execute([
            ':t' => 'Ritiro pacco corriere dal portiere',
            ':c' => 'Consegna croccantini Luna prevista entro le 18:00.',
            ':tag' => 'Pacchi',
            ':col' => '#f59e0b',
            ':exp' => $day(3),
            ':pin' => 1,
            ':cb' => $actorUserId,
            ':ub' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $summary['household_notes'] = 2;

        $insCl = $pdo->prepare(
            'INSERT INTO reusable_checklists
                (title, category, icon, description, sort_order, is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:t, :cat, :ic, :d, 10, 1, 1, :cb, :ca, :ua)'
        );
        $insCl->execute([
            ':t' => 'Partenza weekend / Valigia',
            ':cat' => 'Viaggi',
            ':ic' => '🧳',
            ':d' => 'Checklist rapida prima di partire per 2-3 giorni',
            ':cb' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $clDemoId = (int) $pdo->lastInsertId();
        $insClIt = $pdo->prepare('INSERT INTO reusable_checklist_items (checklist_id, label, is_checked, sort_order) VALUES (:cid, :lbl, :chk, :so)');
        $clDemoItems = [
            ['Documenti, patente e tessera sanitaria', 1, 10],
            ['Caricabatterie smartphone e powerbank', 1, 20],
            ['Chiudere finestre e tapparelle', 0, 30],
            ['Svuotare spazzatura e frigo da cibi in scadenza', 0, 40],
        ];
        foreach ($clDemoItems as $ci) {
            $insClIt->execute([':cid' => $clDemoId, ':lbl' => $ci[0], ':chk' => $ci[1], ':so' => $ci[2]]);
        }
        $summary['reusable_checklists'] = 1;

        $insCt = $pdo->prepare(
            'INSERT INTO household_contacts
                (name, role_category, phone, phone_alt, email, address, hours_or_notes, is_emergency, is_active, is_demo, created_by, created_at, updated_at)
             VALUES
                (:nm, :rc, :p1, :p2, :em, :addr, :hn, :emg, 1, 1, :cb, :ca, :ua)'
        );
        $insCt->execute([
            ':nm' => 'Clinica Veterinaria San Marco H24',
            ':rc' => 'Clinica veterinaria H24',
            ':p1' => '+39 02 9876543',
            ':p2' => '+39 333 1122334',
            ':em' => 'urgenze@vet-sanmarco.example',
            ':addr' => 'Via San Marco 18',
            ':hn' => 'Pronto soccorso H24 · Dr. Verdi (Luna e Milo)',
            ':emg' => 1,
            ':cb' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $insCt->execute([
            ':nm' => 'Termoidraulica Rossi',
            ':rc' => 'Caldaista',
            ':p1' => '+39 02 123456',
            ':p2' => null,
            ':em' => 'assistenza@rossicaldaie.example',
            ':addr' => null,
            ':hn' => 'Lun-Ven 08:30-18:00 · Codice impianto CALD-2021-884',
            ':emg' => 0,
            ':cb' => $actorUserId,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        $summary['household_contacts'] = 2;

        if (!$inTx) {
            $pdo->commit();
        }

        // Materializza le occorrenze future nel Calendario per i dati demo appena caricati
        if (function_exists('domo_recurrence_ensure_window')) {
            try {
                domo_recurrence_ensure_window($pdo, ['cleaning', 'maintenance', 'garden', 'personal_care'], $day(90), 90);
            } catch (Throwable $e) {
            }
        }
    } catch (Throwable $e) {
        if (!$inTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'inserted_total' => array_sum($summary),
        'summary' => $summary,
    ];
}
