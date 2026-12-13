<?php
declare(strict_types=1);

/**
 * Domo - Modulo H: Feed Calendario iCalendar (.ics) protetto da token privato.
 *
 * URL di sottoscrizione:
 *   calendar/feed.php?token=<users.calendar_token>
 * Compatibile con Google Calendar, Apple Calendar, Outlook e calendari smartphone.
 * Esporta esclusivamente i moduli autorizzati per l'utente proprietario del token.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$token = trim((string) ($_GET['token'] ?? ''));
if ($token === '' || !preg_match('/^[a-f0-9]{32,64}$/i', $token)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Token calendario mancante o non valido.';
    exit;
}

$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_deadlines_schema($pdo);
$stmtUser = $pdo->prepare(
    'SELECT id, username, display_name, role, is_active
     FROM users
     WHERE calendar_token = :token AND is_active = 1
     LIMIT 1'
);
$stmtUser->execute([':token' => $token]);
$user = $stmtUser->fetch();

if (!$user) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Token calendario non autorizzato.';
    exit;
}

/**
 * Escape testi secondo RFC 5545.
 */
function domo_ics_escape(string $text): string
{
    $text = str_replace(["\r\n", "\r", "\n"], "\\n", $text);
    return str_replace(['\\', ';', ','], ['\\\\', '\;', '\,'], $text);
}

/**
 * Aggiunge un VEVENT tutto il giorno (DATE) oppure con orario (DATE-TIME locale).
 *
 * @param list<string> $lines
 */
function domo_ics_add_event(
    array &$lines,
    string $uid,
    string $summary,
    string $description,
    string $dateOrDatetime,
    bool $allDay = true,
    int $durationMinutes = 30,
    string $tz = 'Europe/Rome',
    int $alarmDaysBefore = 0
): void {
    $dtStamp = gmdate('Ymd\THis\Z');
    $lines[] = 'BEGIN:VEVENT';
    $lines[] = 'UID:' . $uid . '@domo.local';
    $lines[] = 'DTSTAMP:' . $dtStamp;

    if ($allDay) {
        $d = str_replace('-', '', substr($dateOrDatetime, 0, 10));
        $nextDay = date('Ymd', strtotime(substr($dateOrDatetime, 0, 10) . ' +1 day'));
        $lines[] = 'DTSTART;VALUE=DATE:' . $d;
        $lines[] = 'DTEND;VALUE=DATE:' . $nextDay;
    } else {
        $ts = strtotime($dateOrDatetime) ?: time();
        $durSec = max(15, min(360, $durationMinutes)) * 60;
        $safeTz = preg_replace('/[^A-Za-z0-9_\/+-]/', '', $tz) ?: 'Europe/Rome';
        $lines[] = 'DTSTART;TZID=' . $safeTz . ':' . date('Ymd\THis', $ts);
        $lines[] = 'DTEND;TZID=' . $safeTz . ':' . date('Ymd\THis', $ts + $durSec);
    }

    $lines[] = 'SUMMARY:' . domo_ics_escape($summary);
    if (trim($description) !== '') {
        $lines[] = 'DESCRIPTION:' . domo_ics_escape($description);
    }
    if ($alarmDaysBefore > 0 && $alarmDaysBefore <= 365) {
        $lines[] = 'BEGIN:VALARM';
        $lines[] = 'ACTION:DISPLAY';
        $lines[] = 'TRIGGER:-P' . $alarmDaysBefore . 'D';
        $lines[] = 'DESCRIPTION:' . domo_ics_escape('Promemoria: ' . $summary);
        $lines[] = 'END:VALARM';
    }
    $lines[] = 'END:VEVENT';
}

$appName = (string) domo_config('app.name', 'Domo');
$tz = (string) domo_config('app.timezone', 'Europe/Rome');

$lines = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Domo//Casa Organizzata//IT',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'X-WR-CALNAME:' . domo_ics_escape($appName . ' — Casa'),
    'X-WR-TIMEZONE:' . $tz,
];

// 1. Pulizie & Attivita Casa
if (domo_can_view('cleaning', $user)) {
    $cleanStats = domo_get_task_time_stats($pdo, 'cleaning');
    $rows = $pdo->query('SELECT id, title, task_type, room, description, next_due_at, due_time FROM cleaning_tasks WHERE is_active = 1')->fetchAll();
    foreach ($rows as $r) {
        $tType = trim((string) ($r['task_type'] ?? '')) ?: 'Pulizia stanza';
        $tRoom = trim((string) ($r['room'] ?? ''));
        $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
        $prefix = $tType === 'Pulizia stanza' ? '[Pulizie]' : '[' . $tType . ']';
        $summary = $prefix . ' ' . $r['title'] . ($tRoom !== '' ? ' (' . $tRoom . ')' : '');
        $durMin = isset($cleanStats[(int) $r['id']]) ? (int) $cleanStats[(int) $r['id']]['avg_minutes'] : 30;
        $dtVal = $tTime !== null ? ((string) $r['next_due_at'] . ' ' . $tTime . ':00') : (string) $r['next_due_at'];

        domo_ics_add_event(
            $lines,
            'cleaning-' . $r['id'] . '-' . $r['next_due_at'] . ($tTime ? '-' . str_replace(':', '', $tTime) : ''),
            $summary,
            (string) ($r['description'] ?? ''),
            $dtVal,
            $tTime === null,
            $durMin,
            $tz
        );
    }
}

// 2. Manutenzioni Casa & Scadenze Amministrative / Veicoli / Garanzie
if (domo_can_view('maintenance', $user)) {
    $maintStats = domo_get_task_time_stats($pdo, 'maintenance');
    $rows = $pdo->query(
        "SELECT id, title, category, item_kind, description, vendor_contact, reference_code, estimated_cost,
                remind_days_before, due_date, due_time
         FROM maintenance_items
         WHERE status = 'pending'"
    )->fetchAll();
    foreach ($rows as $r) {
        $kind = domo_normalize_deadline_kind((string) ($r['item_kind'] ?? ''), (string) ($r['category'] ?? ''));
        $isAdminKind = ($kind === 'admin');
        $descLines = [];
        if (!empty($r['reference_code'])) {
            $descLines[] = 'Riferimento / Targa: ' . $r['reference_code'];
        }
        if (!empty($r['vendor_contact'])) {
            $descLines[] = ($isAdminKind ? 'Fornitore / Compagnia: ' : 'Tecnico: ') . $r['vendor_contact'];
        }
        if ($r['estimated_cost'] !== null && (float) $r['estimated_cost'] > 0) {
            $descLines[] = 'Importo stimato: EUR ' . number_format((float) $r['estimated_cost'], 2, ',', '.');
        }
        if (trim((string) ($r['description'] ?? '')) !== '') {
            $descLines[] = trim((string) $r['description']);
        }
        $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
        $durMin = isset($maintStats[(int) $r['id']]) ? (int) $maintStats[(int) $r['id']]['avg_minutes'] : 45;
        $dtVal = $tTime !== null ? ((string) $r['due_date'] . ' ' . $tTime . ':00') : (string) $r['due_date'];
        $prefix = $isAdminKind ? '[Scadenza] ' : '[Casa] ';
        $remind = max(0, min(365, (int) ($r['remind_days_before'] ?? 0)));

        domo_ics_add_event(
            $lines,
            'maintenance-' . $r['id'] . '-' . $r['due_date'] . ($tTime ? '-' . str_replace(':', '', $tTime) : ''),
            $prefix . $r['title'] . ' (' . $r['category'] . ')',
            implode("\n", $descLines),
            $dtVal,
            $tTime === null,
            $durMin,
            $tz,
            $remind
        );
    }
}

// 3. Animali Domestici
if (domo_can_view('pets', $user)) {
    $rows = $pdo->query(
        'SELECT s.id, s.title, s.care_type, s.dosage_or_notes, s.next_due_at, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1'
    )->fetchAll();
    foreach ($rows as $r) {
        $ct = mb_strtolower((string) ($r['care_type'] ?? ''));
        $isTimed = str_contains($ct, 'farmac') || str_contains($ct, 'terap') || str_contains($ct, 'visit') || in_array($ct, ['medication', 'vet_visit'], true);
        domo_ics_add_event(
            $lines,
            'petcare-' . $r['id'] . '-' . preg_replace('/\D+/', '', (string) $r['next_due_at']),
            '[Animali · ' . $r['pet_name'] . '] ' . $r['title'],
            (string) ($r['dosage_or_notes'] ?? ''),
            (string) $r['next_due_at'],
            !$isTimed,
            30,
            $tz
        );
    }
}

// 4. Giardino e Piante
if (domo_can_view('garden', $user)) {
    $gardenStats = domo_get_task_time_stats($pdo, 'garden');
    $rows = $pdo->query('SELECT id, title, zone_or_plant, description, next_due_at, due_time FROM garden_tasks WHERE is_active = 1')->fetchAll();
    foreach ($rows as $r) {
        $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
        $durMin = isset($gardenStats[(int) $r['id']]) ? (int) $gardenStats[(int) $r['id']]['avg_minutes'] : 30;
        $dtVal = $tTime !== null ? ((string) $r['next_due_at'] . ' ' . $tTime . ':00') : (string) $r['next_due_at'];

        domo_ics_add_event(
            $lines,
            'garden-' . $r['id'] . '-' . $r['next_due_at'] . ($tTime ? '-' . str_replace(':', '', $tTime) : ''),
            '[Giardino] ' . $r['title'] . ' (' . $r['zone_or_plant'] . ')',
            (string) ($r['description'] ?? ''),
            $dtVal,
            $tTime === null,
            $durMin,
            $tz
        );
    }
}

// 5. Scadenze Dispensa (prossimi 30 giorni o gia scaduti con quantita > 0)
if (domo_can_view('pantry', $user)) {
    $limitDate = date('Y-m-d', strtotime('+30 days'));
    $stmt = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, expiry_date
         FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :lim'
    );
    $stmt->execute([':lim' => $limitDate]);
    foreach ($stmt->fetchAll() as $r) {
        domo_ics_add_event(
            $lines,
            'pantry-' . $r['id'] . '-' . $r['expiry_date'],
            '[Scadenza Dispensa] ' . $r['custom_name'],
            'Ubicazione: ' . $r['location'] . ' · Quantita: ' . domo_format_qty($r['quantity']) . ' ' . $r['unit'],
            (string) $r['expiry_date'],
            true
        );
    }
}

// 6. Cura Persona (strettamente filtrata per privacy del proprietario del token)
if (domo_can_view('personal_care', $user)) {
    domo_ensure_personal_care_schema($pdo);
    $visSql = domo_personal_care_visibility_sql('s', ':pc_uid');
    $stmtPc = $pdo->prepare(
        "SELECT s.id, s.owner_user_id, s.title, s.care_type, s.dosage_or_notes, s.next_due_at, s.due_time, s.is_private,
                COALESCE(u.display_name, u.username) AS owner_name
         FROM personal_care_schedules s
         INNER JOIN users u ON u.id = s.owner_user_id
         WHERE s.is_active = 1 AND u.is_active = 1 AND {$visSql}"
    );
    $stmtPc->execute([':pc_uid' => (int) $user['id']]);
    foreach ($stmtPc->fetchAll() as $r) {
        $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
        if ($tTime === null) {
            $hm = substr((string) ($r['next_due_at'] ?? ''), 11, 5);
            if ($hm !== '' && $hm !== '00:00') {
                $tTime = domo_normalize_time($hm);
            }
        }
        $dateIso = substr((string) $r['next_due_at'], 0, 10);
        $dtVal = $tTime !== null ? ($dateIso . ' ' . $tTime . ':00') : $dateIso;
        $isOwn = (int) $r['owner_user_id'] === (int) $user['id'];
        $prefix = $isOwn ? '[Cura Persona]' : '[Cura Persona · ' . $r['owner_name'] . ']';
        $desc = trim((string) ($r['care_type'] ?? ''));
        if (!empty($r['dosage_or_notes'])) {
            $desc .= ($desc !== '' ? "\n" : '') . (string) $r['dosage_or_notes'];
        }
        domo_ics_add_event(
            $lines,
            'personal-care-' . $r['id'] . '-' . $dateIso . ($tTime ? '-' . str_replace(':', '', $tTime) : ''),
            $prefix . ' ' . $r['title'],
            $desc,
            $dtVal,
            $tTime === null,
            30,
            $tz
        );
    }
}

$lines[] = 'END:VCALENDAR';

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="domo.ics"');
header('Cache-Control: no-cache, must-revalidate');
echo implode("\r\n", $lines) . "\r\n";
