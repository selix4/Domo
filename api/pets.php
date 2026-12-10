<?php
declare(strict_types=1);

/**
 * Domo - Modulo E: API Animali Domestici (anagrafica, vaccini, visite, terapie, antiparassitari e scorte).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/pet_activities.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_avatar_columns($pdo);

if ($method === 'GET') {
    $currentUser = domo_require_permission('pets', 'view', true);

    $activitySummary = domo_get_pets_activity_summary($pdo, $currentUser, 7);
    $activityByPet = [];
    foreach ($activitySummary as $as) {
        $activityByPet[(int) $as['pet']['id']] = $as;
    }

    $petsRaw = $pdo->query(
        'SELECT * FROM pets WHERE is_active = 1 ORDER BY name ASC'
    )->fetchAll();

    $pets = [];
    foreach ($petsRaw as $p) {
        $pid = (int) $p['id'];
        $p['id'] = $pid;
        $av = domo_avatar_payload('pet', $p);
        $p['avatar_type'] = $av['avatar_type'];
        $p['avatar_value'] = $av['avatar_value'];
        $p['avatar_color'] = $av['avatar_color'];
        $p['avatar_url'] = $av['avatar_url'];
        $p['activity_count'] = (int) ($activityByPet[$pid]['total_count'] ?? 0);
        $p['activity_hint'] = (string) ($activityByPet[$pid]['summary_hint'] ?? 'Tutto in ordine');
        $pets[] = $p;
    }

    $petIdFilter = (int) ($_GET['pet_id'] ?? 0);
    $careType = trim((string) ($_GET['care_type'] ?? ''));
    $onlyDue = ((int) ($_GET['only_due'] ?? 0)) === 1;

    $where = ['s.is_active = 1', 'p.is_active = 1'];
    $params = [];

    if ($petIdFilter > 0) {
        $where[] = 's.pet_id = :pet_id';
        $params[':pet_id'] = $petIdFilter;
    }
    if ($careType !== '') {
        $where[] = 's.care_type = :care_type';
        $params[':care_type'] = $careType;
    }

    $sql = 'SELECT s.*,
                   p.name AS pet_name,
                   p.species AS pet_species,
                   pr.name AS product_name,
                   pr.default_unit AS product_unit,
                   COALESCE(ul.display_name, ul.username) AS last_done_by_name
            FROM pet_care_schedules s
            INNER JOIN pets p ON p.id = s.pet_id
            LEFT JOIN products pr ON pr.id = s.product_id
            LEFT JOIN users ul ON ul.id = s.last_done_by
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY s.next_due_at ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $schedules = $stmt->fetchAll();

    if ($onlyDue) {
        $schedules = array_values(array_filter($schedules, static function (array $s): bool {
            $days = domo_days_until((string) ($s['next_due_at'] ?? ''));
            if ($days === null) {
                return false;
            }
            $window = max(7, max(0, (int) ($s['remind_days_before'] ?? 0)));
            return $days <= $window;
        }));
    }

    domo_json_ok([
        'pets' => $pets,
        'schedules' => $schedules,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('pets', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? '');

    // ------------------------------------------------------------------------
    // Anagrafica Animali
    // ------------------------------------------------------------------------
    if ($action === 'save_pet') {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $species = trim((string) ($data['species'] ?? ''));
        $breed = trim((string) ($data['breed'] ?? ''));
        $birthDate = trim((string) ($data['birth_date'] ?? ''));
        $weightRaw = trim((string) ($data['weight_kg'] ?? ''));
        $weight = $weightRaw !== '' ? max(0.0, (float) str_replace(',', '.', $weightRaw)) : null;
        $microchip = trim((string) ($data['microchip'] ?? ''));
        $vetInfo = trim((string) ($data['vet_info'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));

        if ($name === '' || $species === '') {
            domo_json_error('Nome e specie dell\'animale sono obbligatori.', 422);
        }
        if ($birthDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate)) {
            $birthDate = '';
        }

        $now = domo_now();

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE pets
                 SET name = :name, species = :species, breed = :breed, birth_date = :birth_date,
                     weight_kg = :weight, microchip = :microchip, vet_info = :vet_info,
                     notes = :notes, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':name' => mb_substr($name, 0, 100),
                ':species' => mb_substr($species, 0, 60),
                ':breed' => $breed !== '' ? mb_substr($breed, 0, 100) : null,
                ':birth_date' => $birthDate !== '' ? $birthDate : null,
                ':weight' => $weight,
                ':microchip' => $microchip !== '' ? mb_substr($microchip, 0, 64) : null,
                ':vet_info' => $vetInfo !== '' ? mb_substr($vetInfo, 0, 255) : null,
                ':notes' => $notes !== '' ? $notes : null,
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pets
                    (name, species, breed, birth_date, weight_kg, microchip, vet_info, notes,
                     is_active, created_by, created_at, updated_at)
                 VALUES
                    (:name, :species, :breed, :birth_date, :weight, :microchip, :vet_info, :notes,
                     1, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':name' => mb_substr($name, 0, 100),
                ':species' => mb_substr($species, 0, 60),
                ':breed' => $breed !== '' ? mb_substr($breed, 0, 100) : null,
                ':birth_date' => $birthDate !== '' ? $birthDate : null,
                ':weight' => $weight,
                ':microchip' => $microchip !== '' ? mb_substr($microchip, 0, 64) : null,
                ':vet_info' => $vetInfo !== '' ? mb_substr($vetInfo, 0, 255) : null,
                ':notes' => $notes !== '' ? $notes : null,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            domo_json_ok(['id' => (int) $pdo->lastInsertId()]);
        }
    }

    if ($action === 'delete_pet') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID animale non valido.', 422);
        }
        $oldStmt = $pdo->prepare('SELECT avatar_type, avatar_value FROM pets WHERE id = :id LIMIT 1');
        $oldStmt->execute([':id' => $id]);
        $oldPet = $oldStmt->fetch();
        if ($oldPet && ($oldPet['avatar_type'] ?? '') === 'upload' && !empty($oldPet['avatar_value'])) {
            $oldPath = domo_avatars_dir() . '/' . basename((string) $oldPet['avatar_value']);
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
        $stmt = $pdo->prepare('DELETE FROM pets WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    // ------------------------------------------------------------------------
    // Pianificazione Cure, Terapie, Vaccini, Visite e Scorte
    // ------------------------------------------------------------------------
    if ($action === 'save_care') {
        $id = (int) ($data['id'] ?? 0);
        $petId = (int) ($data['pet_id'] ?? 0);
        $careType = trim((string) ($data['care_type'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $dosage = trim((string) ($data['dosage_or_notes'] ?? ''));
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $isRecurring = (int) ($data['is_recurring'] ?? 1) === 1 ? 1 : 0;
        $recUnit = (string) ($data['recurrence_unit'] ?? 'days');
        $recValue = max(0, (int) ($data['recurrence_value'] ?? 1));
        $nextDueRaw = trim((string) ($data['next_due_at'] ?? ''));
        $remindDays = max(0, min(90, (int) ($data['remind_days_before'] ?? 1)));

        if ($petId <= 0 || $title === '') {
            domo_json_error('Seleziona un animale e inserisci il titolo della cura/promemoria.', 422);
        }
        if ($careType === '') {
            $careType = domo_lookup_default_label('pet_care_type', 'Farmaci');
        }
        $careType = mb_substr($careType, 0, 80);
        if (!in_array($recUnit, ['none', 'hours', 'days', 'weeks', 'months', 'years'], true)) {
            $recUnit = 'days';
        }
        if ($isRecurring === 0 || $recUnit === 'none' || $recValue <= 0) {
            $isRecurring = 0;
            $recUnit = 'none';
            $recValue = 0;
        }

        // Supporta input datetime-local ('YYYY-MM-DDTHH:MM') o solo data ('YYYY-MM-DD')
        $nextDueRaw = str_replace('T', ' ', $nextDueRaw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDueRaw)) {
            $nextDueAt = $nextDueRaw . ' 09:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $nextDueRaw)) {
            $nextDueAt = $nextDueRaw . ':00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $nextDueRaw)) {
            $nextDueAt = $nextDueRaw;
        } else {
            $nextDueAt = date('Y-m-d 09:00:00');
        }

        $now = domo_now();
        domo_ensure_recurrence_schema($pdo);
        $recEnd = domo_parse_recurrence_end($data);

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE pet_care_schedules
                 SET pet_id = :pet_id, care_type = :care_type, title = :title,
                     dosage_or_notes = :dosage, product_id = :product_id,
                     is_recurring = :is_rec, recurrence_unit = :rec_unit, recurrence_value = :rec_val,
                     recurrence_end_mode = :rec_end_mode, end_after_count = :end_after_count, end_until_date = :end_until_date,
                     next_due_at = :next_due, remind_days_before = :remind, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':pet_id' => $petId,
                ':care_type' => $careType,
                ':title' => mb_substr($title, 0, 191),
                ':dosage' => $dosage !== '' ? $dosage : null,
                ':product_id' => $productId,
                ':is_rec' => $isRecurring,
                ':rec_unit' => $recUnit,
                ':rec_val' => $recValue,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':next_due' => $nextDueAt,
                ':remind' => $remindDays,
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_recurrence_rebuild_pending_for_series($pdo, 'pets', $id, false);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pet_care_schedules
                    (pet_id, care_type, title, dosage_or_notes, product_id, is_recurring,
                     recurrence_unit, recurrence_value, recurrence_end_mode, end_after_count, end_until_date,
                     next_due_at, remind_days_before,
                     is_active, created_by, created_at, updated_at)
                 VALUES
                    (:pet_id, :care_type, :title, :dosage, :product_id, :is_rec,
                     :rec_unit, :rec_val, :rec_end_mode, :end_after_count, :end_until_date,
                     :next_due, :remind,
                     1, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':pet_id' => $petId,
                ':care_type' => $careType,
                ':title' => mb_substr($title, 0, 191),
                ':dosage' => $dosage !== '' ? $dosage : null,
                ':product_id' => $productId,
                ':is_rec' => $isRecurring,
                ':rec_unit' => $recUnit,
                ':rec_val' => $recValue,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':next_due' => $nextDueAt,
                ':remind' => $remindDays,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $newId = (int) $pdo->lastInsertId();
            domo_recurrence_rebuild_pending_for_series($pdo, 'pets', $newId, true);
            domo_json_ok(['id' => $newId]);
        }
    }

    if ($action === 'complete_care') {
        $id = (int) ($data['id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));

        $stmt = $pdo->prepare(
            'SELECT s.*, p.name AS pet_name
             FROM pet_care_schedules s
             INNER JOIN pets p ON p.id = s.pet_id
             WHERE s.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $care = $stmt->fetch();
        if (!$care) {
            domo_json_error('Promemoria animale non trovato.', 404);
        }

        $now = domo_now();
        $isRecurring = (int) $care['is_recurring'] === 1
            && (string) $care['recurrence_unit'] !== 'none'
            && (int) $care['recurrence_value'] > 0;

        if ($isRecurring) {
            $nextDue = domo_compute_next_recurrence(
                $now,
                (string) $care['recurrence_unit'],
                (int) $care['recurrence_value'],
                false
            );
            $stillActive = 1;
        } else {
            $nextDue = (string) $care['next_due_at'];
            $stillActive = 0;
        }

        $upd = $pdo->prepare(
            'UPDATE pet_care_schedules
             SET last_done_at = :done_at,
                 last_done_by = :done_by,
                 next_due_at = :next_due,
                 is_active = :active,
                 updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':done_at' => $now,
            ':done_by' => (int) $currentUser['id'],
            ':next_due' => $nextDue,
            ':active' => $stillActive,
            ':now' => $now,
            ':id' => $id,
        ]);

        $details = trim((string) ($care['dosage_or_notes'] ?? ''));
        if ($isRecurring) {
            $details = ($details !== '' ? $details . ' · ' : '') . 'Prossima: ' . domo_format_datetime($nextDue);
        }
        if ($notes !== '') {
            $details = ($details !== '' ? $details . ' · ' : '') . $notes;
        }

        domo_log_history(
            'pets',
            'administered',
            $id,
            $care['pet_name'] . ' — ' . $care['title'],
            $details,
            $currentUser
        );

        domo_json_ok([
            'next_due_at' => $nextDue,
            'is_active' => $stillActive,
        ]);
    }

    if ($action === 'order_supply') {
        if (!domo_can_operate('shopping', $currentUser)) {
            domo_json_error('Non hai il permesso di aggiungere articoli alla Lista della Spesa.', 403);
        }

        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT s.*, p.name AS pet_name, pr.name AS product_name, pr.default_unit AS product_unit
             FROM pet_care_schedules s
             INNER JOIN pets p ON p.id = s.pet_id
             LEFT JOIN products pr ON pr.id = s.product_id
             WHERE s.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $care = $stmt->fetch();
        if (!$care) {
            domo_json_error('Voce non trovata.', 404);
        }

        $itemName = !empty($care['product_name'])
            ? (string) $care['product_name']
            : ($care['title'] . ' (' . $care['pet_name'] . ')');
        $unit = !empty($care['product_unit']) ? (string) $care['product_unit'] : 'pz';
        $now = domo_now();

        $ins = $pdo->prepare(
            'INSERT INTO shopping_items
                (product_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
             VALUES
                (:product_id, :item_name, :category, 1, :unit, :priority, :status, :source_type, :notes, :added_by, :created_at, :updated_at)'
        );
        $ins->execute([
            ':product_id' => !empty($care['product_id']) ? (int) $care['product_id'] : null,
            ':item_name' => mb_substr($itemName, 0, 191),
            ':category' => 'Animali',
            ':unit' => $unit,
            ':priority' => 'normal',
            ':status' => 'pending',
            ':source_type' => 'pet_supply',
            ':notes' => 'Per ' . $care['pet_name'],
            ':added_by' => (int) $currentUser['id'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        domo_json_ok(['shopping_id' => (int) $pdo->lastInsertId()]);
    }

    if ($action === 'delete_care') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM pet_care_schedules WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
