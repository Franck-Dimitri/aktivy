<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un produit compté. Le stock attendu est celui de l'application moins ce qui est déjà vendu
 * mais pas encore dans un rapport.
 *
 * @property int $stock_before stock de l'application au moment du comptage
 * @property int $sold déjà vendu, rapport pas encore envoyé
 * @property int $counted
 * @property int $gap compté moins attendu
 * @property bool $applied faux si le stock a été recompté après (envoi tardif) : l'écart est gardé, le stock ne bouge pas
 */
#[Fillable(['stock_count_id', 'site_product_id', 'product_name', 'unit', 'unit_price', 'stock_before', 'sold', 'counted', 'gap', 'applied'])]
class StockCountLine extends Model
{
    /** Écart à signaler : au moins ces unités, et au moins cette part du stock attendu. */
    public const ALERT_UNITS = 3;

    public const ALERT_RATIO = 0.1;

    protected function casts(): array
    {
        return ['unit_price' => 'float', 'stock_before' => 'integer', 'sold' => 'integer', 'counted' => 'integer', 'gap' => 'integer', 'applied' => 'boolean'];
    }

    /** @return BelongsTo<StockCount, $this> */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    public function expected(): int
    {
        return max(0, $this->stock_before - $this->sold);
    }

    public function isAlarming(): bool
    {
        return abs($this->gap) >= self::ALERT_UNITS && abs($this->gap) >= $this->expected() * self::ALERT_RATIO;
    }
}
