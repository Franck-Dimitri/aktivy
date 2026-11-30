<?php

namespace App\Jobs;

use App\Models\PaymentWebhookEvent;
use App\Models\SubscriptionOrder;
use App\Support\Payments\MercyPay;
use App\Support\Payments\SettleOrder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessMercyPayEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $eventId) {}

    public function handle(SettleOrder $settle, MercyPay $mercyPay): void
    {
        $event = PaymentWebhookEvent::findOrFail($this->eventId);
        if (in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }

        if ($event->livemode !== MercyPay::livemode()) {
            $this->close($event, 'ignored', 'autre environnement que celui de la clé');

            return;
        }

        $data = $event->payload['data'] ?? [];

        match ($event->type) {
            'payment.succeeded' => $this->succeeded($event, $settle, $data['checkout_session'] ?? null, $data['id'] ?? null),
            'checkout_session.completed' => $this->succeeded($event, $settle, $data['id'] ?? null,
                $mercyPay->session((string) ($data['id'] ?? ''))['payment']['id'] ?? null),
            'payment.failed' => $this->failedPayment($event, $data),
            'payment.refunded', 'payment.disputed', 'payment.dispute_closed', 'refund.succeeded', 'refund.failed' => $this->attention($event, $data),
            default => $this->close($event, 'ignored'),
        };
    }

    private function succeeded(PaymentWebhookEvent $event, SettleOrder $settle, ?string $session, ?string $payment): void
    {
        $order = $session ? SubscriptionOrder::where('checkout_session', $session)->first() : null;

        if (! $order || ! $payment) {
            SettleOrder::alert('Paiement '.($payment ?? $session ?? $event->event_id).' reçu sans commande correspondante.');
            $this->close($event, 'ignored', 'commande introuvable');

            return;
        }

        $this->close($event, 'processed', $settle->settle($order, $payment));
    }

    /** Le client peut réessayer dans la même session : la commande reste ouverte. */
    private function failedPayment(PaymentWebhookEvent $event, array $data): void
    {
        SubscriptionOrder::where('checkout_session', $data['checkout_session'] ?? '')
            ->where('status', SubscriptionOrder::PENDING)
            ->update(['failure_code' => mb_substr((string) ($data['failure_code'] ?? 'unspecified_failure'), 0, 60)]);

        $this->close($event, 'processed');
    }

    /** Remboursement ou litige : aucun forfait n'est coupé automatiquement. */
    private function attention(PaymentWebhookEvent $event, array $data): void
    {
        SettleOrder::alert("{$event->type} sur ".($data['payment'] ?? $data['id'] ?? $event->event_id).' : à vérifier.');
        $this->close($event, 'processed');
    }

    private function close(PaymentWebhookEvent $event, string $status, ?string $note = null): void
    {
        $event->update(['status' => $status, 'note' => $note, 'processed_at' => now()]);
    }

    public function failed(?Throwable $e): void
    {
        $event = PaymentWebhookEvent::find($this->eventId);
        $event?->update(['status' => 'failed', 'note' => mb_substr((string) $e?->getMessage(), 0, 255)]);
        SettleOrder::alert('Événement '.($event?->event_id ?? $this->eventId).' non traité.');
    }
}
