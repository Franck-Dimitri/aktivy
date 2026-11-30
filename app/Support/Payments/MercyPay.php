<?php

namespace App\Support\Payments;

use App\Models\SubscriptionOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Appels à l'API Mercy Pay (https://docs.mercy-pay.com). La clé ne quitte jamais le serveur. */
class MercyPay
{
    public static function configured(): bool
    {
        return (bool) preg_match('/^mp_(sandbox|live)_.+/', (string) config('mercypay.api_key'));
    }

    /** Un nouveau paiement peut-il être créé ? */
    public static function available(): bool
    {
        return config('mercypay.enabled') && self::configured();
    }

    public static function livemode(): bool
    {
        return str_starts_with((string) config('mercypay.api_key'), 'mp_live_');
    }

    /**
     * Page de paiement Mobile Money d'une commande (valable 30 minutes).
     *
     * @return array<string, mixed>
     */
    public function createSession(SubscriptionOrder $order, string $successUrl, string $cancelUrl, ?string $payerName = null): array
    {
        return $this->send(fn (PendingRequest $http) => $http
            // Même commande renvoyée (réseau coupé) : Mercy Pay rend la même session
            ->withHeaders(['Idempotency-Key' => 'motriks-order-'.$order->uuid])
            ->post('checkout_sessions', array_filter([
                'amount' => $order->amount,
                'currency' => $order->currency,
                'description' => $order->plan->label(),
                'payer_name' => $payerName,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'payment_method_types' => ['mobile_money'],
                // Sans allowed_countries : tous les pays Mobile Money ouverts chez Mercy Pay
                'metadata' => ['order' => $order->uuid],
            ])));
    }

    /**
     * @return array<string, mixed>
     */
    public function session(string $id): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('checkout_sessions/'.rawurlencode($id)));
    }

    /**
     * @return array<string, mixed>
     */
    public function payment(string $id): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('payments/'.rawurlencode($id)));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(callable $call): array
    {
        if (! self::configured()) {
            throw new MercyPayException('not_configured');
        }

        try {
            $response = $call(Http::baseUrl(rtrim((string) config('mercypay.base_url'), '/').'/api/v1')
                ->withToken((string) config('mercypay.api_key'))
                ->acceptJson()->asJson()->connectTimeout(5)->timeout(15));
        } catch (ConnectionException) {
            throw new MercyPayException('connection_failed');
        }

        if ($response->failed()) {
            throw new MercyPayException((string) $response->json('error.code', 'unknown'), $response->status(), $response->header('Request-Id') ?: null);
        }

        return (array) $response->json();
    }
}
