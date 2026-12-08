<?php

/*
 * Forfaits Motriks : la seule source des prix, quotas et textes. Le site, la page Tarifs, le tableau de bord,
 * les factures et les contrôles de limites lisent tous ce fichier (App\Enums\Plan, PlanPresenter).
 * Prix mensuels en FCFA. Une limite à null = illimitée.
 *
 * Grille du 8 décembre 2026 : 1 000 FCFA par hôtesse au-delà de 10 (Pro 15 000 pour 10, Business 25 000
 * pour 20, Entreprise 55 000 pour 50) ; le pack hôtesses suit la même règle (5 000 FCFA pour 5).
 */
return [

    // Essai gratuit de Motriks Business offert à une nouvelle entreprise (jours)
    'trial_days' => 30,

    // Jours de tolérance après l'échéance d'un forfait payé (jamais après un essai)
    'grace_days' => 3,

    // Paiement à l'année : nombre de mois facturés pour 12
    'annual_months' => 10,

    // Forfait mis en avant sur la page Tarifs
    'recommended' => 'business',

    // Opérateurs Mobile Money ouverts chez Mercy Pay (docs.mercy-pay.com/payments/overview), et nombre de pays
    'operators' => [
        ['name' => 'MTN MoMo', 'url' => '/images/operators/mtn.webp'],
        ['name' => 'Orange Money', 'url' => '/images/operators/orange-money.svg'],
        ['name' => 'Airtel Money', 'url' => '/images/operators/airtel-money.webp'],
        ['name' => 'Moov Money', 'url' => '/images/operators/moov-money.webp'],
        ['name' => 'M-Pesa', 'url' => '/images/operators/mpesa.webp'],
        ['name' => 'Free Money', 'url' => '/images/operators/free-money.webp'],
        ['name' => 'Zamtel', 'url' => '/images/operators/zamtel.webp'],
    ],
    'countries' => 13,

    'packs' => [
        'hostesses' => ['price' => 5000, 'hostesses' => 5, 'sites' => 5],
        'supervisors' => ['price' => 1500, 'supervisors' => 1],
        'commercials' => ['price' => 1500, 'commercials' => 1],
    ],

    'plans' => [
        'starter' => [
            'label' => 'Starter',
            'price' => 0,
            'audience' => 'Pour découvrir Motriks avec une hôtesse et un point de vente. Gratuit pour toujours, dans ses limites.',
            'limits' => ['hostesses' => 1, 'sites' => 1, 'supervisors' => 0, 'commercials' => 0, 'events_per_month' => 0, 'packs_per_month' => 1, 'photos_per_report' => 0, 'history_days' => 30, 'pdf_per_month' => 5, 'excel_per_month' => 0, 'exports_per_month' => 0],
            // Points forts (espace client)
            'highlights' => [
                'Suivi terrain sur téléphone, même sans réseau',
                'Rapports journaliers et chiffres du jour',
                'Import Excel de vos fichiers',
                'Historique des 30 derniers jours',
            ],
            // Résumé (site public)
            'summary' => [
                '1 hôtesse et 1 point de vente',
                'Suivi terrain, même sans réseau',
                'Rapports journaliers et chiffres du jour',
                'Historique de 30 jours',
            ],
        ],
        'pro' => [
            'label' => 'Pro',
            'price' => 15000,
            'audience' => 'Pour la PME qui pilote son réseau de vente : stocks, rappels et documents à son nom.',
            'limits' => ['hostesses' => 10, 'sites' => 10, 'supervisors' => 2, 'commercials' => 1, 'events_per_month' => 1, 'packs_per_month' => 3, 'photos_per_report' => 2, 'history_days' => 730, 'pdf_per_month' => 30, 'excel_per_month' => 10, 'exports_per_month' => 1],
            // Points forts (espace client)
            'highlights' => [
                'Gestion des stocks et alertes de stock bas',
                'Correction et validation des rapports',
                'Rappels automatiques et notifications push',
                'Ventes et objectifs par hôtesse',
                'Documents PDF à vos couleurs et exports Excel',
                '1 événement et 3 packs par mois',
            ],
            // Résumé (site public)
            'summary' => [
                '10 hôtesses, 10 points de vente et 2 superviseurs',
                'Stocks, rappels et notifications push',
                'Ventes et objectifs par hôtesse',
                'PDF à vos couleurs et exports Excel',
                '1 événement et 3 packs par mois',
            ],
        ],
        'business' => [
            'label' => 'Business',
            'price' => 25000,
            'audience' => 'Pour les agences et les marques qui mènent des campagnes en point de vente.',
            'limits' => ['hostesses' => 20, 'sites' => 20, 'supervisors' => 4, 'commercials' => 3, 'events_per_month' => 3, 'packs_per_month' => 10, 'photos_per_report' => 6, 'history_days' => null, 'pdf_per_month' => 150, 'excel_per_month' => 50, 'exports_per_month' => 2],
            // Points forts (espace client)
            'highlights' => [
                'Tout Pro, plus 3 événements et 10 packs par mois',
                '6 photos par rapport',
                'Documents du personnel',
                'Historique illimité',
                'Mise en service offerte, support WhatsApp',
            ],
            // Résumé (site public)
            'summary' => [
                '20 hôtesses, 20 points de vente et 4 superviseurs',
                '3 événements et 10 packs par mois',
                '6 photos par rapport',
                'Historique illimité',
                'Mise en service offerte',
            ],
        ],
        'entreprise' => [
            'label' => 'Entreprise',
            'price' => 55000,
            'audience' => 'Pour les grands réseaux et les groupes, avec un interlocuteur dédié.',
            'limits' => ['hostesses' => 50, 'sites' => 50, 'supervisors' => null, 'commercials' => null, 'events_per_month' => null, 'packs_per_month' => null, 'photos_per_report' => 6, 'history_days' => null, 'pdf_per_month' => null, 'excel_per_month' => null, 'exports_per_month' => null],
            // Points forts (espace client)
            'highlights' => [
                'Tout Business, sans limite d’événements ni de packs',
                'Superviseurs illimités',
                'PDF et exports illimités',
                'Mise en service sur place',
                'Interlocuteur dédié',
            ],
            // Résumé (site public)
            'summary' => [
                '50 hôtesses et 50 points de vente',
                'Superviseurs illimités',
                'Événements et packs illimités',
                'PDF et exports illimités',
                'Interlocuteur dédié',
            ],
        ],
    ],

];
