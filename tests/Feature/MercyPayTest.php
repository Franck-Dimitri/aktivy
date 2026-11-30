<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\PaymentWebhookEvent;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Payments\MercyPay;
use App\Support\Payments\MercyPayException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Webhook Mercy Pay, vérification du paiement et activation du forfait. Aucun appel réel. */
class MercyPayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mercypay.api_key' => 'mp_sandbox_test', 'mercypay.webhook_secret' => self::SECRET, 'mercypay.enabled' => true]);
        Http::preventStrayRequests();
        Notification::fake();
    }

    private function order(?Company $company = null, array $with = []): SubscriptionOrder
    {
        if (! $company) {
            $company = Company::factory()->create();
            $company->setPlan(Plan::Starter);
        }
        User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin']);

        return SubscriptionOrder::create([
            'company_id' => $company->id, 'plan' => Plan::Pro, 'billing' => 'monthly', 'amount' => 14500,
            'currency' => 'XAF', 'livemode' => false, 'checkout_session' => 'cs_1', ...$with,
        ]);
    }

    private function remote(array $with = [], array $session = []): void
    {
        Http::fake(['mercy-pay.com/api/v1/checkout_sessions/cs_1' => Http::response(['data' => [
            'id' => 'cs_1', 'status' => 'completed', 'amount' => 14500, 'currency' => 'XAF', 'livemode' => false,
            'payment' => ['id' => 'pay_1'], ...$session,
        ]]), 'mercy-pay.com/api/v1/payments/pay_1' => Http::response(['data' => [
            'id' => 'pay_1', 'status' => 'succeeded', 'checkout_session' => 'cs_1', 'amount' => 14500, 'currency' => 'XAF',
            'livemode' => false, 'mobile_money_provider' => 'MTN_MOMO_CMR', ...$with,
        ]])]);
    }

    private function event(string $type = 'payment.succeeded', array $data = [], string $id = 'evt_1', bool $live = false): array
    {
        return ['id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => $live, 'data' => ['id' => 'pay_1', 'checkout_session' => 'cs_1', ...$data]];
    }

    private function hook(array $event, ?string $secret = null, ?int $time = null, string $prefix = ''): TestResponse
    {
        $body = json_encode($event);
        $time ??= now()->timestamp;
        $signature = hash_hmac('sha256', "{$time}.{$body}", $secret ?? self::SECRET);

        return $this->call('POST', '/webhooks/mercy-pay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_MERCYPAY_SIGNATURE' => "t={$time},{$prefix}v1={$signature}",
        ], $body);
    }

    public function test_forged_old_or_unsigned_webhooks_are_refused()
    {
        $this->order();
        $this->hook($this->event(), 'whsec_autre')->assertStatus(400);
        $this->hook($this->event(), null, now()->subMinutes(6)->timestamp)->assertStatus(400);
        $this->postJson('/webhooks/mercy-pay', $this->event())->assertStatus(400);
        $this->assertSame(0, PaymentWebhookEvent::count());

        config(['mercypay.webhook_secret' => '...']);
        $this->hook($this->event())->assertStatus(503);
        $this->assertSame(0, SubscriptionPayment::count());
    }

    public function test_one_valid_signature_is_enough_during_a_secret_rotation()
    {
        $this->hook($this->event('webhook.test'), prefix: 'v1='.str_repeat('a', 64).',')->assertOk();
        $this->assertSame('ignored', PaymentWebhookEvent::sole()->status);
    }

    public function test_a_confirmed_payment_activates_the_plan_with_one_invoice()
    {
        $order = $this->order();
        $this->remote();
        $this->hook($this->event())->assertOk();

        $company = $order->company->fresh();
        $payment = SubscriptionPayment::sole();
        $this->assertSame(Plan::Pro, $company->currentPlan());
        $this->assertFalse($company->plan_trial);
        $this->assertSame(today()->addMonthNoOverflow()->toDateString(), $company->plan_ends_on->toDateString());
        $this->assertSame([14500, 'mtn_momo', 'pay_1'], [$payment->amount, $payment->method, $payment->reference]);
        $this->assertSame(SubscriptionOrder::PAID, $order->fresh()->status);

        // Même événement, puis l'autre événement du même paiement : rien de plus
        $this->hook($this->event())->assertOk();
        $this->hook($this->event(id: 'evt_2'))->assertOk();
        $this->assertSame(1, SubscriptionPayment::count());
    }

    public function test_a_payment_that_does_not_match_is_never_activated()
    {
        $admin = User::factory()->superAdmin()->create();
        foreach ([[['amount' => 100], []], [['checkout_session' => 'cs_autre'], []], [['livemode' => true], []], [[], ['amount' => 100]], [['currency' => 'CDF'], ['currency' => 'CDF']]] as $i => $wrong) {
            SubscriptionOrder::query()->delete();
            $order = $this->order();
            Http::swap(new Factory);
            $this->remote(...$wrong);
            $this->hook($this->event(id: "evt_{$i}"))->assertOk();

            $this->assertSame(SubscriptionOrder::REVIEW, $order->fresh()->status, json_encode($wrong));
            $this->assertSame(Plan::Starter, $order->company->fresh()->currentPlan());
        }
        $this->assertSame(0, SubscriptionPayment::count());
        Notification::assertSentTo($admin, LiveNotification::class);
    }

    public function test_a_payment_converted_to_another_currency_is_accepted_at_the_price_asked()
    {
        $order = $this->order();
        $this->remote(['amount' => 6543210, 'currency' => 'CDF', 'mobile_money_country' => 'COD', 'mobile_money_provider' => 'VODACOM_MPESA_COD']);
        $this->hook($this->event())->assertOk();

        $payment = SubscriptionPayment::sole();
        $this->assertSame([14500, 'XAF', 'mobile_money'], [$payment->amount, $payment->currency, $payment->method]);
        $this->assertSame('CDF', $order->fresh()->details['charged']['currency']);
    }

    public function test_real_payment_events_carry_our_metadata_instead_of_the_session()
    {
        $order = $this->order();
        $data = ['checkout_session' => null, 'metadata' => ['order' => $order->uuid]];
        $this->hook($this->event('payment.failed', [...$data, 'failure_code' => 'payment_not_approved']))->assertOk();
        $this->assertSame('payment_not_approved', $order->fresh()->failure_code);

        $this->remote();
        $this->hook($this->event('payment.succeeded', $data, 'evt_2'))->assertOk();
        $this->assertSame(SubscriptionOrder::PAID, $order->fresh()->status);

        $this->hook($this->event('payment.succeeded', ['checkout_session' => null, 'metadata' => ['order' => "x' or 1=1"]], 'evt_3'))->assertOk();
        $this->assertSame(1, SubscriptionPayment::count());
    }

    public function test_the_webhook_alone_is_not_trusted()
    {
        $order = $this->order();
        $this->remote(['status' => 'processing']);
        $this->hook($this->event())->assertOk();

        $this->assertSame(SubscriptionOrder::PENDING, $order->fresh()->status);
        $this->assertSame(0, SubscriptionPayment::count());
    }

    public function test_events_of_the_other_environment_are_ignored()
    {
        $this->order();
        $this->hook($this->event(live: true))->assertOk();
        $this->assertSame('ignored', PaymentWebhookEvent::sole()->status);
        Http::assertNothingSent();
    }

    public function test_remaining_days_are_kept_on_renewal_and_during_the_trial()
    {
        foreach ([[Plan::Pro, false], [Plan::Business, true]] as $i => [$plan, $trial]) {
            SubscriptionOrder::query()->delete();
            $company = Company::factory()->create();
            $company->setPlan($plan, today()->addDays(10), trial: $trial);
            $this->order($company);
            $this->remote();
            $this->hook($this->event(id: "evt_{$i}"))->assertOk();

            $this->assertSame(today()->addDays(10)->addMonthNoOverflow()->toDateString(), $company->fresh()->plan_ends_on->toDateString());
            $this->assertSame(Plan::Pro, $company->fresh()->currentPlan());
        }
    }

    public function test_an_unlimited_plan_is_left_for_a_human()
    {
        foreach ([null] as $i => $endsOn) {
            SubscriptionOrder::query()->delete();
            $company = Company::factory()->create();
            $company->setPlan(Plan::Business, $endsOn);
            $order = $this->order($company);
            $this->remote();
            $this->hook($this->event(id: "evt_{$i}"))->assertOk();

            $this->assertSame(SubscriptionOrder::REVIEW, $order->fresh()->status);
            $this->assertSame(Plan::Business, $company->fresh()->currentPlan());
        }
        $this->assertSame(0, SubscriptionPayment::count());
    }

    public function test_a_failure_keeps_the_order_open_and_a_refund_does_not_cut_the_plan()
    {
        $admin = User::factory()->superAdmin()->create();
        $order = $this->order();
        $this->hook($this->event('payment.failed', ['failure_code' => 'insufficient_balance']))->assertOk();
        $this->assertSame([SubscriptionOrder::PENDING, 'insufficient_balance'], [$order->fresh()->status, $order->fresh()->failure_code]);

        $this->remote();
        $this->hook($this->event(id: 'evt_2'))->assertOk();
        $this->hook($this->event('payment.refunded', id: 'evt_3'))->assertOk();
        $this->assertSame(Plan::Pro, $order->company->fresh()->currentPlan());
        Notification::assertSentTo($admin, LiveNotification::class);
    }

    public function test_reconciliation_recovers_a_lost_webhook_and_closes_expired_sessions()
    {
        $paid = $this->order();
        $expired = $this->order(with: ['checkout_session' => 'cs_2']);
        SubscriptionOrder::query()->update(['created_at' => now()->subMinutes(45)]);
        $this->remote();
        Http::fake([
            'mercy-pay.com/api/v1/checkout_sessions/cs_2' => Http::response(['data' => ['status' => 'expired', 'payment' => null]]),
        ]);

        $this->artisan('subscriptions:reconcile')->assertSuccessful();
        $this->assertSame(SubscriptionOrder::PAID, $paid->fresh()->status);
        $this->assertSame(SubscriptionOrder::EXPIRED, $expired->fresh()->status);
    }

    public function test_an_abandoned_session_left_open_is_closed_after_its_expiry()
    {
        $order = $this->order();
        Http::fake(['mercy-pay.com/*' => Http::response(['data' => ['status' => 'created', 'payment' => null]])]);

        foreach ([20 => SubscriptionOrder::PENDING, 50 => SubscriptionOrder::EXPIRED] as $minutes => $status) {
            SubscriptionOrder::query()->update(['created_at' => now()->subMinutes($minutes)]);
            $this->artisan('subscriptions:reconcile');
            $this->assertSame($status, $order->fresh()->status);
        }
    }

    public function test_the_client_offers_mobile_money_in_every_open_country_and_reports_errors_without_the_key()
    {
        $order = $this->order();
        Http::fake(['mercy-pay.com/api/v1/checkout_sessions' => Http::sequence()
            ->push(['data' => ['id' => 'cs_9', 'checkout_url' => 'https://mercy-pay.com/c/cs_9']], 201)
            ->push(['error' => ['code' => 'validation_failed']], 422)]);

        $this->assertSame('cs_9', (new MercyPay)->createSession($order, 'https://motriks.com/ok', 'https://motriks.com/non')['id']);
        Http::assertSent(fn ($r) => $r['payment_method_types'] === ['mobile_money'] && ! isset($r['allowed_countries'])
            && $r['amount'] === 14500 && $r['metadata']['order'] === $order->uuid && $r->hasHeader('Idempotency-Key') && $r->hasHeader('Authorization', 'Bearer mp_sandbox_test'));

        try {
            (new MercyPay)->createSession($order, 'https://motriks.com/ok', 'https://motriks.com/non');
            $this->fail('Une erreur était attendue.');
        } catch (MercyPayException $e) {
            $this->assertSame('validation_failed', $e->errorCode);
            $this->assertStringNotContainsString('mp_sandbox', $e->getMessage());
        }
    }
}
