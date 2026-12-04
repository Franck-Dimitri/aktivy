<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan d'action hebdomadaire d'un commercial : magasins prévus jour par jour et objectifs.
 *
 * @property CarbonImmutable $week_start lundi de la semaine planifiée
 * @property array<string, array{site_ids: array<int, int>, note: ?string}> $days
 * @property CarbonImmutable|null $submitted_at
 */
#[Fillable(['company_id', 'user_id', 'week_start', 'days', 'objectives', 'submitted_at'])]
class ActionPlan extends Model
{
    use BelongsToCompany;
    use HasPublicUuid;

    /** Jours planifiables, du lundi au samedi. */
    public const DAYS = ['mon' => 'Lundi', 'tue' => 'Mardi', 'wed' => 'Mercredi', 'thu' => 'Jeudi', 'fri' => 'Vendredi', 'sat' => 'Samedi'];

    protected function casts(): array
    {
        return [
            'week_start' => 'immutable_date',
            'days' => 'array',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    /** Semaine à planifier aujourd'hui : toujours la suivante (le plan s'envoie en fin de semaine, idéalement le samedi). */
    public static function upcomingWeek(?CarbonImmutable $today = null): CarbonImmutable
    {
        $today ??= CarbonImmutable::today();

        return $today->startOfWeek()->addWeek();
    }

    /** Le plan peut encore être modifié : sa semaine n'a pas commencé. */
    public function isEditable(): bool
    {
        return $this->week_start->isAfter(CarbonImmutable::today());
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** Magasins prévus sur la semaine, sans doublon. @return array<int, int> */
    public function siteIds(): array
    {
        return collect($this->days)->flatMap(fn ($d) => $d['site_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
