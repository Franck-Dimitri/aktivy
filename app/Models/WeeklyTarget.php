<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Objectif hebdomadaire de chiffre d'affaires d'une hôtesse (du lundi au dimanche), facultatif.
 * Le réalisé se lit dans daily_reports.target_week (cf. countsFor : un repos travaillé en début
 * de semaine compte pour la semaine précédente).
 * Il s'applique à partir de sa semaine et reste en vigueur les semaines suivantes, jusqu'à un
 * nouvel objectif (ou un retrait, montant 0) : week_start est la semaine de départ.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property CarbonImmutable $week_start
 * @property int $amount
 * @property int|null $updated_by
 */
#[Fillable(['company_id', 'user_id', 'week_start', 'amount', 'updated_by'])]
class WeeklyTarget extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return [
            'week_start' => 'immutable_date',
            'amount' => 'integer',
        ];
    }

    /**
     * Toujours enregistré « AAAA-MM-JJ » : la comparaison avec une date fonctionne alors à l'identique
     * sous SQLite, PostgreSQL et MySQL (le cast seul stockerait « AAAA-MM-JJ 00:00:00 » sous SQLite).
     *
     * @return Attribute<CarbonImmutable, \DateTimeInterface|string>
     */
    protected function weekStart(): Attribute
    {
        return Attribute::make(set: fn ($value) => CarbonImmutable::parse($value)->toDateString());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function hostess(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Objectifs reconduits : celui d'une hôtesse pour une semaine est le dernier fixé à partir
     * de cette semaine ou d'une précédente. Une ligne à 0 marque un objectif retiré à partir de là.
     *
     * @param  iterable<int>  $userIds
     * @return Collection<int, static> par user_id, y compris les retraits (montant 0)
     */
    public static function latestFor(iterable $userIds, CarbonInterface $week): Collection
    {
        // Seulement la dernière ligne de chaque hôtesse, choisie en base (une par hôtesse et par semaine,
        // cf. l'index unique) : la page Objectifs appelle ceci une trentaine de fois, et chargeait à
        // chaque fois tout l'historique des objectifs pour n'en garder qu'une ligne
        $latest = static::query()
            ->selectRaw('user_id, MAX(week_start) as latest_week')
            ->whereIn('user_id', collect($userIds)->all())
            ->whereDate('week_start', '<=', $week->toDateString())
            ->groupBy('user_id');

        return static::query()
            ->joinSub($latest, 'latest', fn ($join) => $join
                ->on('weekly_targets.user_id', '=', 'latest.user_id')
                ->on('weekly_targets.week_start', '=', 'latest.latest_week'))
            ->select('weekly_targets.*')
            ->get()
            ->keyBy(fn (self $target) => $target->user_id);
    }

    /**
     * Objectifs en vigueur cette semaine-là (montant > 0), par user_id.
     *
     * @param  iterable<int>  $userIds
     * @return Collection<int, static>
     */
    public static function effective(iterable $userIds, CarbonInterface $week): Collection
    {
        return self::latestFor($userIds, $week)->filter(fn (self $t) => $t->amount > 0);
    }

    /** Lundi de la semaine qui contient cette date. */
    public static function weekOf(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /**
     * Semaine d'objectif pour laquelle compte une journée de travail de l'hôtesse.
     *
     * D'ordinaire la semaine de calendrier. Mais un repos en début de semaine (le lundi, ou lundi et
     * mardi…) termine en fait la semaine précédente : y travailler, c'est rattraper l'objectif de la
     * semaine qui s'achève. Ces jours-là comptent donc pour la semaine d'avant. Un repos en milieu
     * ou en fin de semaine reste dans sa semaine.
     *
     * @param  array<int>  $restDays  jours de repos, 1 = lundi … 7 = dimanche
     * @return array{week: CarbonImmutable, rest_day: bool}
     */
    public static function countsFor(array $restDays, CarbonInterface $day): array
    {
        $week = self::weekOf($day);
        $dow = CarbonImmutable::instance($day)->dayOfWeekIso;
        $restDay = in_array($dow, $restDays, true);

        // Repos en tête de semaine : tous les jours du lundi jusqu'à celui-ci sont des jours de repos
        $leading = $restDay && collect(range(1, $dow))->every(fn (int $d) => in_array($d, $restDays, true));

        return ['week' => $leading ? $week->subWeek() : $week, 'rest_day' => $restDay];
    }
}
