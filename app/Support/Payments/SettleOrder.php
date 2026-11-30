<?php

namespace App\Support\Payments;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;

/**
 * Relit un paiement chez Mercy Pay et, si tout correspond à la commande, active le forfait.
 * Peut être appelé plusieurs fois pour la même commande (webhook en double, vérification périodique).
 */
class SettleOrder
{
    private const METHODS = ['MTN_MOMO_CMR' => 'mtn_momo', 'ORANGE_CMR' => 'orange_money'];

    public function __construct(private MercyPay $mercyPay, private ActivateSubscription $activate) {}

    /** Résultat : paid, already, pending ou review. */
    public function settle(SubscriptionOrder $order, string $paymentId): string
    {
        if ($order->status === SubscriptionOrder::PAID && $order->payment_reference === $paymentId) {
            return 'already';
        }

        // Déjà signalée à l'administrateur : pas de seconde alerte pour le même paiement
        if ($order->status === SubscriptionOrder::REVIEW && $order->payment_reference === $paymentId) {
            return 'review';
        }

        $order->loadMissing('company');

        // Jamais sur la foi du seul webhook
        $remote = $this->mercyPay->payment($paymentId);

        if (($remote['status'] ?? null) !== 'succeeded') {
            return 'pending';
        }

        $same = ($remote['id'] ?? null) === $paymentId
            && ($remote['checkout_session'] ?? null) === $order->checkout_session
            && (int) ($remote['amount'] ?? -1) === $order->amount
            && ($remote['currency'] ?? null) === $order->currency
            && ($remote['livemode'] ?? null) === $order->livemode;

        if (! $same) {
            return $this->review($order, $paymentId, 'le paiement ne correspond pas à la commande');
        }

        $outcome = 'already';
        $this->activate->record(
            $order->company,
            function ($company) use ($order, $paymentId, $remote, &$outcome) {
                // Sous verrou : un autre traitement a pu passer juste avant
                $order->refresh();
                if ($order->status === SubscriptionOrder::PAID) {
                    $outcome = $order->payment_reference === $paymentId ? 'already' : 'review';

                    return null;
                }

                $period = ActivateSubscription::periodFor($company, $order);
                if ($period === null) {
                    $outcome = 'review';

                    return null;
                }

                return [
                    'amount' => $order->amount,
                    'currency' => $order->currency,
                    'method' => self::METHODS[$remote['mobile_money_provider'] ?? ''] ?? 'autre',
                    'plan' => $order->plan,
                    'extra_packs' => $order->extra_packs,
                    'supervisor_packs' => $order->supervisor_packs,
                    'reference' => $paymentId,
                    'paid_at' => today(),
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                ];
            },
            function ($payment) use ($order, $paymentId, &$outcome) {
                $order->update([
                    'status' => SubscriptionOrder::PAID, 'payment_reference' => $paymentId, 'failure_code' => null,
                    'paid_at' => now(), 'subscription_payment_id' => $payment->id,
                ]);
                $outcome = 'paid';
            },
        );

        return $outcome === 'review'
            ? $this->review($order, $paymentId, 'le forfait ne peut pas être activé automatiquement')
            : $outcome;
    }

    private function review(SubscriptionOrder $order, string $paymentId, string $why): string
    {
        // Une commande déjà payée le reste : seul le second paiement est à traiter
        if ($order->status !== SubscriptionOrder::PAID) {
            $order->update(['status' => SubscriptionOrder::REVIEW, 'payment_reference' => $paymentId]);
        }
        self::alert("Paiement {$paymentId} de {$order->company->name} à vérifier : {$why}.");

        return 'review';
    }

    /** Prévient les super administrateurs : aucun argent ne doit rester sans suite. */
    public static function alert(string $message): void
    {
        logger()->warning('[paiement] '.$message);

        $admins = User::where('role', Role::SuperAdmin)->where('status', AccountStatus::Active)->get();
        if ($admins->isNotEmpty()) {
            Notify::send($admins, LiveNotification::paymentAlert($message));
        }
    }
}
