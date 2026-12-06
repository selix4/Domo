<?php
declare(strict_types=1);

/**
 * Domo - Servizio Modulare Calcolo Attivita e Scadenze per Animale Domestico.
 *
 * Separa completamente le query/calcoli dal rendering UI della Home Page e del modulo Animali:
 * - Rispetta i permessi RBAC dell'utente corrente (pets + opzionalmente pantry per scorte collegate).
 * - Compatibile sia con MySQL 8 sia con SQLite 3.
 * - Calcola per ogni animale: terapie/vaccini/visite arretrate, di oggi o in scadenza entro l'orizzonte
 *   (rispettando anche remind_days_before di ciascun promemoria) + eventuali scorte cibo/prodotti
 *   collegati sotto soglia in dispensa.
 */

/**
 * Restituisce il riepilogo strutturato delle attivita da fare per ogni animale attivo.
 *
 * @param array<string, mixed> $currentUser
 * @return list<array{
 *     pet: array<string, mixed>,
 *     total_count: int,
 *     due_schedules_count: int,
 *     overdue_count: int,
 *     today_count: int,
 *     upcoming_count: int,
 *     low_stock_count: int,
 *     next_due_at: ?string,
 *     next_title: ?string,
 *     summary_hint: string,
 *     action_url: string
 * }>
 */
function domo_get_pets_activity_summary(PDO $pdo, array $currentUser, int $horizonDays = 7): array
{
    if (!domo_can_view('pets', $currentUser)) {
        return [];
    }

    domo_ensure_avatar_columns($pdo);

    $pets = $pdo->query(
        'SELECT * FROM pets WHERE is_active = 1 ORDER BY name ASC'
    )->fetchAll();

    if (empty($pets)) {
        return [];
    }

    $byPet = [];
    foreach ($pets as $pet) {
        $pid = (int) $pet['id'];
        $pet['id'] = $pid;
        $byPet[$pid] = [
            'pet' => $pet,
            'total_count' => 0,
            'due_schedules_count' => 0,
            'overdue_count' => 0,
            'today_count' => 0,
            'upcoming_count' => 0,
            'low_stock_count' => 0,
            'next_due_at' => null,
            'next_title' => null,
            'summary_hint' => 'Tutto in ordine',
            'action_url' => domo_url('index.php?page=pets&pet_id=' . $pid . '#anagrafica-animali'),
        ];
    }

    // 1. Terapie, farmaci, visite, vaccini e promemoria attivi
    $schedRows = $pdo->query(
        'SELECT s.id, s.pet_id, s.title, s.care_type, s.next_due_at, s.remind_days_before, s.product_id
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1
         ORDER BY s.next_due_at ASC'
    )->fetchAll();

    $petProductIds = [];
    foreach ($schedRows as $s) {
        $pid = (int) $s['pet_id'];
        if (!isset($byPet[$pid])) {
            continue;
        }
        if (!empty($s['product_id'])) {
            $petProductIds[$pid][(int) $s['product_id']] = true;
        }

        $days = domo_days_until((string) $s['next_due_at']);
        if ($days === null) {
            continue;
        }

        $window = max($horizonDays, max(0, (int) ($s['remind_days_before'] ?? 0)));
        if ($days > $window) {
            continue;
        }

        $byPet[$pid]['due_schedules_count']++;
        if ($days < 0) {
            $byPet[$pid]['overdue_count']++;
        } elseif ($days === 0) {
            $byPet[$pid]['today_count']++;
        } else {
            $byPet[$pid]['upcoming_count']++;
        }

        if ($byPet[$pid]['next_due_at'] === null) {
            $byPet[$pid]['next_due_at'] = (string) $s['next_due_at'];
            $byPet[$pid]['next_title'] = (string) $s['title'];
        }
    }

    // 2. Scorte cibo/prodotti collegati all'animale sotto soglia in Dispensa (solo se utente puo vedere Dispensa)
    if (domo_can_view('pantry', $currentUser) && !empty($petProductIds)) {
        $lowRows = $pdo->query(
            'SELECT DISTINCT product_id
             FROM pantry_items
             WHERE product_id IS NOT NULL AND min_threshold > 0 AND quantity <= min_threshold'
        )->fetchAll();

        $lowProductSet = [];
        foreach ($lowRows as $lr) {
            $lowProductSet[(int) $lr['product_id']] = true;
        }

        if (!empty($lowProductSet)) {
            foreach ($petProductIds as $pid => $prodMap) {
                $lowCount = 0;
                foreach (array_keys($prodMap) as $prodId) {
                    if (isset($lowProductSet[$prodId])) {
                        $lowCount++;
                    }
                }
                if ($lowCount > 0 && isset($byPet[$pid])) {
                    $byPet[$pid]['low_stock_count'] = $lowCount;
                }
            }
        }
    }

    // 3. Calcolo totale, etichetta sintetica e URL di routing filtrato
    $result = [];
    foreach ($byPet as $pid => $entry) {
        $total = $entry['due_schedules_count'] + $entry['low_stock_count'];
        $entry['total_count'] = $total;

        $parts = [];
        if ($entry['overdue_count'] > 0) {
            $parts[] = $entry['overdue_count'] === 1 ? '1 arretrata' : $entry['overdue_count'] . ' arretrate';
        }
        if ($entry['today_count'] > 0) {
            $parts[] = $entry['today_count'] . ' oggi';
        }
        if ($entry['upcoming_count'] > 0) {
            $parts[] = $entry['upcoming_count'] === 1 ? '1 in scadenza' : $entry['upcoming_count'] . ' in scadenza';
        }
        if ($entry['low_stock_count'] > 0) {
            $parts[] = $entry['low_stock_count'] === 1 ? '1 scorta bassa' : $entry['low_stock_count'] . ' scorte basse';
        }

        if (!empty($parts)) {
            $entry['summary_hint'] = implode(' · ', array_slice($parts, 0, 2));
            $entry['action_url'] = domo_url('index.php?page=pets&pet_id=' . $pid . '&only_due=1#calendario-cure');
        } else {
            $entry['summary_hint'] = 'Tutto in ordine';
            $entry['action_url'] = domo_url('index.php?page=pets&pet_id=' . $pid . '#anagrafica-animali');
        }

        $result[] = $entry;
    }

    // Ordina mettendo prima gli animali con attivita urgenti/da fare, poi alfabetico
    usort($result, static function (array $a, array $b): int {
        if ($a['total_count'] !== $b['total_count']) {
            return $b['total_count'] <=> $a['total_count'];
        }
        if ($a['overdue_count'] !== $b['overdue_count']) {
            return $b['overdue_count'] <=> $a['overdue_count'];
        }
        if ($a['today_count'] !== $b['today_count']) {
            return $b['today_count'] <=> $a['today_count'];
        }
        return strcasecmp((string) $a['pet']['name'], (string) $b['pet']['name']);
    });

    return $result;
}
