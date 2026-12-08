<?php

namespace App\Support\Targets;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Models\Company;
use App\Models\DailyReport;
use App\Models\User;
use App\Models\WeeklyTarget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Objectifs hebdomadaires : hôtesses concernées pour un responsable, et état de la semaine.
 */
class WeeklyTargets
{
    /** Seuls le gérant et les superviseurs fixent des objectifs. */
    public static function canManage(User $user): bool
    {
        return in_array($user->role, [Role::CompanyAdmin, Role::Supervisor], true);
    }

    /** Date du jour dans le fuseau de l'entreprise. */
    public static function today(User $user): CarbonImmutable
    {
        return CarbonImmutable::now($user->company?->timezone ?: config('app.timezone'));
    }

    /**
     * Hôtesses actives que ce responsable gère : affectées à l'un de ses sites (le superviseur),
     * ou à n'importe quel site (le gérant), plus celles qui ont déjà un objectif cette semaine.
     *
     * @return Builder<User>
     */
    public static function hostesses(User $manager, CarbonImmutable $weekStart): Builder
    {
        $siteIds = $manager->managedSiteIds();

        return User::query()
            ->where('company_id', $manager->company_id)
            ->where('role', Role::FieldAgent)
            ->where('status', AccountStatus::Active)
            ->visibleTo($manager)
            ->where(fn ($q) => $q
                ->whereHas('affectations', fn ($a) => $a->ongoing()->when($siteIds !== null, fn ($a) => $a->whereIn('site_id', $siteIds)))
                ->orWhereIn('id', WeeklyTarget::whereDate('week_start', '<=', $weekStart->toDateString())->where('amount', '>', 0)->select('user_id')));
    }

    /**
     * Réalisé de chaque hôtesse pour une semaine d'objectif : les ventes des rapports envoyés qui
     * comptent pour cette semaine, repos travaillé du lundi suivant compris (cf. WeeklyTarget::countsFor).
     *
     * @param  array<int, int>|null  $siteIds  sites visibles (superviseur) ; null = toute l'entreprise
     * @param  iterable<int>|null  $userIds  null = toutes les hôtesses
     * @return array<int, float> par user_id
     */
    public static function actualByHostess(Company $company, CarbonInterface $weekStart, ?array $siteIds = null, ?iterable $userIds = null): array
    {
        return DB::table('daily_report_lines as l')
            ->join('daily_reports as r', 'r.id', '=', 'l.daily_report_id')
            ->where('r.company_id', $company->id)
            ->where('r.status', 'submitted')
            ->where('r.target_week', WeeklyTarget::weekOf($weekStart)->toDateString())
            ->when($siteIds !== null, fn ($q) => $q->whereIn('r.site_id', $siteIds))
            ->when($userIds !== null, fn ($q) => $q->whereIn('r.user_id', collect($userIds)->all()))
            ->groupBy('r.user_id')
            ->selectRaw('r.user_id, SUM(l.revenue) as revenue')
            ->pluck('revenue', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * Change les jours de repos d'une hôtesse. Ses rapports de la semaine passée et de celle-ci
     * sont rangés à nouveau d'après eux (un lundi de repos déjà travaillé rejoint ainsi la semaine
     * d'avant) ; les semaines plus anciennes, déjà jugées, ne bougent pas.
     *
     * @param  array<int>  $days  1 = lundi … 7 = dimanche
     */
    public static function setRestDays(User $hostess, array $days): bool
    {
        $days = collect($days)->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
        if ($days === $hostess->restDays()) {
            return false;
        }

        $hostess->rest_days = $days ?: null;
        $hostess->save();

        self::regroupReports($hostess, WeeklyTarget::weekOf(self::today($hostess))->subWeek());

        return true;
    }

    /**
     * Range à nouveau, d'après ses jours de repos actuels, les rapports de l'hôtesse faits depuis
     * cette date : un lundi de repos travaillé rejoint la semaine d'avant.
     *
     * @return int nombre de rapports qui changent de semaine d'objectif
     */
    public static function regroupReports(User $hostess, CarbonInterface $from): int
    {
        $days = $hostess->restDays();
        $moved = 0;

        DailyReport::where('user_id', $hostess->id)
            ->whereDate('report_date', '>=', $from->toDateString())
            ->get()
            ->each(function (DailyReport $report) use ($days, &$moved) {
                $report->applyRestDays($days);
                $moved += (int) $report->isDirty('target_week');
                $report->saveQuietly();
            });

        return $moved;
    }

    /**
     * Bandeau du tableau de bord : combien d'hôtesses ont un objectif cette semaine.
     *
     * @return array{week_start: string, hostesses: int, with_target: int}|null
     */
    public static function summary(User $manager): ?array
    {
        if (! self::canManage($manager) || ! $manager->company) {
            return null;
        }

        $weekStart = WeeklyTarget::weekOf(self::today($manager));
        $ids = self::hostesses($manager, $weekStart)->pluck('id');

        return [
            'week_start' => $weekStart->toDateString(),
            'hostesses' => $ids->count(),
            // Objectifs en vigueur cette semaine, y compris ceux reconduits des semaines précédentes
            'with_target' => WeeklyTarget::effective($ids, $weekStart)->count(),
        ];
    }
}
