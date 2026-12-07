<?php

namespace App\Support\Payments;

use App\Enums\Plan;
use App\Http\Controllers\Admin\CompanyPlanController;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Notifications\LiveNotification;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Le seul endroit où un paiement devient une facture et un forfait actif, qu'il vienne de Mercy Pay
 * ou d'une saisie de l'administrateur. L'entreprise est verrouillée pendant toute l'opération.
 */
class ActivateSubscription
{
    /**
     * @param  Closure(Company): ?array<string, mixed>  $attributes  appelé sous verrou, sur l'entreprise à jour ; null = ne rien enregistrer
     * @param  Closure(SubscriptionPayment): void|null  $then  dans la même transaction
     */
    public function record(Company $company, Closure $attributes, ?Closure $then = null): ?SubscriptionPayment
    {
        $record = fn () => DB::transaction(function () use ($company, $attributes, $then) {
            DB::table('companies')->where('id', $company->id)->lockForUpdate()->value('id');
            $company->refresh();

            $data = $attributes($company);
            if ($data === null) {
                return null;
            }

            // Forfait inférieur : payé maintenant, actif à la fin du forfait en cours
            $scheduled = $data['scheduled'] ?? false;
            unset($data['scheduled']);

            $payment = SubscriptionPayment::create([
                'company_id' => $company->id,
                'invoice_number' => SubscriptionPayment::nextInvoiceNumber(),
                'currency' => $company->currency ?: 'XAF',
                ...$data,
            ]);

            if ($scheduled) {
                $company->forceFill([
                    'next_plan' => $payment->plan,
                    'next_plan_months' => (int) $payment->period_start->diffInMonths($payment->period_end) ?: 1,
                    'next_extra_packs' => $payment->extra_packs,
                    'next_supervisor_packs' => $payment->supervisor_packs,
                    'next_commercial_packs' => $payment->commercial_packs ?? 0,
                ])->save();
            } else {
                $company->setPlan($payment->plan, $payment->period_end, trial: false, extraPacks: $payment->extra_packs, supervisorPacks: $payment->supervisor_packs, commercialPacks: $payment->commercial_packs ?? 0);
            }

            AuditLog::record('subscription.payment_recorded', $company, new: [
                'invoice' => $payment->invoice_number,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'plan' => $payment->plan->value,
                'extra_packs' => $payment->extra_packs,
                'supervisor_packs' => $payment->supervisor_packs,
                'commercial_packs' => $payment->commercial_packs ?? 0,
                'period_end' => $payment->period_end->toDateString(),
            ]);

            if ($then) {
                $then($payment);
            }

            return $payment;
        });

        // Deux factures numérotées au même instant (deux entreprises) : le numéro est unique en base,
        // le second enregistrement reprend simplement avec le numéro suivant
        for ($attempt = 1; ; $attempt++) {
            try {
                $payment = $record();
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }

        if ($payment) {
            CompanyPlanController::notifyManagers($company, LiveNotification::paymentReceived(
                $payment->invoice_number, $payment->amount, $payment->currency, $payment->period_end?->format('d/m/Y'),
            ));
        }

        return $payment;
    }

    /** Active le forfait déjà payé si celui en cours est terminé. */
    public function applyScheduled(Company $company): bool
    {
        $applied = DB::transaction(function () use ($company) {
            DB::table('companies')->where('id', $company->id)->lockForUpdate()->value('id');
            $company->refresh();

            $over = $company->plan === Plan::Starter || ($company->plan_ends_on !== null && $company->plan_ends_on->lt(today()));
            if ($company->next_plan === null || ! $over) {
                return false;
            }

            // Passage à la date prévue, même si la tâche a un peu de retard
            $recent = $company->plan_ends_on !== null && $company->plan_ends_on->gte(today()->subDays((int) config('plans.grace_days') + 1));
            $start = $recent ? CarbonImmutable::parse($company->plan_ends_on) : CarbonImmutable::today();
            $old = $company->plan;
            $company->setPlan($company->next_plan, $start->addMonthsNoOverflow($company->next_plan_months ?? 1), trial: false,
                extraPacks: $company->next_extra_packs, supervisorPacks: $company->next_supervisor_packs, commercialPacks: $company->next_commercial_packs);
            $company->forceFill(['next_plan' => null, 'next_plan_months' => null, 'next_extra_packs' => 0, 'next_supervisor_packs' => 0, 'next_commercial_packs' => 0])->save();
            AuditLog::record('plan.changed', $company, ['plan' => $old->value], ['plan' => $company->plan->value, 'ends_on' => $company->plan_ends_on->toDateString(), 'scheduled' => true]);

            return true;
        });

        if ($applied) {
            CompanyPlanController::notifyManagers($company, LiveNotification::planChanged($company->plan->label(), $company->plan_ends_on->format('d/m/Y'), false, (int) $company->plan_extra_packs, (int) $company->plan_supervisor_packs, (int) $company->plan_commercial_packs));
        }

        return $applied;
    }

    /**
     * Ce que ce forfait représente pour l'entreprise : new, trial (essai en cours), renewal, upgrade,
     * downgrade, ou unlimited (forfait accordé sans date de fin).
     */
    public static function kind(Company $company, Plan $plan): string
    {
        $current = $company->currentPlan();
        $rank = fn (Plan $p) => array_search($p, Plan::cases(), true);

        return match (true) {
            $current === Plan::Starter => 'new',
            $company->plan_ends_on === null => 'unlimited',
            (bool) $company->plan_trial => 'trial',
            $plan === $current => 'renewal',
            // Période terminée, tolérance en cours : tout forfait peut démarrer
            $company->inGrace() => 'new',
            $rank($plan) > $rank($current) => 'upgrade',
            default => 'downgrade',
        };
    }

    /**
     * Période ouverte par une commande ; null si elle ne peut pas s'appliquer sans décision humaine.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, scheduled: bool}|null
     */
    public static function periodFor(Company $company, SubscriptionOrder $order): ?array
    {
        $kind = self::kind($company, $order->plan);

        // Un crédit déduit ne vaut que pour le changement de forfait pour lequel il a été calculé
        if ($kind === 'unlimited' || $company->next_plan !== null || (($order->details['credit'] ?? 0) > 0 && $kind !== 'upgrade')) {
            return null;
        }

        // Essai ou renouvellement : les jours restants sont conservés
        $start = in_array($kind, ['trial', 'renewal', 'downgrade'], true) ? CarbonImmutable::parse($company->plan_ends_on) : CarbonImmutable::today();

        return ['start' => $start, 'end' => $start->addMonthsNoOverflow($order->months()), 'scheduled' => $kind === 'downgrade'];
    }
}
