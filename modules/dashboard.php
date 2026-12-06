<?php
declare(strict_types=1);

/**
 * Domo - Modulo Dashboard Bento 2x2 (Dispensa, Attivita, Calendario mensile interattivo, Animali + Briefing AI).
 * Ogni sezione rispetta i permessi RBAC dell'utente autenticato.
 */

$pdo = domo_db();
require_once dirname(__DIR__) . '/includes/pet_activities.php';

$today = date('Y-m-d');
$in7Days = date('Y-m-d', strtotime('+7 days'));
$in14Days = date('Y-m-d', strtotime('+14 days'));
$in7DaysDt = date('Y-m-d 23:59:59', strtotime('+7 days'));

$monthYear = (int) date('Y');
$monthNum = (int) date('n');
$monthStart = sprintf('%04d-%02d-01', $monthYear, $monthNum);
$monthEnd = date('Y-m-t', strtotime($monthStart));
$monthEndDt = $monthEnd . ' 23:59:59';

$italianMonths = [
    1 => 'Gennaio', 2 => 'Febbraio', 3 => 'Marzo', 4 => 'Aprile',
    5 => 'Maggio', 6 => 'Giugno', 7 => 'Luglio', 8 => 'Agosto',
    9 => 'Settembre', 10 => 'Ottobre', 11 => 'Novembre', 12 => 'Dicembre',
];
$monthLabel = ($italianMonths[$monthNum] ?? date('F')) . ' ' . $monthYear;

$canShopping = domo_can_view('shopping', $currentUser);
$canPantry = domo_can_view('pantry', $currentUser);
$canProducts = domo_can_view('products', $currentUser);
$canCleaning = domo_can_view('cleaning', $currentUser);
$canMaintenance = domo_can_view('maintenance', $currentUser);
$canPets = domo_can_view('pets', $currentUser);
$canGarden = domo_can_view('garden', $currentUser);
$canHistory = domo_can_view('history', $currentUser);
$aiEnabled = domo_ai_is_available($currentUser);

$kpis = [];
$upcomingAgenda = [];
$shoppingPreview = [];
$recentHistory = [];
$pantryTiles = [];
$calendarEventsByDate = [];
$pendingShoppingCount = 0;
$petsActivitySummary = $canPets ? domo_get_pets_activity_summary($pdo, $currentUser, 7) : [];

$pushCalEvent = static function (string $dateStr, string $domainKey, string $domainLabel, string $title, string $href) use (&$calendarEventsByDate): void {
    $d = substr(trim($dateStr), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return;
    }
    $calendarEventsByDate[$d][] = [
        'domain_key' => $domainKey,
        'domain' => $domainLabel,
        'title' => $title,
        'href' => $href,
    ];
};

// 1. Lista della spesa
if ($canShopping) {
    $pendingShoppingCount = (int) $pdo->query("SELECT COUNT(*) FROM shopping_items WHERE status = 'pending'")->fetchColumn();
    $kpis[] = [
        'mod' => 'shopping',
        'label' => 'Da comprare',
        'value' => $pendingShoppingCount,
        'hint' => 'Lista spesa attiva',
        'icon' => 'cart',
        'tone' => $pendingShoppingCount > 0 ? 'primary' : 'neutral',
        'href' => domo_url('index.php?page=shopping'),
    ];

    $stmt = $pdo->query(
        "SELECT id, item_name, category, quantity, unit, priority
         FROM shopping_items
         WHERE status = 'pending'
         ORDER BY CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END, category ASC, id DESC
         LIMIT 8"
    );
    $shoppingPreview = $stmt->fetchAll();
}

// 2. Dispensa (scadenze, sotto soglia e tessere rapide Bento)
if ($canPantry) {
    $stmtExp = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :limit_date
         ORDER BY expiry_date ASC
         LIMIT 10'
    );
    $stmtExp->execute([':limit_date' => $in7Days]);
    $expiringItems = $stmtExp->fetchAll();

    $lowStockCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM pantry_items WHERE min_threshold > 0 AND quantity <= min_threshold'
    )->fetchColumn();

    $kpis[] = [
        'mod' => 'pantry',
        'label' => 'Scadenze dispensa',
        'value' => count($expiringItems),
        'hint' => $lowStockCount > 0 ? "{$lowStockCount} sotto soglia" : 'Prossimi 7 giorni',
        'icon' => 'box',
        'tone' => count($expiringItems) > 0 ? 'warning' : ($lowStockCount > 0 ? 'info' : 'neutral'),
        'href' => domo_url('index.php?page=pantry'),
    ];

    foreach ($expiringItems as $item) {
        $upcomingAgenda[] = [
            'date' => (string) $item['expiry_date'],
            'domain' => 'Dispensa',
            'domain_key' => 'pantry',
            'title' => (string) $item['custom_name'],
            'meta' => ucfirst((string) $item['location']) . ' · ' . domo_format_qty($item['quantity']) . ' ' . $item['unit'],
            'href' => domo_url('index.php?page=pantry'),
        ];
    }

    // Eventi calendario mese corrente per Dispensa
    $stmtPantryCal = $pdo->prepare(
        'SELECT custom_name, expiry_date
         FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date BETWEEN :ms AND :me
         ORDER BY expiry_date ASC
         LIMIT 40'
    );
    $stmtPantryCal->execute([':ms' => $monthStart, ':me' => $monthEnd]);
    foreach ($stmtPantryCal->fetchAll() as $pc) {
        $pushCalEvent((string) $pc['expiry_date'], 'pantry', 'Dispensa', 'Scade: ' . (string) $pc['custom_name'], domo_url('index.php?page=pantry'));
    }

    // Tessere visive Bento per la card Dispensa (prima elementi in scadenza/sotto soglia, poi scorte principali)
    $stmtTiles = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE quantity > 0 OR (min_threshold > 0 AND quantity <= min_threshold)
         ORDER BY
            CASE
                WHEN expiry_date IS NOT NULL AND expiry_date <= :lim THEN 0
                WHEN min_threshold > 0 AND quantity <= min_threshold THEN 1
                ELSE 2
            END,
            expiry_date IS NULL ASC,
            expiry_date ASC,
            updated_at DESC
         LIMIT 6'
    );
    $stmtTiles->execute([':lim' => $in7Days]);
    foreach ($stmtTiles->fetchAll() as $idx => $pt) {
        $isExp = !empty($pt['expiry_date']) && (string) $pt['expiry_date'] <= $in7Days;
        $isLow = ((float) $pt['min_threshold']) > 0 && ((float) $pt['quantity']) <= ((float) $pt['min_threshold']);
        $tileTone = $isExp ? 'is-warn' : ($isLow ? 'is-warn' : ($idx === 0 ? 'is-mint is-accent' : 'is-mint'));
        $tileIcon = $isExp ? 'clock' : ($isLow ? 'alert' : 'box');
        $qtyLabel = domo_format_qty($pt['quantity']) . ' ' . $pt['unit'];
        if ($isExp) {
            $d = domo_days_until((string) $pt['expiry_date']);
            $qtyLabel = $d !== null && $d < 0 ? 'Scaduto' : ($d === 0 ? 'Scade oggi' : "Tra {$d} gg");
        } elseif ($isLow) {
            $qtyLabel = 'Sotto soglia';
        }
        $pantryTiles[] = [
            'name' => (string) $pt['custom_name'],
            'qty' => $qtyLabel,
            'tone' => $tileTone,
            'icon' => $tileIcon,
            'href' => domo_url('index.php?page=pantry'),
        ];
    }
}

// 3. Pulizie
if ($canCleaning) {
    $stmtClean = $pdo->prepare(
        'SELECT id, title, room, next_due_at
         FROM cleaning_tasks
         WHERE is_active = 1 AND next_due_at <= :limit_date
         ORDER BY next_due_at ASC
         LIMIT 10'
    );
    $stmtClean->execute([':limit_date' => $in7Days]);
    $cleaningDue = $stmtClean->fetchAll();

    $todayClean = count(array_filter($cleaningDue, static fn(array $r): bool => (string) $r['next_due_at'] <= $today));
    $kpis[] = [
        'mod' => 'cleaning',
        'label' => 'Pulizie oggi/arretrate',
        'value' => $todayClean,
        'hint' => count($cleaningDue) . ' entro 7 gg',
        'icon' => 'sparkles',
        'tone' => $todayClean > 0 ? 'warning' : 'neutral',
        'href' => domo_url('index.php?page=cleaning'),
    ];

    foreach ($cleaningDue as $row) {
        $upcomingAgenda[] = [
            'date' => (string) $row['next_due_at'],
            'domain' => 'Pulizie',
            'domain_key' => 'cleaning',
            'title' => (string) $row['title'],
            'meta' => (string) $row['room'],
            'href' => domo_url('index.php?page=cleaning'),
        ];
    }

    $stmtCleanCal = $pdo->prepare(
        'SELECT title, next_due_at FROM cleaning_tasks WHERE is_active = 1 AND next_due_at BETWEEN :ms AND :me ORDER BY next_due_at ASC LIMIT 40'
    );
    $stmtCleanCal->execute([':ms' => $monthStart, ':me' => $monthEnd]);
    foreach ($stmtCleanCal->fetchAll() as $cc) {
        $pushCalEvent((string) $cc['next_due_at'], 'cleaning', 'Pulizie', (string) $cc['title'], domo_url('index.php?page=cleaning'));
    }
}

// 4. Manutenzioni casa
if ($canMaintenance) {
    $stmtMaint = $pdo->prepare(
        "SELECT id, title, category, due_date
         FROM maintenance_items
         WHERE status = 'pending' AND due_date <= :limit_date
         ORDER BY due_date ASC
         LIMIT 10"
    );
    $stmtMaint->execute([':limit_date' => $in14Days]);
    $maintDue = $stmtMaint->fetchAll();

    $kpis[] = [
        'mod' => 'maintenance',
        'label' => 'Manutenzioni',
        'value' => count($maintDue),
        'hint' => 'Entro 14 giorni',
        'icon' => 'wrench',
        'tone' => count($maintDue) > 0 ? 'danger' : 'neutral',
        'href' => domo_url('index.php?page=maintenance'),
    ];

    foreach ($maintDue as $row) {
        $upcomingAgenda[] = [
            'date' => (string) $row['due_date'],
            'domain' => 'Manutenzioni',
            'domain_key' => 'maintenance',
            'title' => (string) $row['title'],
            'meta' => (string) $row['category'],
            'href' => domo_url('index.php?page=maintenance'),
        ];
    }

    $stmtMaintCal = $pdo->prepare(
        "SELECT title, due_date FROM maintenance_items WHERE status = 'pending' AND due_date BETWEEN :ms AND :me ORDER BY due_date ASC LIMIT 40"
    );
    $stmtMaintCal->execute([':ms' => $monthStart, ':me' => $monthEnd]);
    foreach ($stmtMaintCal->fetchAll() as $mc) {
        $pushCalEvent((string) $mc['due_date'], 'maintenance', 'Manutenzioni', (string) $mc['title'], domo_url('index.php?page=maintenance'));
    }
}

// 5. Animali domestici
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
    $petDue = $stmtPets->fetchAll();

    $kpis[] = [
        'mod' => 'pets',
        'label' => 'Cure animali',
        'value' => count($petDue),
        'hint' => 'Prossimi 7 giorni',
        'icon' => 'paw',
        'tone' => count($petDue) > 0 ? 'info' : 'neutral',
        'href' => domo_url('index.php?page=pets'),
    ];

    foreach ($petDue as $row) {
        $upcomingAgenda[] = [
            'date' => substr((string) $row['next_due_at'], 0, 10),
            'domain' => 'Animali',
            'domain_key' => 'pets',
            'title' => $row['pet_name'] . ': ' . $row['title'],
            'meta' => domo_format_datetime((string) $row['next_due_at']),
            'href' => domo_url('index.php?page=pets&pet_id=' . (int) $row['pet_id'] . '&only_due=1#calendario-cure'),
        ];
    }

    $stmtPetCal = $pdo->prepare(
        'SELECT s.pet_id, s.title, s.next_due_at, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at BETWEEN :ms AND :me
         ORDER BY s.next_due_at ASC
         LIMIT 40'
    );
    $stmtPetCal->execute([':ms' => $monthStart . ' 00:00:00', ':me' => $monthEndDt]);
    foreach ($stmtPetCal->fetchAll() as $pc) {
        $pushCalEvent(
            (string) $pc['next_due_at'],
            'pets',
            'Animali',
            $pc['pet_name'] . ': ' . $pc['title'],
            domo_url('index.php?page=pets&pet_id=' . (int) $pc['pet_id'] . '&only_due=1#calendario-cure')
        );
    }
}

// 6. Giardino e piante
if ($canGarden) {
    $stmtGarden = $pdo->prepare(
        'SELECT id, title, zone_or_plant, next_due_at
         FROM garden_tasks
         WHERE is_active = 1 AND next_due_at <= :limit_date
         ORDER BY next_due_at ASC
         LIMIT 10'
    );
    $stmtGarden->execute([':limit_date' => $in7Days]);
    $gardenDue = $stmtGarden->fetchAll();

    $kpis[] = [
        'mod' => 'garden',
        'label' => 'Giardino',
        'value' => count($gardenDue),
        'hint' => 'Attivita entro 7 gg',
        'icon' => 'leaf',
        'tone' => count($gardenDue) > 0 ? 'success' : 'neutral',
        'href' => domo_url('index.php?page=garden'),
    ];

    foreach ($gardenDue as $row) {
        $upcomingAgenda[] = [
            'date' => (string) $row['next_due_at'],
            'domain' => 'Giardino',
            'domain_key' => 'garden',
            'title' => (string) $row['title'],
            'meta' => (string) $row['zone_or_plant'],
            'href' => domo_url('index.php?page=garden'),
        ];
    }

    $stmtGardenCal = $pdo->prepare(
        'SELECT title, next_due_at FROM garden_tasks WHERE is_active = 1 AND next_due_at BETWEEN :ms AND :me ORDER BY next_due_at ASC LIMIT 40'
    );
    $stmtGardenCal->execute([':ms' => $monthStart, ':me' => $monthEnd]);
    foreach ($stmtGardenCal->fetchAll() as $gc) {
        $pushCalEvent((string) $gc['next_due_at'], 'garden', 'Giardino', (string) $gc['title'], domo_url('index.php?page=garden'));
    }
}

// Ordina l'agenda per data crescente
usort($upcomingAgenda, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));
$bentoTasks = array_slice($upcomingAgenda, 0, 5);

// 7. Ultimi eventi dello storico operativo
if ($canHistory) {
    $recentHistory = $pdo->query(
        'SELECT id, domain, title, details, performed_by_name, performed_at
         FROM operational_history
         ORDER BY performed_at DESC, id DESC
         LIMIT 6'
    )->fetchAll();
}

// Costruzione griglia Calendario Mensile (settimana Lun-Dom)
$firstTs = strtotime($monthStart);
$daysInMonth = (int) date('t', $firstTs);
$startIsoWeekday = (int) date('N', $firstTs); // 1=Lun .. 7=Dom
$prevMonthDays = (int) date('t', strtotime($monthStart . ' -1 month'));
$calCells = [];
for ($i = $startIsoWeekday - 1; $i > 0; $i--) {
    $calCells[] = ['day' => $prevMonthDays - $i + 1, 'date' => '', 'outside' => true];
}
for ($d = 1; $d <= $daysInMonth; $d++) {
    $iso = sprintf('%04d-%02d-%02d', $monthYear, $monthNum, $d);
    $calCells[] = ['day' => $d, 'date' => $iso, 'outside' => false];
}
$rem = count($calCells) % 7;
if ($rem !== 0) {
    for ($n = 1; $n <= (7 - $rem); $n++) {
        $calCells[] = ['day' => $n, 'date' => '', 'outside' => true];
    }
}
?>

<!-- Barra ricerca rapida Dashboard -->
<div class="dash-search-bar" role="search">
    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>
    </svg>
    <input type="search" id="dashboardQuickSearch" placeholder="Cerca nella dashboard (dispensa, attivita, animali, spesa)..." aria-label="Cerca nella dashboard">
</div>

<!-- Intestazione Dashboard & Azioni Rapide -->
<section class="hero-strip">
    <div>
        <h2>Dashboard di Casa</h2>
        <p class="muted">Ciao <?= domo_e($currentUser['display_name'] ?: $currentUser['username']) ?> · Oggi e <?= domo_e(date('d/m/Y')) ?>.</p>
    </div>
    <div class="quick-actions">
        <?php if ($canShopping): ?>
            <a class="btn btn-quick-shopping btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                <?= domo_icon('plus') ?> Lista Spesa<?= $pendingShoppingCount > 0 ? ' (' . $pendingShoppingCount . ')' : '' ?>
            </a>
        <?php endif; ?>
        <?php if ($canProducts): ?>
            <a class="btn btn-quick-scan btn-sm" href="<?= domo_e(domo_url('index.php?page=products')) ?>">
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
<section class="bento-grid" aria-label="Panoramica rapida casa">
    <!-- 1. DISPENSA (Menta tenue + tessere) -->
    <?php if ($canPantry || $canShopping): ?>
    <article class="bento-card bento-card-mint">
        <div class="bento-card-head">
            <h3 class="bento-card-title">
                <?= domo_icon('box') ?>
                <span>Dispensa</span>
            </h3>
            <a class="bento-more-link" href="<?= domo_e(domo_url($canPantry ? 'index.php?page=pantry' : 'index.php?page=shopping')) ?>" title="Apri tutta la Dispensa">&#8226;&#8226;&#8226;</a>
        </div>

        <?php if (!empty($pantryTiles)): ?>
            <div class="bento-pantry-grid">
                <?php foreach ($pantryTiles as $tile): ?>
                    <a class="bento-pantry-tile <?= domo_e($tile['tone']) ?>"
                       href="<?= domo_e($tile['href']) ?>"
                       data-dash-item="<?= domo_e(mb_strtolower($tile['name'] . ' ' . $tile['qty'] . ' dispensa')) ?>">
                        <span class="bento-pantry-icon"><?= domo_icon($tile['icon']) ?></span>
                        <span class="bento-pantry-name"><?= domo_e($tile['name']) ?></span>
                        <span class="bento-pantry-qty"><?= domo_e($tile['qty']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="bento-pantry-grid">
                <?php if ($canPantry): ?>
                    <a class="bento-pantry-tile is-mint is-accent" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">
                        <span class="bento-pantry-icon"><?= domo_icon('plus') ?></span>
                        <span class="bento-pantry-name">Aggiungi scorte</span>
                        <span class="bento-pantry-qty">Dispensa</span>
                    </a>
                <?php endif; ?>
                <?php if ($canProducts): ?>
                    <a class="bento-pantry-tile is-mint" href="<?= domo_e(domo_url('index.php?page=products&scan=1')) ?>">
                        <span class="bento-pantry-icon"><?= domo_icon('barcode') ?></span>
                        <span class="bento-pantry-name">Scansiona EAN</span>
                        <span class="bento-pantry-qty">Fotocamera</span>
                    </a>
                <?php endif; ?>
                <?php if ($canShopping): ?>
                    <a class="bento-pantry-tile is-warn" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                        <span class="bento-pantry-icon"><?= domo_icon('cart') ?></span>
                        <span class="bento-pantry-name">Lista Spesa</span>
                        <span class="bento-pantry-qty"><?= $pendingShoppingCount ?> in coda</span>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>
    <?php endif; ?>

    <!-- 2. ATTIVITA (Crema caldo + barre pastello checklist) -->
    <article class="bento-card bento-card-warm">
        <div class="bento-card-head">
            <h3 class="bento-card-title">
                <?= domo_icon('check') ?>
                <span>Attivita</span>
            </h3>
            <a class="bento-more-link" href="<?= domo_e(domo_url($canCleaning ? 'index.php?page=cleaning' : ($canMaintenance ? 'index.php?page=maintenance' : 'index.php?page=history'))) ?>" title="Vedi tutte le attivita">&#8226;&#8226;&#8226;</a>
        </div>

        <?php if (empty($bentoTasks)): ?>
            <div class="empty-inline">
                <p>Nessuna scadenza o attivita urgente nei prossimi giorni. Tutto sotto controllo!</p>
                <div class="toolbar-group">
                    <?php if ($canCleaning && domo_can_operate('cleaning', $currentUser)): ?>
                        <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=cleaning')) ?>">
                            <?= domo_icon('plus') ?> Nuova pulizia
                        </a>
                    <?php endif; ?>
                    <?php if ($canMaintenance && domo_can_operate('maintenance', $currentUser)): ?>
                        <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=maintenance')) ?>">
                            <?= domo_icon('plus') ?> Nuova scadenza
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <ul class="bento-task-list">
                <?php foreach ($bentoTasks as $idx => $ev): ?>
                    <?php
                        $badge = domo_due_badge($ev['date']);
                        $days = domo_days_until($ev['date']);
                        $isSpotlight = ($idx === 0 && ($days === null || $days <= 1));
                    ?>
                    <li data-dash-item="<?= domo_e(mb_strtolower($ev['title'] . ' ' . $ev['domain'] . ' ' . $ev['meta'])) ?>">
                        <a class="bento-task-row<?= $isSpotlight ? ' is-spotlight' : '' ?>" href="<?= domo_e($ev['href']) ?>">
                            <span class="bento-task-check" aria-hidden="true"></span>
                            <div class="bento-task-pill">
                                <div class="bento-task-main">
                                    <strong><?= domo_e($ev['title']) ?></strong>
                                    <span class="bento-task-sub"><?= domo_e($ev['domain']) ?> · <?= domo_e($ev['meta']) ?></span>
                                </div>
                                <span class="badge <?= domo_e($badge['class']) ?>"><?= domo_e($badge['label']) ?></span>
                            </div>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <!-- 3. CALENDARIO (Mensile interattivo con scadenze reali del mese) -->
    <article class="bento-card">
        <div class="bento-card-head">
            <h3 class="bento-card-title">
                <?= domo_icon('clock') ?>
                <span>Calendario · <?= domo_e($monthLabel) ?></span>
            </h3>
            <a class="bento-more-link" href="<?= domo_e(domo_url('index.php?page=settings&tab=general')) ?>" title="Feed Calendario .ics">&#8226;&#8226;&#8226;</a>
        </div>

        <div class="bento-cal-weekdays" aria-hidden="true">
            <span>Lun</span><span>Mar</span><span>Mer</span><span>Gio</span><span>Ven</span><span>Sab</span><span>Dom</span>
        </div>

        <div class="bento-cal-days" id="bentoCalDays" role="grid" aria-label="Calendario <?= domo_e($monthLabel) ?>">
            <?php foreach ($calCells as $cell): ?>
                <?php
                    $isOutside = $cell['outside'];
                    $iso = $cell['date'];
                    $isToday = !$isOutside && $iso === $today;
                    $dayEvents = (!$isOutside && isset($calendarEventsByDate[$iso])) ? $calendarEventsByDate[$iso] : [];
                ?>
                <?php if ($isOutside): ?>
                    <span class="bento-cal-day is-outside" aria-hidden="true"><?= (int) $cell['day'] ?></span>
                <?php else: ?>
                    <button type="button"
                            class="bento-cal-day<?= $isToday ? ' is-today' : '' ?>"
                            data-cal-date="<?= domo_e($iso) ?>"
                            aria-label="<?= domo_e($cell['day'] . ' ' . $monthLabel . (!empty($dayEvents) ? ' (' . count($dayEvents) . ' eventi)' : '')) ?>">
                        <span><?= (int) $cell['day'] ?></span>
                        <?php if (!empty($dayEvents)): ?>
                            <span class="bento-cal-dots" aria-hidden="true">
                                <?php foreach (array_slice($dayEvents, 0, 3) as $de): ?>
                                    <span class="bento-cal-dot dot-<?= domo_e($de['domain_key']) ?>"></span>
                                <?php endforeach; ?>
                            </span>
                        <?php endif; ?>
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <div class="bento-cal-detail" id="bentoCalDetail"></div>
    </article>

    <!-- 4. ANIMALI (Crema caldo + grandi tessere quadrate pastello con avatar e badge attivita > 0) -->
    <?php if ($canPets): ?>
    <article class="bento-card bento-card-warm">
        <div class="bento-card-head">
            <h3 class="bento-card-title">
                <?= domo_icon('paw') ?>
                <span>Animali</span>
            </h3>
            <a class="bento-more-link" href="<?= domo_e(domo_url('index.php?page=pets')) ?>" title="Apri modulo Animali Domestici">&#8226;&#8226;&#8226;</a>
        </div>

        <?php if (empty($petsActivitySummary)): ?>
            <div class="empty-inline">
                <p>Nessun animale registrato in casa.</p>
                <?php if (domo_can_operate('pets', $currentUser)): ?>
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=pets')) ?>">
                        <?= domo_icon('plus') ?> Aggiungi il primo animale
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="bento-pets-grid">
                <?php foreach ($petsActivitySummary as $pIdx => $petItem): ?>
                    <?php
                        $petRow = $petItem['pet'];
                        $petCount = (int) $petItem['total_count'];
                        $petHint = (string) $petItem['summary_hint'];
                        $toneCls = ($pIdx % 2 === 0) ? 'tone-mint' : 'tone-warm';
                    ?>
                    <a class="bento-pet-card <?= $toneCls ?><?= $petCount > 0 ? ' has-due' : '' ?>"
                       href="<?= domo_e($petItem['action_url']) ?>"
                       data-dash-item="<?= domo_e(mb_strtolower($petRow['name'] . ' ' . $petRow['species'] . ' ' . $petHint . ' animali')) ?>"
                       title="<?= domo_e($petRow['name'] . ' · ' . $petHint) ?>">
                        <?= renderAvatar($petRow, [
                            'type' => 'pet',
                            'size' => 'xl',
                            'badge_count' => $petCount,
                            'badge_title' => $petHint,
                        ]) ?>
                        <strong><?= domo_e($petRow['name']) ?></strong>
                        <span class="bento-pet-sub"><?= domo_e($petCount > 0 ? $petHint : $petRow['species']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>
    <?php endif; ?>
</section>

<?php if ($aiEnabled): ?>
<section class="card card-ai card-ai-briefing">
    <div class="briefing-decor" aria-hidden="true">
        <svg viewBox="0 0 240 160" fill="none" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid slice">
            <circle cx="198" cy="24" r="64" stroke="currentColor" stroke-width="1.4"/>
            <circle cx="198" cy="24" r="42" stroke="currentColor" stroke-width="1.2" stroke-dasharray="4 6"/>
            <path d="M135 158 C148 112, 185 84, 236 74" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
            <path d="M168 122 C156 102, 162 82, 184 78 C186 99, 179 114, 168 122 Z" fill="currentColor" fill-opacity="0.32" stroke="currentColor" stroke-width="1.2"/>
            <path d="M196 100 C200 79, 218 68, 236 74 C228 93, 213 102, 196 100 Z" fill="currentColor" fill-opacity="0.24" stroke="currentColor" stroke-width="1.2"/>
            <path d="M150 140 C166 132, 184 138, 192 154 C174 156, 159 150, 150 140 Z" fill="currentColor" fill-opacity="0.22" stroke="currentColor" stroke-width="1.2"/>
        </svg>
    </div>
    <div class="card-header">
        <div>
            <h3>&#10024; Briefing Domestico</h3>
            <small class="muted">Le 3-4 priorita reali di oggi incrociando dispensa, pulizie, terapie e spesa</small>
        </div>
        <button type="button" class="btn btn-ai btn-sm" id="btnDashboardBriefing">&#10024; Genera briefing</button>
    </div>
    <div id="dashboardBriefingBody">
        <p class="muted" style="font-size:0.88rem;">Premi "Genera briefing" per sintetizzare le priorita della giornata.</p>
    </div>
</section>
<?php endif; ?>

<!-- Indicatori Rapidi per Modulo -->
<?php if (!empty($kpis)): ?>
<section class="kpi-grid" aria-label="Indicatori rapidi">
    <?php foreach ($kpis as $kpi): ?>
        <a class="kpi-card tone-<?= domo_e($kpi['tone']) ?> mod-<?= domo_e($kpi['mod']) ?>" href="<?= domo_e($kpi['href']) ?>">
            <div class="kpi-icon"><?= domo_icon($kpi['icon']) ?></div>
            <div class="kpi-body">
                <span class="kpi-value"><?= (int) $kpi['value'] ?></span>
                <span class="kpi-label"><?= domo_e($kpi['label']) ?></span>
                <small class="kpi-hint"><?= domo_e($kpi['hint']) ?></small>
            </div>
        </a>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- Riga inferiore: Lista della Spesa + Ultime attivita svolte -->
<?php if ($canShopping || $canHistory): ?>
<div class="grid-2">
    <?php if ($canShopping): ?>
    <section class="card">
        <div class="card-header">
            <div class="toolbar-group" style="gap:0.5rem;">
                <h3>Lista della Spesa</h3>
                <span class="badge badge-mod-shopping"><?= count($shoppingPreview) ?> in coda</span>
            </div>
            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">Apri tutta</a>
        </div>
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
                    <li class="item-row" data-dash-item="<?= domo_e(mb_strtolower($sp['item_name'] . ' ' . $sp['category'] . ' spesa')) ?>">
                        <div class="item-main">
                            <strong><?= domo_e($sp['item_name']) ?></strong>
                            <small class="muted"><?= domo_e($sp['category']) ?></small>
                        </div>
                        <span class="badge <?= $sp['priority'] === 'high' ? 'badge-danger' : 'badge-neutral' ?>">
                            <?= domo_e(domo_format_qty($sp['quantity']) . ' ' . $sp['unit']) ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canHistory): ?>
    <section class="card">
        <div class="card-header">
            <h3>Ultime attivita svolte</h3>
            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=history')) ?>">Storico</a>
        </div>
        <?php if (empty($recentHistory)): ?>
            <div class="empty-inline">
                <p>Nessuna attivita registrata nello storico operativo.</p>
                <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=history')) ?>">
                    Apri storico operativo
                </a>
            </div>
        <?php else: ?>
            <ul class="item-list">
                <?php foreach ($recentHistory as $h): ?>
                    <li class="item-row" data-dash-item="<?= domo_e(mb_strtolower($h['title'] . ' ' . domo_domain_label((string) $h['domain']))) ?>">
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
    </section>
    <?php endif; ?>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const calEvents = <?= json_encode($calendarEventsByDate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const todayIso = <?= json_encode($today) ?>;
    const calDays = document.getElementById('bentoCalDays');
    const calDetail = document.getElementById('bentoCalDetail');

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmtIsoIt(iso) {
        const p = String(iso || '').split('-');
        return p.length === 3 ? `${p[2]}/${p[1]}/${p[0]}` : iso;
    }

    function renderCalDay(iso) {
        if (!calDetail) return;
        const list = Array.isArray(calEvents[iso]) ? calEvents[iso] : [];
        if (calDays) {
            calDays.querySelectorAll('[data-cal-date]').forEach((btn) => {
                btn.classList.toggle('is-selected', btn.getAttribute('data-cal-date') === iso);
            });
        }
        if (!list.length) {
            calDetail.innerHTML = `<span class="muted" style="font-size:0.8rem;">${iso === todayIso ? 'Oggi' : fmtIsoIt(iso)}: nessuna scadenza in programma.</span>`;
            return;
        }
        calDetail.innerHTML =
            `<strong style="font-size:0.78rem;color:var(--domo-text-muted);">${iso === todayIso ? 'Eventi di oggi' : 'Eventi del ' + fmtIsoIt(iso)} (${list.length})</strong>` +
            list.slice(0, 4).map((ev) => `
                <a class="bento-cal-ev" href="${esc(ev.href)}">
                    <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(ev.title)}</span>
                    <span class="badge badge-mod-${esc(ev.domain_key)}">${esc(ev.domain)}</span>
                </a>
            `).join('');
    }

    if (calDays) {
        calDays.addEventListener('click', (ev) => {
            const btn = ev.target.closest('[data-cal-date]');
            if (!btn) return;
            renderCalDay(btn.getAttribute('data-cal-date'));
        });
        renderCalDay(todayIso);
    }

    // Ricerca rapida live sugli elementi della dashboard
    const searchInp = document.getElementById('dashboardQuickSearch');
    if (searchInp) {
        searchInp.addEventListener('input', () => {
            const q = searchInp.value.trim().toLowerCase();
            document.querySelectorAll('[data-dash-item]').forEach((el) => {
                const hay = el.getAttribute('data-dash-item') || '';
                el.hidden = q !== '' && !hay.includes(q);
            });
        });
    }

    // Briefing AI
    const btnBrief = document.getElementById('btnDashboardBriefing');
    const bodyBrief = document.getElementById('dashboardBriefingBody');
    if (btnBrief && bodyBrief) {
        btnBrief.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.runDashboardBriefing(bodyBrief, btnBrief);
        });
    }
});
</script>
