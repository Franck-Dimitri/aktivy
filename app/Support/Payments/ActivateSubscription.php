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

            $payment = SubscriptionPayment::create([
                'company_id' => $company->id,
                'invoice_number' => SubscriptionPayment::nextInvoiceNumber(),
                'currency' => $company->currency ?: 'XAF',
                ...$data,
            ]);

            $company->setPlan($payment->plan, $payment->period_end, trial: false, extraPacks: $payment->extra_packs, supervisorPacks: $payment->supervisor_packs);

            AuditLog::record('subscription.payment_recorded', $company, new: [
                'invoice' => $payment->invoice_number,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'plan' => $payment->plan->value,
                'extra_packs' => $payment->extra_packs,
                'supervisor_packs' => $payment->supervisor_packs,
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

    /**
     * Période ouverte par une commande payée ; null si elle ne peut pas s'appliquer sans décision humaine.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public static function periodFor(Company $company, SubscriptionOrder $order): ?array
    {
        $today = CarbonImmutable::today();
        $current = $company->currentPlan();
        $rank = fn (Plan $plan) => array_search($plan, Plan::cases(), true);
        $start = $today;

        if ($current !== Plan::Starter) {
            // Forfait accordé sans date de fin : un paiement ne doit pas lui en donner une
            if ($company->plan_ends_on === null) {
                return null;
            }

            $endsOn = CarbonImmutable::parse($company->plan_ends_on);

            if ($company->plan_trial || $order->plan === $current) {
                // Essai ou renouvellement : les jours restants sont conservés
                $start = $endsOn;
            } elseif ($rank($order->plan) < $rank($current)) {
                // Forfait inférieur en cours de période : il prendrait effet trop tôt
                return null;
            }
        }

        return ['start' => $start, 'end' => $start->addMonthsNoOverflow($order->months())];
    }
}
