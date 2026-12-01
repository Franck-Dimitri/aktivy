<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Photo d'un bon de commande papier, sur le disque privé.
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $user_id
 * @property string $path
 * @property int $size
 * @property-read PurchaseOrder $order
 */
#[Fillable(['purchase_order_id', 'user_id', 'path', 'size'])]
class PurchaseOrderPhoto extends Model
{
    use HasPublicUuid;

    /** Nombre maximal de photos par bon. */
    public const MAX = 4;

    public const RULES = [
        'photos' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX],
        'photos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=6000,max_height=6000'],
    ];

    public const MESSAGES = [
        'photos.required' => 'Prenez une photo du bon.',
        'photos.max' => self::MAX.' photos au maximum par bon.',
        'photos.*.max' => 'La photo dépasse 8 Mo.',
        'photos.*.image' => 'Ce fichier n’est pas une photo.',
        'photos.*.uploaded' => 'La photo n’a pas pu être envoyée (connexion coupée ?). Réessayez.',
    ];

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }
}
