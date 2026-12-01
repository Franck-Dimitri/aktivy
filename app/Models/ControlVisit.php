<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Passage d'un commercial sur un point de vente de son portefeuille. Table à part des journées des
 * hôtesses (Visit) : aucun chiffre de présence ne la compte.
 *
 * @property CarbonImmutable $checked_in_at
 * @property CarbonImmutable|null $checked_out_at
 * @property string $status in_progress, completed ou incomplete
 */
#[Fillable(['company_id', 'site_id', 'user_id', 'checked_in_at', 'checked_out_at', 'latitude', 'longitude', 'distance_m', 'accuracy_m', 'synced_at', 'status'])]
class ControlVisit extends Model
{
    use BelongsToCompany;
    use HasPublicUuid;

    /** Magasin sans passage depuis plus longtemps : à voir en priorité. */
    public const OVERDUE_DAYS = 7;

    protected $attributes = ['status' => 'in_progress'];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'immutable_datetime',
            'checked_out_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'distance_m' => 'integer',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<User, $this> */
    public function controller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** @return HasMany<HostessControl, $this> */
    public function controls(): HasMany
    {
        return $this->hasMany(HostessControl::class);
    }

    /** @return HasMany<StockCount, $this> */
    public function stockCounts(): HasMany
    {
        return $this->hasMany(StockCount::class);
    }
}
