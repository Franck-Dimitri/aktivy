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
    public function __construct(private MercyPay $mercyPay, private ActivateSubscription $activate) {}

    /** Résultat : paid, already, pending ou review. */
    public function settle(SubscriptionOrder $order, string $paymentId, bool $force = false): string
    {
        if (in_array($order->status, [SubscriptionOrder::PAID, SubscriptionOrder::RESOLVED], true) && $order->payment_reference === $paymentId) {
            return 'already';
        }

        // Déjà signalée à l'administrateur : pas de seconde alerte pour le même paiement
        if (! $force && $order->status === SubscriptionOrder::REVIEW && $order->payment_reference === $paymentId) {
            return 'review';
        }

        $order->loadMissing('company');

        // Jamais sur la foi du seul webhook
        $remote = $this->mercyPay->payment($paymentId);
        $session = $this->mercyPay->session((string) $order->checkout_session);

        if (($remote['status'] ?? null) !== 'succeeded' || ($session['status'] ?? null) !== 'completed') {
            return 'pending';
        }

        $same = ($remote['id'] ?? null) === $paymentId
            && ($remote['checkout_session'] ?? null) === $order->checkout_session
            // Hors XAF, le paiement porte le montant converti en monnaie locale : seule la session garde le prix demandé
            && (int) ($session['amount'] ?? -1) === $order->amount
            && ($session['currency'] ?? null) === $order->currency
            && (($remote['currency'] ?? null) !== $order->currency || (int) ($remote['amount'] ?? -1) === $order->amount)
            && ($session['livemode'] ?? $order->livemode) === $order->livemode
            && ($remote['livemode'] ?? null) === $order->livemode
            && MercyPay::allows($order->company);

        if (! $same) {
            return $this->review($order, $paymentId, 'le paiement ne correspond pas à la commande');
        }

        $outcome = 'already';
        $this->activate->record(
            $order->company,
            function ($company) use ($order, $paymentId, $remote, &$outcome) {
                // Sous verrou : un autre traitement a pu passer juste avant
                $order->refresh();
                if (in_array($order->status, [SubscriptionOrder::PAID, SubscriptionOrder::RESOLVED], true)) {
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
                    'method' => self::method((string) ($remote['mobile_money_provider'] ?? '')),
                    'plan' => $order->plan,
                    'extra_packs' => $order->extra_packs,
                    'supervisor_packs' => $order->supervisor_packs,
                    'commercial_packs' => $order->commercial_packs,
                    'reference' => $paymentId,
                    'paid_at' => today(),
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                    'scheduled' => $period['scheduled'],
                ];
            },
            function ($payment) use ($order, $paymentId, $remote, &$outcome) {
                $order->update([
                    'status' => SubscriptionOrder::PAID, 'payment_reference' => $paymentId, 'failure_code' => null,
                    'paid_at' => now(), 'subscription_payment_id' => $payment->id,
                    // Montant réellement prélevé, en unités mineures de la monnaie du payeur
                    'details' => [...($order->details ?? []), 'charged' => array_intersect_key($remote, array_flip(['amount', 'currency', 'mobile_money_country', 'mobile_money_provider', 'fee_amount', 'net_amount']))],
                ]);
                $outcome = 'paid';
            },
        );

        if ($outcome === 'paid') {
            self::notifyAdmins(LiveNotification::onlinePayment($order->company, $order->plan->label(), $order->amount));
        }

        return $outcome === 'review'
            ? $this->review($order, $paymentId, 'le forfait ne peut pas être activé automatiquement')
            : $outcome;
    }

    /** Relit la session d'une commande en attente : paie, ferme, ou ne change rien. */
    public function check(SubscriptionOrder $order, bool $force = false): void
    {
        $open = $force ? [SubscriptionOrder::PENDING, SubscriptionOrder::EXPIRED, SubscriptionOrder::REVIEW] : [SubscriptionOrder::PENDING];
        if (! in_array($order->status, $open, true) || ! $order->checkout_session || $order->livemode !== MercyPay::livemode()) {
            return;
        }

        $session = $this->mercyPay->session($order->checkout_session);
        $payment = $session['payment']['id'] ?? null;

        if (($session['status'] ?? null) === 'completed' && $payment) {
            $this->settle($order, $payment, $force);
        } elseif ($order->status === SubscriptionOrder::PENDING && (in_array($session['status'] ?? null, ['expired', 'cancelled'], true)
            // Session abandonnée : Mercy Pay la laisse « created » même après son expiration
            || (($session['status'] ?? null) === 'created' && ! $payment && $order->created_at->lt(now()->subMinutes(45))))) {
            $order->update(['status' => SubscriptionOrder::EXPIRED]);
        }
    }

    private static function method(string $provider): string
    {
        return match (true) {
            str_starts_with($provider, 'MTN_') => 'mtn_momo',
            str_starts_with($provider, 'ORANGE_') => 'orange_money',
            default => 'mobile_money',
        };
    }

    private function review(SubscriptionOrder $order, string $paymentId, string $why): string
    {
        // Une commande déjà payée le reste : seul le second paiement est à traiter
        if (! in_array($order->status, [SubscriptionOrder::PAID, SubscriptionOrder::RESOLVED], true)) {
            $order->update(['status' => SubscriptionOrder::REVIEW, 'payment_reference' => $paymentId]);
        }
        self::alert("Paiement {$paymentId} de {$order->company->name} à vérifier : {$why}.");

        return 'review';
    }

    /** Prévient les super administrateurs : aucun argent ne doit rester sans suite. */
    public static function alert(string $message): void
    {
        logger()->warning('[paiement] '.$message);

        self::notifyAdmins(LiveNotification::paymentAlert($message));
    }

    private static function notifyAdmins(LiveNotification $notification): void
    {
        $admins = User::where('role', Role::SuperAdmin)->where('status', AccountStatus::Active)->get();
        if ($admins->isNotEmpty()) {
            Notify::send($admins, $notification);
        }
    }
}
