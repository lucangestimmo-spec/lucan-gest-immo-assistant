<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Contacts Google (People API), en lecture seule, pour retrouver une adresse.
    | INACTIF tant que GOOGLE_CONTACTS_ENABLED n'est pas à true.
    | Un jeton de rafraîchissement OAuth par boîte (portée contacts.readonly
    | et contacts.other.readonly), obtenu une fois depuis le compte Gmail concerné.
    */
    // Veille Rachat (étape 5) : Google Sheet « Veille entreprises », OAuth sur ce compte seulement.
    'google_sheets' => [
        'client_id' => env('GOOGLE_SHEETS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_SHEETS_CLIENT_SECRET'),
        'account' => env('GOOGLE_SHEETS_ACCOUNT', 'guillaume.lucan.immo@gmail.com'),
        'title' => 'Veille entreprises',
    ],

    'google_contacts' => [
        'enabled' => (bool) env('GOOGLE_CONTACTS_ENABLED', false),
        'client_id' => env('GOOGLE_CONTACTS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CONTACTS_CLIENT_SECRET'),
        'refresh_tokens' => [
            'lucan_horizon' => env('GOOGLE_CONTACTS_TOKEN_LUCAN_HORIZON'),
            'guillaume_lucan_immo' => env('GOOGLE_CONTACTS_TOKEN_GUILLAUME_LUCAN_IMMO'),
            'guichbret' => env('GOOGLE_CONTACTS_TOKEN_GUICHBRET'),
        ],
    ],

];
