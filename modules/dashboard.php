<?php
declare(strict_types=1);

/**
 * Domo - Modulo Dashboard Bento (Riquadri apribili su richiesta con badge in sospeso,
 * Dispensa a tessere, Attivita a barre pastello, Calendario mensile interattivo e Animali).
 * Ogni sezione rispetta i permessi dell'utente autenticato.
 */

$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
require_once dirname(__DIR__) . '/includes/pet_activities.php';

$today = date('Y-m-d');
$in7Days = date('Y-m-d', strtotime('+7 days'));
$in14Days = date('Y-m-d', strtotime('+14 days'));
$in7DaysDt = date('Y-m-d 23:59:59', strtotime('+7 days'));

$monthYear = date('Y-m');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$monthEndDt = $monthEnd . ' 23:59:59';

$italianMonths = [
    1 => 'Gennaio', 2 => 'Febbraio', 3 => 'Marzo', 4 => 'Aprile',
    5 => 'Maggio', 6 => 'Giugno', 7 => 'Luglio', 8 => 'Agosto',
    9 => 'Settembre', 10 => 'Ottobre', 11 => 'Novembre', 12 => 'Dicembre',
];
$italianDays = [
    0 => 'Domenica', 1 => 'Lunedi', 2 => 'Martedi', 3 => 'Mercoledi',
    4 => 'Giovedi', 5 => 'Venerdi', 6 => 'Sabato',
];
$monthTitle = ($italianMonths[(int) date('n')] ?? date('F')) . ' ' . date('Y');
$todayNiceLabel = ($italianDays[(int) date('w')] ?? '') . ' ' . date('j') . ' ' . ($italianMonths[(int) date('n')] ?? date('F')) . ' ' . date('Y');

$canShopping = domo_can_view('shopping', $currentUser);
$canPantry = domo_can_view('pantry', $currentUser);
$canProducts = domo_can_view('products', $currentUser);
$canCleaning = domo_can_view('cleaning', $currentUser);
$canMaintenance = domo_can_view('maintenance', $currentUser);
$canPets = domo_can_view('pets', $currentUser);
$canGarden = domo_can_view('garden', $currentUser);
$canHistory = domo_can_view('history', $currentUser);
$aiEnabled = domo_ai_is_available($currentUser);

$upcomingAgenda = [];
$calendarEvents = []; // 'YYYY-MM-DD' => list of events
$shoppingPreview = [];
$pendingShoppingCount = 0;
$recentHistory = [];
$pantryTiles = [];
$pantryPendingCount = 0;
$pantrySubtitle = 'Nessun articolo in dispensa';

$addCalendarEvent = static function (string $dateIso, string $domainKey, string $domainLabel, string $title, string $href, ?string $timeHm = null) use (&$calendarEvents): void {
    $d = substr(trim($dateIso), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return;
    }
    $t = domo_normalize_time($timeHm);
    $calendarEvents[$d][] = [
        'domain_key' => $domainKey,
        'domain' => $domainLabel,
        'title' => $title,
        'href' => $href,
        'time' => $t,
    ];
};

// 1. Lista della spesa
if ($canShopping) {
    $pendingShoppingCount = (int) $pdo->query("SELECT COUNT(*) FROM shopping_items WHERE status = 'pending'")->fetchColumn();
    $stmt = $pdo->query(
        "SELECT id, item_name, category, quantity, unit, priority
         FROM shopping_items
         WHERE status = 'pending'
         ORDER BY CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END, category ASC, id DESC
         LIMIT 8"
    );
    $shoppingPreview = $stmt->fetchAll();
}

// 2. Dispensa (scadenze, sotto soglia e tessere rapide)
if ($canPantry) {
    $stmtExp = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :limit_date
         ORDER BY expiry_date ASC
         LIMIT 12'
    );
    $stmtExp->execute([':limit_date' => $in7Days]);
    $expiringItems = $stmtExp->fetchAll();

    $lowStockItems = $pdo->query(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE min_threshold > 0 AND quantity <= min_threshold
         ORDER BY quantity ASC, custom_name ASC
         LIMIT 12'
    )->fetchAll();

    $pantryAlertIds = [];
    foreach ($expiringItems as $item) {
        $pantryAlertIds[(int) $item['id']] = true;
        $days = domo_days_until((string) $item['expiry_date']);
        $pantryTiles[] = [
            'name' => (string) $item['custom_name'],
            'qty' => ($days !== null && $days <= 0) ? 'Scaduto' : domo_format_qty($item['quantity']) . ' ' . $item['unit'],
            'style' => ($days !== null && $days <= 0) ? 'is-warn is-danger' : 'is-warn',
            'icon' => ($days !== null && $days <= 0) ? 'alert' : 'clock',
            'href' => domo_url('index.php?page=pantry'),
        ];
        $upcomingAgenda[] = [
            'date' => (string) $item['expiry_date'],
            'domain' => 'Dispensa',
            'domain_key' => 'pantry',
            'title' => (string) $item['custom_name'],
            'meta' => ucfirst((string) $item['location']) . ' · ' . domo_format_qty($item['quantity']) . ' ' . $item['unit'],
            'href' => domo_url('index.php?page=pantry'),
        ];
    }

    foreach ($lowStockItems as $item) {
        $iid = (int) $item['id'];
        if (!isset($pantryAlertIds[$iid])) {
            $pantryAlertIds[$iid] = true;
            $pantryTiles[] = [
                'name' => (string) $item['custom_name'],
                'qty' => 'Sotto soglia (' . domo_format_qty($item['quantity']) . ')',
                'style' => 'is-warn',
                'icon' => 'box',
                'href' => domo_url('index.php?page=pantry'),
            ];
        }
    }

    $pantryPendingCount = count($pantryAlertIds);

    // Completa fino a 6 tessere con gli articoli attivi piu recenti in dispensa
    $otherPantry = $pdo->query(
        'SELECT id, custom_name, location, quantity, unit
         FROM pantry_items
         WHERE quantity > 0
         ORDER BY updated_at DESC, id DESC
         LIMIT 10'
    )->fetchAll();

    foreach ($otherPantry as $op) {
        if (count($pantryTiles) >= 6) {
            break;
        }
        if (isset($pantryAlertIds[(int) $op['id']])) {
            continue;
        }
        $pantryTiles[] = [
            'name' => (string) $op['custom_name'],
            'qty' => domo_format_qty($op['quantity']) . ' ' . $op['unit'],
            'style' => count($pantryTiles) === 0 ? 'is-mint is-accent' : 'is-mint',
            'icon' => 'box',
            'href' => domo_url('index.php?page=pantry'),
        ];
    }
    $pantryTiles = array_slice($pantryTiles, 0, 6);

    $pParts = [];
    if (count($expiringItems) > 0) {
        $pParts[] = count($expiringItems) . ' in scadenza';
    }
    if (count($lowStockItems) > 0) {
        $pParts[] = count($lowStockItems) . ' sotto soglia';
    }
    if (!empty($pParts)) {
        $pantrySubtitle = implode(' · ', $pParts);
    } elseif (!empty($pantryTiles)) {
        $pantrySubtitle = 'Scorte e scadenze in ordine';
    }

    // Eventi calendario del mese (scadenze dispensa)
    $calPantry = $pdo->prepare(
        'SELECT custom_name, expiry_date FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date BETWEEN :m_start AND :m_end'
    );
    $calPantry->execute([':m_start' => $monthStart, ':m_end' => $monthEnd]);
    foreach ($calPantry->fetchAll() as $row) {
        $addCalendarEvent((string) $row['expiry_date'], 'pantry', 'Dispensa', 'Scade: ' . (string) $row['custom_name'], domo_url('index.php?page=pantry'));
    }
}

// 3. Pulizie
$canOpCleaning = domo_can_operate('cleaning', $currentUser);
$canOpMaint = domo_can_operate('maintenance', $currentUser);
$canOpGarden = domo_can_operate('garden', $currentUser);

if ($canCleaning) {
    $cleanTimeStats = domo_get_task_time_stats($pdo, 'cleaning');
    $stmtClean = $pdo->prepare(
        'SELECT id, title, task_type, room, next_due_at, due_time
         FROM cleaning_tasks
         WHERE is_active = 1 AND next_due_at <= :limit_date
         ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC
         LIMIT 12'
    );
    $stmtClean->execute([':limit_date' => $in7Days]);
    foreach ($stmtClean->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $st = $cleanTimeStats[$tid] ?? null;
        $tType = trim((string) ($row['task_type'] ?? '')) ?: 'Pulizia stanza';
        $tRoom = trim((string) ($row['room'] ?? ''));
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $upcomingAgenda[] = [
            'task_id' => $tid,
            'can_timer' => $canOpCleaning,
            'avg_minutes' => $st ? (int) $st['avg_minutes'] : null,
            'date' => (string) $row['next_due_at'],
            'time' => $tTime,
            'task_type' => $tType,
            'domain' => $tType !== 'Pulizia stanza' ? $tType : 'Pulizie',
            'domain_key' => 'cleaning',
            'title' => (string) $row['title'],
            'meta' => $tRoom !== '' ? $tRoom : 'Casa',
            'href' => domo_url('index.php?page=cleaning'),
        ];
    }

    $calClean = $pdo->prepare(
        'SELECT title, task_type, next_due_at, due_time FROM cleaning_tasks
         WHERE is_active = 1 AND next_due_at BETWEEN :m_start AND :m_end'
    );
    $calClean->execute([':m_start' => $monthStart, ':m_end' => $monthEnd]);
    foreach ($calClean->fetchAll() as $row) {
        $tType = trim((string) ($row['task_type'] ?? '')) ?: 'Pulizie';
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $addCalendarEvent((string) $row['next_due_at'], 'cleaning', $tType !== 'Pulizia stanza' ? $tType : 'Pulizie', (string) $row['title'], domo_url('index.php?page=cleaning'), $tTime);
    }
}

// 4. Manutenzioni casa
if ($canMaintenance) {
    $maintTimeStats = domo_get_task_time_stats($pdo, 'maintenance');
    $stmtMaint = $pdo->prepare(
        "SELECT id, title, category, due_date, due_time
         FROM maintenance_items
         WHERE status = 'pending' AND due_date <= :limit_date
         ORDER BY due_date ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC
         LIMIT 10"
    );
    $stmtMaint->execute([':limit_date' => $in14Days]);
    foreach ($stmtMaint->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $st = $maintTimeStats[$tid] ?? null;
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $upcomingAgenda[] = [
            'task_id' => $tid,
            'can_timer' => $canOpMaint,
            'avg_minutes' => $st ? (int) $st['avg_minutes'] : null,
            'date' => (string) $row['due_date'],
            'time' => $tTime,
            'domain' => 'Manutenzioni',
            'domain_key' => 'maintenance',
            'title' => (string) $row['title'],
            'meta' => (string) $row['category'],
            'href' => domo_url('index.php?page=maintenance'),
        ];
    }

    $calMaint = $pdo->prepare(
        "SELECT title, due_date, due_time FROM maintenance_items
         WHERE status = 'pending' AND due_date BETWEEN :m_start AND :m_end"
    );
    $calMaint->execute([':m_start' => $monthStart, ':m_end' => $monthEnd]);
    foreach ($calMaint->fetchAll() as $row) {
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $addCalendarEvent((string) $row['due_date'], 'maintenance', 'Manutenzioni', (string) $row['title'], domo_url('index.php?page=maintenance'), $tTime);
    }
}

// 5. Animali domestici (servizio modulare conteggio attivita per animale)
$petsActivitySummary = $canPets ? domo_get_pets_activity_summary($pdo, $currentUser, 7) : [];
$totalPetTasks = array_sum(array_map(static fn(array $e): int => (int) $e['total_count'], $petsActivitySummary));

if ($canPets) {
    $stmtPets = $pdo->prepare(
        'SELECT s.id, s.pet_id, s.title, s.care_type, s.next_due_at, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at <= :limit_dt
         ORDER BY s.next_due_at ASC
         LIMIT 10'
    );
    $stmtPets->execute([':limit_dt' => $in7DaysDt]);
    foreach ($stmtPets->fetchAll() as $row) {
        $pTime = domo_normalize_time(substr((string) $row['next_due_at'], 11, 5));
        $upcomingAgenda[] = [
            'date' => substr((string) $row['next_due_at'], 0, 10),
            'time' => $pTime,
            'domain' => 'Animali',
            'domain_key' => 'pets',
            'title' => $row['pet_name'] . ': ' . $row['title'],
            'meta' => domo_format_datetime((string) $row['next_due_at']),
            'href' => domo_url('index.php?page=pets&pet_id=' . (int) $row['pet_id'] . '&only_due=1#calendario-cure'),
        ];
    }

    $calPets = $pdo->prepare(
        'SELECT s.pet_id, s.title, s.next_due_at, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at BETWEEN :m_start AND :m_end'
    );
    $calPets->execute([':m_start' => $monthStart . ' 00:00:00', ':m_end' => $monthEndDt]);
    foreach ($calPets->fetchAll() as $row) {
        $pTime = domo_normalize_time(substr((string) $row['next_due_at'], 11, 5));
        $addCalendarEvent(
            (string) $row['next_due_at'],
            'pets',
            'Animali',
            $row['pet_name'] . ': ' . $row['title'],
            domo_url('index.php?page=pets&pet_id=' . (int) $row['pet_id'] . '&only_due=1#calendario-cure'),
            $pTime
        );
    }
}

// 6. Giardino e piante
if ($canGarden) {
    $gardenTimeStats = domo_get_task_time_stats($pdo, 'garden');
    $stmtGarden = $pdo->prepare(
        'SELECT id, title, zone_or_plant, next_due_at, due_time
         FROM garden_tasks
         WHERE is_active = 1 AND next_due_at <= :limit_date
         ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC
         LIMIT 10'
    );
    $stmtGarden->execute([':limit_date' => $in7Days]);
    foreach ($stmtGarden->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $st = $gardenTimeStats[$tid] ?? null;
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $upcomingAgenda[] = [
            'task_id' => $tid,
            'can_timer' => $canOpGarden,
            'avg_minutes' => $st ? (int) $st['avg_minutes'] : null,
            'date' => (string) $row['next_due_at'],
            'time' => $tTime,
            'domain' => 'Giardino',
            'domain_key' => 'garden',
            'title' => (string) $row['title'],
            'meta' => (string) $row['zone_or_plant'],
            'href' => domo_url('index.php?page=garden'),
        ];
    }

    $calGarden = $pdo->prepare(
        'SELECT title, next_due_at, due_time FROM garden_tasks
         WHERE is_active = 1 AND next_due_at BETWEEN :m_start AND :m_end'
    );
    $calGarden->execute([':m_start' => $monthStart, ':m_end' => $monthEnd]);
    foreach ($calGarden->fetchAll() as $row) {
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $addCalendarEvent((string) $row['next_due_at'], 'garden', 'Giardino', (string) $row['title'], domo_url('index.php?page=garden'), $tTime);
    }
}

// Ordina le attivita per data crescente; a parita di giornata, prima quelle con orario specifico (cronologico crescente), poi senza orario fisso
usort($upcomingAgenda, static function (array $a, array $b): int {
    $cmpDate = strcmp((string) $a['date'], (string) $b['date']);
    if ($cmpDate !== 0) {
        return $cmpDate;
    }
    $ta = !empty($a['time']) ? (string) $a['time'] : '99:99';
    $tb = !empty($b['time']) ? (string) $b['time'] : '99:99';
    $cmpTime = strcmp($ta, $tb);
    if ($cmpTime !== 0) {
        return $cmpTime;
    }
    return strcasecmp((string) $a['title'], (string) $b['title']);
});
$upcomingAgenda = array_slice($upcomingAgenda, 0, 14);

foreach ($calendarEvents as $dKey => &$evArr) {
    usort($evArr, static function (array $a, array $b): int {
        $ta = !empty($a['time']) ? (string) $a['time'] : '99:99';
        $tb = !empty($b['time']) ? (string) $b['time'] : '99:99';
        return strcmp($ta, $tb);
    });
}
unset($evArr);
$urgentAgendaCount = count(array_filter($upcomingAgenda, static fn(array $ev): bool => (string) $ev['date'] <= $today));
$totalAgendaCount = count($upcomingAgenda);

$todayCalEventsCount = isset($calendarEvents[$today]) ? count($calendarEvents[$today]) : 0;
$monthCalEventsCount = 0;
foreach ($calendarEvents as $evList) {
    $monthCalEventsCount += count($evList);
}

// 7. Ultimi eventi dello storico operativo
if ($canHistory) {
    $recentHistory = $pdo->query(
        'SELECT id, domain, title, details, performed_by_name, performed_at
         FROM operational_history
         ORDER BY performed_at DESC, id DESC
         LIMIT 6'
    )->fetchAll();
}

$chevronSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>';
?>

<!-- Barra Ricerca Rapida + Controllo Apri/Chiudi Riquadri -->
<div class="toolbar" style="gap:0.75rem;">
    <div class="dash-search-bar" style="flex:1;min-width:220px;">
        <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
        </svg>
        <input type="search" id="dashboardQuickSearch" placeholder="Cerca nella dashboard (dispensa, attivita, animali, spesa)..." aria-label="Cerca nella dashboard">
    </div>
    <button type="button" class="btn btn-ghost btn-sm" id="btnToggleAllBento" data-all-open="0">Apri tutti i riquadri</button>
</div>

<!-- Testata Dashboard + Azioni Rapide -->
<section class="hero-strip">
    <div>
        <h2>Ciao <?= domo_e($currentUser['display_name'] ?: $currentUser['username']) ?></h2>
        <p class="muted"><?= domo_e($todayNiceLabel) ?> · Tocca un riquadro per aprirlo quando ti serve.</p>
    </div>
    <div class="quick-actions">
        <?php if ($canShopping): ?>
            <a class="btn btn-quick-shopping btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                <?= domo_icon('cart') ?> Lista Spesa
                <?php if ($pendingShoppingCount > 0): ?>
                    <span class="badge" style="background:rgba(255,255,255,0.22);color:inherit;border-color:transparent;padding:0.08rem 0.45rem;"><?= $pendingShoppingCount ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>
        <?php if ($canProducts): ?>
            <a class="btn btn-quick-scan btn-sm" href="<?= domo_e(domo_url('index.php?page=products&scan=1')) ?>">
                <?= domo_icon('barcode') ?> Scanner EAN
            </a>
        <?php endif; ?>
        <?php if ($canPantry): ?>
            <a class="btn btn-quick-pantry btn-sm" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">
                <?= domo_icon('box') ?> Dispensa
            </a>
        <?php endif; ?>
    </div>
</section>

<!-- Griglia Bento 2x2: Dispensa · Attivita · Calendario · Animali -->
<section class="bento-grid" id="dashboardBentoGrid" aria-label="Riquadri casa">

    <!-- 1. DISPENSA (Soft Mint) -->
    <?php if ($canPantry): ?>
    <details class="bento-card bento-card-mint" data-bento-id="pantry">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill mod-pantry"><?= domo_icon('box') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Dispensa</span>
                    <span class="bento-card-subtitle"><?= domo_e($pantrySubtitle) ?></span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <?php if ($pantryPendingCount > 0): ?>
                    <span class="bento-count-badge tone-warn" title="<?= domo_e($pantrySubtitle) ?>"><?= $pantryPendingCount ?></span>
                <?php endif; ?>
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <?php if (empty($pantryTiles)): ?>
                <div class="empty-inline">
                    <p>La dispensa e ancora vuota.</p>
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>"><?= domo_icon('plus') ?> Aggiungi prodotto</a>
                </div>
            <?php else: ?>
                <div class="bento-pantry-grid">
                    <?php foreach ($pantryTiles as $tile): ?>
                        <a class="bento-pantry-tile <?= domo_e($tile['style']) ?>"
                           href="<?= domo_e($tile['href']) ?>"
                           data-search-item="<?= domo_e(mb_strtolower($tile['name'] . ' ' . $tile['qty'])) ?>">
                            <span class="bento-pantry-icon"><?= domo_icon($tile['icon']) ?></span>
                            <span class="bento-pantry-name"><?= domo_e($tile['name']) ?></span>
                            <span class="bento-pantry-qty"><?= domo_e($tile['qty']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="bento-card-footer-row">
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">Apri tutta la Dispensa &rarr;</a>
            </div>
        </div>
    </details>
    <?php endif; ?>

    <!-- 2. ATTIVITA (Soft Warm Cream / Amber) -->
    <details class="bento-card bento-card-warm" data-bento-id="tasks">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill mod-cleaning"><?= domo_icon('check') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Attivita</span>
                    <span class="bento-card-subtitle">
                        <?php if ($urgentAgendaCount > 0): ?>
                            <?= $urgentAgendaCount ?> per oggi / arretrate · <?= $totalAgendaCount ?> in programma
                        <?php elseif ($totalAgendaCount > 0): ?>
                            <?= $totalAgendaCount ?> prossime scadenze in agenda
                        <?php else: ?>
                            Nessuna scadenza imminente
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <?php if ($totalAgendaCount > 0): ?>
                    <span class="bento-count-badge <?= $urgentAgendaCount > 0 ? '' : 'tone-warn' ?>"
                          title="<?= $totalAgendaCount ?> attivita in sospeso"><?= $totalAgendaCount ?></span>
                <?php endif; ?>
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <?php if (empty($upcomingAgenda)): ?>
                <div class="empty-inline">
                    <p>Nessuna attivita in scadenza nei moduli attivi. Tutto sotto controllo!</p>
                    <div class="toolbar-group">
                        <?php if ($canCleaning && domo_can_operate('cleaning', $currentUser)): ?>
                            <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=cleaning')) ?>"><?= domo_icon('plus') ?> Nuova pulizia</a>
                        <?php endif; ?>
                        <?php if ($canMaintenance && domo_can_operate('maintenance', $currentUser)): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=maintenance')) ?>"><?= domo_icon('plus') ?> Manutenzione</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <ul class="bento-task-list">
                    <?php foreach (array_slice($upcomingAgenda, 0, 8) as $idx => $ev): ?>
                        <?php
                            $badge = domo_due_badge($ev['date']);
                            $isSpotlight = ($idx === 0 && (string) $ev['date'] <= $today);
                            $canStartTimer = !empty($ev['can_timer']) && !empty($ev['task_id']);
                            $avgMin = !empty($ev['avg_minutes']) ? (int) $ev['avg_minutes'] : 0;
                            $evTime = !empty($ev['time']) ? (string) $ev['time'] : '';
                        ?>
                        <li data-search-item="<?= domo_e(mb_strtolower($ev['title'] . ' ' . $ev['domain'] . ' ' . $ev['meta'] . ' ' . $evTime)) ?>">
                            <div class="bento-task-row<?= $isSpotlight ? ' is-spotlight' : '' ?>">
                                <span class="bento-task-check" aria-hidden="true"></span>
                                <div class="bento-task-pill">
                                    <a class="bento-task-main" href="<?= domo_e($ev['href']) ?>" style="color:inherit;text-decoration:none;flex:1;">
                                        <strong>
                                            <?php if ($evTime !== ''): ?>
                                                <span class="badge badge-info" style="font-size:0.7rem;padding:0.08rem 0.42rem;margin-right:0.3rem;">&#128339; <?= domo_e($evTime) ?></span>
                                            <?php endif; ?>
                                            <?= domo_e($ev['title']) ?>
                                        </strong>
                                        <span class="bento-task-sub">
                                            <?= domo_e($ev['domain']) ?> · <?= domo_e($ev['meta']) ?><?= $avgMin > 0 ? " · ~{$avgMin} min" : '' ?>
                                        </span>
                                    </a>
                                    <div class="bento-task-actions">
                                        <?php if ($canStartTimer): ?>
                                            <button type="button"
                                                    class="bento-mini-play"
                                                    data-timer-start="<?= domo_e($ev['domain_key']) ?>"
                                                    data-timer-id="<?= (int) $ev['task_id'] ?>"
                                                    data-timer-title="<?= domo_e($ev['title']) ?>"
                                                    title="Avvia cronometro">&#9654; Inizia</button>
                                        <?php endif; ?>
                                        <span class="badge <?= domo_e($badge['class']) ?>"><?= domo_e($badge['label']) ?></span>
                                    </div>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="bento-card-footer-row">
                <?php if ($aiEnabled && $canCleaning): ?>
                    <button type="button" class="btn btn-ai btn-sm" id="btnDashAiTimeOpt" style="margin-right:auto;">&#10024; Ho N minuti</button>
                <?php endif; ?>
                <?php if ($canCleaning): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=cleaning')) ?>">Pulizie</a>
                <?php endif; ?>
                <?php if ($canMaintenance): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=maintenance')) ?>">Manutenzioni</a>
                <?php endif; ?>
                <?php if ($canGarden): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=garden')) ?>">Giardino</a>
                <?php endif; ?>
            </div>
        </div>
    </details>

    <!-- 3. CALENDARIO MENSILE INTERATTIVO -->
    <details class="bento-card" data-bento-id="calendar">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill mod-maintenance"><?= domo_icon('clock') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Calendario</span>
                    <span class="bento-card-subtitle">
                        <?= domo_e($monthTitle) ?>
                        <?php if ($todayCalEventsCount > 0): ?>
                            · <?= $todayCalEventsCount ?> oggi
                        <?php elseif ($monthCalEventsCount > 0): ?>
                            · <?= $monthCalEventsCount ?> eventi nel mese
                        <?php else: ?>
                            · Nessun evento questo mese
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <?php if ($todayCalEventsCount > 0): ?>
                    <span class="bento-count-badge tone-warn" title="<?= $todayCalEventsCount ?> eventi oggi"><?= $todayCalEventsCount ?></span>
                <?php elseif ($monthCalEventsCount > 0): ?>
                    <span class="bento-count-badge tone-accent" title="<?= $monthCalEventsCount ?> eventi in questo mese"><?= $monthCalEventsCount ?></span>
                <?php endif; ?>
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <div class="toolbar" style="padding:0 0.1rem;">
                <strong style="font-size:0.92rem;"><?= domo_e($monthTitle) ?></strong>
                <small class="muted">Tocca un giorno per i dettagli</small>
            </div>
            <div class="bento-cal-weekdays" aria-hidden="true">
                <span>Lun</span><span>Mar</span><span>Mer</span><span>Gio</span><span>Ven</span><span>Sab</span><span>Dom</span>
            </div>
            <div class="bento-cal-days" id="bentoCalDays"></div>
            <div class="bento-cal-detail" id="bentoCalDetail"></div>
            <?php if ($canCleaning || $canMaintenance || $canGarden || $canPets): ?>
                <div class="bento-card-footer-row">
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">Apri Calendario interattivo &rarr;</a>
                </div>
            <?php endif; ?>
        </div>
    </details>

    <!-- 4. ANIMALI (Grandi tessere quadrate pastello con Avatar + Badge conteggio per animale) -->
    <?php if ($canPets): ?>
    <details class="bento-card bento-card-warm" data-bento-id="pets">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill mod-pets"><?= domo_icon('paw') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Animali</span>
                    <span class="bento-card-subtitle">
                        <?php if (empty($petsActivitySummary)): ?>
                            Aggiungi il primo profilo animale
                        <?php elseif ($totalPetTasks > 0): ?>
                            <?= count($petsActivitySummary) ?> in famiglia · <?= $totalPetTasks ?> da fare
                        <?php else: ?>
                            <?= count($petsActivitySummary) ?> in famiglia · Tutto in ordine
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <?php if ($totalPetTasks > 0): ?>
                    <span class="bento-count-badge tone-pets" title="<?= $totalPetTasks ?> attivita animali da fare"><?= $totalPetTasks ?></span>
                <?php endif; ?>
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <?php if (empty($petsActivitySummary)): ?>
                <div class="empty-inline">
                    <p>Nessun animale domestico registrato.</p>
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=pets')) ?>"><?= domo_icon('plus') ?> Aggiungi animale</a>
                </div>
            <?php else: ?>
                <div class="bento-pets-grid">
                    <?php foreach ($petsActivitySummary as $pIdx => $petItem): ?>
                        <?php
                            $petRow = $petItem['pet'];
                            $petCount = (int) $petItem['total_count'];
                            $petHint = (string) $petItem['summary_hint'];
                            $toneClass = ($pIdx % 2 === 0) ? 'tone-mint' : 'tone-warm';
                        ?>
                        <a class="bento-pet-card <?= $toneClass ?><?= $petCount > 0 ? ' has-due' : '' ?>"
                           href="<?= domo_e($petItem['action_url']) ?>"
                           title="<?= domo_e($petRow['name'] . ' · ' . $petHint) ?>"
                           data-search-item="<?= domo_e(mb_strtolower($petRow['name'] . ' ' . $petRow['species'] . ' ' . $petHint)) ?>">
                            <?= renderAvatar($petRow, [
                                'type' => 'pet',
                                'size' => 'xl',
                                'badge_count' => $petCount,
                                'badge_title' => $petHint,
                            ]) ?>
                            <strong><?= domo_e($petRow['name']) ?></strong>
                            <span class="bento-pet-sub"><?= domo_e($petHint) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="bento-card-footer-row">
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=pets')) ?>">Apri scheda Animali &rarr;</a>
            </div>
        </div>
    </details>
    <?php endif; ?>

    <!-- 5. LISTA DELLA SPESA (apribile su richiesta con badge articoli da comprare) -->
    <?php if ($canShopping): ?>
    <details class="bento-card bento-card-mint" data-bento-id="shopping">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill mod-shopping"><?= domo_icon('cart') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Lista della Spesa</span>
                    <span class="bento-card-subtitle">
                        <?= $pendingShoppingCount > 0 ? "{$pendingShoppingCount} articoli da comprare" : 'Lista vuota' ?>
                    </span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <?php if ($pendingShoppingCount > 0): ?>
                    <span class="bento-count-badge tone-accent" title="<?= $pendingShoppingCount ?> articoli da comprare"><?= $pendingShoppingCount ?></span>
                <?php endif; ?>
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <?php if (empty($shoppingPreview)): ?>
                <div class="empty-inline">
                    <p>La lista della spesa e vuota.</p>
                    <?php if (domo_can_operate('shopping', $currentUser)): ?>
                        <a class="btn btn-primary btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                            <?= domo_icon('plus') ?> Aggiungi articolo
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <ul class="item-list">
                    <?php foreach ($shoppingPreview as $sp): ?>
                        <li class="item-row" data-search-item="<?= domo_e(mb_strtolower($sp['item_name'] . ' ' . $sp['category'])) ?>">
                            <div class="item-main">
                                <strong><?= domo_e($sp['item_name']) ?></strong>
                                <small class="muted"><?= domo_e($sp['category']) ?></small>
                            </div>
                            <span class="badge <?= $sp['priority'] === 'high' ? 'badge-danger' : 'badge-mod-shopping' ?>">
                                <?= domo_e(domo_format_qty($sp['quantity']) . ' ' . $sp['unit']) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="bento-card-footer-row">
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">Apri tutta la Lista &rarr;</a>
            </div>
        </div>
    </details>
    <?php endif; ?>

    <!-- 6. ULTIME ATTIVITA SVOLTE (Storico) -->
    <?php if ($canHistory): ?>
    <details class="bento-card" data-bento-id="history">
        <summary class="bento-card-head">
            <div class="bento-card-head-left">
                <span class="bento-card-icon-pill"><?= domo_icon('clock') ?></span>
                <div class="bento-card-title-wrap">
                    <span class="bento-card-title">Ultime attivita svolte</span>
                    <span class="bento-card-subtitle">
                        <?= !empty($recentHistory) ? 'Ultimo aggiornamento: ' . domo_format_datetime((string) $recentHistory[0]['performed_at']) : 'Nessuna attivita recente' ?>
                    </span>
                </div>
            </div>
            <div class="bento-card-head-right">
                <span class="bento-chevron"><?= $chevronSvg ?></span>
            </div>
        </summary>
        <div class="bento-card-body">
            <?php if (empty($recentHistory)): ?>
                <div class="empty-inline">
                    <p>Nessuna attivita registrata nello storico operativo.</p>
                </div>
            <?php else: ?>
                <ul class="item-list">
                    <?php foreach ($recentHistory as $h): ?>
                        <li class="item-row" data-search-item="<?= domo_e(mb_strtolower($h['title'] . ' ' . domo_domain_label((string) $h['domain']) . ' ' . ($h['performed_by_name'] ?? ''))) ?>">
                            <div class="item-main">
                                <strong><?= domo_e($h['title']) ?></strong>
                                <div class="item-meta-line">
                                    <span class="badge badge-mod-<?= domo_e((string) $h['domain']) ?>"><?= domo_e(domo_domain_label((string) $h['domain'])) ?></span>
                                    <span><?= domo_e($h['performed_by_name'] ?: 'Sistema') ?> · <?= domo_e(domo_format_datetime((string) $h['performed_at'])) ?></span>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="bento-card-footer-row">
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=history')) ?>">Apri Storico completo &rarr;</a>
            </div>
        </div>
    </details>
    <?php endif; ?>
</section>

<!-- Briefing Domestico AI (opzionale, anch'esso apribile su richiesta) -->
<?php if ($aiEnabled): ?>
<details class="bento-card card-ai card-ai-briefing" data-bento-id="briefing">
    <summary class="bento-card-head">
        <div class="bento-card-head-left">
            <span class="bento-card-icon-pill"><?= domo_icon('sparkles') ?></span>
            <div class="bento-card-title-wrap">
                <span class="bento-card-title">&#10024; Briefing Domestico AI</span>
                <span class="bento-card-subtitle">Sintesi intelligente delle 3-4 priorita reali di oggi</span>
            </div>
        </div>
        <div class="bento-card-head-right">
            <span class="bento-chevron"><?= $chevronSvg ?></span>
        </div>
    </summary>
    <div class="bento-card-body" style="position:relative;">
        <div class="briefing-decor" aria-hidden="true">
            <svg viewBox="0 0 240 160" fill="none" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid slice">
                <circle cx="198" cy="24" r="64" stroke="currentColor" stroke-width="1.4"/>
                <circle cx="198" cy="24" r="42" stroke="currentColor" stroke-width="1.2" stroke-dasharray="4 6"/>
                <path d="M135 158 C148 112, 185 84, 236 74" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                <path d="M168 122 C156 102, 162 82, 184 78 C186 99, 179 114, 168 122 Z" fill="currentColor" fill-opacity="0.32" stroke="currentColor" stroke-width="1.2"/>
                <path d="M196 100 C200 79, 218 68, 236 74 C228 93, 213 102, 196 100 Z" fill="currentColor" fill-opacity="0.24" stroke="currentColor" stroke-width="1.2"/>
            </svg>
        </div>
        <div class="toolbar">
            <span class="muted" style="font-size:0.86rem;">Incrocia dispensa, pulizie, terapie animali e lista spesa in un colpo solo.</span>
            <button type="button" class="btn btn-ai btn-sm" id="btnDashboardBriefing">&#10024; Genera briefing</button>
        </div>
        <div id="dashboardBriefingBody">
            <p class="muted" style="font-size:0.88rem;">Premi "Genera briefing" per sintetizzare le priorita della giornata.</p>
        </div>
    </div>
</details>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const STORAGE_KEY = 'domo_dash_bento_open_v1';
    const cards = Array.from(document.querySelectorAll('details[data-bento-id]'));
    const toggleAllBtn = document.getElementById('btnToggleAllBento');
    const searchInp = document.getElementById('dashboardQuickSearch');

    function readSavedState() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            return raw ? JSON.parse(raw) : {};
        } catch (e) {
            return {};
        }
    }

    function saveState() {
        const map = {};
        cards.forEach((d) => {
            map[d.getAttribute('data-bento-id')] = d.open;
        });
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(map));
        } catch (e) { /* ignore */ }
        syncToggleAllLabel();
    }

    function syncToggleAllLabel() {
        if (!toggleAllBtn || !cards.length) return;
        const allOpen = cards.every((d) => d.open);
        toggleAllBtn.setAttribute('data-all-open', allOpen ? '1' : '0');
        toggleAllBtn.textContent = allOpen ? 'Chiudi tutti i riquadri' : 'Apri tutti i riquadri';
    }

    // Ripristina eventuali riquadri lasciati aperti dall'utente (di default tutti chiusi e ordinati)
    const saved = readSavedState();
    cards.forEach((d) => {
        const key = d.getAttribute('data-bento-id');
        if (saved[key] === true) {
            d.open = true;
        }
        d.addEventListener('toggle', saveState);
    });
    syncToggleAllLabel();

    if (toggleAllBtn) {
        toggleAllBtn.addEventListener('click', () => {
            const shouldOpen = toggleAllBtn.getAttribute('data-all-open') !== '1';
            cards.forEach((d) => { d.open = shouldOpen; });
            saveState();
        });
    }

    // Ricerca rapida nella dashboard: apre automaticamente i riquadri che contengono risultati
    if (searchInp) {
        searchInp.addEventListener('input', () => {
            const q = searchInp.value.trim().toLowerCase();
            cards.forEach((card) => {
                const items = Array.from(card.querySelectorAll('[data-search-item]'));
                if (!items.length) return;
                if (!q) {
                    items.forEach((el) => { el.hidden = false; });
                    return;
                }
                let matches = 0;
                items.forEach((el) => {
                    const hay = el.getAttribute('data-search-item') || '';
                    const ok = hay.includes(q);
                    el.hidden = !ok;
                    if (ok) matches++;
                });
                if (matches > 0) {
                    card.open = true;
                }
            });
        });
    }

    // Briefing AI e Ottimizzatore "Ho N minuti"
    const btnBrief = document.getElementById('btnDashboardBriefing');
    const bodyBrief = document.getElementById('dashboardBriefingBody');
    if (btnBrief && bodyBrief) {
        btnBrief.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.runDashboardBriefing(bodyBrief, btnBrief);
        });
    }
    const btnDashTimeOpt = document.getElementById('btnDashAiTimeOpt');
    if (btnDashTimeOpt) {
        btnDashTimeOpt.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openCleaningTimeOptimizer(() => window.location.reload());
        });
    }

    // Calendario Mensile Interattivo
    const calEvents = <?= json_encode($calendarEvents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const todayIso = <?= json_encode($today) ?>;
    const yearNum = <?= (int) date('Y') ?>;
    const monthIdx = <?= (int) date('n') - 1 ?>;
    const calDaysEl = document.getElementById('bentoCalDays');
    const calDetailEl = document.getElementById('bentoCalDetail');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    let selectedIso = todayIso;

    function renderCalDetail(iso) {
        if (!calDetailEl) return;
        const list = calEvents[iso] || [];
        const niceDate = iso.split('-').reverse().join('/');
        if (!list.length) {
            calDetailEl.innerHTML = `<span class="muted" style="font-size:0.82rem;">Nessuna scadenza registrata per il <strong>${esc(niceDate)}</strong>.</span>`;
            return;
        }
        calDetailEl.innerHTML = `<small class="muted" style="font-weight:700;">Eventi del ${esc(niceDate)}:</small>` +
            list.map((ev) => `
                <a class="bento-cal-ev" href="${esc(ev.href)}">
                    <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${ev.time ? `<strong>&#128339; ${esc(ev.time)}</strong> · ` : ''}${esc(ev.title)}</span>
                    <span class="badge badge-mod-${esc(ev.domain_key)}">${esc(ev.domain)}</span>
                </a>
            `).join('');
    }

    function renderCalendar() {
        if (!calDaysEl) return;
        const firstDay = new Date(yearNum, monthIdx, 1);
        const lastDay = new Date(yearNum, monthIdx + 1, 0);
        const startOffset = (firstDay.getDay() + 6) % 7; // Lun=0 ... Dom=6
        const prevMonthLast = new Date(yearNum, monthIdx, 0).getDate();
        const totalCells = Math.ceil((startOffset + lastDay.getDate()) / 7) * 7;

        const pad2 = (n) => String(n).padStart(2, '0');
        const cells = [];

        for (let i = 0; i < totalCells; i++) {
            const dayNum = i - startOffset + 1;
            if (dayNum < 1) {
                cells.push(`<span class="bento-cal-day is-outside">${prevMonthLast + dayNum}</span>`);
            } else if (dayNum > lastDay.getDate()) {
                cells.push(`<span class="bento-cal-day is-outside">${dayNum - lastDay.getDate()}</span>`);
            } else {
                const iso = `${yearNum}-${pad2(monthIdx + 1)}-${pad2(dayNum)}`;
                const evs = calEvents[iso] || [];
                const isToday = iso === todayIso;
                const isSel = iso === selectedIso;
                const dots = evs.slice(0, 3).map((ev) => `<span class="bento-cal-dot dot-${esc(ev.domain_key)}"></span>`).join('');
                cells.push(`
                    <button type="button"
                            class="bento-cal-day${isToday ? ' is-today' : ''}${isSel ? ' is-selected' : ''}"
                            data-cal-date="${iso}"
                            aria-label="${dayNum} (${evs.length} eventi)">
                        <span>${dayNum}</span>
                        ${dots ? `<span class="bento-cal-dots">${dots}</span>` : ''}
                    </button>
                `);
            }
        }

        calDaysEl.innerHTML = cells.join('');
        renderCalDetail(selectedIso);
    }

    if (calDaysEl) {
        calDaysEl.addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-cal-date]');
            if (!btn) return;
            selectedIso = btn.getAttribute('data-cal-date');
            renderCalendar();
        });
        renderCalendar();
    }

    // Aggiorna la dashboard al completamento di un'attivita dal cronometro
    window.addEventListener('domo:timer-completed', () => {
        window.setTimeout(() => window.location.reload(), 700);
    });
});
</script>
