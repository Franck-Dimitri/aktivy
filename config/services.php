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

    // Clé de chiffrement des sauvegardes : à garder aussi hors du serveur, sans elle elles sont illisibles
    'backup' => [
        'passphrase' => env('BACKUP_PASSPHRASE'),
        // Disque hors du serveur (config/filesystems.php) où chaque sauvegarde est copiée : à configurer
        // chez un autre hébergeur que le serveur, sinon perdre le serveur fait perdre les sauvegardes
        'disk' => env('BACKUP_DISK'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'allowed_ids' => env('TELEGRAM_ALLOWED_IDS', ''),
    ],

    // Cloudflare Turnstile (vérification « pas un robot ») sur le formulaire d'inscription.
    // Clés à créer sur dash.cloudflare.com > Turnstile ; sans elles, la vérification est désactivée.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

];
