<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Notifications\PlanExpiring;
use App\Support\Payments\SettleOrder;
use App\Support\Payments\SubscriptionQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Tolérance, renouvellement en retard, forfait inférieur programmé, notifications. */
class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mercypay.api_key' => 'mp_sandbox_test', 'mercypay.enabled' => true]);
        Notification::fake();
        $this->company = Company::factory()->create();
        $this->manager = User::factory()->create(['company_id' => $this->company->id, 'role' => 'company_admin']);
    }

    private function pay(Plan $plan, int $amount, string $id = '1'): string
    {
        $order = SubscriptionOrder::create(['company_id' => $this->company->id, 'plan' => $plan, 'billing' => 'monthly', 'amount' => $amount,
            'livemode' => false, 'checkout_session' => "cs_{$id}"]);
        Http::fake([
            "mercy-pay.com/api/v1/checkout_sessions/cs_{$id}" => Http::response(['data' => ['status' => 'completed', 'amount' => $amount, 'currency' => 'XAF', 'livemode' => false]]),
            "mercy-pay.com/api/v1/payments/pay_{$id}" => Http::response(['data' => ['id' => "pay_{$id}", 'status' => 'succeeded', 'checkout_session' => "cs_{$id}", 'amount' => $amount, 'currency' => 'XAF', 'livemode' => false, 'mobile_money_provider' => 'MTN_MOMO_CMR']]),
        ]);

        return app(SettleOrder::class)->settle($order->fresh(), "pay_{$id}");
    }

    public function test_a_late_renewal_continues_from_the_due_date()
    {
        $this->company->setPlan(Plan::Pro, today()->subDays(2));
        $this->assertTrue($this->company->inGrace());
        $this->assertSame('paid', $this->pay(Plan::Pro, 14500));
        $this->assertSame(today()->subDays(2)->addMonthNoOverflow()->toDateString(), $this->company->fresh()->plan_ends_on->toDateString());
    }

    public function test_any_plan_can_start_today_during_the_grace_period()
    {
        $this->company->setPlan(Plan::Business, today()->subDay());
        $quote = SubscriptionQuote::for($this->company->fresh(), Plan::Pro, 'monthly');
        $this->assertSame(['new', 0, null, today()->format('d/m/Y')], [$quote['kind'], $quote['credit'], $quote['refusal'], $quote['starts_on']]);
    }

    public function test_a_trial_has_no_grace_period()
    {
        $this->company->setPlan(Plan::Business, today()->subDay(), trial: true);
        $this->assertFalse($this->company->inGrace());
        $this->assertSame(Plan::Starter, $this->company->currentPlan());
    }

    public function test_a_lower_plan_is_paid_now_and_starts_at_the_end_of_the_current_one()
    {
        $this->company->setPlan(Plan::Business, today()->addDays(10));
        $end = today()->addDays(10);
        $this->assertSame('paid', $this->pay(Plan::Pro, 14500));

        $company = $this->company->fresh();
        $this->assertSame([Plan::Business, Plan::Pro], [$company->currentPlan(), $company->next_plan]);
        $this->assertSame($end->toDateString(), $company->plan_ends_on->toDateString());
        $this->assertSame($end->toDateString(), SubscriptionPayment::sole()->period_start->toDateString());

        // Déjà payé : pas de second achat, ni de second paiement activé
        $this->assertNotNull(SubscriptionQuote::for($company, Plan::Business, 'monthly')['refusal']);
        $this->assertSame('review', $this->pay(Plan::Business, 48000, '2'));

        $this->artisan('subscriptions:apply-scheduled');
        $this->assertSame(Plan::Business, $this->company->fresh()->plan, 'pas avant la date');

        $this->travel(11)->days();
        $this->artisan('subscriptions:apply-scheduled');
        $this->artisan('subscriptions:apply-scheduled');
        $company = $this->company->fresh();
        $this->assertSame([Plan::Pro, null], [$company->currentPlan(), $company->next_plan]);
        $this->assertSame($end->copy()->addMonthNoOverflow()->toDateString(), $company->plan_ends_on->toDateString());
    }

    public function test_an_annual_lower_plan_keeps_its_twelve_months()
    {
        $this->company->setPlan(Plan::Business, today()->addDays(10));
        SubscriptionOrder::creating(fn ($o) => $o->billing = 'annual');
        $this->pay(Plan::Pro, 145000);
        SubscriptionOrder::flushEventListeners();
        $this->assertSame(12, $this->company->fresh()->next_plan_months);
    }

    public function test_reminders_follow_the_grace_period_and_stop_when_the_next_plan_is_paid()
    {
        foreach ([[-1, 'échéance dépassée'], [-4, 'terminé']] as [$days, $title]) {
            Notification::fake();
            $this->company->setPlan(Plan::Pro, today()->addDays($days));
            $this->artisan('subscriptions:reminders');
            Notification::assertSentTo($this->manager, PlanExpiring::class, fn ($n) => str_contains($n->title(), $title));
        }

        Notification::fake();
        $this->company->setPlan(Plan::Pro, today()->addDays(3));
        $this->company->forceFill(['next_plan' => Plan::Pro, 'next_plan_months' => 1])->save();
        $this->artisan('subscriptions:reminders');
        Notification::assertNothingSent();
    }

    public function test_the_manager_gets_an_email_and_the_admins_are_told()
    {
        $admin = User::factory()->superAdmin()->create();
        $this->company->setPlan(Plan::Starter);
        $this->pay(Plan::Pro, 14500);

        Notification::assertSentTo($this->manager, LiveNotification::class, fn ($n, $channels) => $n->type === 'payment_received' && in_array('mail', $channels, true));
        Notification::assertSentTo($admin, LiveNotification::class, fn ($n) => $n->type === 'online_payment');
    }
}
