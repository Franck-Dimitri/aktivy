<?php

/*
 * Paiement en ligne des abonnements (Mercy Pay, Mobile Money). La clé choisit l'environnement :
 * mp_sandbox_… (aucun argent réel) ou mp_live_…
 */
return [

    // Coupe la création de nouveaux paiements ; les webhooks restent traités
    'enabled' => (bool) env('MERCYPAY_ENABLED', false),

    'api_key' => env('MERCYPAY_API_KEY'),

    'webhook_secret' => env('MERCYPAY_WEBHOOK_SECRET'),

    'base_url' => env('MERCYPAY_BASE_URL', 'https://mercy-pay.com'),

    // Âge maximal d'une signature de webhook (secondes)
    'tolerance' => 300,

];
