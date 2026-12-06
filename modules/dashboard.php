<?php
declare(strict_types=1);

/**
 * Domo - Modulo Dashboard (Panoramica giornaliera e scadenze imminenti).
 * Ogni sezione rispetta i permessi dell'utente autenticato.
 */

$pdo = domo_db();
require_once dirname(__DIR__) . '/includes/pet_activities.php';
$today = date('Y-m-d');
$in7Days = date('Y-m-d', strtotime('+7 days'));
$in14Days = date('Y-m-d', strtotime('+14 days'));
$in7DaysDt = date('Y-m-d 23:59:59', strtotime('+7 days'));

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
$petsActivitySummary = $canPets ? domo_get_pets_activity_summary($pdo, $currentUser, 7) : [];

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

// 2. Dispensa (scadenze e sotto soglia)
if ($canPantry) {
    $stmtExp = $pdo->prepare(
        'SELECT id, custom_name, location, quantity, unit, expiry_date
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
}

// 5. Animali domestici
if ($canPets) {
    $stmtPets = $pdo->prepare(
        'SELECT s.id, s.title, s.care_type, s.next_due_at, p.name AS pet_name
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
            'href' => domo_url('index.php?page=pets'),
        ];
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
}

// Ordina l'agenda per data crescente
usort($upcomingAgenda, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));
$upcomingAgenda = array_slice($upcomingAgenda, 0, 12);

// 7. Ultimi eventi dello storico operativo
if ($canHistory) {
    $recentHistory = $pdo->query(
        'SELECT id, domain, title, details, performed_by_name, performed_at
         FROM operational_history
         ORDER BY performed_at DESC, id DESC
         LIMIT 6'
    )->fetchAll();
}
?>

<section class="hero-strip">
    <div>
        <h2>Ciao <?= domo_e($currentUser['display_name'] ?: $currentUser['username']) ?></h2>
        <p class="muted">Oggi e <?= domo_e(date('d/m/Y')) ?> · Ecco il punto della casa.</p>
    </div>
    <div class="quick-actions">
        <?php if ($canShopping): ?>
            <a class="btn btn-quick-shopping btn-sm" href="<?= domo_e(domo_url('index.php?page=shopping')) ?>">
                <?= domo_icon('cart') ?> Lista Spesa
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

<?php if ($canPets && !empty($petsActivitySummary)): ?>
<section class="card dashboard-pets-card" aria-label="I nostri animali e attivita">
    <div class="card-header">
        <div class="toolbar-group" style="gap:0.5rem;">
            <h3>I nostri animali</h3>
            <?php
                $totalPetTasks = array_sum(array_map(static fn(array $e): int => (int) $e['total_count'], $petsActivitySummary));
            ?>
            <?php if ($totalPetTasks > 0): ?>
                <span class="badge badge-mod-pets"><?= (int) $totalPetTasks ?> <?= $totalPetTasks === 1 ? 'attivita da fare' : 'attivita da fare' ?></span>
            <?php else: ?>
                <span class="badge badge-success">Tutto in ordine</span>
            <?php endif; ?>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=pets')) ?>">Apri scheda animali</a>
    </div>
    <div class="dashboard-pets-grid">
        <?php foreach ($petsActivitySummary as $petItem): ?>
            <?php
                $petRow = $petItem['pet'];
                $petCount = (int) $petItem['total_count'];
                $petHint = (string) $petItem['summary_hint'];
            ?>
            <a class="dashboard-pet-tile<?= $petCount > 0 ? ' has-due' : '' ?>"
               href="<?= domo_e($petItem['action_url']) ?>"
               title="<?= domo_e($petRow['name'] . ' · ' . $petHint) ?>">
                <?= renderAvatar($petRow, [
                    'type' => 'pet',
                    'size' => 'md',
                    'badge_count' => $petCount,
                    'badge_title' => $petHint,
                ]) ?>
                <div class="dashboard-pet-meta">
                    <strong><?= domo_e($petRow['name']) ?></strong>
                    <small class="muted" style="font-size:0.76rem;"><?= domo_e($petRow['species']) ?></small>
                    <span class="dashboard-pet-hint"><?= domo_e($petHint) ?></span>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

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
<script>
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('btnDashboardBriefing');
    const body = document.getElementById('dashboardBriefingBody');
    if (btn && body) {
        btn.addEventListener('click', () => {
            if (window.DomoAI) window.DomoAI.runDashboardBriefing(body, btn);
        });
    }
});
</script>
<?php endif; ?>

<div class="grid-2">
    <!-- Agenda unificata scadenze imminenti -->
    <section class="card">
        <div class="card-header">
            <h3>Oggi e scadenze imminenti</h3>
            <span class="badge badge-neutral"><?= count($upcomingAgenda) ?></span>
        </div>

        <?php if (empty($upcomingAgenda)): ?>
            <div class="empty-inline">
                <p>Nessuna scadenza imminente nei moduli attivi. Tutto sotto controllo!</p>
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
                    <?php if ($canPantry && domo_can_operate('pantry', $currentUser)): ?>
                        <a class="btn btn-ghost btn-sm" href="<?= domo_e(domo_url('index.php?page=pantry')) ?>">
                            <?= domo_icon('plus') ?> Aggiungi in dispensa
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <ul class="item-list">
                <?php foreach ($upcomingAgenda as $ev): ?>
                    <?php $badge = domo_due_badge($ev['date']); ?>
                    <li class="item-row">
                        <a class="item-row-link" href="<?= domo_e($ev['href']) ?>">
                            <div class="item-main">
                                <strong><?= domo_e($ev['title']) ?></strong>
                                <div class="item-meta-line">
                                    <span class="badge badge-mod-<?= domo_e($ev['domain_key']) ?>"><?= domo_e($ev['domain']) ?></span>
                                    <span><?= domo_e($ev['meta']) ?></span>
                                </div>
                            </div>
                            <span class="badge <?= domo_e($badge['class']) ?>"><?= domo_e($badge['label']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <!-- Colonna destra: Lista Spesa + Storico -->
    <div class="stack-lg">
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
                        <li class="item-row">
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
                        <li class="item-row">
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
</div>
