<?php
declare(strict_types=1);

/**
 * Domo - API Modulo Cura della Persona (personal_care) con Privacy Granulare a Doppio Livello.
 *
 * Regole di sicurezza e privacy:
 * - Ogni record con is_private = 1 e strettamente confinato al proprietario (owner_user_id = currentUser.id),
 *   invisibile a tutti gli altri familiari incluso l'amministratore.
 * - I record con is_private = 0 sono visibili ai familiari autorizzati sul modulo personal_care,
 *   e modificabili dal proprietario o da un caregiver esplicitamente delegato (personal_care_delegations).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_recurrence_schema($pdo);
domo_ensure_personal_care_schema($pdo);

if ($method === 'GET') {
    $currentUser = domo_require_permission('personal_care', 'view', true);
    $uid = (int) $currentUser['id'];

    $scope = trim((string) ($_GET['scope'] ?? 'due')); // due | all
    $person = trim((string) ($_GET['person'] ?? 'all')); // all | mine | <user_id>
    $careType = trim((string) ($_GET['care_type'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $includeInactive = (int) ($_GET['include_inactive'] ?? 0) === 1;

    $where = [domo_personal_care_visibility_sql('s', ':pc_uid')];
    $params = [':pc_uid' => $uid];

    if (!$includeInactive) {
        $where[] = 's.is_active = 1';
    }
    if ($person === 'mine') {
        $where[] = 's.owner_user_id = :only_mine';
        $params[':only_mine'] = $uid;
    } elseif (ctype_digit($person) && (int) $person > 0) {
        $where[] = 's.owner_user_id = :person_uid';
        $params[':person_uid'] = (int) $person;
    }
    if ($careType !== '') {
        $where[] = 's.care_type = :ct';
        $params[':ct'] = $careType;
    }
    if ($scope === 'due') {
        $where[] = 's.next_due_at <= :due_limit';
        $params[':due_limit'] = date('Y-m-d 23:59:59', strtotime('+14 days'));
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(s.title LIKE :q1 OR COALESCE(s.dosage_or_notes, '') LIKE :q2 OR COALESCE(s.doctor_or_location, '') LIKE :q3 OR s.care_type LIKE :q4)";
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }

    $sql = 'SELECT s.*,
                   COALESCE(u.display_name, u.username) AS owner_name,
                   u.username AS owner_username,
                   pi.custom_name AS pantry_name,
                   pi.quantity AS pantry_quantity,
                   pi.unit AS pantry_unit,
                   pi.min_threshold AS pantry_min_threshold,
                   pi.expiry_date AS pantry_expiry_date,
                   (SELECT COUNT(*) FROM attachments a WHERE a.entity_type = \'personal_care\' AND a.entity_id = s.id) AS attachments_count
            FROM personal_care_schedules s
            INNER JOIN users u ON u.id = s.owner_user_id
            LEFT JOIN pantry_items pi ON pi.id = s.pantry_item_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY s.next_due_at ASC, CASE WHEN s.due_time IS NULL OR s.due_time = \'\' THEN 1 ELSE 0 END ASC, s.due_time ASC, s.title ASC';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    $items = [];
    foreach ($rows as $r) {
        // Doppio controllo difensivo lato PHP
        if (!domo_personal_care_can_view_item($r, $currentUser)) {
            continue;
        }
        $r['id'] = (int) $r['id'];
        $r['owner_user_id'] = (int) $r['owner_user_id'];
        $r['is_private'] = (int) ($r['is_private'] ?? 1);
        $r['is_recurring'] = domo_series_is_recurring('personal_care', $r);
        $r['is_owner'] = ($r['owner_user_id'] === $uid);
        $r['can_operate'] = domo_personal_care_can_operate_item($pdo, $r, $currentUser);
        $r['attachments_count'] = (int) ($r['attachments_count'] ?? 0);
        $r['due_date'] = substr((string) $r['next_due_at'], 0, 10);
        $r['due_time'] = domo_normalize_time(
            $r['due_time'] !== null && trim((string) $r['due_time']) !== ''
                ? (string) $r['due_time']
                : (strlen((string) $r['next_due_at']) >= 16 && substr((string) $r['next_due_at'], 11, 5) !== '00:00' ? substr((string) $r['next_due_at'], 11, 5) : null)
        );
        $r['stock_info'] = domo_personal_care_stock_info($r);
        $items[] = $r;
    }

    // Familiari visibili nel filtro (solo quelli con voci condivise attive o delegati all'utente corrente)
    $delegatedMap = domo_personal_care_delegated_owners($pdo, $uid, true);
    $sharedOwnersStmt = $pdo->query(
        'SELECT DISTINCT u.id, u.username, u.display_name
         FROM personal_care_schedules s
         INNER JOIN users u ON u.id = s.owner_user_id
         WHERE s.is_active = 1 AND s.is_private = 0 AND u.is_active = 1
         ORDER BY u.display_name ASC'
    );
    $peopleById = [];
    foreach ($sharedOwnersStmt->fetchAll() as $p) {
        $pid = (int) $p['id'];
        if ($pid !== $uid) {
            $peopleById[$pid] = [
                'id' => $pid,
                'name' => (string) ($p['display_name'] ?: $p['username']),
                'is_delegated' => !empty($delegatedMap[$pid]),
            ];
        }
    }
    if (!empty($delegatedMap)) {
        $delIds = array_keys($delegatedMap);
        $placeholders = [];
        $dParams = [];
        foreach ($delIds as $idx => $did) {
            $ph = ':d' . $idx;
            $placeholders[] = $ph;
            $dParams[$ph] = $did;
        }
        $dSt = $pdo->prepare('SELECT id, username, display_name FROM users WHERE is_active = 1 AND id IN (' . implode(',', $placeholders) . ')');
        $dSt->execute($dParams);
        foreach ($dSt->fetchAll() as $p) {
            $pid = (int) $p['id'];
            if ($pid !== $uid) {
                $peopleById[$pid] = [
                    'id' => $pid,
                    'name' => (string) ($p['display_name'] ?: $p['username']),
                    'is_delegated' => true,
                ];
            }
        }
    }

    $manageableOwners = [
        [
            'id' => $uid,
            'name' => (string) ($currentUser['display_name'] ?: $currentUser['username']) . ' (Io)',
            'is_self' => true,
        ],
    ];
    foreach ($peopleById as $p) {
        if (!empty($p['is_delegated'])) {
            $manageableOwners[] = [
                'id' => $p['id'],
                'name' => $p['name'] . ' (Delega)',
                'is_self' => false,
            ];
        }
    }

    domo_json_ok([
        'items' => $items,
        'visible_people' => array_values($peopleById),
        'manageable_owners' => $manageableOwners,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('personal_care', 'operate', true);
    $uid = (int) $currentUser['id'];
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? 'save'));
    $now = domo_now();

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $careType = trim((string) ($data['care_type'] ?? '')) ?: 'Terapie & Farmaci';
        $dosage = trim((string) ($data['dosage_or_notes'] ?? ''));
        $doctorLoc = trim((string) ($data['doctor_or_location'] ?? ''));
        $dueDate = trim((string) ($data['due_date'] ?? date('Y-m-d')));
        $rawDueTime = trim((string) ($data['due_time'] ?? ''));
        $dueTime = domo_normalize_time($rawDueTime);
        $remindDays = max(0, min(60, (int) ($data['remind_days_before'] ?? 0)));
        $isRecurring = ((int) ($data['is_recurring'] ?? 0)) === 1 ? 1 : 0;
        $recUnit = trim((string) ($data['recurrence_unit'] ?? 'none'));
        $recVal = max(1, min(365, (int) ($data['recurrence_value'] ?? 1)));
        $pantryItemId = !empty($data['pantry_item_id']) ? (int) $data['pantry_item_id'] : null;
        $doseQty = max(0.1, min(1000.0, (float) str_replace(',', '.', (string) ($data['dose_quantity'] ?? 1))));
        $discreetShop = array_key_exists('discreet_shopping_label', $data)
            ? (((int) $data['discreet_shopping_label']) === 1 ? 1 : 0)
            : 1;
        $isActive = array_key_exists('is_active', $data) ? (((int) $data['is_active']) === 1 ? 1 : 0) : 1;

        if ($title === '') {
            domo_json_error('Inserisci il titolo della terapia, visita o promemoria.', 422);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $dueDate = date('Y-m-d');
        }
        if ($rawDueTime !== '' && $dueTime === null) {
            domo_json_error('Orario non valido (usa il formato HH:MM, es. 08:30).', 422);
        }
        if (!in_array($recUnit, ['none', 'hours', 'days', 'weeks', 'months', 'years'], true)) {
            $recUnit = 'none';
        }
        if ($isRecurring === 0 || $recUnit === 'none') {
            $isRecurring = 0;
            $recUnit = 'none';
            $recVal = 1;
        }

        $nextDueAt = $dueDate . ' ' . ($dueTime ?: '00:00') . ':00';
        $recEnd = domo_parse_recurrence_end($data);

        // Privacy sicura di default: is_private = 1 se non esplicitamente disattivato
        $requestedPrivate = array_key_exists('is_private', $data)
            ? (((int) $data['is_private']) === 1 ? 1 : 0)
            : 1;

        if ($id > 0) {
            $st = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
            $st->execute([':id' => $id]);
            $existing = $st->fetch();
            if (!$existing) {
                domo_json_error('Voce Cura Persona non trovata.', 404);
            }
            if (!domo_personal_care_can_operate_item($pdo, $existing, $currentUser)) {
                domo_json_error('Non sei autorizzato a modificare questa voce.', 403);
            }

            $ownerId = (int) $existing['owner_user_id'];
            // Solo il proprietario puo rendere privata una voce; un caregiver delegato gestisce solo voci condivise
            $finalPrivate = ($ownerId === $uid) ? $requestedPrivate : 0;

            $upd = $pdo->prepare(
                'UPDATE personal_care_schedules
                 SET care_type = :ct,
                     title = :title,
                     dosage_or_notes = :dosage,
                     doctor_or_location = :doc,
                     is_private = :priv,
                     is_recurring = :is_rec,
                     recurrence_unit = :rec_u,
                     recurrence_value = :rec_v,
                     recurrence_end_mode = :end_m,
                     end_after_count = :end_c,
                     end_until_date = :end_d,
                     next_due_at = :next_due,
                     due_time = :due_time,
                     remind_days_before = :rem,
                     pantry_item_id = :pid,
                     dose_quantity = :dq,
                     discreet_shopping_label = :dsl,
                     is_active = :active,
                     updated_at = :u
                 WHERE id = :id'
            );
            $upd->execute([
                ':ct' => mb_substr($careType, 0, 80),
                ':title' => mb_substr($title, 0, 191),
                ':dosage' => $dosage !== '' ? $dosage : null,
                ':doc' => $doctorLoc !== '' ? mb_substr($doctorLoc, 0, 191) : null,
                ':priv' => $finalPrivate,
                ':is_rec' => $isRecurring,
                ':rec_u' => $recUnit,
                ':rec_v' => $recVal,
                ':end_m' => $recEnd['mode'],
                ':end_c' => $recEnd['after_count'],
                ':end_d' => $recEnd['until_date'],
                ':next_due' => $nextDueAt,
                ':due_time' => $dueTime,
                ':rem' => $remindDays,
                ':pid' => $pantryItemId,
                ':dq' => $doseQty,
                ':dsl' => $discreetShop,
                ':active' => $isActive,
                ':u' => $now,
                ':id' => $id,
            ]);

            domo_recurrence_rebuild_pending_for_series($pdo, 'personal_care', $id, false);
            domo_json_ok(['id' => $id, 'is_private' => $finalPrivate]);
        }

        // Creazione nuova voce
        $ownerId = !empty($data['owner_user_id']) ? (int) $data['owner_user_id'] : $uid;
        $finalPrivate = ($ownerId === $uid) ? $requestedPrivate : 0;
        if (!domo_personal_care_can_create_for($pdo, $ownerId, $currentUser, $finalPrivate === 1)) {
            domo_json_error('Non disponi di delega Caregiver per creare voci per questo familiare.', 403);
        }

        $ins = $pdo->prepare(
            'INSERT INTO personal_care_schedules
                (owner_user_id, created_by, care_type, title, dosage_or_notes, doctor_or_location,
                 is_private, is_recurring, recurrence_unit, recurrence_value,
                 recurrence_end_mode, end_after_count, end_until_date,
                 next_due_at, due_time, remind_days_before,
                 pantry_item_id, dose_quantity, discreet_shopping_label,
                 is_active, created_at, updated_at)
             VALUES
                (:owner, :cby, :ct, :title, :dosage, :doc,
                 :priv, :is_rec, :rec_u, :rec_v,
                 :end_m, :end_c, :end_d,
                 :next_due, :due_time, :rem,
                 :pid, :dq, :dsl,
                 :active, :c, :u)'
        );
        $ins->execute([
            ':owner' => $ownerId,
            ':cby' => $uid,
            ':ct' => mb_substr($careType, 0, 80),
            ':title' => mb_substr($title, 0, 191),
            ':dosage' => $dosage !== '' ? $dosage : null,
            ':doc' => $doctorLoc !== '' ? mb_substr($doctorLoc, 0, 191) : null,
            ':priv' => $finalPrivate,
            ':is_rec' => $isRecurring,
            ':rec_u' => $recUnit,
            ':rec_v' => $recVal,
            ':end_m' => $recEnd['mode'],
            ':end_c' => $recEnd['after_count'],
            ':end_d' => $recEnd['until_date'],
            ':next_due' => $nextDueAt,
            ':due_time' => $dueTime,
            ':rem' => $remindDays,
            ':pid' => $pantryItemId,
            ':dq' => $doseQty,
            ':dsl' => $discreetShop,
            ':active' => $isActive,
            ':c' => $now,
            ':u' => $now,
        ]);
        $newId = (int) $pdo->lastInsertId();
        domo_recurrence_rebuild_pending_for_series($pdo, 'personal_care', $newId, true);

        domo_json_ok(['id' => $newId, 'is_private' => $finalPrivate], 201);
    }

    if ($action === 'complete') {
        $id = (int) ($data['id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));
        $st = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $item = $st->fetch();
        if (!$item) {
            domo_json_error('Voce Cura Persona non trovata.', 404);
        }
        if (!domo_personal_care_can_operate_item($pdo, $item, $currentUser)) {
            domo_json_error('Permessi insufficienti per registrare questa voce.', 403);
        }

        $pdo->beginTransaction();
        try {
            $res = domo_personal_care_complete_item($pdo, $item, $currentUser, $notes);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore registrazione assunzione: ' . $e->getMessage(), 500);
        }

        $msg = 'Registrato!';
        if (!empty($res['next_due_at'])) {
            $msg .= ' Prossima: ' . domo_format_datetime((string) $res['next_due_at']);
        }
        if (!empty($res['stock_message'])) {
            $msg .= ' · ' . $res['stock_message'];
        }
        if (!empty($res['reordered'])) {
            $msg .= ' · Riordino aggiunto in Lista Spesa.';
        }

        domo_json_ok($res + ['completed' => true, 'message' => $msg]);
    }

    if ($action === 'toggle_privacy') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $item = $st->fetch();
        if (!$item) {
            domo_json_error('Voce non trovata.', 404);
        }
        if ((int) $item['owner_user_id'] !== $uid) {
            domo_json_error('Solo il proprietario puo cambiare la privacy di questa voce.', 403);
        }

        $nextPriv = ((int) $item['is_private'] === 1) ? 0 : 1;
        $pdo->prepare('UPDATE personal_care_schedules SET is_private = :p, updated_at = :u WHERE id = :id')
            ->execute([':p' => $nextPriv, ':u' => $now, ':id' => $id]);

        domo_json_ok([
            'id' => $id,
            'is_private' => $nextPriv,
            'message' => $nextPriv === 1 ? 'Voce impostata come Privata (visibile solo a te).' : 'Voce condivisa con i familiari autorizzati.',
        ]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
