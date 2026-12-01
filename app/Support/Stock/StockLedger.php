<?php

namespace App\Support\Stock;

use App\Enums\Module;
use App\Models\Company;
use App\Models\SiteProduct;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Notifications\StockCritical;
use App\Support\Notifications\Notify;
use Illuminate\Support\Facades\DB;

/**
 * Seule porte d'entrée pour changer le stock d'un produit sur un site : la ligne est
 * verrouillée le temps du calcul, et chaque changement laisse un mouvement dans le journal.
 */
class StockLedger
{
    /**
     * Ajoute (ou retire, si négatif) une quantité au stock ; le stock ne descend pas sous zéro.
     */
    public static function move(
        int $siteProductId,
        int $delta,
        string $type,
        ?User $by = null,
        ?int $dailyReportId = null,
        ?string $notes = null,
        ?int $stockCountId = null,
    ): ?StockMovement {
        return DB::transaction(function () use ($siteProductId, $delta, $type, $by, $dailyReportId, $notes, $stockCountId) {
            $stock = SiteProduct::whereKey($siteProductId)->lockForUpdate()->first();

            if (! $stock) {
                return null;
            }

            return self::apply($stock, max(0, $stock->current_stock + $delta), $type, $by, $dailyReportId, $notes, $stockCountId);
        });
    }

    /**
     * Fixe le stock à une valeur comptée (inventaire, stock initial).
     */
    public static function set(SiteProduct $stock, int $count, string $type, ?User $by = null, ?string $notes = null): ?StockMovement
    {
        return DB::transaction(function () use ($stock, $count, $type, $by, $notes) {
            $locked = SiteProduct::whereKey($stock->id)->lockForUpdate()->firstOrFail();

            return self::apply($locked, max(0, $count), $type, $by, null, $notes);
        });
    }

    private static function apply(SiteProduct $stock, int $after, string $type, ?User $by, ?int $dailyReportId, ?string $notes, ?int $stockCountId = null): ?StockMovement
    {
        $before = $stock->current_stock;
        $change = $after - $before;

        // Un inventaire qui confirme le stock n'est pas un mouvement ; le stock initial, si
        if ($change === 0 && $type !== StockMovement::INITIAL) {
            return null;
        }

        $stock->update(['current_stock' => $after, 'updated_by' => $by?->id ?? $stock->updated_by]);

        // Passage sous un seuil : les responsables du site sont prévenus (une fois, au franchissement).
        // Le seuil critique prime : un stock qui tombe d'un coup sous les deux n'envoie que l'alerte critique.
        $crossesCritical = $before > $stock->critical_threshold && $after <= $stock->critical_threshold;
        $crossesAlert = $before > $stock->alert_threshold && $after <= $stock->alert_threshold;

        if (($crossesCritical || $crossesAlert) && Company::find($stock->company_id)?->hasModule(Module::Stocks)) {
            $stock->loadMissing(['product:id,name,unit', 'site:id,name']);
            Notify::send(
                Notify::siteManagers($stock->company_id, [$stock->site_id]),
                $crossesCritical ? new StockCritical($stock, $after, $stock->critical_threshold) : LiveNotification::stockLow($stock, $after),
            );
        }

        return StockMovement::create([
            'company_id' => $stock->company_id,
            'site_id' => $stock->site_id,
            'site_product_id' => $stock->id,
            'type' => $type,
            'quantity' => $change,
            'stock_after' => $after,
            'daily_report_id' => $dailyReportId,
            'stock_count_id' => $stockCountId,
            'user_id' => $by?->id,
            'notes' => $notes,
        ]);
    }
}
