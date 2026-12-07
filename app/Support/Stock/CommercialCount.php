<?php

namespace App\Support\Stock;

use App\Models\ControlVisit;
use App\Models\SiteProduct;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Inventaire d'un commercial : corrige directement le stock de l'application.
 *
 * Les ventes du jour ne sortent du stock qu'à l'envoi du rapport. Le commercial indique donc ce qui est
 * déjà vendu : seul le vrai écart est corrigé, et l'envoi du rapport ne déduit rien deux fois.
 */
class CommercialCount
{
    /**
     * @param  array<int, array{counted: int, sold: int}>  $counts  par identifiant de SiteProduct
     */
    public static function record(ControlVisit $visit, User $by, string $uuid, CarbonInterface $at, bool $late, array $counts): ?StockCount
    {
        return DB::transaction(function () use ($visit, $by, $uuid, $at, $late, $counts) {
            // Double envoi : le second attend, puis trouve l'inventaire
            ControlVisit::whereKey($visit->id)->lockForUpdate()->first();
            if (StockCount::where('uuid', $uuid)->exists()) {
                return null;
            }

            $count = new StockCount([
                'company_id' => $visit->company_id,
                'control_visit_id' => $visit->id,
                'site_id' => $visit->site_id,
                'user_id' => $by->id,
                'counted_at' => $at,
            ]);
            $count->uuid = $uuid;
            $count->save();

            $stocks = SiteProduct::where('company_id', $visit->company_id)->where('site_id', $visit->site_id)
                ->whereIn('id', array_keys($counts))->whereHas('product')->with('product')
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($stocks as $stock) {
                ['counted' => $counted, 'sold' => $sold] = $counts[$stock->id];
                [$since, $recounted] = $late ? self::since($stock, $at) : [0, false];
                $before = $stock->current_stock - $since;
                $gap = $counted - ($before - $sold);

                $count->lines()->create([
                    'site_product_id' => $stock->id,
                    'product_name' => $stock->product->name,
                    'unit' => $stock->product->unit,
                    'unit_price' => $stock->product->price ?? 0,
                    'stock_before' => $before,
                    'sold' => $sold,
                    'counted' => $counted,
                    'gap' => $gap,
                    'applied' => ! $recounted,
                ]);

                if ($gap !== 0 && ! $recounted) {
                    StockLedger::move($stock->id, $gap, StockMovement::COUNT, $by, notes: "Inventaire : {$counted} comptés", stockCountId: $count->id);
                }
            }

            return $count;
        });
    }

    /**
     * Inventaire reçu tard : ce qui a bougé entre le comptage et maintenant, et si le stock a été recompté depuis.
     * Une vente ou un inventaire compte à son heure réelle, pas à son heure de réception.
     *
     * @return array{0: int, 1: bool}
     */
    private static function since(SiteProduct $stock, CarbonInterface $at): array
    {
        $movements = DB::table('stock_movements as m')
            ->leftJoin('daily_reports as r', 'r.id', '=', 'm.daily_report_id')
            ->leftJoin('stock_counts as c', 'c.id', '=', 'm.stock_count_id')
            ->where('m.site_product_id', $stock->id)
            ->where('m.created_at', '>', $at)
            ->get(['m.type', 'm.quantity', 'r.submitted_at', 'c.counted_at'])
            ->filter(function (object $m) use ($at) {
                $real = match ($m->type) {
                    StockMovement::SALE, StockMovement::CLOSING_GAP => $m->submitted_at,
                    StockMovement::COUNT => $m->counted_at,
                    default => null,
                };

                return $real === null || $at->lt($real);
            });

        return [
            (int) $movements->sum('quantity'),
            $movements->whereIn('type', [StockMovement::ADJUSTMENT, StockMovement::CLOSING_GAP, StockMovement::COUNT])->isNotEmpty(),
        ];
    }
}
