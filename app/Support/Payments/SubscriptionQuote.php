<?php

namespace App\Support\Payments;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\SubscriptionOrder;

/** Prix d'une commande, toujours calculé par le serveur. */
class SubscriptionQuote
{
    /**
     * @return array{plan: string, label: string, billing: string, kind: string, extra_packs: int, supervisor_packs: int, commercial_packs: int, lines: list<array{label: string, amount: int}>, credit: int, amount: int, starts_on: string|null, period_end: string|null, refusal: string|null}
     */
    public static function for(Company $company, Plan $plan, string $billing): array
    {
        $kind = ActivateSubscription::kind($company, $plan);
        $factor = $billing === 'annual' ? (int) config('plans.annual_months') : 1;
        // Les packs en cours suivent le forfait ; en changer se fait à part
        $packs = $plan->acceptsPacks() ? $company->activeExtraPacks() : 0;
        $supervisorPacks = $plan->acceptsSupervisorPacks() ? $company->activeSupervisorPacks() : 0;
        $commercialPacks = $plan->acceptsCommercialPacks() ? $company->activeCommercialPacks() : 0;
        $duration = $billing === 'annual' ? '1 an' : '1 mois';

        $lines = [['label' => "{$plan->label()}, {$duration}", 'amount' => $plan->price() * $factor]];
        if ($packs) {
            $lines[] = ['label' => "{$packs} pack".($packs > 1 ? 's' : '')." hôtesses, {$duration}", 'amount' => $packs * Plan::packPrice() * $factor];
        }
        if ($supervisorPacks) {
            $lines[] = ['label' => "{$supervisorPacks} pack".($supervisorPacks > 1 ? 's' : '')." superviseur, {$duration}", 'amount' => $supervisorPacks * Plan::supervisorPackPrice() * $factor];
        }

        if ($commercialPacks) {
            $lines[] = ['label' => "{$commercialPacks} pack".($commercialPacks > 1 ? 's' : '')." commercial, {$duration}", 'amount' => $commercialPacks * Plan::commercialPackPrice() * $factor];
        }

        $credit = $kind === 'upgrade' ? self::unusedValue($company) : 0;

        if ($plan !== Plan::Starter && ($test = self::testPrice($company)) !== null) {
            $lines = [['label' => "{$plan->label()}, {$duration} (prix de test)", 'amount' => $test]];
            $credit = 0;
        }

        $total = array_sum(array_column($lines, 'amount'));
        $period = ActivateSubscription::periodFor($company, new SubscriptionOrder(['plan' => $plan, 'billing' => $billing]));

        $refusal = match (true) {
            $plan === Plan::Starter => 'Motriks Starter est gratuit : il n’y a rien à payer.',
            $kind === 'unlimited' => 'Votre forfait n’a pas de date de fin : écrivez-nous pour le modifier.',
            $company->next_plan !== null => "{$company->next_plan->label()} est déjà payé : il démarre le ".$company->plan_ends_on?->format('d/m/Y').'. Écrivez-nous pour changer.',
            $credit >= $total => 'Le temps restant sur votre forfait dépasse ce prix : écrivez-nous ou choisissez le paiement à l’année.',
            default => null,
        };

        return [
            'plan' => $plan->value,
            'label' => $plan->label(),
            'billing' => $billing,
            'kind' => $kind,
            'extra_packs' => $packs,
            'supervisor_packs' => $supervisorPacks,
            'commercial_packs' => $commercialPacks,
            'lines' => $lines,
            'credit' => $credit,
            'amount' => max(0, $total - $credit),
            'starts_on' => $period ? $period['start']->format('d/m/Y') : null,
            'period_end' => $period ? $period['end']->format('d/m/Y') : null,
            'refusal' => $refusal,
        ];
    }

    /** Prix de test de cette entreprise, s'il y en a un (config mercypay.test_price). */
    private static function testPrice(Company $company): ?int
    {
        [$slug, $amount] = array_pad(explode(':', config('mercypay.test_price'), 2), 2, '');

        return $slug !== '' && $slug === $company->slug && ctype_digit($amount) && (int) $amount > 0 ? (int) $amount : null;
    }

    /** Part non utilisée du dernier paiement de la période en cours (0 si le forfait a été accordé sans paiement). */
    private static function unusedValue(Company $company): int
    {
        $payment = $company->subscriptionPayments()
            ->whereDate('period_end', $company->plan_ends_on->toDateString())
            ->latest('id')->first();
        if (! $payment?->period_start) {
            return 0;
        }

        $days = (int) $payment->period_start->diffInDays($payment->period_end);
        // Période payée d'avance mais pas encore commencée : au plus sa valeur entière
        $left = min($days, (int) today()->diffInDays($payment->period_end, false));

        return $days > 0 && $left > 0 ? intdiv($payment->amount * $left, $days) : 0;
    }
}
