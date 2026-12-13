<?php
declare(strict_types=1);

/**
 * Domo - API Modulo Bacheca & Rubrica Casa (household_board):
 * - Note condivise / post-it con tag, colore, scadenza, archiviazione e fissaggio in Dashboard
 * - Liste di controllo riutilizzabili (checklist) con spunta rapida e pulsante "Resetta spunte"
 * - Rubrica contatti utili e di emergenza con telefono, email, orari/note e allegati protetti.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_household_board_schema($pdo);

// ----------------------------------------------------------------------------
// GET: Caricamento note, checklist riutilizzabili e rubrica contatti
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    domo_require_permission('household_board', 'view', true);

    $section = trim((string) ($_GET['section'] ?? 'all')); // all | notes | checklists | contacts
    $includeArchived = (int) ($_GET['include_archived'] ?? 0) === 1;
    $q = trim((string) ($_GET['q'] ?? ''));
    $catFilter = trim((string) ($_GET['category'] ?? ''));

    $out = [];

    if ($section === 'all' || $section === 'notes') {
        $where = [];
        $params = [];
        if (!$includeArchived) {
            $where[] = 'n.is_archived = 0';
        }
        if ($q !== '') {
            $where[] = '(n.title LIKE :nq1 OR COALESCE(n.content, \'\') LIKE :nq2 OR COALESCE(n.tag, \'\') LIKE :nq3)';
            $like = '%' . $q . '%';
            $params[':nq1'] = $like;
            $params[':nq2'] = $like;
            $params[':nq3'] = $like;
        }
        $sql = 'SELECT n.*, COALESCE(u.display_name, u.username) AS author_name
                FROM household_notes n
                LEFT JOIN users u ON u.id = COALESCE(n.updated_by, n.created_by)';
        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY n.is_archived ASC, n.is_pinned DESC,
                           CASE WHEN n.expires_at IS NULL THEN 1 ELSE 0 END ASC,
                           n.expires_at ASC, n.updated_at DESC
                  LIMIT 200';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $out['notes'] = $st->fetchAll();
    }

    if ($section === 'all' || $section === 'checklists') {
        $lists = $pdo->query(
            'SELECT * FROM reusable_checklists WHERE is_active = 1 ORDER BY sort_order ASC, title ASC LIMIT 100'
        )->fetchAll();

        $listIds = array_map(static fn (array $r): int => (int) $r['id'], $lists);
        $itemsByList = [];
        if (!empty($listIds)) {
            $ph = implode(',', array_fill(0, count($listIds), '?'));
            $iSt = $pdo->prepare(
                "SELECT * FROM reusable_checklist_items WHERE checklist_id IN ({$ph}) ORDER BY sort_order ASC, id ASC"
            );
            $iSt->execute($listIds);
            foreach ($iSt->fetchAll() as $it) {
                $itemsByList[(int) $it['checklist_id']][] = $it;
            }
        }

        $qLow = mb_strtolower($q);
        $filteredLists = [];
        foreach ($lists as $cl) {
            $cid = (int) $cl['id'];
            $items = $itemsByList[$cid] ?? [];
            if ($qLow !== '') {
                $hay = mb_strtolower((string) $cl['title'] . ' ' . (string) ($cl['category'] ?? '') . ' ' . (string) ($cl['description'] ?? ''));
                foreach ($items as $it) {
                    $hay .= ' ' . mb_strtolower((string) $it['label']);
                }
                if (!str_contains($hay, $qLow)) {
                    continue;
                }
            }
            $total = count($items);
            $checked = 0;
            foreach ($items as $it) {
                if ((int) ($it['is_checked'] ?? 0) === 1) {
                    $checked++;
                }
            }
            $cl['items'] = $items;
            $cl['total_count'] = $total;
            $cl['checked_count'] = $checked;
            $cl['progress_pct'] = $total > 0 ? (int) round(($checked / $total) * 100) : 0;
            $filteredLists[] = $cl;
        }
        $out['checklists'] = $filteredLists;
    }

    if ($section === 'all' || $section === 'contacts') {
        $where = ['c.is_active = 1'];
        $params = [];
        if ($catFilter !== '') {
            if ($catFilter === '__emergency__') {
                $where[] = 'c.is_emergency = 1';
            } else {
                $where[] = 'c.role_category = :cat';
                $params[':cat'] = $catFilter;
            }
        }
        if ($q !== '') {
            $where[] = '(c.name LIKE :cq1 OR c.role_category LIKE :cq2 OR COALESCE(c.phone, \'\') LIKE :cq3 OR COALESCE(c.hours_or_notes, \'\') LIKE :cq4)';
            $like = '%' . $q . '%';
            $params[':cq1'] = $like;
            $params[':cq2'] = $like;
            $params[':cq3'] = $like;
            $params[':cq4'] = $like;
        }
        $sql = 'SELECT c.* FROM household_contacts c WHERE ' . implode(' AND ', $where)
             . ' ORDER BY c.is_emergency DESC, c.role_category ASC, c.name ASC LIMIT 200';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $contacts = $st->fetchAll();

        // Conteggio allegati protetti per contatto
        $attCounts = [];
        try {
            $aRows = $pdo->query(
                "SELECT entity_id, COUNT(*) AS cnt FROM attachments WHERE entity_type = 'household_contact' GROUP BY entity_id"
            )->fetchAll();
            foreach ($aRows as $ar) {
                $attCounts[(int) $ar['entity_id']] = (int) $ar['cnt'];
            }
        } catch (Throwable $e) {
        }
        foreach ($contacts as &$c) {
            $c['attachments_count'] = $attCounts[(int) $c['id']] ?? 0;
        }
        unset($c);

        $out['contacts'] = $contacts;
    }

    domo_json_ok($out);
}

// ----------------------------------------------------------------------------
// POST: Azioni su Note, Checklist Riutilizzabili e Contatti
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('household_board', 'operate', true);
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? ''));
    $uid = (int) $currentUser['id'];
    $now = domo_now();

    // ========================================================================
    // 1. NOTE CONDIVISE / POST-IT
    // ========================================================================
    if ($action === 'save_note') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            domo_json_error('Inserisci il titolo della nota.', 422);
        }
        $content = trim((string) ($data['content'] ?? ''));
        $tag = trim((string) ($data['tag'] ?? ''));
        $color = trim((string) ($data['color'] ?? '#f59e0b'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#f59e0b';
        }
        $expiresAt = trim((string) ($data['expires_at'] ?? ''));
        if ($expiresAt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresAt)) {
            domo_json_error('Data di scadenza non valida (attesa YYYY-MM-DD).', 422);
        }
        $isPinned = !empty($data['is_pinned']) ? 1 : 0;

        if ($id > 0) {
            $pdo->prepare(
                'UPDATE household_notes
                 SET title = :t, content = :c, tag = :tag, color = :col, expires_at = :exp,
                     is_pinned = :pin, updated_by = :ub, updated_at = :ua
                 WHERE id = :id'
            )->execute([
                ':t' => mb_substr($title, 0, 191),
                ':c' => $content !== '' ? $content : null,
                ':tag' => $tag !== '' ? mb_substr($tag, 0, 60) : null,
                ':col' => $color,
                ':exp' => $expiresAt !== '' ? $expiresAt : null,
                ':pin' => $isPinned,
                ':ub' => $uid,
                ':ua' => $now,
                ':id' => $id,
            ]);
            domo_json_ok(['saved' => true, 'id' => $id]);
        }

        $pdo->prepare(
            'INSERT INTO household_notes
                (title, content, tag, color, expires_at, is_pinned, is_archived, created_by, updated_by, created_at, updated_at)
             VALUES
                (:t, :c, :tag, :col, :exp, :pin, 0, :cb, :ub, :ca, :ua)'
        )->execute([
            ':t' => mb_substr($title, 0, 191),
            ':c' => $content !== '' ? $content : null,
            ':tag' => $tag !== '' ? mb_substr($tag, 0, 60) : null,
            ':col' => $color,
            ':exp' => $expiresAt !== '' ? $expiresAt : null,
            ':pin' => $isPinned,
            ':cb' => $uid,
            ':ub' => $uid,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        domo_json_ok(['saved' => true, 'id' => (int) $pdo->lastInsertId()]);
    }

    if ($action === 'toggle_pin_note') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT is_pinned FROM household_notes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            domo_json_error('Nota non trovata.', 404);
        }
        $next = ((int) $cur === 1) ? 0 : 1;
        $pdo->prepare('UPDATE household_notes SET is_pinned = :p, updated_by = :ub, updated_at = :u WHERE id = :id')
            ->execute([':p' => $next, ':ub' => $uid, ':u' => $now, ':id' => $id]);
        domo_json_ok([
            'is_pinned' => $next,
            'message' => $next === 1 ? 'Nota fissata in Dashboard!' : 'Nota rimossa dalla Dashboard.',
        ]);
    }

    if ($action === 'toggle_archive_note') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT is_archived FROM household_notes WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            domo_json_error('Nota non trovata.', 404);
        }
        $next = ((int) $cur === 1) ? 0 : 1;
        // Archiviando una nota la rimuove dal fissaggio Dashboard
        $pdo->prepare('UPDATE household_notes SET is_archived = :a, is_pinned = CASE WHEN :a2 = 1 THEN 0 ELSE is_pinned END, updated_by = :ub, updated_at = :u WHERE id = :id')
            ->execute([':a' => $next, ':a2' => $next, ':ub' => $uid, ':u' => $now, ':id' => $id]);
        domo_json_ok(['is_archived' => $next]);
    }

    if ($action === 'delete_note') {
        $id = (int) ($data['id'] ?? 0);
        $pdo->prepare('DELETE FROM household_notes WHERE id = :id')->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    // ========================================================================
    // 2. LISTE DI CONTROLLO RIUTILIZZABILI (CHECKLIST)
    // ========================================================================
    if ($action === 'save_checklist') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            domo_json_error('Inserisci il titolo della checklist.', 422);
        }
        $category = trim((string) ($data['category'] ?? 'Casa')) ?: 'Casa';
        $icon = trim((string) ($data['icon'] ?? '📋')) ?: '📋';
        $description = trim((string) ($data['description'] ?? ''));
        $rawItems = is_array($data['items'] ?? null) ? $data['items'] : null;

        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $pdo->prepare(
                    'UPDATE reusable_checklists
                     SET title = :t, category = :c, icon = :ic, description = :d, updated_at = :u
                     WHERE id = :id'
                )->execute([
                    ':t' => mb_substr($title, 0, 191),
                    ':c' => mb_substr($category, 0, 60),
                    ':ic' => mb_substr($icon, 0, 16),
                    ':d' => $description !== '' ? $description : null,
                    ':u' => $now,
                    ':id' => $id,
                ]);
                $checklistId = $id;
            } else {
                $pdo->prepare(
                    'INSERT INTO reusable_checklists
                        (title, category, icon, description, sort_order, is_active, created_by, created_at, updated_at)
                     VALUES
                        (:t, :c, :ic, :d, 0, 1, :cb, :ca, :ua)'
                )->execute([
                    ':t' => mb_substr($title, 0, 191),
                    ':c' => mb_substr($category, 0, 60),
                    ':ic' => mb_substr($icon, 0, 16),
                    ':d' => $description !== '' ? $description : null,
                    ':cb' => $uid,
                    ':ca' => $now,
                    ':ua' => $now,
                ]);
                $checklistId = (int) $pdo->lastInsertId();
            }

            if ($rawItems !== null && $id === 0) {
                $insIt = $pdo->prepare(
                    'INSERT INTO reusable_checklist_items (checklist_id, label, is_checked, sort_order) VALUES (:cid, :lbl, 0, :ord)'
                );
                $ord = 10;
                foreach ($rawItems as $lbl) {
                    $txt = trim((string) $lbl);
                    if ($txt === '') {
                        continue;
                    }
                    $insIt->execute([':cid' => $checklistId, ':lbl' => mb_substr($txt, 0, 191), ':ord' => $ord]);
                    $ord += 10;
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore salvataggio checklist: ' . $e->getMessage(), 500);
        }

        domo_json_ok(['saved' => true, 'id' => $checklistId]);
    }

    if ($action === 'create_from_template') {
        $tplKey = trim((string) ($data['template_key'] ?? ''));
        $templates = domo_household_checklist_templates();
        if (!isset($templates[$tplKey])) {
            domo_json_error('Modello checklist non valido.', 422);
        }
        $tpl = $templates[$tplKey];

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO reusable_checklists
                    (title, category, icon, description, sort_order, is_active, created_by, created_at, updated_at)
                 VALUES
                    (:t, :c, :ic, :d, 0, 1, :cb, :ca, :ua)'
            )->execute([
                ':t' => $tpl['title'],
                ':c' => $tpl['category'],
                ':ic' => $tpl['icon'],
                ':d' => $tpl['description'],
                ':cb' => $uid,
                ':ca' => $now,
                ':ua' => $now,
            ]);
            $cid = (int) $pdo->lastInsertId();

            $insIt = $pdo->prepare(
                'INSERT INTO reusable_checklist_items (checklist_id, label, is_checked, sort_order) VALUES (:cid, :lbl, 0, :ord)'
            );
            $ord = 10;
            foreach ($tpl['items'] as $lbl) {
                $insIt->execute([':cid' => $cid, ':lbl' => $lbl, ':ord' => $ord]);
                $ord += 10;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore creazione modello: ' . $e->getMessage(), 500);
        }

        domo_json_ok(['created' => true, 'id' => $cid, 'message' => 'Checklist "' . $tpl['title'] . '" creata!']);
    }

    if ($action === 'delete_checklist') {
        $id = (int) ($data['id'] ?? 0);
        $pdo->prepare('DELETE FROM reusable_checklist_items WHERE checklist_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM reusable_checklists WHERE id = :id')->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    if ($action === 'add_checklist_item') {
        $cid = (int) ($data['checklist_id'] ?? 0);
        $label = trim((string) ($data['label'] ?? ''));
        if ($cid <= 0 || $label === '') {
            domo_json_error('Inserisci il testo della voce.', 422);
        }
        $maxOrd = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM reusable_checklist_items WHERE checklist_id = :cid');
        $maxOrd->execute([':cid' => $cid]);
        $nextOrd = (int) $maxOrd->fetchColumn() + 10;

        $pdo->prepare(
            'INSERT INTO reusable_checklist_items (checklist_id, label, is_checked, sort_order) VALUES (:cid, :lbl, 0, :ord)'
        )->execute([
            ':cid' => $cid,
            ':lbl' => mb_substr($label, 0, 191),
            ':ord' => $nextOrd,
        ]);
        domo_json_ok(['added' => true, 'id' => (int) $pdo->lastInsertId()]);
    }

    if ($action === 'toggle_checklist_item') {
        $id = (int) ($data['id'] ?? 0);
        $st = $pdo->prepare('SELECT is_checked FROM reusable_checklist_items WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            domo_json_error('Voce non trovata.', 404);
        }
        $next = ((int) $cur === 1) ? 0 : 1;
        $pdo->prepare('UPDATE reusable_checklist_items SET is_checked = :c, checked_at = :ca, checked_by = :cb WHERE id = :id')
            ->execute([
                ':c' => $next,
                ':ca' => $next === 1 ? $now : null,
                ':cb' => $next === 1 ? $uid : null,
                ':id' => $id,
            ]);
        domo_json_ok(['is_checked' => $next]);
    }

    if ($action === 'delete_checklist_item') {
        $id = (int) ($data['id'] ?? 0);
        $pdo->prepare('DELETE FROM reusable_checklist_items WHERE id = :id')->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    if ($action === 'reset_checklist') {
        $cid = (int) ($data['checklist_id'] ?? $data['id'] ?? 0);
        if ($cid <= 0) {
            domo_json_error('Checklist non valida.', 422);
        }
        $pdo->prepare('UPDATE reusable_checklist_items SET is_checked = 0, checked_at = NULL, checked_by = NULL WHERE checklist_id = :cid')
            ->execute([':cid' => $cid]);
        $pdo->prepare('UPDATE reusable_checklists SET updated_at = :u WHERE id = :cid')
            ->execute([':u' => $now, ':cid' => $cid]);
        domo_json_ok(['reset' => true, 'message' => 'Tutte le spunte sono state azzerate: checklist pronta per il prossimo utilizzo!']);
    }

    // ========================================================================
    // 3. RUBRICA CONTATTI UTILI E DI EMERGENZA
    // ========================================================================
    if ($action === 'save_contact') {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            domo_json_error('Inserisci il nome del contatto o del servizio.', 422);
        }
        $roleCat = trim((string) ($data['role_category'] ?? 'Altro')) ?: 'Altro';
        $phone = trim((string) ($data['phone'] ?? ''));
        $phoneAlt = trim((string) ($data['phone_alt'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            domo_json_error('Indirizzo email non valido.', 422);
        }
        $address = trim((string) ($data['address'] ?? ''));
        $notes = trim((string) ($data['hours_or_notes'] ?? ''));
        $isEmergency = !empty($data['is_emergency']) ? 1 : 0;

        if ($id > 0) {
            $pdo->prepare(
                'UPDATE household_contacts
                 SET name = :nm, role_category = :rc, phone = :p1, phone_alt = :p2,
                     email = :em, address = :addr, hours_or_notes = :hn, is_emergency = :emg, updated_at = :u
                 WHERE id = :id'
            )->execute([
                ':nm' => mb_substr($name, 0, 191),
                ':rc' => mb_substr($roleCat, 0, 80),
                ':p1' => $phone !== '' ? mb_substr($phone, 0, 60) : null,
                ':p2' => $phoneAlt !== '' ? mb_substr($phoneAlt, 0, 60) : null,
                ':em' => $email !== '' ? mb_substr($email, 0, 191) : null,
                ':addr' => $address !== '' ? mb_substr($address, 0, 255) : null,
                ':hn' => $notes !== '' ? $notes : null,
                ':emg' => $isEmergency,
                ':u' => $now,
                ':id' => $id,
            ]);
            domo_json_ok(['saved' => true, 'id' => $id]);
        }

        $pdo->prepare(
            'INSERT INTO household_contacts
                (name, role_category, phone, phone_alt, email, address, hours_or_notes, is_emergency, is_active, created_by, created_at, updated_at)
             VALUES
                (:nm, :rc, :p1, :p2, :em, :addr, :hn, :emg, 1, :cb, :ca, :ua)'
        )->execute([
            ':nm' => mb_substr($name, 0, 191),
            ':rc' => mb_substr($roleCat, 0, 80),
            ':p1' => $phone !== '' ? mb_substr($phone, 0, 60) : null,
            ':p2' => $phoneAlt !== '' ? mb_substr($phoneAlt, 0, 60) : null,
            ':em' => $email !== '' ? mb_substr($email, 0, 191) : null,
            ':addr' => $address !== '' ? mb_substr($address, 0, 255) : null,
            ':hn' => $notes !== '' ? $notes : null,
            ':emg' => $isEmergency,
            ':cb' => $uid,
            ':ca' => $now,
            ':ua' => $now,
        ]);
        domo_json_ok(['saved' => true, 'id' => (int) $pdo->lastInsertId()]);
    }

    if ($action === 'delete_contact') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('Contatto non valido.', 422);
        }
        $pdo->prepare('DELETE FROM household_contacts WHERE id = :id')->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
