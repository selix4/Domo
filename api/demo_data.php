<?php
declare(strict_types=1);

/**
 * Domo - API Gestione Dati Demo (SOLO ADMIN, protetta da sessione e CSRF).
 *
 * - GET                     : restituisce conteggio record demo (is_demo = 1) vs reali (is_demo = 0).
 * - POST action=load        : carica il dataset dimostrativo italiano completo (is_demo = 1).
 * - POST action=remove      : elimina ESCLUSIVAMENTE i record is_demo = 1 (preserva utenti e dati reali).
 * - POST action=wipe_all    : opzionale, azzera tutti i dati operativi (richiede conferma 'AZZERA'; bloccato in DEMO_MODE).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/demo_dataset.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_admin(true);
$pdo = domo_db();

if ($method === 'GET') {
    $stats = domo_demo_stats($pdo);
    domo_json_ok([
        'demo_mode' => domo_is_demo_mode(),
        'stats' => $stats,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? '');

    if ($action === 'load') {
        $actorName = (string) ($currentUser['display_name'] ?: $currentUser['username']);
        $res = domo_demo_load($pdo, (int) $currentUser['id'], $actorName);
        domo_json_ok([
            'action' => 'load',
            'inserted_total' => $res['inserted_total'],
            'summary' => $res['summary'],
            'stats' => domo_demo_stats($pdo),
            'message' => "Dataset demo caricato con successo ({$res['inserted_total']} record di esempio creati).",
        ]);
    }

    if ($action === 'remove') {
        domo_block_in_demo_mode('Nella Modalita Demo Pubblica la rimozione manuale dei dati demo e disabilitata (usa il reset automatico programmato).');
        $res = domo_demo_remove($pdo);
        domo_json_ok([
            'action' => 'remove',
            'removed_total' => $res['removed_total'],
            'by_table' => $res['by_table'],
            'stats' => domo_demo_stats($pdo),
            'message' => $res['removed_total'] > 0
                ? "Rimossi {$res['removed_total']} record demo (utenti e dati reali preservati)."
                : 'Nessun dato demo presente da rimuovere.',
        ]);
    }

    if ($action === 'wipe_all') {
        domo_block_in_demo_mode('L\'azzeramento completo e disabilitato nella Modalita Demo Pubblica.');
        $confirm = strtoupper(trim((string) ($data['confirm_phrase'] ?? '')));
        if ($confirm !== 'AZZERA') {
            domo_json_error('Digita esattamente AZZERA per confermare la pulizia completa dei dati operativi.', 422);
        }

        $removed = 0;
        $pdo->beginTransaction();
        try {
            foreach (['task_occurrences', 'active_timers', 'recipe_ingredients', 'reusable_checklist_items', 'personal_care_delegations'] as $auxTbl) {
                try {
                    $pdo->exec("DELETE FROM {$auxTbl}");
                } catch (Throwable $e) {
                }
            }
            foreach (domo_demo_tables() as $tbl) {
                try {
                    $stmt = $pdo->prepare("DELETE FROM {$tbl}");
                    $stmt->execute();
                    $removed += $stmt->rowCount();
                } catch (Throwable $e) {
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore durante la pulizia dati operativi: ' . $e->getMessage(), 500);
        }

        domo_json_ok([
            'action' => 'wipe_all',
            'removed_total' => $removed,
            'stats' => domo_demo_stats($pdo),
            'message' => "Puliti {$removed} record operativi. Utenti, permessi e classificazioni 'La Mia Casa' sono rimasti intatti.",
        ]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
