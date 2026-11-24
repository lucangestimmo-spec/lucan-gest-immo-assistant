<?php

/*
| Boîtes lues par l'agent Réponses de l'assistant.
|
| L'agent mails du Mac (lucan-agent-mails) trie d'abord ; l'assistant ne lit
| ensuite que la boîte de réception de ces boîtes, en lecture seule, et
| n'envoie un mail que lorsque Guillaume appuie sur « Envoyer » dans Telegram.
|
| policy :
|   all          → tout mail qui attend une réponse remonte sur Telegram
|   urgent_only  → seulement notaires et urgences (boîte perso)
|
| Mots de passe : un mot de passe d'application Gmail par boîte, dans .env,
| créé exprès pour l'assistant (différent de celui du Mac, révocable à part).
*/

return [

    'imap_host' => env('MAILBOX_IMAP_HOST', 'imap.gmail.com'),
    'imap_port' => (int) env('MAILBOX_IMAP_PORT', 993),
    'smtp_host' => env('MAILBOX_SMTP_HOST', 'smtp.gmail.com'),
    'smtp_port' => (int) env('MAILBOX_SMTP_PORT', 587),

    // Un mail sans libellé Agent/ n'est lu qu'après ce délai, pour laisser l'agent du Mac le trier d'abord.
    'wait_for_sorting_minutes' => 20,

    // Fenêtre de lecture à chaque passage (jours).
    'lookback_days' => 3,

    // Texte du mail transmis à l'IA (caractères).
    'max_body_chars' => 12000,

    // Libellés posés par l'agent du Mac qui excluent un mail (pub, info, actu…).
    'skip_labels' => ['A-supprimer', 'Agent/Info', 'Agent/Actu', 'Agent/Comptes', 'Agent/Veille opérations', 'Agent/Veille cessions'],

    'sender_name' => 'Guillaume Bretillard',

    // Ordre = priorité pour choisir la boîte d'envoi quand un mail est reçu sur plusieurs.
    'boxes' => [
        'lucan_horizon' => [
            'address' => 'lucan.horizon@gmail.com',
            'role' => 'Holding Lucan Horizon et opérations de marchand de biens',
            'policy' => 'all',
            'password' => env('MAILBOX_LUCAN_HORIZON_PASSWORD'),
        ],
        'guillaume_lucan_immo' => [
            'address' => 'guillaume.lucan.immo@gmail.com',
            'role' => 'Boîte principale des opérations de marchand de biens',
            'policy' => 'all',
            'password' => env('MAILBOX_GUILLAUME_LUCAN_IMMO_PASSWORD'),
        ],
        'guichbret' => [
            'address' => 'guichbret@gmail.com',
            'role' => 'Boîte personnelle ; reçoit aussi les messages leboncoin',
            'policy' => 'urgent_only',
            'password' => env('MAILBOX_GUICHBRET_PASSWORD'),
        ],
    ],
];
