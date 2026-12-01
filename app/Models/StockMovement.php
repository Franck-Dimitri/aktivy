<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un changement du stock d'un produit sur un site, avec le stock obtenu.
 *
 * @property int $id
 * @property int $company_id
 * @property int $site_id
 * @property int $site_product_id
 * @property string $type
 * @property int $quantity
 * @property int $stock_after
 * @property int|null $daily_report_id
 * @property int|null $stock_count_id
 * @property int|null $user_id
 * @property string|null $notes
 */
#[Fillable(['company_id', 'site_id', 'site_product_id', 'type', 'quantity', 'stock_after', 'daily_report_id', 'stock_count_id', 'user_id', 'notes'])]
class StockMovement extends Model
{
    public const INITIAL = 'initial';

    public const RESTOCK = 'restock';

    public const SALE = 'sale';

    public const ADJUSTMENT = 'adjustment';

    public const CORRECTION = 'correction';

    public const CLOSING_GAP = 'closing_gap';

    /** Inventaire d'un commercial. */
    public const COUNT = 'count';

    /** Libellés affichés au responsable. */
    public const LABELS = [
        self::INITIAL => 'Stock initial',
        self::RESTOCK => 'Réassort',
        self::SALE => 'Ventes',
        self::ADJUSTMENT => 'Inventaire',
        self::CORRECTION => 'Correction de rapport',
        self::CLOSING_GAP => 'Écart de clôture',
        self::COUNT => 'Inventaire du commercial',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'stock_after' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SiteProduct, $this>
     */
    public function siteProduct(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<DailyReport, $this>
     */
    public function dailyReport(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class);
    }
}
