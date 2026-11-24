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
];
