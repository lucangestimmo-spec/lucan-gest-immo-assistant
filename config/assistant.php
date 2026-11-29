<?php

return [

    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        // Ton identifiant Telegram numérique : seul ce compte est écouté.
        'owner_id' => (int) env('TELEGRAM_OWNER_ID'),
        // Chaîne aléatoire, renvoyée par Telegram dans l'en-tête de chaque appel du webhook.
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // Petit modèle : routage, classement, lecture de dates.
        'model_fast' => env('ANTHROPIC_MODEL_FAST', 'claude-haiku-5-5'),
        // Grand modèle : évaluation des idées, stratégie, rédaction.
        'model_smart' => env('ANTHROPIC_MODEL_SMART', 'claude-sonnet-5-5'),
    ],

    'timezone' => 'Europe/Paris',

    // Aucune relance entre ces heures.
    'quiet_hours' => ['start' => '21:00', 'end' => '07:30'],

    // Échelle de relance des tâches datées (voir RelanceService).
    'relance' => [
        'veille_at' => '18:00',
        'jour_at' => '17:00',
        'retard_at' => '09:00',
    ],

    // Au-delà de ce nombre de reports, le Chef propose de découper ou déléguer.
    'postpone_alert_after' => 3,

    // Un fichier envoyé au bot reste candidat comme pièce jointe pendant ce délai (minutes).
    'attachment_window_minutes' => 60,

    // Nombre d'échanges récents donnés au Chef comme contexte de conversation.
    'chef_history' => 6,

    // Brief du matin (docs/briefs/reponse.md) : Lucan Finance appelée en direct, un jeton
    // reports:read par organisation (pro et Foyer).
    'lucan_finance' => [
        'url' => env('LUCAN_FINANCE_URL', 'https://finance.lucan-gest-immo.fr/api/v1'),
        'tokens' => ['pro' => env('LUCAN_FINANCE_TOKEN_PRO'), 'foyer' => env('LUCAN_FINANCE_TOKEN_FOYER')],
        'timeout' => 10,
    ],

    // Instantané poussé par le Mac (POST /api/mac/instantane). Seule l'empreinte SHA-256 du
    // jeton est gardée ; vide = point d'entrée fermé (403).
    'mac_snapshot' => [
        'token_sha256' => env('MAC_SNAPSHOT_TOKEN_SHA256'),
        'stale_after_minutes' => 90,
        'keep_days' => 14,
        // Applications (libellés Agent/Bugs/*) et commandes du Mac acceptées dans l'instantané.
        'apps' => ['Lucan Booth', 'Lucan Finance', 'Lucan Gest Immo', 'Sourcing Immo', 'Tortue Mania', 'Autre'],
        'commands' => [
            'mails:trier', 'mails:resume', 'apayer:suivre', 'factures:detecter', 'factures:boutons', 'factures:lucan-finance-envoyer',
            'papiers:bot', 'papiers:mails', 'papiers:index', 'papiers:garanties', 'papiers:lucan-finance', 'brief:pousser',
        ],
    ],

    'brief' => [
        // Sans brief précédent, « la nuit » commence la veille à cette heure.
        'night_starts_at' => '19:00',
        'payments_days' => 7,
        'obligations_days' => 30,
        'warranties_days' => 30,
        // Tri des mails sans réussite depuis plus longtemps : signalé.
        'sort_stale_minutes' => 60,
        // Trésorerie : relevé plus vieux que ça signalé par ⚠️.
        'statement_stale_days' => 30,
        // Trésorerie : sociétés à ne pas afficher, séparées par des virgules (vide = toutes affichées).
        'hidden_companies' => array_values(array_filter(array_map('trim', explode(',', (string) env('BRIEF_SOCIETES_MASQUEES', 'GJ du chateau,SAS Fontblanque'))))),
        // Tâches bloquées : seules les plus anciennes sont listées.
        'blocked_tasks_shown' => 3,
    ],
];
