<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Models\Company;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Payments\MercyPay;
use App\Support\Payments\SubscriptionQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Récapitulatif, ouverture du paiement et page de retour. */
class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mercypay.api_key' => 'mp_sandbox_test', 'mercypay.enabled' => true]);
        $this->withoutVite();
        Notification::fake();
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Starter);
        $this->manager = User::factory()->create(['company_id' => $this->company->id, 'role' => 'company_admin']);
    }

    private function fakeSession(string $url = 'https://mercy-pay.com/c/cs_1', int $status = 201): void
    {
        Http::fake(['mercy-pay.com/api/v1/checkout_sessions' => Http::response(
            $status < 300 ? ['data' => ['id' => 'cs_1', 'checkout_url' => $url, 'expires_at' => now()->addMinutes(30)->utc()->toIso8601String()]] : ['error' => ['code' => 'server_error']], $status,
        )]);
    }

    private function pay(string $plan = 'pro', string $billing = 'monthly')
    {
        return $this->actingAs($this->manager->fresh())->post('/abonnement/payer', ['plan' => $plan, 'billing' => $billing, 'amount' => 1]);
    }

    private function paidUntil(Plan $plan, int $daysUsed, int $total, int $amount): void
    {
        $start = today()->subDays($daysUsed);
        $this->company->setPlan($plan, $start->copy()->addDays($total));
        SubscriptionPayment::create(['company_id' => $this->company->id, 'invoice_number' => 'FAC-T-1', 'amount' => $amount, 'currency' => 'XAF', 'method' => 'mtn_momo',
            'plan' => $plan, 'paid_at' => $start, 'period_start' => $start, 'period_end' => $start->copy()->addDays($total)]);
    }

    public function test_the_server_sets_the_price_and_sends_the_manager_to_mercy_pay()
    {
        $this->fakeSession();
        $this->pay('pro', 'annual')->assertRedirect('https://mercy-pay.com/c/cs_1');

        $order = SubscriptionOrder::sole();
        // Heure donnée en UTC, gardée à l'heure de l'application
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($order->expires_at), 1);
        $this->assertSame([145000, 'annual', 'pending', 'cs_1', false], [$order->amount, $order->billing, $order->status, $order->checkout_session, $order->livemode]);
        Http::assertSent(fn ($r) => $r['amount'] === 145000);
        // Rien n'est actif avant la confirmation
        $this->assertSame(Plan::Starter, $this->company->fresh()->currentPlan());
    }

    public function test_a_test_price_only_applies_to_the_chosen_company()
    {
        config(['mercypay.test_price' => 'ekotto-distribution:105']);
        $this->assertSame(14500, SubscriptionQuote::for($this->company, Plan::Pro, 'monthly')['amount']);

        $this->company->forceFill(['slug' => 'ekotto-distribution'])->save();
        $this->assertSame(105, SubscriptionQuote::for($this->company, Plan::Pro, 'monthly')['amount']);
        $this->assertNotNull(SubscriptionQuote::for($this->company, Plan::Starter, 'monthly')['refusal']);

        foreach (['', 'ekotto-distribution', 'ekotto-distribution:0', 'ekotto-distribution:abc', ':105'] as $bad) {
            config(['mercypay.test_price' => $bad]);
            $this->assertSame(14500, SubscriptionQuote::for($this->company, Plan::Pro, 'monthly')['amount'], $bad);
        }
    }

    public function test_paying_twice_reuses_the_open_order()
    {
        $this->fakeSession();
        $this->pay();
        $this->pay()->assertRedirect('https://mercy-pay.com/c/cs_1');
        $this->assertSame(1, SubscriptionOrder::count());
        Http::assertSentCount(1);
    }

    public function test_an_upgrade_deducts_the_unused_time()
    {
        $this->paidUntil(Plan::Pro, 15, 30, 14500);
        $quote = SubscriptionQuote::for($this->company->fresh(), Plan::Business, 'monthly');
        $this->assertSame(['upgrade', 7250, 40750, null], [$quote['kind'], $quote['credit'], $quote['amount'], $quote['refusal']]);
    }

    public function test_refused_orders_never_reach_mercy_pay()
    {
        Http::fake();
        $this->pay('starter')->assertSessionHas('error');

        $this->paidUntilAnnualPro();
        $this->pay('business')->assertSessionHas('error');

        $this->company->setPlan(Plan::Pro, null);
        $this->pay('business')->assertSessionHas('error');

        $this->assertSame(0, SubscriptionOrder::count());
        Http::assertNothingSent();
    }

    private function paidUntilAnnualPro(): void
    {
        SubscriptionPayment::query()->delete();
        $this->paidUntil(Plan::Pro, 5, 365, 145000);
    }

    public function test_an_api_failure_or_a_foreign_address_is_reported_and_nothing_is_open()
    {
        $this->fakeSession(status: 500);
        $this->pay()->assertSessionHas('error');

        Http::swap(new Factory);
        $this->fakeSession('https://mercy-pay.com.pirate.test/c/1');
        $this->pay()->assertSessionHas('error');

        $this->assertSame(['failed'], SubscriptionOrder::pluck('status')->unique()->all());
    }

    public function test_only_the_manager_pays_and_never_through_an_impersonation()
    {
        Http::fake();
        foreach (['supervisor', 'accountant', 'field_agent'] as $role) {
            $user = User::factory()->create(['company_id' => $this->company->id, 'role' => $role]);
            $this->actingAs($user)->post('/abonnement/payer', ['plan' => 'pro', 'billing' => 'monthly'])->assertForbidden();
        }

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($this->manager)->withSession([ImpersonationController::SESSION_KEY => $admin->id])
            ->post('/abonnement/payer', ['plan' => 'pro', 'billing' => 'monthly'])->assertForbidden();
        $this->assertSame(0, SubscriptionOrder::count());
    }

    public function test_a_sandbox_key_in_production_only_serves_the_test_company()
    {
        $this->app['env'] = 'production';
        $this->assertFalse(MercyPay::available($this->company));

        $this->company->slug = 'ekotto-distribution';
        $this->assertTrue(MercyPay::available($this->company));

        // Clé réelle : toutes les entreprises
        $this->company->slug = 'autre';
        config(['mercypay.api_key' => 'mp_live_test']);
        $this->assertTrue(MercyPay::available($this->company));
        $this->app['env'] = 'testing';
    }

    public function test_another_company_cannot_see_or_verify_an_order()
    {
        $this->fakeSession();
        $this->pay();
        $order = SubscriptionOrder::sole();
        $other = User::factory()->create(['company_id' => Company::factory()->create()->id, 'role' => 'company_admin']);

        $this->actingAs($other)->get("/abonnement/paiement/{$order->uuid}")->assertNotFound();
        $this->actingAs($other)->post("/abonnement/paiement/{$order->uuid}/verifier")->assertNotFound();
    }

    public function test_the_return_page_activates_nothing_until_the_payment_is_verified()
    {
        $this->fakeSession();
        $this->pay();
        $order = SubscriptionOrder::sole();

        $this->get("/abonnement/paiement/{$order->uuid}")->assertOk()->assertInertia(fn ($p) => $p->where('order.status', 'pending'));
        $this->assertSame(Plan::Starter, $this->company->fresh()->currentPlan());

        Http::fake([
            'mercy-pay.com/api/v1/checkout_sessions/cs_1' => Http::response(['data' => ['id' => 'cs_1', 'status' => 'completed', 'amount' => 14500, 'currency' => 'XAF', 'livemode' => false, 'payment' => ['id' => 'pay_1']]]),
            'mercy-pay.com/api/v1/payments/pay_1' => Http::response(['data' => ['id' => 'pay_1', 'status' => 'succeeded', 'checkout_session' => 'cs_1', 'amount' => 14500, 'currency' => 'XAF', 'livemode' => false, 'mobile_money_provider' => 'ORANGE_CMR']]),
        ]);
        $this->post("/abonnement/paiement/{$order->uuid}/verifier")->assertRedirect();
        $this->get("/abonnement/paiement/{$order->uuid}")->assertInertia(fn ($p) => $p->where('order.status', 'paid')->whereNot('order.invoice', null));
        $this->assertSame(Plan::Pro, $this->company->fresh()->currentPlan());
    }

    public function test_the_buttons_stay_on_whatsapp_while_payments_are_closed()
    {
        config(['mercypay.enabled' => false]);
        $this->actingAs($this->manager)->get('/abonnement/payer?forfait=pro')->assertOk()->assertInertia(fn ($p) => $p->where('available', false));
        $this->get('/dashboard')->assertInertia(fn ($p) => $p->where('subscription.payable', false));
        $this->pay()->assertSessionHas('error');
        $this->assertSame(0, SubscriptionOrder::count());
    }
}
