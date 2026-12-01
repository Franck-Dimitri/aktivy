<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fiche de contrôle d'une hôtesse pendant une visite. L'hôtesse voit sa note, jamais le commentaire.
 *
 * @property string $presence present, late ou absent
 * @property int|null $rating 1 à 5 ; vide si l'hôtesse est absente
 */
#[Fillable(['company_id', 'control_visit_id', 'site_id', 'user_id', 'hostess_id', 'presence', 'outfit_ok', 'shelf_ok', 'rating', 'comment', 'photo_path'])]
class HostessControl extends Model
{
    use BelongsToCompany;
    use HasPublicUuid;

    /** Note à partir de laquelle (et en dessous) les responsables sont prévenus. */
    public const LOW_RATING = 2;

    public const PRESENCES = ['present', 'late', 'absent'];

    protected function casts(): array
    {
        return ['outfit_ok' => 'boolean', 'shelf_ok' => 'boolean', 'rating' => 'integer'];
    }

    /** @return BelongsTo<ControlVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(ControlVisit::class, 'control_visit_id');
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Le commercial. @return BelongsTo<User, $this> */
    public function controller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** Absence ou note basse : à signaler. */
    public function isAlarming(): bool
    {
        return $this->presence === 'absent' || ($this->rating !== null && $this->rating <= self::LOW_RATING);
    }

    /** @return BelongsTo<User, $this> */
    public function hostess(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hostess_id')->withTrashed();
    }
}
