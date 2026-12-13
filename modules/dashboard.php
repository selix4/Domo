<?php
declare(strict_types=1);

/**
 * Domo - Plancia Operativa Dashboard (Layout Desktop 65% / 35%, Colonna Singola Mobile).
 * - Intestazione compatta con saluto, data odierna e ricerca rapida integrata
 * - 4 pillole di stato cliccabili (Oggi, Spesa, Scadenze, Animali) + 3 azioni immediate
 * - Colonna sinistra (65%): Attivita di Oggi (cronologiche con timer + spunta AJAX) + La tua Famiglia a 4 zampe
 * - Colonna destra (35%): Briefing Domestico AI (o Riepilogo svolte) + Calendario Imminente (3 gg) + Spesa & Dispensa
 * Tutte le scritte principali sono localizzate tramite lang/it.php (domo_t).
 */

$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
require_once dirname(__DIR__) . '/includes/pet_activities.php';

$today = date('Y-m-d');
$in7Days = date('Y-m-d', strtotime('+7 days'));

$italianMonths = [
    1 => 'Gennaio', 2 => 'Febbraio', 3 => 'Marzo', 4 => 'Aprile',
    5 => 'Maggio', 6 => 'Giugno', 7 => 'Luglio', 8 => 'Agosto',
    9 => 'Settembre', 10 => 'Ottobre', 11 => 'Novembre', 12 => 'Dicembre',
];
$italianDays = [
    0 => 'Domenica', 1 => 'Lunedi', 2 => 'Martedi', 3 => 'Mercoledi',
    4 => 'Giovedi', 5 => 'Venerdi', 6 => 'Sabato',
];
$todayNiceLabel = ($italianDays[(int) date('w')] ?? '') . ' ' . date('j') . ' ' . ($italianMonths[(int) date('n')] ?? date('F')) . ' ' . date('Y');

$canShopping = domo_can_view('shopping', $currentUser);
$canPantry = domo_can_view('pantry', $currentUser);
$canProducts = domo_can_view('products', $currentUser);
$canCleaning = domo_can_view('cleaning', $currentUser);
$canMaintenance = domo_can_view('maintenance', $currentUser);
$canPets = domo_can_view('pets', $currentUser);
$canPersonalCare = domo_can_view('personal_care', $currentUser);
$canRecipes = domo_can_view('recipes', $currentUser);
$canGarden = domo_can_view('garden', $currentUser);
$canBoard = domo_can_view('household_board', $currentUser);
$canHistory = domo_can_view('history', $currentUser);
$canCalendar = $canCleaning || $canMaintenance || $canGarden || $canPets || $canPersonalCare || $canRecipes;
$aiEnabled = domo_ai_is_available($currentUser);

$canOpCleaning = domo_can_operate('cleaning', $currentUser);
$canOpMaint = domo_can_operate('maintenance', $currentUser);
$canOpGarden = domo_can_operate('garden', $currentUser);
$canOpPets = domo_can_operate('pets', $currentUser);
$canOpPersonalCare = domo_can_operate('personal_care', $currentUser);
$canOpShopping = domo_can_operate('shopping', $currentUser);

$userId = (int) ($currentUser['id'] ?? 0);
$isLimited = ((string) ($currentUser['role'] ?? 'limited')) === 'limited';

$todayTasks = [];
$todayCalEvents = [];

$addCalPreview = static function (string $dateIso, string $domainKey, string $domainLabel, string $title, string $href, ?string $timeHm = null) use (&$todayCalEvents, $today): void {
    $d = substr(trim($dateIso), 0, 10);
    if ($d !== $today) {
        return;
    }
    $todayCalEvents[] = [
        'domain_key' => $domainKey,
        'domain' => $domainLabel,
        'title' => $title,
        'href' => $href,
        'time' => domo_normalize_time($timeHm),
    ];
};

// 1. Lista della Spesa
$pendingShoppingCount = 0;
$shoppingPreview = [];
if ($canShopping) {
    $pendingShoppingCount = (int) $pdo->query("SELECT COUNT(*) FROM shopping_items WHERE status = 'pending'")->fetchColumn();
    $shoppingPreview = $pdo->query(
        "SELECT id, item_name, category, quantity, unit, priority
         FROM shopping_items
         WHERE status = 'pending'
         ORDER BY CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END, category ASC, id DESC
         LIMIT 5"
    )->fetchAll();
}

// 2. Dispensa (scadenze entro 7 giorni e prodotti sotto soglia)
$pantryAlerts = [];
$pantryAlertsCount = 0;
if ($canPantry) {
    $stmtExp = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :limit_date
         ORDER BY expiry_date ASC
         LIMIT 10'
    );
    $stmtExp->execute([':limit_date' => $in7Days]);
    $expRows = $stmtExp->fetchAll();

    $lowRows = $pdo->query(
        'SELECT id, custom_name, location, quantity, unit, min_threshold, expiry_date
         FROM pantry_items
         WHERE min_threshold > 0 AND quantity <= min_threshold
         ORDER BY quantity ASC, custom_name ASC
         LIMIT 10'
    )->fetchAll();

    $seenPantry = [];
    foreach ($expRows as $pi) {
        $pid = (int) $pi['id'];
        $seenPantry[$pid] = true;
        $days = domo_days_until((string) $pi['expiry_date']);
        $isExpired = ($days !== null && $days <= 0);
        $pantryAlerts[] = [
            'name' => (string) $pi['custom_name'],
            'meta' => ucfirst((string) $pi['location']),
            'badge' => $isExpired
                ? domo_t('dashboard.card_pantry_expired', 'Scaduto')
                : domo_format_date((string) $pi['expiry_date']),
            'tone' => $isExpired ? 'badge-danger' : 'badge-warning',
        ];
        $addCalPreview((string) $pi['expiry_date'], 'pantry', 'Dispensa', 'Scade: ' . (string) $pi['custom_name'], domo_url('index.php?page=pantry'));
    }
    foreach ($lowRows as $pi) {
        $pid = (int) $pi['id'];
        if (isset($seenPantry[$pid])) {
            continue;
        }
        $seenPantry[$pid] = true;
        $pantryAlerts[] = [
            'name' => (string) $pi['custom_name'],
            'meta' => ucfirst((string) $pi['location']) . ' · ' . domo_format_qty($pi['quantity']) . ' ' . $pi['unit'],
            'badge' => domo_t('dashboard.card_pantry_low', 'Sotto soglia'),
            'tone' => 'badge-warning',
        ];
    }
    $pantryAlertsCount = count($seenPantry);
}

// 3. Pulizie & Attivita Casa (oggi e arretrate)
if ($canCleaning) {
    $sqlClean = 'SELECT id, title, task_type, room, next_due_at, due_time, assigned_user_id
                 FROM cleaning_tasks
                 WHERE is_active = 1 AND next_due_at <= :limit_date';
    $paramsClean = [':limit_date' => $today];
    if ($isLimited && $userId > 0) {
        $sqlClean .= ' AND (assigned_user_id IS NULL OR assigned_user_id = :uid)';
        $paramsClean[':uid'] = $userId;
    }
    $sqlClean .= " ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC";

    $stmtClean = $pdo->prepare($sqlClean);
    $stmtClean->execute($paramsClean);
    foreach ($stmtClean->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $due = (string) $row['next_due_at'];
        $tType = trim((string) ($row['task_type'] ?? '')) ?: 'Pulizia stanza';
        $tRoom = trim((string) ($row['room'] ?? ''));
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $labelCat = $tRoom !== '' ? $tRoom : ($tType !== 'Pulizia stanza' ? $tType : 'Casa');

        $todayTasks[] = [
            'task_id' => $tid,
            'domain_key' => 'cleaning',
            'domain' => $tType !== 'Pulizia stanza' ? $tType : 'Pulizie',
            'category_badge' => $labelCat,
            'title' => (string) $row['title'],
            'date' => $due,
            'is_overdue' => $due < $today,
            'time' => $tTime,
            'can_operate' => $canOpCleaning,
            'can_timer' => $canOpCleaning,
            'href' => domo_url('index.php?page=cleaning'),
        ];
        $addCalPreview($due, 'cleaning', $tType !== 'Pulizia stanza' ? $tType : 'Pulizie', (string) $row['title'], domo_url('index.php?page=cleaning'), $tTime);
    }
}

// 4. Manutenzioni Casa & Scadenze Amministrative, Veicoli e Garanzie
//    - Scadenze di oggi/arretrate -> Attivita di Oggi
//    - Scadenze future dentro la finestra di preavviso (remind_days_before) -> card "Scadenze in Avvicinamento"
$upcomingDeadlines = [];
if ($canMaintenance) {
    domo_ensure_deadlines_schema($pdo);
    $horizonMaint = date('Y-m-d', strtotime('+365 days'));
    $todayTsDash = strtotime($today) ?: time();
    $stmtMaint = $pdo->prepare(
        "SELECT id, title, category, item_kind, room, reference_code, vendor_contact, estimated_cost,
                due_date, due_time, remind_days_before, is_recurring
         FROM maintenance_items
         WHERE status = 'pending' AND due_date <= :horizon
         ORDER BY due_date ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC"
    );
    $stmtMaint->execute([':horizon' => $horizonMaint]);
    foreach ($stmtMaint->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $due = (string) $row['due_date'];
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        $kind = domo_normalize_deadline_kind((string) ($row['item_kind'] ?? ''), (string) ($row['category'] ?? ''));
        $isAdminKind = ($kind === 'admin');
        $remind = max(0, (int) ($row['remind_days_before'] ?? 14));
        $daysLeft = (int) round(((strtotime($due) ?: $todayTsDash) - $todayTsDash) / 86400);
        $cat = trim((string) ($row['room'] ?: $row['category'] ?: 'Manutenzioni'));
        $maintHref = domo_url('index.php?page=maintenance' . ($isAdminKind ? '&kind=admin' : ''));

        if ($due <= $today) {
            $todayTasks[] = [
                'task_id' => $tid,
                'domain_key' => 'maintenance',
                'domain' => $isAdminKind ? 'Scadenze' : 'Manutenzioni',
                'category_badge' => $isAdminKind ? (string) ($row['category'] ?: 'Scadenze') : $cat,
                'title' => (string) $row['title'] . (!empty($row['reference_code']) ? ' (' . $row['reference_code'] . ')' : ''),
                'date' => $due,
                'is_overdue' => $due < $today,
                'time' => $tTime,
                'can_operate' => $canOpMaint,
                'can_timer' => $canOpMaint && !$isAdminKind,
                'done_label' => ($isAdminKind && (int) ($row['is_recurring'] ?? 0) === 1) ? 'Rinnova' : domo_t('dashboard.btn_quick_done', 'Spunta'),
                'href' => $maintHref,
            ];
            $addCalPreview($due, 'maintenance', $isAdminKind ? 'Scadenze' : 'Manutenzioni', (string) $row['title'], $maintHref, $tTime);
        } elseif ($daysLeft <= $remind) {
            $upcomingDeadlines[] = [
                'id' => $tid,
                'title' => (string) $row['title'],
                'category' => (string) ($row['category'] ?? ''),
                'item_kind' => $kind,
                'reference_code' => (string) ($row['reference_code'] ?? ''),
                'vendor_contact' => (string) ($row['vendor_contact'] ?? ''),
                'estimated_cost' => $row['estimated_cost'] !== null ? (float) $row['estimated_cost'] : null,
                'due_date' => $due,
                'days_left' => $daysLeft,
                'href' => domo_url('index.php?page=maintenance&status=notice' . ($isAdminKind ? '&kind=admin' : '')),
            ];
        }
    }
    $upcomingDeadlines = array_slice($upcomingDeadlines, 0, 5);
}

// 5. Giardino & Piante (oggi e arretrate)
if ($canGarden) {
    $stmtGarden = $pdo->prepare(
        "SELECT id, title, zone_or_plant, next_due_at, due_time
         FROM garden_tasks
         WHERE is_active = 1 AND next_due_at <= :limit_date
         ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC"
    );
    $stmtGarden->execute([':limit_date' => $today]);
    foreach ($stmtGarden->fetchAll() as $row) {
        $tid = (int) $row['id'];
        $due = (string) $row['next_due_at'];
        $tTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);

        $todayTasks[] = [
            'task_id' => $tid,
            'domain_key' => 'garden',
            'domain' => 'Giardino',
            'category_badge' => (string) ($row['zone_or_plant'] ?: 'Giardino'),
            'title' => (string) $row['title'],
            'date' => $due,
            'is_overdue' => $due < $today,
            'time' => $tTime,
            'can_operate' => $canOpGarden,
            'can_timer' => $canOpGarden,
            'href' => domo_url('index.php?page=garden'),
        ];
        $addCalPreview($due, 'garden', 'Giardino', (string) $row['title'], domo_url('index.php?page=garden'), $tTime);
    }
}

// 6. Animali Domestici (avatar e cure odierne: in Dashboard filtra solo animali con count > 0)
$petsActivitySummary = $canPets ? domo_get_pets_activity_summary($pdo, $currentUser, 0) : [];
$totalActivePets = count($petsActivitySummary);
$petsDueToday = array_values(array_filter($petsActivitySummary, static fn(array $p): bool => (int) $p['total_count'] > 0));
$totalPetTodayCount = 0;
foreach ($petsDueToday as $pEntry) {
    $totalPetTodayCount += (int) $pEntry['total_count'];
}

if ($canPets) {
    $stmtPets = $pdo->prepare(
        'SELECT s.id, s.pet_id, s.title, s.care_type, s.next_due_at, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at <= :limit_dt
         ORDER BY s.next_due_at ASC'
    );
    $stmtPets->execute([':limit_dt' => $today . ' 23:59:59']);
    foreach ($stmtPets->fetchAll() as $row) {
        $sid = (int) $row['id'];
        $dIso = substr((string) $row['next_due_at'], 0, 10);
        $rawHm = substr((string) $row['next_due_at'], 11, 5);
        $pTime = ($rawHm === '' || $rawHm === '00:00') ? null : domo_normalize_time($rawHm);
        $petHref = domo_url('index.php?page=pets&pet_id=' . (int) $row['pet_id'] . '&only_due=1#calendario-cure');

        $todayTasks[] = [
            'task_id' => $sid,
            'domain_key' => 'pets',
            'domain' => 'Animali',
            'category_badge' => (string) $row['pet_name'] . ($row['care_type'] ? ' · ' . $row['care_type'] : ''),
            'title' => (string) $row['pet_name'] . ': ' . (string) $row['title'],
            'date' => $dIso,
            'is_overdue' => $dIso < $today,
            'time' => $pTime,
            'can_operate' => $canOpPets,
            'can_timer' => false,
            'href' => $petHref,
        ];
        $addCalPreview($dIso, 'pets', 'Animali', (string) $row['pet_name'] . ': ' . (string) $row['title'], $petHref, $pTime);
    }
}

// 6b. Cura della Persona (terapie/visite odierne o arretrate — filtro privacy rigoroso!)
$personalCareTodayCount = 0;
if ($canPersonalCare) {
    domo_ensure_personal_care_schema($pdo);
    $visSqlPc = domo_personal_care_visibility_sql('s', ':pc_uid');
    $stmtPc = $pdo->prepare(
        "SELECT s.*, COALESCE(u.display_name, u.username) AS owner_name
         FROM personal_care_schedules s
         INNER JOIN users u ON u.id = s.owner_user_id
         WHERE s.is_active = 1 AND u.is_active = 1
           AND {$visSqlPc}
           AND s.next_due_at <= :limit_dt
         ORDER BY s.next_due_at ASC"
    );
    $stmtPc->execute([
        ':pc_uid' => $userId,
        ':limit_dt' => $today . ' 23:59:59',
    ]);
    foreach ($stmtPc->fetchAll() as $row) {
        $personalCareTodayCount++;
        $sid = (int) $row['id'];
        $dIso = substr((string) $row['next_due_at'], 0, 10);
        $pTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
        if ($pTime === null) {
            $rawHm = substr((string) $row['next_due_at'], 11, 5);
            if ($rawHm !== '' && $rawHm !== '00:00') {
                $pTime = domo_normalize_time($rawHm);
            }
        }
        $isOwn = (int) $row['owner_user_id'] === $userId;
        $isPriv = (int) ($row['is_private'] ?? 1) === 1;
        $pcTitle = $isOwn
            ? ($isPriv ? '🔒 ' . (string) $row['title'] : (string) $row['title'])
            : ((string) $row['owner_name'] . ': ' . (string) $row['title']);
        $pcHref = domo_url('index.php?page=personal_care');
        $canOpPcItem = $canOpPersonalCare && domo_personal_care_can_operate_item($pdo, $row, $currentUser);

        $todayTasks[] = [
            'task_id' => $sid,
            'domain_key' => 'personal_care',
            'domain' => 'Cura Persona',
            'category_badge' => ($isPriv ? 'Privata · ' : ($isOwn ? 'Condivisa · ' : (string) $row['owner_name'] . ' · ')) . (string) ($row['care_type'] ?: 'Cura Persona'),
            'title' => $pcTitle,
            'date' => $dIso,
            'is_overdue' => $dIso < $today,
            'time' => $pTime,
            'can_operate' => $canOpPcItem,
            'can_timer' => false,
            'done_label' => 'Preso',
            'href' => $pcHref,
        ];
        $addCalPreview($dIso, 'personal_care', 'Cura Persona', $pcTitle, $pcHref, $pTime);
    }
}

// 6c. Pasti previsti oggi (Ricettario & Pianificatore Pasti)
$todayMeals = [];
if ($canRecipes) {
    domo_ensure_recipes_schema($pdo);
    $slotsMeta = domo_meal_slots();
    $stMeals = $pdo->prepare(
        "SELECT mp.id, mp.meal_slot, mp.recipe_id, mp.custom_title, mp.servings, mp.status, mp.notes,
                r.title AS recipe_title
         FROM meal_plan_entries mp
         LEFT JOIN recipes r ON r.id = mp.recipe_id
         WHERE mp.plan_date = :today
         ORDER BY CASE mp.meal_slot
                      WHEN 'breakfast' THEN 1
                      WHEN 'lunch' THEN 2
                      WHEN 'snack' THEN 3
                      ELSE 4
                  END ASC, mp.id ASC"
    );
    $stMeals->execute([':today' => $today]);
    foreach ($stMeals->fetchAll() as $m) {
        $slotKey = (string) ($m['meal_slot'] ?? 'dinner');
        $sm = $slotsMeta[$slotKey] ?? $slotsMeta['dinner'];
        $mTitle = trim((string) ($m['recipe_title'] ?: $m['custom_title'] ?: 'Pasto'));
        $mHref = !empty($m['recipe_id'])
            ? domo_url('index.php?page=recipes&recipe_id=' . (int) $m['recipe_id'])
            : domo_url('index.php?page=recipes&tab=plan');
        $todayMeals[] = [
            'id' => (int) $m['id'],
            'recipe_id' => !empty($m['recipe_id']) ? (int) $m['recipe_id'] : null,
            'slot_label' => $sm['label'],
            'slot_emoji' => $sm['emoji'],
            'slot_time' => $sm['time'],
            'title' => $mTitle,
            'servings' => (int) ($m['servings'] ?? 2),
            'status' => (string) ($m['status'] ?? 'planned'),
            'href' => $mHref,
        ];
        $addCalPreview($today, 'recipes', 'Pasti', $sm['label'] . ': ' . $mTitle, $mHref, $sm['time']);
    }
}

// 6d. Note condivise fissate in Dashboard (Bacheca Famiglia)
$pinnedNotes = [];
if ($canBoard) {
    domo_ensure_household_board_schema($pdo);
    $stNotes = $pdo->prepare(
        'SELECT id, title, content, tag, color, expires_at
         FROM household_notes
         WHERE is_archived = 0
           AND is_pinned = 1
           AND (expires_at IS NULL OR expires_at >= :today)
         ORDER BY CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC,
                  expires_at ASC, updated_at DESC
         LIMIT 6'
    );
    $stNotes->execute([':today' => $today]);
    $pinnedNotes = $stNotes->fetchAll();
}

// Ordine cronologico rigoroso: priorita a quelle odierne con orario (07:45, 09:00...), poi generiche della giornata
usort($todayTasks, static function (array $a, array $b): int {
    $hasTimeA = !empty($a['time']);
    $hasTimeB = !empty($b['time']);
    if ($hasTimeA !== $hasTimeB) {
        return $hasTimeA ? -1 : 1;
    }
    if ($hasTimeA && $hasTimeB) {
        $ct = strcmp((string) $a['time'], (string) $b['time']);
        if ($ct !== 0) {
            return $ct;
        }
    }
    $cd = strcmp((string) $b['date'], (string) $a['date']); // odierne/imminenti in cima
    if ($cd !== 0) {
        return $cd;
    }
    return strcasecmp((string) $a['title'], (string) $b['title']);
});

$totalTodayTasks = count($todayTasks);
$visibleTodayTasks = array_slice($todayTasks, 0, 5);

usort($todayCalEvents, static function (array $a, array $b): int {
    $ta = !empty($a['time']) ? (string) $a['time'] : '99:99';
    $tb = !empty($b['time']) ? (string) $b['time'] : '99:99';
    $ct = strcmp($ta, $tb);
    return $ct !== 0 ? $ct : strcasecmp((string) $a['title'], (string) $b['title']);
});
$todayCalCount = count($todayCalEvents);

// 7. Riepilogo rapido ultime attivita svolte (usato come fallback quando AI BYOK non e attiva)
$recentHistory = [];
if (!$aiEnabled && $canHistory) {
    domo_ensure_personal_care_schema($pdo);
    $stHist = $pdo->prepare(
        'SELECT id, domain, title, performed_by_name, performed_at
         FROM operational_history
         WHERE (COALESCE(is_private, 0) = 0 OR owner_user_id = :hist_uid)
         ORDER BY performed_at DESC, id DESC
         LIMIT 20'
    );
    $stHist->execute([':hist_uid' => $userId]);
    $rawHistory = $stHist->fetchAll();
    foreach ($rawHistory as $hRow) {
        $hDom = (string) ($hRow['domain'] ?? '');
        if ($hDom !== '' && !domo_is_house_module_enabled($hDom)) {
            continue;
        }
        if ($hDom !== '' && !domo_can_view($hDom, $currentUser)) {
            continue;
        }
        $recentHistory[] = $hRow;
        if (count($recentHistory) >= 5) {
            break;
        }
    }
}

$displayName = (string) ($currentUser['display_name'] ?: $currentUser['username']);
$newTaskHref = $canCleaning
    ? domo_url('index.php?page=cleaning')
    : ($canMaintenance ? domo_url('index.php?page=maintenance') : domo_url('index.php?page=calendar'));
?>

<!-- =========================================================================
     1. GERARCHIA SUPERIORE COMPATTA (Saluto + Ricerca integrata + Pillole + CTA)
     ========================================================================= -->
<section class="ops-header-zone" aria-label="Riepilogo e azioni rapide">
    <div class="ops-top-row">
        <div class="ops-greeting">
            <h2><?= domo_e(domo_t('dashboard.greeting', 'Ciao {name}', ['name' => $displayName])) ?></h2>
            <p class="ops-date-sub"><?= domo_e($todayNiceLabel) ?></p>
        </div>

        <div class="ops-search-wrap" id="dashSearchWrap">
            <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
            </svg>
            <input type="search"
                   id="dashboardQuickSearch"
                   placeholder="<?= domo_e(domo_t('dashboard.search_placeholder', 'Cerca nella dashboard (dispensa, attivita, animali, spesa)...')) ?>"
                   aria-label="<?= domo_e(domo_t('dashboard.search_aria', 'Cerca nella dashboard')) ?>">
            <button type="button" class="ops-search-close mobile-only" id="dashSearchCloseBtn" aria-label="Chiudi ricerca">&times;</button>
        </div>
    </div>

    <div class="ops-status-strip">
        <div class="ops-pills-group" role="navigation" aria-label="Contatori rapidi">
            <a class="ops-pill pill-today" href="#cardTodayTasks" data-scroll-target="cardTodayTasks">
                <span class="ops-pill-dot" aria-hidden="true"></span>
                <span class="ops-pill-lbl"><?= domo_e(domo_t('dashboard.pill_today', 'Oggi')) ?></span>
                <strong class="ops-pill-count" id="pillCountToday"><?= $totalTodayTasks ?></strong>
            </a>

            <?php if ($canShopping): ?>
            <a class="ops-pill pill-shopping" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                <span class="ops-pill-dot" aria-hidden="true"></span>
                <span class="ops-pill-lbl"><?= domo_e(domo_t('dashboard.pill_shopping', 'Spesa')) ?></span>
                <strong class="ops-pill-count"><?= $pendingShoppingCount ?></strong>
            </a>
            <?php endif; ?>

            <?php if ($canPantry): ?>
            <a class="ops-pill pill-pantry" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">
                <span class="ops-pill-dot" aria-hidden="true"></span>
                <span class="ops-pill-lbl"><span class="m-lbl-full"><?= domo_e(domo_t('dashboard.pill_expiring', 'Scadenze')) ?></span><span class="m-lbl-short" aria-hidden="true">Scad.</span></span>
                <strong class="ops-pill-count"><?= $pantryAlertsCount ?></strong>
            </a>
            <?php endif; ?>

            <?php if ($canPets): ?>
            <a class="ops-pill pill-pets" href="#cardPetsFamily" data-scroll-target="cardPetsFamily">
                <span class="ops-pill-dot" aria-hidden="true"></span>
                <span class="ops-pill-lbl"><?= domo_e(domo_t('dashboard.pill_pets', 'Animali')) ?></span>
                <strong class="ops-pill-count" id="pillCountPets"><?= $totalPetTodayCount ?></strong>
            </a>
            <?php endif; ?>
        </div>

        <div class="ops-cta-group">
            <?php if ($canShopping): ?>
                <a class="btn btn-quick-shopping ops-cta-btn" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                    <?= domo_icon('cart') ?> <span><?= domo_e(domo_t('dashboard.btn_add_shopping', '+ Spesa')) ?></span>
                </a>
            <?php endif; ?>
            <?php if ($canProducts): ?>
                <a class="btn btn-quick-scan ops-cta-btn" href="<?= domo_e(domo_url('index.php?page=products&scan=1')) ?>">
                    <?= domo_icon('barcode') ?> <span class="m-lbl-full"><?= domo_e(domo_t('dashboard.btn_scan_ean', 'Scanner EAN')) ?></span><span class="m-lbl-short" aria-hidden="true">EAN</span>
                </a>
            <?php endif; ?>
            <?php if ($canCleaning || $canMaintenance || $canGarden): ?>
                <a class="btn btn-quick-task ops-cta-btn" href="<?= domo_e($newTaskHref) ?>">
                    <?= domo_icon('plus') ?> <span><?= domo_e(domo_t('dashboard.btn_add_task', '+ Attivita')) ?></span>
                </a>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- =========================================================================
     2. PLANCIA ASIMMETRICA A 2 COLONNE (65% SINISTRA / 35% DESTRA)
     ========================================================================= -->
<div class="ops-grid" id="dashboardOpsGrid">

    <!-- COLONNA PRINCIPALE SINISTRA (65% DESKTOP) -->
    <div class="ops-col-main">

        <!-- 1. CARD "ATTIVITA DI OGGI" (aperta di default, cronologica, azioni dirette) -->
        <section class="card ops-card ops-accent-today" id="cardTodayTasks">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-cleaning"><?= domo_icon('check') ?></span>
                    <div>
                        <h3 class="ops-card-title"><?= domo_e(domo_t('dashboard.card_today_title', 'Attivita di Oggi')) ?></h3>
                        <p class="ops-card-sub" id="todayCardSubtitle">
                            <?php if ($totalTodayTasks > 0): ?>
                                <?= domo_e(domo_t('dashboard.card_today_subtitle_some', '{count} da completare tra oggi e arretrate', ['count' => $totalTodayTasks])) ?>
                            <?php else: ?>
                                <?= domo_e(domo_t('dashboard.card_today_subtitle_none', 'Nessun impegno urgente oggi')) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="ops-card-head-right">
                    <?php if ($aiEnabled && $canCleaning): ?>
                        <button type="button" class="btn btn-ai btn-sm" id="btnDashAiTimeOpt">
                            &#10024; <?= domo_e(domo_t('dashboard.btn_ai_minutes', 'Ho N minuti')) ?>
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($visibleTodayTasks)): ?>
                <div class="ops-empty-state" id="todayEmptyState">
                    <p><?= domo_e(domo_t('dashboard.card_today_empty', 'Ottimo! Non hai attivita in sospeso per oggi.')) ?></p>
                    <div class="toolbar-group" style="justify-content:center;">
                        <a class="btn btn-primary btn-sm" href="<?= domo_e($newTaskHref) ?>">
                            <?= domo_icon('plus') ?> <?= domo_e(domo_t('dashboard.card_today_new_cta', '+ Nuova attivita')) ?>
                        </a>
                        <?php if ($canCalendar): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">
                                <?= domo_icon('calendar') ?> <?= domo_e(domo_t('dashboard.card_calendar_open', 'Apri Vista Calendario')) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <ul class="ops-task-list" id="opsTodayTaskList">
                    <?php foreach ($visibleTodayTasks as $ev): ?>
                        <?php
                            $evTime = !empty($ev['time']) ? (string) $ev['time'] : '';
                            $isOverdue = !empty($ev['is_overdue']);
                            $searchHay = mb_strtolower($ev['title'] . ' ' . $ev['domain'] . ' ' . $ev['category_badge'] . ' ' . $evTime);
                        ?>
                        <li class="ops-task-row ops-task-slim<?= $isOverdue ? ' is-overdue' : '' ?>"
                            data-search-item="<?= domo_e($searchHay) ?>"
                            data-task-domain="<?= domo_e($ev['domain_key']) ?>"
                            data-task-id="<?= (int) $ev['task_id'] ?>">

                            <div class="ops-task-left">
                                <?php if ($evTime !== ''): ?>
                                    <span class="ops-time-pill"><?= domo_e($evTime) ?></span>
                                <?php elseif ($isOverdue): ?>
                                    <span class="ops-time-pill is-overdue"><?= domo_e(domo_t('dashboard.badge_overdue', 'Arretrata')) ?></span>
                                <?php else: ?>
                                    <span class="ops-time-pill is-allday"><?= domo_e(domo_t('dashboard.badge_today', 'Oggi')) ?></span>
                                <?php endif; ?>

                                <a class="ops-task-title" href="<?= domo_e($ev['href']) ?>" title="<?= domo_e($ev['title'] . ' · ' . $ev['category_badge']) ?>">
                                    <?= domo_e($ev['title']) ?>
                                </a>
                            </div>

                            <?php if (!empty($ev['can_operate'])): ?>
                                <div class="ops-task-actions">
                                    <?php if (!empty($ev['can_timer'])): ?>
                                        <button type="button"
                                                class="ops-btn-play ops-btn-mini"
                                                data-timer-start="<?= domo_e($ev['domain_key']) ?>"
                                                data-timer-id="<?= (int) $ev['task_id'] ?>"
                                                data-timer-title="<?= domo_e($ev['title']) ?>"
                                                title="Avvia timer">&#9654; <?= domo_e(domo_t('dashboard.btn_timer_start', 'Inizia')) ?></button>
                                    <?php endif; ?>
                                    <button type="button"
                                            class="ops-btn-done ops-btn-mini"
                                            data-quick-complete="1"
                                            data-domain="<?= domo_e($ev['domain_key']) ?>"
                                            data-id="<?= (int) $ev['task_id'] ?>"
                                            data-title="<?= domo_e($ev['title']) ?>"
                                            title="Segna completata">&#10003; <?= domo_e(!empty($ev['done_label']) ? (string) $ev['done_label'] : domo_t('dashboard.btn_quick_done', 'Spunta')) ?></button>
                                </div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="ops-card-footer">
                <?php if ($totalTodayTasks > 0): ?>
                    <a class="ops-footer-link" href="<?= domo_e($newTaskHref) ?>">
                        <?= domo_e(domo_t('dashboard.card_today_view_all', 'Vedi tutte le {count} attivita', ['count' => $totalTodayTasks])) ?> &rarr;
                    </a>
                <?php else: ?>
                    <a class="ops-footer-link" href="<?= domo_e($newTaskHref) ?>">
                        <?= domo_e(domo_t('dashboard.card_today_open_module', 'Apri Pulizie & Casa')) ?> &rarr;
                    </a>
                <?php endif; ?>
                <?php if ($canCalendar): ?>
                    <a class="ops-footer-link is-muted" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">
                        <?= domo_icon('calendar') ?> Calendario
                    </a>
                <?php endif; ?>
            </div>
        </section>

        <!-- 2. CARD "SCADENZE IN AVVICINAMENTO" (solo se presenti scadenze in finestra di preavviso) -->
        <?php if ($canMaintenance && !empty($upcomingDeadlines)): ?>
        <section class="card ops-card ops-accent-maintenance ops-card-compact" id="cardUpcomingDeadlines">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-maintenance"><?= domo_icon('wrench') ?></span>
                    <div>
                        <h3 class="ops-card-title">Scadenze in Avvicinamento</h3>
                        <p class="ops-card-sub"><?= count($upcomingDeadlines) === 1 ? '1 scadenza nel periodo di preavviso' : count($upcomingDeadlines) . ' scadenze nel periodo di preavviso' ?></p>
                    </div>
                </div>
                <div class="ops-card-head-right">
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=maintenance&status=notice')) ?>">Tutte &rarr;</a>
                </div>
            </div>
            <div class="ops-upcoming-deadlines">
                <?php foreach ($upcomingDeadlines as $ud): ?>
                    <a class="ops-deadline-row"
                       href="<?= domo_e($ud['href']) ?>"
                       data-search-item="<?= domo_e(mb_strtolower($ud['title'] . ' ' . $ud['category'] . ' ' . $ud['reference_code'] . ' ' . $ud['vendor_contact'] . ' scadenza garanzia bollo assicurazione')) ?>">
                        <span class="badge <?= $ud['days_left'] <= 7 ? 'badge-warning' : 'badge-info' ?>">
                            tra <?= (int) $ud['days_left'] ?> gg · <?= domo_e(domo_format_date($ud['due_date'])) ?>
                        </span>
                        <strong class="ops-deadline-title"><?= domo_e($ud['title']) ?></strong>
                        <span class="badge <?= $ud['item_kind'] === 'admin' ? 'badge-kind-admin' : 'badge-kind-tech' ?>">
                            <?= domo_e($ud['category']) ?>
                        </span>
                        <?php if ($ud['reference_code'] !== ''): ?>
                            <span class="badge badge-neutral"><?= domo_e($ud['reference_code']) ?></span>
                        <?php endif; ?>
                        <?php if ($ud['estimated_cost'] !== null && $ud['estimated_cost'] > 0): ?>
                            <span class="ops-deadline-cost">&euro; <?= domo_e(number_format($ud['estimated_cost'], 2, ',', '.')) ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- 2b. CARD "LA TUA FAMIGLIA A 4 ZAMPE" (filtrata SOLO su animali con attivita oggi > 0) -->
        <?php if ($canPets): ?>
        <section class="card ops-card ops-accent-pets ops-card-compact" id="cardPetsFamily">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-pets"><?= domo_icon('paw') ?></span>
                    <div>
                        <h3 class="ops-card-title"><?= domo_e(domo_t('dashboard.card_pets_title', 'La tua Famiglia a 4 zampe')) ?></h3>
                        <?php if (!empty($petsDueToday)): ?>
                            <p class="ops-card-sub">
                                <?= domo_e(domo_t('dashboard.card_pets_subtitle_some', '{due} su {pets} con attivita oggi · {tasks} da fare', [
                                    'due' => count($petsDueToday),
                                    'pets' => $totalActivePets,
                                    'tasks' => $totalPetTodayCount,
                                ])) ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ops-card-head-right">
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=pets')) ?>">
                        <?= domo_e(domo_t('dashboard.card_pets_open', 'Scheda Animali')) ?> &rarr;
                    </a>
                </div>
            </div>

            <?php if ($totalActivePets === 0): ?>
                <div class="ops-pets-ok-line">
                    <span>&#128062; <?= domo_e(domo_t('dashboard.card_pets_empty', 'Nessun animale domestico registrato.')) ?></span>
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=pets')) ?>">
                        <?= domo_icon('plus') ?> <?= domo_e(domo_t('dashboard.card_pets_add', 'Aggiungi animale')) ?>
                    </a>
                </div>
            <?php elseif (empty($petsDueToday)): ?>
                <div class="ops-pets-ok-line">
                    <span>&#128062; <?= domo_e($totalActivePets === 1
                        ? domo_t('dashboard.card_pets_all_ok_single', 'Il tuo animale e in regola oggi')
                        : domo_t('dashboard.card_pets_all_ok_plural', 'Tutti i {pets} animali sono in regola oggi', ['pets' => $totalActivePets])) ?></span>
                </div>
            <?php else: ?>
                <div class="ops-pets-due-grid">
                    <?php foreach ($petsDueToday as $petItem): ?>
                        <?php
                            $petRow = $petItem['pet'];
                            $petCount = (int) $petItem['total_count'];
                            $petStatus = (string) $petItem['summary_hint'];
                        ?>
                        <a class="ops-pet-due-chip"
                           href="<?= domo_e($petItem['action_url']) ?>"
                           title="<?= domo_e($petRow['name'] . ' · ' . $petStatus) ?>"
                           data-search-item="<?= domo_e(mb_strtolower($petRow['name'] . ' ' . $petRow['species'] . ' ' . $petStatus)) ?>">
                            <?= renderAvatar($petRow, [
                                'type' => 'pet',
                                'size' => 'md',
                                'badge_count' => $petCount,
                                'badge_title' => $petStatus,
                            ]) ?>
                            <div class="ops-pet-due-meta">
                                <strong class="ops-pet-name"><?= domo_e($petRow['name']) ?></strong>
                                <span class="ops-pet-status"><?= domo_e($petStatus) ?></span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- 3. CARD "PASTI DI OGGI" (Ricettario & Pianificatore Pasti, ultra-compatta) -->
        <?php if ($canRecipes): ?>
        <section class="card ops-card ops-accent-recipes ops-card-compact" id="cardTodayMeals">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-recipes"><?= domo_icon('utensils') ?></span>
                    <div>
                        <h3 class="ops-card-title">Pasti di Oggi</h3>
                    </div>
                </div>
                <div class="ops-card-head-right">
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=recipes&tab=plan')) ?>">
                        Piano Pasti &rarr;
                    </a>
                </div>
            </div>
            <?php if (empty($todayMeals)): ?>
                <div class="ops-pets-ok-line">
                    <span>&#127869; Nessun pasto pianificato per oggi.</span>
                    <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=recipes&tab=plan')) ?>">
                        + Pianifica
                    </a>
                </div>
            <?php else: ?>
                <div class="ops-meals-strip">
                    <?php foreach ($todayMeals as $tm): ?>
                        <a class="ops-meal-chip<?= $tm['status'] === 'cooked' ? ' is-cooked' : '' ?>"
                           href="<?= domo_e($tm['href']) ?>"
                           data-search-item="<?= domo_e(mb_strtolower($tm['title'] . ' ' . $tm['slot_label'] . ' pasti ricette')) ?>">
                            <span class="ops-meal-slot-tag"><?= domo_e($tm['slot_emoji'] . ' ' . $tm['slot_label']) ?></span>
                            <strong class="ops-meal-name"><?= domo_e($tm['title']) ?></strong>
                            <small class="muted"><?= (int) $tm['servings'] ?>p</small>
                            <?php if ($tm['status'] === 'cooked'): ?>
                                <span class="badge badge-success">&#10003;</span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- 4. CARD "BACHECA FAMIGLIA" (solo se esistono note fissate in Dashboard) -->
        <?php if ($canBoard && !empty($pinnedNotes)): ?>
        <section class="card ops-card ops-accent-board ops-card-compact" id="cardPinnedNotes">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-household-board"><?= domo_icon('clipboard') ?></span>
                    <div>
                        <h3 class="ops-card-title">Bacheca Famiglia</h3>
                        <p class="ops-card-sub"><?= count($pinnedNotes) === 1 ? '1 nota in evidenza' : count($pinnedNotes) . ' note in evidenza' ?></p>
                    </div>
                </div>
                <div class="ops-card-head-right">
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=household_board&tab=contacts')) ?>">Rubrica</a>
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=household_board')) ?>">Bacheca &rarr;</a>
                </div>
            </div>
            <div class="ops-pinned-notes-grid">
                <?php foreach ($pinnedNotes as $pn): ?>
                    <?php
                        $pnColor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($pn['color'] ?? '')) ? (string) $pn['color'] : '#f59e0b';
                        $pnSnippet = trim((string) ($pn['content'] ?? ''));
                        if (mb_strlen($pnSnippet) > 110) {
                            $pnSnippet = mb_substr($pnSnippet, 0, 107) . '...';
                        }
                    ?>
                    <a class="ops-pinned-note-item"
                       href="<?= domo_e(domo_url('index.php?page=household_board&tab=notes')) ?>"
                       style="--hb-note-color:<?= domo_e($pnColor) ?>;"
                       data-search-item="<?= domo_e(mb_strtolower((string) $pn['title'] . ' ' . (string) ($pn['tag'] ?? '') . ' ' . (string) ($pn['content'] ?? '') . ' bacheca nota')) ?>">
                        <div class="ops-pinned-note-top">
                            <strong class="ops-pinned-note-title">&#128204; <?= domo_e((string) $pn['title']) ?></strong>
                            <?php if (!empty($pn['tag'])): ?>
                                <span class="badge badge-neutral"><?= domo_e((string) $pn['tag']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($pn['expires_at'])): ?>
                                <span class="badge badge-warning">Scade <?= domo_e(domo_format_date((string) $pn['expires_at'])) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($pnSnippet !== ''): ?>
                            <div class="ops-pinned-note-body"><?= domo_e($pnSnippet) ?></div>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <!-- COLONNA SECONDARIA DESTRA (35% DESKTOP) -->
    <aside class="ops-col-side" aria-label="Briefing, calendario e scorte">

        <!-- 1. CARD "BRIEFING DOMESTICO AI" (oppure Ultime attivita svolte se AI non attiva) -->
        <?php if ($aiEnabled): ?>
        <section class="card ops-card ops-accent-briefing ops-card-briefing" id="cardAiBriefing">
            <div class="briefing-decor" aria-hidden="true">
                <svg viewBox="0 0 240 160" fill="none" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid slice">
                    <circle cx="198" cy="24" r="64" stroke="currentColor" stroke-width="1.4"/>
                    <circle cx="198" cy="24" r="42" stroke="currentColor" stroke-width="1.2" stroke-dasharray="4 6"/>
                    <path d="M135 158 C148 112, 185 84, 236 74" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                </svg>
            </div>
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-ai"><?= domo_icon('sparkles') ?></span>
                    <div>
                        <h3 class="ops-card-title">&#10024; <?= domo_e(domo_t('dashboard.card_briefing_title', 'Briefing Domestico AI')) ?></h3>
                        <p class="ops-card-sub"><?= domo_e(domo_t('dashboard.card_briefing_subtitle', 'Priorita sintetiche di oggi')) ?></p>
                    </div>
                </div>
            </div>
            <div id="dashboardBriefingBody" class="ops-briefing-body">
                <p class="muted" style="font-size:0.85rem;">
                    <?= domo_e(domo_t('dashboard.card_briefing_empty', 'Premi "Genera nuovo briefing" per ricevere i punti chiave della giornata incrociando attivita, animali, dispensa e spesa.')) ?>
                </p>
            </div>
            <div class="ops-card-footer">
                <button type="button" class="btn btn-ai btn-sm" id="btnDashboardBriefing" style="width:100%;justify-content:center;">
                    &#10024; <?= domo_e(domo_t('dashboard.card_briefing_generate', 'Genera nuovo briefing')) ?>
                </button>
            </div>
        </section>
        <?php elseif ($canHistory): ?>
        <section class="card ops-card ops-accent-briefing" id="cardQuickSummary">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-maintenance"><?= domo_icon('clock') ?></span>
                    <div>
                        <h3 class="ops-card-title"><?= domo_e(domo_t('dashboard.card_summary_title', 'Ultime attivita svolte')) ?></h3>
                    </div>
                </div>
            </div>
            <?php if (empty($recentHistory)): ?>
                <p class="muted" style="font-size:0.85rem;"><?= domo_e(domo_t('dashboard.card_summary_empty', 'Nessuna attivita recente registrata.')) ?></p>
            <?php else: ?>
                <ul class="ops-compact-list">
                    <?php foreach ($recentHistory as $h): ?>
                        <li class="ops-compact-row" data-search-item="<?= domo_e(mb_strtolower($h['title'] . ' ' . domo_domain_label((string) $h['domain']))) ?>">
                            <div class="ops-compact-main">
                                <strong><?= domo_e($h['title']) ?></strong>
                                <small class="muted"><?= domo_e($h['performed_by_name'] ?: 'Sistema') ?> · <?= domo_e(domo_format_datetime((string) $h['performed_at'])) ?></small>
                            </div>
                            <span class="badge badge-mod-<?= domo_e((string) $h['domain']) ?>"><?= domo_e(domo_domain_label((string) $h['domain'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="ops-card-footer">
                <a class="ops-footer-link" href="<?= domo_e(domo_url('index.php?page=history')) ?>">
                    <?= domo_e(domo_t('dashboard.card_summary_open', 'Storico completo')) ?> &rarr;
                </a>
            </div>
        </section>
        <?php endif; ?>

        <!-- 2. CARD "CALENDARIO DI OGGI" (Compatto: solo giornata odierna per portare Spesa & Dispensa above the fold) -->
        <?php if ($canCalendar): ?>
        <section class="card ops-card ops-accent-calendar ops-card-compact" id="cardUpcomingCal">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-maintenance"><?= domo_icon('calendar') ?></span>
                    <div>
                        <h3 class="ops-card-title"><?= domo_e(domo_t('dashboard.card_calendar_title', 'Calendario di Oggi')) ?></h3>
                    </div>
                </div>
                <span class="badge <?= $todayCalCount > 0 ? 'badge-primary' : 'badge-neutral' ?>"><?= $todayCalCount ?></span>
            </div>

            <?php if ($todayCalCount === 0): ?>
                <div class="ops-cal3-empty"><?= domo_e(domo_t('dashboard.card_calendar_no_events', 'Nessun impegno programmato oggi')) ?></div>
            <?php else: ?>
                <ul class="ops-cal3-events">
                    <?php foreach (array_slice($todayCalEvents, 0, 4) as $cev): ?>
                        <li data-search-item="<?= domo_e(mb_strtolower($cev['title'] . ' ' . $cev['domain'])) ?>">
                            <a class="ops-cal3-ev" href="<?= domo_e($cev['href']) ?>">
                                <span class="ops-cal3-dot dot-<?= domo_e($cev['domain_key']) ?>" aria-hidden="true"></span>
                                <span class="ops-cal3-ev-title">
                                    <?php if (!empty($cev['time'])): ?>
                                        <strong><?= domo_e($cev['time']) ?></strong>
                                    <?php endif; ?>
                                    <?= domo_e($cev['title']) ?>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                    <?php if ($todayCalCount > 4): ?>
                        <li class="ops-cal3-more">+<?= $todayCalCount - 4 ?> altr<?= ($todayCalCount - 4) === 1 ? 'o' : 'i' ?> oggi</li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>

            <div class="ops-card-footer">
                <a class="ops-footer-link" href="<?= domo_e(domo_url('index.php?page=calendar')) ?>">
                    <?= domo_e(domo_t('dashboard.card_calendar_open', 'Apri Vista Calendario')) ?> &rarr;
                </a>
            </div>
        </section>
        <?php endif; ?>

        <!-- 3. CARD "SPESA & DISPENSA" (anteprima articoli spesa + scadenze/soglie dispensa) -->
        <?php if ($canShopping || $canPantry): ?>
        <section class="card ops-card ops-accent-shoppantry" id="cardShoppingPantry">
            <div class="ops-card-head">
                <div class="ops-card-head-left">
                    <span class="ops-card-icon mod-shopping"><?= domo_icon('cart') ?></span>
                    <div>
                        <h3 class="ops-card-title"><?= domo_e(domo_t('dashboard.card_shop_pantry_title', 'Spesa & Dispensa')) ?></h3>
                    </div>
                </div>
            </div>

            <?php if ($canShopping): ?>
            <div class="ops-subblock">
                <div class="ops-subblock-head">
                    <strong><?= domo_e(domo_t('dashboard.card_shopping_sub', 'Lista Spesa')) ?></strong>
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                        <?= domo_e(domo_t('dashboard.card_shopping_open', 'Apri Lista')) ?> &rarr;
                    </a>
                </div>
                <?php if (empty($shoppingPreview)): ?>
                    <div class="ops-inline-empty">
                        <span><?= domo_e(domo_t('dashboard.card_shopping_empty', 'La lista della spesa e vuota.')) ?></span>
                        <?php if ($canOpShopping): ?>
                            <a class="btn btn-soft btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                                <?= domo_e(domo_t('dashboard.card_shopping_add', '+ Aggiungi articolo')) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <ul class="ops-compact-list">
                        <?php foreach ($shoppingPreview as $sp): ?>
                            <li class="ops-compact-row" data-search-item="<?= domo_e(mb_strtolower($sp['item_name'] . ' ' . $sp['category'])) ?>">
                                <div class="ops-compact-main">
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
            </div>
            <?php endif; ?>

            <?php if ($canPantry): ?>
            <div class="ops-subblock<?= $canShopping ? ' has-divider' : '' ?>">
                <div class="ops-subblock-head">
                    <strong><?= domo_e(domo_t('dashboard.card_pantry_sub', 'Dispensa · Scadenze & Soglie')) ?></strong>
                    <a class="ops-mini-link" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">
                        <?= domo_e(domo_t('dashboard.card_pantry_open', 'Apri Dispensa')) ?> &rarr;
                    </a>
                </div>
                <?php if (empty($pantryAlerts)): ?>
                    <div class="ops-pantry-ok">&#10003; <?= domo_e(domo_t('dashboard.card_pantry_ok', 'Scorte e scadenze in ordine')) ?></div>
                <?php else: ?>
                    <ul class="ops-compact-list">
                        <?php foreach (array_slice($pantryAlerts, 0, 5) as $pa): ?>
                            <li class="ops-compact-row" data-search-item="<?= domo_e(mb_strtolower($pa['name'] . ' ' . $pa['meta'] . ' ' . $pa['badge'])) ?>">
                                <div class="ops-compact-main">
                                    <strong><?= domo_e($pa['name']) ?></strong>
                                    <small class="muted"><?= domo_e($pa['meta']) ?></small>
                                </div>
                                <span class="badge <?= domo_e($pa['tone']) ?>"><?= domo_e($pa['badge']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </aside>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const searchInp = document.getElementById('dashboardQuickSearch');
    const searchWrap = document.getElementById('dashSearchWrap');
    const topSearchBtn = document.getElementById('dashTopSearchToggle');
    const searchCloseBtn = document.getElementById('dashSearchCloseBtn');
    const todayList = document.getElementById('opsTodayTaskList');
    const pillTodayEl = document.getElementById('pillCountToday');
    const pillPetsEl = document.getElementById('pillCountPets');
    const todaySubEl = document.getElementById('todayCardSubtitle');

    // Toggle barra di ricerca rapida da icona topbar su smartphone (<= 768px)
    if (topSearchBtn && searchWrap) {
        topSearchBtn.addEventListener('click', () => {
            const willOpen = !searchWrap.classList.contains('is-open');
            searchWrap.classList.toggle('is-open', willOpen);
            topSearchBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (willOpen && searchInp) {
                window.setTimeout(() => searchInp.focus(), 40);
            } else if (!willOpen && searchInp && searchInp.value !== '') {
                searchInp.value = '';
                searchInp.dispatchEvent(new Event('input'));
            }
        });
    }
    if (searchCloseBtn && searchWrap) {
        searchCloseBtn.addEventListener('click', () => {
            searchWrap.classList.remove('is-open');
            if (topSearchBtn) topSearchBtn.setAttribute('aria-expanded', 'false');
            if (searchInp && searchInp.value !== '') {
                searchInp.value = '';
                searchInp.dispatchEvent(new Event('input'));
            }
        });
    }

    // 1. Scorrimento fluido cliccando sulle pillole Oggi / Animali
    document.querySelectorAll('[data-scroll-target]').forEach((link) => {
        link.addEventListener('click', (ev) => {
            const id = link.getAttribute('data-scroll-target');
            const target = id ? document.getElementById(id) : null;
            if (target) {
                ev.preventDefault();
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });

    // 2. Ricerca live in tutta la Plancia Operativa
    if (searchInp) {
        searchInp.addEventListener('input', () => {
            const q = searchInp.value.trim().toLowerCase();
            document.querySelectorAll('#dashboardOpsGrid [data-search-item]').forEach((el) => {
                const hay = el.getAttribute('data-search-item') || '';
                el.hidden = q !== '' && !hay.includes(q);
            });
        });
    }

    // 3. Completamento rapido AJAX ("✓ Spunta") direttamente dalla card Attivita di Oggi
    if (todayList) {
        todayList.addEventListener('click', async (ev) => {
            const btn = ev.target.closest('[data-quick-complete]');
            if (!btn) return;

            const domain = btn.getAttribute('data-domain') || '';
            const id = Number(btn.getAttribute('data-id') || 0);
            const title = btn.getAttribute('data-title') || 'Attivita';
            const row = btn.closest('.ops-task-row');
            if (!domain || !id) return;

            btn.disabled = true;
            const origText = btn.textContent;
            btn.textContent = '...';

            try {
                let endpoint = 'api/cleaning.php';
                let actionName = 'complete';
                if (domain === 'maintenance') endpoint = 'api/maintenance.php';
                else if (domain === 'garden') endpoint = 'api/garden.php';
                else if (domain === 'pets') {
                    endpoint = 'api/pets.php';
                    actionName = 'complete_care';
                } else if (domain === 'personal_care') {
                    endpoint = 'api/personal_care.php';
                    actionName = 'complete';
                }

                await Domo.api(endpoint, {
                    method: 'POST',
                    body: { action: actionName, id },
                });

                Domo.toast(`Completata: ${title}`, 'success');

                if (row) {
                    row.classList.add('is-completing');
                    window.setTimeout(() => {
                        row.remove();
                        if (!todayList.querySelector('.ops-task-row')) {
                            todayList.innerHTML = '<li class="ops-empty-state" style="list-style:none;"><p><?= domo_e(domo_t('dashboard.card_today_empty', 'Ottimo! Non hai attivita in sospeso per oggi.')) ?></p></li>';
                        }
                    }, 220);
                }

                if (pillTodayEl) {
                    const nextVal = Math.max(0, Number(pillTodayEl.textContent || 0) - 1);
                    pillTodayEl.textContent = String(nextVal);
                    if (todaySubEl) {
                        todaySubEl.textContent = nextVal > 0
                            ? `${nextVal} da completare tra oggi e arretrate`
                            : '<?= domo_e(domo_t('dashboard.card_today_subtitle_none', 'Nessun impegno urgente oggi')) ?>';
                    }
                }
                if (domain === 'pets' && pillPetsEl) {
                    pillPetsEl.textContent = String(Math.max(0, Number(pillPetsEl.textContent || 0) - 1));
                }
                if (window.Domo && typeof window.Domo.syncAppBadge === 'function') {
                    window.Domo.syncAppBadge();
                }
            } catch (err) {
                btn.disabled = false;
                btn.textContent = origText;
                Domo.toast(err.message || 'Errore completamento attivita', 'danger');
            }
        });
    }

    // 4. Briefing Domestico AI (ripristina eventuale briefing gia generato oggi + pulsante aggiorna)
    const btnBrief = document.getElementById('btnDashboardBriefing');
    const bodyBrief = document.getElementById('dashboardBriefingBody');
    if (bodyBrief && window.DomoAI && typeof window.DomoAI.renderCachedBriefing === 'function') {
        window.DomoAI.renderCachedBriefing(bodyBrief);
    }
    if (btnBrief && bodyBrief) {
        btnBrief.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.runDashboardBriefing(bodyBrief, btnBrief);
        });
    }

    // 5. Ottimizzatore AI "Ho N minuti"
    const btnDashTimeOpt = document.getElementById('btnDashAiTimeOpt');
    if (btnDashTimeOpt) {
        btnDashTimeOpt.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.openCleaningTimeOptimizer(() => window.location.reload());
        });
    }

    // 6. Aggiorna la dashboard al completamento di un'attivita dal cronometro
    window.addEventListener('domo:timer-completed', () => {
        window.setTimeout(() => window.location.reload(), 650);
    });
});
</script>
