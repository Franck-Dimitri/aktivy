<?php

namespace App\Support\Plans;

use App\Enums\Module;
use App\Enums\Plan;
use App\Models\Company;

/**
 * Forfaits mis en forme pour les pages (administration et page Abonnement du gérant).
 */
class PlanPresenter
{
    /**
     * Les quatre forfaits, avec prix, public, limites et points forts.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(): array
    {
        return array_map(fn (Plan $plan) => [
            'key' => $plan->value,
            'label' => $plan->label(),
            'short' => $plan->shortLabel(),
            'price' => $plan->price(),
            'audience' => $plan->audience(),
            'limits' => $plan->limits(),
            'highlights' => $plan->highlights(),
            'summary' => $plan->summary(),
            'accepts_packs' => $plan->acceptsPacks(),
            'accepts_supervisor_packs' => $plan->acceptsSupervisorPacks(),
            'accepts_commercial_packs' => $plan->acceptsCommercialPacks(),
        ], Plan::cases());
    }

    /**
     * Forfait de l'entreprise : celui en vigueur, celui souscrit (s'il a expiré), limites et usage.
     *
     * @return array<string, mixed>
     */
    public static function state(Company $company): array
    {
        $current = $company->currentPlan();
        $subscribed = $company->plan ?? Plan::Starter;
        $endsOn = $company->plan_ends_on;

        return [
            'status' => self::status($company),
            'period' => self::period($company),
            'over' => self::over($company),
            'key' => $current->value,
            'label' => $current->label(),
            'price' => $current->price(),
            'subscribed_key' => $subscribed->value,
            'subscribed_label' => $subscribed->label(),
            'expired' => $subscribed !== Plan::Starter && $company->planExpired(),
            'trial' => $current !== Plan::Starter && (bool) $company->plan_trial,
            'ends_on' => $endsOn?->format('d/m/Y'),
            'ends_on_iso' => $endsOn?->toDateString(),
            'days_left' => $endsOn && ! $company->planExpired() ? max(0, (int) today()->diffInDays($endsOn, false)) : null,
            // Tolérance après l'échéance : dernier jour d'accès
            'grace_until' => $company->inGrace() ? $company->graceEndsOn()->format('d/m/Y') : null,
            // Forfait inférieur déjà payé
            'next' => $company->next_plan ? ['label' => $company->next_plan->label(), 'starts_on' => $endsOn?->format('d/m/Y')] : null,
            'extra_packs' => $company->activeExtraPacks(),
            'supervisor_packs' => $company->activeSupervisorPacks(),
            'commercial_packs' => $company->activeCommercialPacks(),
            'monthly_price' => $company->monthlyPrice(),
            'limits' => $company->planLimits(),
            'usage' => PlanUsage::of($company),
        ];
    }

    /** Une échéance à 7 jours ou moins est annoncée. */
    private const EXPIRING_DAYS = 7;

    /** Les quatre états du bloc Abonnement : tout l'affichage en découle. */
    public static function status(Company $company): string
    {
        $subscribed = $company->plan ?? Plan::Starter;

        return match (true) {
            $subscribed === Plan::Starter => 'active',
            $company->planExpired() => 'expired',
            (bool) $company->plan_trial => 'trial',
            $company->plan_ends_on !== null && today()->diffInDays($company->plan_ends_on, false) <= self::EXPIRING_DAYS => 'expiring',
            default => 'active',
        };
    }

    /**
     * Avancement de la période en cours ; null si son début n'est pas connu (forfait sans paiement enregistré).
     *
     * @return array{day: int, total: int}|null
     */
    private static function period(Company $company): ?array
    {
        $end = $company->plan_ends_on;
        if ($company->currentPlan() === Plan::Starter || $end === null) {
            return null;
        }

        $start = $company->plan_trial
            ? $end->copy()->subDays(Company::trialDays())->max($company->created_at->copy()->startOfDay())
            : $company->subscriptionPayments()->whereDate('period_end', $end->toDateString())->latest('id')->first()?->period_start;
        $total = $start ? (int) $start->diffInDays($end) : 0;

        return $total > 0 && $start->lte(today())
            ? ['day' => max(1, min($total, $total - (int) today()->diffInDays($end, false))), 'total' => $total]
            : null;
    }

    /**
     * Limites dépassées (retour en Starter avec plus d'une hôtesse) et le plus petit forfait qui convient.
     *
     * @return array{keys: list<string>, fit: string}|null
     */
    private static function over(Company $company): ?array
    {
        $usage = PlanUsage::of($company);
        $exceeds = fn (array $limits) => array_keys(array_filter(
            $usage, fn (int $used, string $key) => $limits[$key] !== null && $used > $limits[$key], ARRAY_FILTER_USE_BOTH,
        ));
        $keys = $exceeds($company->planLimits());
        if ($keys === []) {
            return null;
        }

        foreach (Plan::cases() as $plan) {
            if ($exceeds($plan->limits()) === []) {
                return ['keys' => $keys, 'fit' => $plan->value];
            }
        }

        return ['keys' => $keys, 'fit' => Plan::Entreprise->value];
    }

    /**
     * Tout ce qu'il faut pour afficher et comparer les forfaits.
     *
     * @return array<string, mixed>
     */
    public static function pricing(): array
    {
        return [
            'plans' => self::catalog(),
            'packs' => Plan::packCatalog(),
            'features' => self::features(),
            'annual_months' => config('plans.annual_months'),
            'trial_days' => Company::trialDays(),
            'recommended' => config('plans.recommended'),
            'operators' => config('plans.operators'),
            'countries' => config('plans.countries'),
        ];
    }

    /**
     * Lignes du tableau comparatif : quotas, puis fonctions comprises.
     *
     * @return list<array{key: string, label: string, unit: string, values: array<string, int|bool|null>}>
     */
    private static function features(): array
    {
        $limits = [
            'hostesses' => 'Hôtesses', 'sites' => 'Points de vente', 'supervisors' => 'Superviseurs', 'commercials' => 'Commerciaux terrain',
            'events_per_month' => 'Événements par mois', 'packs_per_month' => 'Packs par mois',
            'photos_per_report' => 'Photos par rapport', 'history_days' => 'Historique',
            'pdf_per_month' => 'Documents PDF par mois', 'excel_per_month' => 'Exports Excel par mois',
            'exports_per_month' => 'Exports complets par mois',
        ];
        $row = fn (string $key, string $label, string $unit, callable $value) => [
            'key' => $key, 'label' => $label, 'unit' => $unit,
            'values' => collect(Plan::cases())->mapWithKeys(fn (Plan $p) => [$p->value => $value($p)])->all(),
        ];

        return [
            ...array_map(fn ($key, $label) => $row($key, $label, $key === 'history_days' ? 'days' : 'count', fn (Plan $p) => $p->limits()[$key]), array_keys($limits), $limits),
            ...array_map(fn (Module $m) => $row('module_'.$m->value, $m->label(), 'bool', fn (Plan $p) => in_array($m, $p->modules(), true)), Module::cases()),
        ];
    }
}
