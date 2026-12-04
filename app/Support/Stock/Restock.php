<?php

namespace App\Support\Stock;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Models\SiteProduct;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;

/**
 * Réassort d'un produit sur un point de vente : le mouvement de stock, puis les hôtesses du site
 * prévenues sur leur téléphone. Même chemin pour le gérant, le superviseur et le commercial.
 */
final class Restock
{
    public static function record(SiteProduct $inventory, int $quantity, User $by, ?string $notes = null): void
    {
        StockLedger::move($inventory->id, $quantity, StockMovement::RESTOCK, $by, notes: $notes);

        $inventory->refresh()->loadMissing(['product:id,name,unit', 'site:id,name']);
        $hostesses = User::where('role', Role::FieldAgent)
            ->where('status', AccountStatus::Active)
            ->whereHas('affectations', fn ($a) => $a->current()->where('site_id', $inventory->site_id))
            ->get();

        if ($hostesses->isNotEmpty()) {
            Notify::send($hostesses, LiveNotification::restocked($inventory, $quantity));
        }
    }
}
