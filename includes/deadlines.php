<?php
declare(strict_types=1);

/**
 * Domo - Helper & Schema Idempotente per Manutenzioni & Scadenze Amministrative,
 * Utenze, Veicoli e Garanzie (Prompt 32 — MySQL 8 + SQLite 3).
 */

/**
 * Restituisce le categorie predefinite di Manutenzioni & Scadenze con colore e tipologia.
 *
 * @return list<array{label: string, color: string, kind: string, sort_order: int}>
 */
function domo_default_deadline_categories(): array
{
    return [
        ['label' => 'Impianti e Caldaia', 'color' => '#0f766e', 'kind' => 'technical', 'sort_order' => 10],
        ['label' => 'Filtri e Elettrodomestici', 'color' => '#0284c7', 'kind' => 'technical', 'sort_order' => 20],
        ['label' => 'Interventi Casa', 'color' => '#475569', 'kind' => 'technical', 'sort_order' => 30],
        ['label' => 'Bollo / Assicurazione / Revisione auto', 'color' => '#b45309', 'kind' => 'admin', 'sort_order' => 40],
        ['label' => 'Utenze / Bollette / Contratti', 'color' => '#7c3aed', 'kind' => 'admin', 'sort_order' => 50],
        ['label' => 'Garanzie elettrodomestici', 'color' => '#0891b2', 'kind' => 'admin', 'sort_order' => 60],
        ['label' => 'Documenti / Abbonamenti / Tasse casa', 'color' => '#be123c', 'kind' => 'admin', 'sort_order' => 70],
        ['label' => 'Promemoria Vari', 'color' => '#64748b', 'kind' => 'technical', 'sort_order' => 80],
    ];
}

/**
 * Deduce la tipologia ('technical' | 'admin') in base al nome della categoria.
 */
function domo_deadline_infer_kind(string $category): string
{
    $low = mb_strtolower(trim($category));
    if ($low === '') {
        return 'technical';
    }
    if (preg_match('/(auto|veicol|moto|bollo|assicur|revision|utenz|bollett|contratt|garanz|document|abbonam|tass|imu|tari|affitt|mutu|polizz|scontrin)/u', $low)) {
        return 'admin';
    }
    return 'technical';
}

/**
 * Normalizza il valore item_kind ('technical' | 'admin').
 */
function domo_normalize_deadline_kind(?string $raw, string $category = ''): string
{
    $clean = strtolower(trim((string) ($raw ?? '')));
    if (in_array($clean, ['technical', 'admin'], true)) {
        return $clean;
    }
    return domo_deadline_infer_kind($category);
}

/**
 * Etichetta leggibile per item_kind.
 */
function domo_deadline_kind_label(string $kind): string
{
    return $kind === 'admin' ? 'Amministrativa / Garanzia' : 'Tecnica casa';
}

/**
 * Auto-migrazione idempotente (MySQL 8 + SQLite 3) per:
 * - maintenance_items.item_kind ('technical' | 'admin')
 * - maintenance_items.reference_code (targa / matricola / polizza / codice cliente)
 * - seed categorie configurabili lookup_options (domain = 'deadline_category').
 */
function domo_ensure_deadlines_schema(?PDO $pdo = null): bool
{
    static $checked = false;
    static $ready = false;
    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $pdo ??= domo_db();
        domo_ensure_schedule_schema($pdo);
        domo_ensure_lookup_mapping_schema($pdo);
        $driver = domo_db_driver();

        $addedKindCol = false;

        if ($driver === 'sqlite') {
            $cols = $pdo->query('PRAGMA table_info(maintenance_items)')->fetchAll();
            $existing = [];
            foreach ($cols as $c) {
                $existing[strtolower((string) ($c['name'] ?? ''))] = true;
            }
            if (!isset($existing['item_kind'])) {
                $pdo->exec("ALTER TABLE maintenance_items ADD COLUMN item_kind TEXT NOT NULL DEFAULT 'technical'");
                $addedKindCol = true;
            }
            if (!isset($existing['reference_code'])) {
                $pdo->exec('ALTER TABLE maintenance_items ADD COLUMN reference_code TEXT NULL DEFAULT NULL');
            }
        } else {
            $hasCol = static function (PDO $db, string $col): bool {
                $st = $db->prepare(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maintenance_items' AND COLUMN_NAME = :c"
                );
                $st->execute([':c' => $col]);
                return (int) $st->fetchColumn() > 0;
            };
            if (!$hasCol($pdo, 'item_kind')) {
                $pdo->exec("ALTER TABLE `maintenance_items` ADD COLUMN `item_kind` VARCHAR(20) NOT NULL DEFAULT 'technical' AFTER `category`");
                $addedKindCol = true;
            }
            if (!$hasCol($pdo, 'reference_code')) {
                $pdo->exec('ALTER TABLE `maintenance_items` ADD COLUMN `reference_code` VARCHAR(120) NULL DEFAULT NULL AFTER `vendor_contact`');
            }
        }

        // Classificazione retroattiva una tantum dei record storici gia presenti
        if ($addedKindCol) {
            $pdo->exec(
                "UPDATE maintenance_items
                 SET item_kind = 'admin'
                 WHERE LOWER(category) LIKE '%auto%'
                    OR LOWER(category) LIKE '%bollo%'
                    OR LOWER(category) LIKE '%assicur%'
                    OR LOWER(category) LIKE '%revision%'
                    OR LOWER(category) LIKE '%utenz%'
                    OR LOWER(category) LIKE '%bollett%'
                    OR LOWER(category) LIKE '%contratt%'
                    OR LOWER(category) LIKE '%garanz%'
                    OR LOWER(category) LIKE '%document%'
                    OR LOWER(category) LIKE '%abbonam%'
                    OR LOWER(category) LIKE '%tass%'"
            );
        }

        // Seed idempotente delle categorie configurabili in lookup_options (deadline_category)
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM lookup_options WHERE domain = 'deadline_category'")->fetchColumn();
        if ($cnt === 0) {
            $now = domo_now();
            $ins = $pdo->prepare(
                "INSERT INTO lookup_options
                    (domain, label, icon_or_color, default_target_label, sort_order, is_active, created_at, updated_at)
                 VALUES
                    ('deadline_category', :lbl, :col, :kind, :so, 1, :ca, :ua)"
            );
            foreach (domo_default_deadline_categories() as $cat) {
                try {
                    $ins->execute([
                        ':lbl' => $cat['label'],
                        ':col' => $cat['color'],
                        ':kind' => $cat['kind'],
                        ':so' => $cat['sort_order'],
                        ':ca' => $now,
                        ':ua' => $now,
                    ]);
                } catch (Throwable $e) {
                    // Gia presente
                }
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Restituisce le categorie attive di Manutenzioni & Scadenze con relativo colore e tipologia ('technical'|'admin').
 *
 * @return list<array{id: int, label: string, color: string, kind: string}>
 */
function domo_deadline_categories(bool $onlyActive = true): array
{
    domo_ensure_deadlines_schema();
    $rows = domo_get_lookups('deadline_category', $onlyActive);
    $out = [];
    foreach ($rows as $r) {
        $lbl = (string) ($r['label'] ?? '');
        $rawKind = trim((string) ($r['default_target_label'] ?? ''));
        $kind = in_array($rawKind, ['technical', 'admin'], true)
            ? $rawKind
            : domo_deadline_infer_kind($lbl);
        $col = trim((string) ($r['icon_or_color'] ?? ''));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $col)) {
            $col = $kind === 'admin' ? '#b45309' : '#0f766e';
        }
        $out[] = [
            'id' => (int) ($r['id'] ?? 0),
            'label' => $lbl,
            'color' => $col,
            'kind' => $kind,
        ];
    }
    return $out;
}
