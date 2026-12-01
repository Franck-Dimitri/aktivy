<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Bon de commande d'un point de vente : demandé à l'hôtesse quand un produit passe sous son seuil
 * d'alerte, envoyé au gérant, puis livré.
 *
 * @property int $id
 * @property string $uuid
 * @property int $company_id
 * @property int $site_id
 * @property int|null $user_id
 * @property string|null $number
 * @property string $status
 * @property bool $is_automatic
 * @property bool $is_paper
 * @property Carbon|null $auto_send_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $due_on
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property string|null $notes
 * @property Carbon $created_at
 * @property-read Company $company
 * @property-read Site|null $site
 * @property-read User|null $agent
 */
#[Fillable(['company_id', 'site_id', 'user_id', 'number', 'status', 'is_automatic', 'is_paper', 'auto_send_at', 'sent_at', 'due_on', 'closed_at', 'closed_by', 'notes'])]
class PurchaseOrder extends Model
{
    use HasPublicUuid;

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    /** Échéance de livraison après l'envoi du bon. */
    public const DELIVERY_DAYS = 7;

    protected function casts(): array
    {
        return [
            'is_automatic' => 'boolean',
            'is_paper' => 'boolean',
            'auto_send_at' => 'datetime',
            'sent_at' => 'datetime',
            'due_on' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Bons qui couvrent encore un besoin : à remplir, ou envoyés et pas encore livrés.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [self::PENDING, self::SENT]);
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    /** @return HasMany<PurchaseOrderPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(PurchaseOrderPhoto::class);
    }

    public function isLate(): bool
    {
        return $this->status === self::SENT && $this->due_on !== null && $this->due_on->lt(today());
    }
}
