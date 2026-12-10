<?php
declare(strict_types=1);

/**
 * Domo - Dizionario testi interfaccia (Italiano).
 * Usato tramite domo_t('chiave', 'Fallback', ['var' => ...]).
 */

return [
    'dashboard' => [
        'greeting' => 'Ciao {name}',
        'search_placeholder' => 'Cerca nella dashboard (dispensa, attivita, animali, spesa)...',
        'search_aria' => 'Cerca nella dashboard',
        'search_empty' => 'Nessun elemento corrisponde alla ricerca.',

        'pill_today' => 'Oggi',
        'pill_shopping' => 'Spesa',
        'pill_expiring' => 'Scadenze',
        'pill_pets' => 'Animali',

        'btn_add_shopping' => '+ Spesa',
        'btn_scan_ean' => 'Scanner EAN',
        'btn_add_task' => '+ Attivita',

        'card_today_title' => 'Attivita di Oggi',
        'card_today_subtitle_some' => '{count} da completare tra oggi e arretrate',
        'card_today_subtitle_none' => 'Nessun impegno urgente oggi',
        'card_today_empty' => 'Ottimo! Non hai attivita in sospeso per oggi.',
        'card_today_new_cta' => '+ Nuova attivita',
        'card_today_view_all' => 'Vedi tutte le {count} attivita',
        'card_today_open_module' => 'Apri Pulizie & Casa',
        'btn_timer_start' => 'Inizia',
        'btn_quick_done' => 'Spunta',
        'badge_overdue' => 'Arretrata',
        'badge_today' => 'Oggi',
        'badge_all_day' => 'Giornata',
        'btn_ai_minutes' => 'Ho N minuti',

        'card_pets_title' => 'La tua Famiglia a 4 zampe',
        'card_pets_subtitle_some' => '{pets} in famiglia · {tasks} cure o scorte da gestire',
        'card_pets_subtitle_ok' => '{pets} in famiglia · Tutto in ordine',
        'card_pets_empty' => 'Nessun animale domestico registrato.',
        'card_pets_add' => 'Aggiungi animale',
        'card_pets_healthy' => 'In salute',
        'card_pets_open' => 'Scheda Animali',

        'card_briefing_title' => 'Briefing Domestico AI',
        'card_briefing_subtitle' => 'Priorita sintetiche di oggi',
        'card_briefing_generate' => 'Genera nuovo briefing',
        'card_briefing_empty' => 'Premi "Genera nuovo briefing" per ricevere i punti chiave della giornata incrociando attivita, animali, dispensa e spesa.',

        'card_summary_title' => 'Ultime attivita svolte',
        'card_summary_empty' => 'Nessuna attivita recente registrata.',
        'card_summary_open' => 'Storico completo',

        'card_calendar_title' => 'Calendario Imminente',
        'card_calendar_subtitle' => 'Prossimi 3 giorni',
        'card_calendar_today' => 'Oggi',
        'card_calendar_tomorrow' => 'Domani',
        'card_calendar_day_after' => 'Dopodomani',
        'card_calendar_no_events' => 'Nessun impegno programmato',
        'card_calendar_open' => 'Apri Vista Calendario',

        'card_shop_pantry_title' => 'Spesa & Dispensa',
        'card_shopping_sub' => 'Lista Spesa',
        'card_shopping_empty' => 'La lista della spesa e vuota.',
        'card_shopping_add' => '+ Aggiungi articolo',
        'card_shopping_open' => 'Apri Lista',
        'card_pantry_sub' => 'Dispensa · Scadenze & Soglie',
        'card_pantry_ok' => 'Scorte e scadenze in ordine',
        'card_pantry_expired' => 'Scaduto',
        'card_pantry_low' => 'Sotto soglia',
        'card_pantry_open' => 'Apri Dispensa',
    ],
    'recurrence' => [
        'end_label' => 'Fine ricorrenza',
        'end_never' => 'Nessuna fine (finestra 90 gg)',
        'end_after_count' => 'Dopo N occorrenze',
        'end_until_date' => 'Fino a una data',
        'scope_title' => 'Sposta attivita ricorrente',
        'scope_single' => 'Solo questa occorrenza',
        'scope_following' => 'Questa e le successive',
        'scope_all' => 'Tutta la serie',
    ],
    'timer' => [
        'mode_countdown' => 'Countdown',
        'mode_overtime' => 'Tempo extra',
        'ref_last' => 'Ultima',
        'ref_avg' => 'Media',
        'alert_on' => 'Avvisa allo scadere',
        'alert_off' => 'Avviso off',
    ],
];
