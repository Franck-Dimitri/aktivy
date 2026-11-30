<?php

/*
 * Paiement en ligne des abonnements (Mercy Pay, Mobile Money). La clé choisit l'environnement :
 * mp_sandbox_… (aucun argent réel) ou mp_live_…
 */
return [

    // Coupe la création de nouveaux paiements ; les webhooks restent traités
    'enabled' => (bool) env('MERCYPAY_ENABLED', false),

    'api_key' => env('MERCYPAY_API_KEY'),

    /*
     * Avec une clé sandbox, un numéro de test activerait un forfait gratuitement : en production, seules
     * ces entreprises (slugs séparés par des virgules) peuvent payer en sandbox.
     */
    'sandbox_companies' => array_filter(explode(',', (string) env('MERCYPAY_SANDBOX_COMPANIES', 'ekotto-distribution'))),

    /*
     * Essai en argent réel à petit montant, pour une seule entreprise : « slug:montant » (ex. ekotto-distribution:105).
     * Vide : prix normaux pour tous. À retirer après l'essai.
     */
    'test_price' => (string) env('MERCYPAY_TEST_PRICE', ''),

    'webhook_secret' => env('MERCYPAY_WEBHOOK_SECRET'),

    'base_url' => env('MERCYPAY_BASE_URL', 'https://mercy-pay.com'),

    // Âge maximal d'une signature de webhook (secondes)
    'tolerance' => 300,

];
