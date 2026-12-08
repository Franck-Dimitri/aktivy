<?php

namespace App\Support;

use App\Enums\Module;
use App\Enums\Role;
use App\Models\User;

/**
 * Mode hors ligne de l'application installée, pour chaque rôle de l'entreprise.
 *
 * - Hôtesse et commercial : ils travaillent sans réseau (pointage, rapports, visites), cf. lib/outbox.ts.
 * - Gérant, superviseur, comptable : consultation seule. Les pages déjà ouvertes restent lisibles, et les
 *   pages principales sont téléchargées d'avance dès qu'il y a du réseau (« warm »).
 * - Super administrateur, ou connexion « en tant que » : jamais. Les données de toutes les entreprises
 *   n'ont pas à rester sur un appareil.
 *
 * Le Service Worker (public/sw.js) efface les pages gardées à la déconnexion et au changement de compte.
 */
class OfflineAccess
{
    /**
     * @return array{enabled: bool, home: string|null, warm: array<int, string>, saved_at: int}
     */
    public static function for(?User $user, bool $impersonated = false): array
    {
        $enabled = $user !== null && ! $impersonated && ! $user->hasRole(Role::SuperAdmin) && $user->company_id !== null;

        return [
            'enabled' => $enabled,
            // Écran d'accueil du rôle : celui qui s'ouvre quand on lance l'application sans réseau
            'home' => $enabled ? $user->homeUrl() : null,
            'warm' => $enabled ? self::warm($user) : [],
            // Heure de la page, en millisecondes : hors ligne, « Données de 14:32 »
            'saved_at' => (int) floor(microtime(true) * 1000),
        ];
    }

    /**
     * Pages principales téléchargées d'avance pour les responsables, selon leur rôle et le forfait.
     *
     * @return array<int, string>
     */
    private static function warm(User $user): array
    {
        if (! $user->hasRole(Role::CompanyAdmin, Role::Supervisor, Role::Accountant)) {
            return [];
        }

        $company = $user->company;
        $has = fn (Module $module) => $company?->hasModule($module) ?? false;

        return array_values(array_filter([
            route('dashboard', absolute: false),
            $has(Module::Terrain) ? route('daily-reports.index', absolute: false) : null,
            $has(Module::Reporting) ? route('reports.objectives', absolute: false) : null,
            $user->hasRole(Role::CompanyAdmin, Role::Supervisor) ? route('personnel.index', absolute: false) : null,
        ]));
    }
}
