<?php

namespace App\Models;

use App\Enums\VisitStatus;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property int $site_id
 * @property int $user_id
 * @property int|null $affectation_id
 * @property Carbon $checked_in_at
 * @property CarbonInterface|null $checked_out_at
 * @property float|null $checkin_latitude
 * @property int|null $checkin_distance_m
 * @property int|null $checkin_accuracy_m Précision du GPS à la prise de service (mètres)
 * @property float|null $checkin_longitude
 * @property float|null $checkout_latitude
 * @property float|null $checkout_longitude
 * @property CarbonInterface|null $checkin_synced_at Pointage fait hors ligne : heure de réception par le serveur
 * @property CarbonInterface|null $checkout_synced_at Fin de service faite hors ligne : heure de réception
 * @property int|null $duration_minutes
 * @property VisitStatus $status
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Site $site
 * @property-read User $agent
 * @property-read Affectation|null $affectation
 */
#[Fillable([
    'site_id', 'user_id', 'affectation_id',
    'checked_in_at', 'checked_out_at',
    'checkin_latitude', 'checkin_longitude', 'checkin_distance_m', 'checkin_accuracy_m',
    'checkout_latitude', 'checkout_longitude',
    'checkin_synced_at', 'checkout_synced_at',
    'duration_minutes', 'status', 'notes',
])]
class Visit extends Model
{
    /** UUID dans les adresses à la place du numéro */
    use HasPublicUuid;

    /** Au-delà de cette distance du site (en mètres), le pointage est signalé « hors site ». */
    public const OFF_SITE_METERS = 300;

    /** Durée d'une journée au-delà de laquelle elle n'est pas enregistrée (cf. checkout). */
    public const MAX_DURATION_MINUTES = 24 * 60;

    /**
     * Pointage fait loin du site : null si la distance n'est pas connue.
     */
    public function isOffSite(): ?bool
    {
        return $this->checkin_distance_m === null ? null : $this->checkin_distance_m > self::OFF_SITE_METERS;
    }

    protected $attributes = [
        'status' => 'in_progress',
    ];

    protected function casts(): array
    {
        return [
            'status' => VisitStatus::class,
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'checkin_latitude' => 'float',
            'checkin_longitude' => 'float',
            'checkout_latitude' => 'float',
            'checkout_longitude' => 'float',
            'checkin_distance_m' => 'integer',
            'checkin_accuracy_m' => 'integer',
            'checkin_synced_at' => 'datetime',
            'checkout_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Affectation, $this>
     */
    public function affectation(): BelongsTo
    {
        return $this->belongsTo(Affectation::class);
    }

    /**
     * @return HasOne<DailyReport, $this>
     */
    public function dailyReport(): HasOne
    {
        return $this->hasOne(DailyReport::class);
    }

    /**
     * Record checkout and compute duration.
     */
    public function checkout(
        CarbonInterface $at,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $notes = null,
    ): void {
        $this->checked_out_at = $at;
        $this->checkout_latitude = $latitude;
        $this->checkout_longitude = $longitude;
        // Clôturée plus d'une journée après le pointage (journée oubliée, rouverte des semaines plus tard) :
        // la durée ne dit rien du temps passé au magasin, elle fausserait les moyennes. Elle reste inconnue.
        $minutes = (int) $this->checked_in_at->diffInMinutes($at);
        $this->duration_minutes = $minutes <= self::MAX_DURATION_MINUTES ? $minutes : null;
        $this->status = VisitStatus::Completed;

        if ($notes !== null) {
            $this->notes = $notes;
        }

        $this->save();

        // Met à jour la date de dernière visite sur le site
        $this->site()->update(['last_visit_at' => $at]);
    }
}
