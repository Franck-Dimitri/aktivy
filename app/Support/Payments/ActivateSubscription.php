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
            $rank($plan) > $rank($current) => 'upgrade',
            default => 'downgrade',
        };
    }

    /**
     * Période ouverte par une commande ; null si elle ne peut pas s'appliquer sans décision humaine.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public static function periodFor(Company $company, SubscriptionOrder $order): ?array
    {
        $kind = self::kind($company, $order->plan);

        // Un crédit déduit ne vaut que pour le changement de forfait pour lequel il a été calculé
        if (in_array($kind, ['unlimited', 'downgrade'], true) || (($order->details['credit'] ?? 0) > 0 && $kind !== 'upgrade')) {
            return null;
        }

        // Essai ou renouvellement : les jours restants sont conservés
        $start = in_array($kind, ['trial', 'renewal'], true) ? CarbonImmutable::parse($company->plan_ends_on) : CarbonImmutable::today();

        return ['start' => $start, 'end' => $start->addMonthsNoOverflow($order->months())];
    }
}
