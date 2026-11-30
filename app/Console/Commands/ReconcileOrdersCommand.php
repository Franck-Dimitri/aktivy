<?php

namespace App\Console\Commands;

use App\Models\SubscriptionOrder;
use App\Support\Payments\MercyPay;
use App\Support\Payments\MercyPayException;
use App\Support\Payments\SettleOrder;
use Illuminate\Console\Command;

/** Commandes restées en attente (webhook perdu ou en retard) : leur état est relu chez Mercy Pay. */
class ReconcileOrdersCommand extends Command
{
    protected $signature = 'subscriptions:reconcile';

    protected $description = 'Vérifie chez Mercy Pay les commandes d’abonnement en attente';

    public function handle(MercyPay $mercyPay, SettleOrder $settle): int
    {
        if (! MercyPay::configured()) {
            return self::SUCCESS;
        }

        SubscriptionOrder::where('status', SubscriptionOrder::PENDING)
            ->where('livemode', MercyPay::livemode())
            ->where('created_at', '<', now()->subMinutes(10))
            ->where('created_at', '>', now()->subDays(3))
            ->whereNotNull('checkout_session')
            ->orderBy('id')->limit(50)->get()
            ->each(function (SubscriptionOrder $order) use ($mercyPay, $settle) {
                try {
                    $session = $mercyPay->session($order->checkout_session);
                    $payment = $session['payment']['id'] ?? null;

                    if (($session['status'] ?? null) === 'completed' && $payment) {
                        $settle->settle($order, $payment);
                    } elseif (in_array($session['status'] ?? null, ['expired', 'cancelled'], true)) {
                        $order->update(['status' => SubscriptionOrder::EXPIRED]);
                    }
                } catch (MercyPayException $e) {
                    logger()->warning('[paiement] '.$e->getMessage());
                }
            });

        return self::SUCCESS;
    }
}
