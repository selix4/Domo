<?php
declare(strict_types=1);

/**
 * Domo - Modulo G: API Storico Operativo (solo event log pratico).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();

if ($method === 'GET') {
    $currentUser = domo_require_permission('history', 'view', true);
    domo_ensure_personal_care_schema($pdo);

    $domain = trim((string) ($_GET['domain'] ?? ''));
    $userId = (int) ($_GET['user_id'] ?? 0);
    $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
    $dateTo = trim((string) ($_GET['date_to'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $limit = max(10, min(500, (int) ($_GET['limit'] ?? 150)));

    $where = [];
    $params = [];

    // Privacy rigorosa e coerenza permessi (moduli disattivati + ruolo limited)
    $where[] = '(COALESCE(is_private, 0) = 0 OR owner_user_id = :hist_self_uid)';
    $params[':hist_self_uid'] = (int) $currentUser['id'];

    $allDomains = ['shopping', 'pantry', 'cleaning', 'maintenance', 'pets', 'garden', 'personal_care', 'recipes', 'household_board'];
    $allowedDomains = [];
    foreach ($allDomains as $dKey) {
        if (domo_can_view($dKey, $currentUser)) {
            $allowedDomains[] = $dKey;
        }
    }

    if (empty($allowedDomains)) {
        domo_json_ok(['items' => []]);
    }

    if ($domain !== '') {
        if (!in_array($domain, $allowedDomains, true)) {
            domo_json_ok(['items' => []]);
        }
        $where[] = 'domain = :domain';
        $params[':domain'] = $domain;
    } else {
        $domPh = [];
        foreach ($allowedDomains as $idx => $dKey) {
            $k = ':ad_' . $idx;
            $domPh[] = $k;
            $params[$k] = $dKey;
        }
        $where[] = 'domain IN (' . implode(', ', $domPh) . ')';
    }
    if ($userId > 0) {
        $where[] = 'performed_by = :uid';
        $params[':uid'] = $userId;
    }
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = 'performed_at >= :date_from';
        $params[':date_from'] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = 'performed_at <= :date_to';
        $params[':date_to'] = $dateTo . ' 23:59:59';
    }
    if ($q !== '') {
        $where[] = '(title LIKE :q1 OR COALESCE(details, \'\') LIKE :q2)';
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
    }

    $sql = 'SELECT * FROM operational_history';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY performed_at DESC, id DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    domo_json_ok([
        'items' => $stmt->fetchAll(),
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('history', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'log');

    if ($action === 'log') {
        $domain = (string) ($data['domain'] ?? 'maintenance');
        $title = trim((string) ($data['title'] ?? ''));
        $details = trim((string) ($data['details'] ?? ''));

        if ($title === '') {
            domo_json_error('Inserisci una breve descrizione dell\'attivita svolta.', 422);
        }

        domo_log_history($domain, 'manual_log', null, $title, $details, $currentUser);
        domo_json_ok(['logged' => true]);
    }

    if ($action === 'delete') {
        if (!domo_is_admin($currentUser)) {
            domo_json_error('Solo un amministratore puo rimuovere voci dallo storico operativo.', 403);
        }
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $stmt = $pdo->prepare(
            'DELETE FROM operational_history
             WHERE id = :id AND (COALESCE(is_private, 0) = 0 OR owner_user_id = :self_uid)'
        );
        $stmt->execute([':id' => $id, ':self_uid' => (int) $currentUser['id']]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
