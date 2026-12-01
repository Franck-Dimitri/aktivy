<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $site_product_id
 * @property string $product_name
 * @property string|null $unit
 * @property string $unit_price
 * @property int $stock
 * @property int $suggested
 * @property int $quantity
 * @property int|null $delivered
 * @property-read SiteProduct|null $siteProduct
 */
#[Fillable(['purchase_order_id', 'site_product_id', 'product_name', 'unit', 'unit_price', 'stock', 'suggested', 'quantity', 'delivered'])]
class PurchaseOrderLine extends Model
{
    protected function casts(): array
    {
        return [
            'stock' => 'integer',
            'suggested' => 'integer',
            'quantity' => 'integer',
            'delivered' => 'integer',
        ];
    }

    /** @return BelongsTo<SiteProduct, $this> */
    public function siteProduct(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class);
    }
}
