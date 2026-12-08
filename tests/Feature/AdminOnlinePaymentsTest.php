<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\PaymentWebhookEvent;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Écran « Paiements en ligne » de l'administration. */
class AdminOnlinePaymentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mercypay.api_key' => 'mp_sandbox_test', 'mercypay.enabled' => true]);
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        Http::preventStrayRequests();
        Notification::fake();
        $this->admin = User::factory()->superAdmin()->create();
    }

    private function order(string $status, array $with = []): SubscriptionOrder
    {
        $company = Company::factory()->create();
        $company->setPlan(Plan::Starter);

        return SubscriptionOrder::create(['company_id' => $company->id, 'plan' => Plan::Pro, 'billing' => 'monthly', 'amount' => 15000,
            'livemode' => false, 'checkout_session' => 'cs_'.uniqid(), 'status' => $status, ...$with]);
    }

    private function paidRemotely(SubscriptionOrder $order): void
    {
        Http::fake([
            '*/checkout_sessions/*' => Http::response(['data' => ['status' => 'completed', 'amount' => 15000, 'currency' => 'XAF', 'livemode' => false, 'payment' => ['id' => 'pay_1']]]),
            '*/payments/pay_1' => Http::response(['data' => ['id' => 'pay_1', 'status' => 'succeeded', 'checkout_session' => $order->checkout_session, 'amount' => 15000, 'currency' => 'XAF', 'livemode' => false, 'mobile_money_provider' => 'ORANGE_CMR']]),
        ]);
    }

    public function test_the_list_shows_orders_and_hides_the_payers_personal_data_in_events()
    {
        $this->order(SubscriptionOrder::PENDING);
        PaymentWebhookEvent::create(['event_id' => 'evt_1', 'type' => 'payment.succeeded', 'livemode' => false, 'payload' => ['data' => ['id' => 'pay_1', 'payer' => ['phone' => '237600000000']]]]);

        $this->actingAs($this->admin)->get('/admin/paiements')->assertOk()->assertInertia(fn ($p) => $p
            ->component('admin/payments/index')->has('orders.data', 1)->where('orders.data.0.can_verify', true));
        $this->get('/admin/paiements?vue=evenements')->assertInertia(fn ($p) => $p->has('events.data', 1)->where('events.data.0.object', 'pay_1'))
            ->assertDontSee('237600000000');
        $this->get('/admin/paiements?statut=paid')->assertInertia(fn ($p) => $p->has('orders.data', 0));
    }

    public function test_only_super_admins_have_access()
    {
        $order = $this->order(SubscriptionOrder::REVIEW);
        $manager = User::factory()->create(['company_id' => $order->company_id, 'role' => 'company_admin']);

        $this->actingAs($manager)->get('/admin/paiements')->assertForbidden();
        $this->post("/admin/paiements/{$order->uuid}/verifier")->assertForbidden();
        $this->post("/admin/paiements/{$order->uuid}/traite", ['note' => 'x'])->assertForbidden();
    }

    public function test_verifying_recovers_a_paid_order_even_after_it_expired_or_needed_review()
    {
        foreach ([SubscriptionOrder::PENDING, SubscriptionOrder::EXPIRED, SubscriptionOrder::REVIEW] as $i => $status) {
            SubscriptionOrder::query()->delete();
            $order = $this->order($status, ['payment_reference' => $status === SubscriptionOrder::REVIEW ? 'pay_1' : null]);
            Http::swap(new Factory);
            $this->paidRemotely($order);

            $this->actingAs($this->admin)->post("/admin/paiements/{$order->uuid}/verifier")->assertSessionHas('success');
            $this->assertSame(SubscriptionOrder::PAID, $order->fresh()->status, $status);
            $this->assertSame($i + 1, SubscriptionPayment::count());
        }

        // Une seconde vérification ne crée rien de plus
        $this->post("/admin/paiements/{$order->uuid}/verifier");
        $this->assertSame(3, SubscriptionPayment::count());
    }

    public function test_verifying_an_unpaid_order_activates_nothing()
    {
        $order = $this->order(SubscriptionOrder::REVIEW);
        Http::fake(['*' => Http::response(['data' => ['status' => 'expired', 'payment' => null]])]);
        $this->actingAs($this->admin)->post("/admin/paiements/{$order->uuid}/verifier");

        $this->assertSame(SubscriptionOrder::REVIEW, $order->fresh()->status, 'reste à traiter');
        $this->assertSame(Plan::Starter, $order->company->fresh()->currentPlan());
    }

    public function test_orders_of_another_environment_are_not_verified()
    {
        $order = $this->order(SubscriptionOrder::PENDING, ['livemode' => true]);
        $this->actingAs($this->admin)->post("/admin/paiements/{$order->uuid}/verifier")->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_a_review_is_closed_with_a_note_and_never_activated_afterwards()
    {
        $order = $this->order(SubscriptionOrder::REVIEW, ['payment_reference' => 'pay_1']);
        $this->actingAs($this->admin)->post("/admin/paiements/{$order->uuid}/traite", ['note' => ''])->assertSessionHasErrors('note');
        $this->post("/admin/paiements/{$order->uuid}/traite", ['note' => 'Remboursé'])->assertSessionHas('success');
        $this->assertSame(['resolved', 'Remboursé'], [$order->fresh()->status, $order->fresh()->details['resolution']['note']]);

        $this->paidRemotely($order);
        $this->post("/admin/paiements/{$order->uuid}/verifier");
        $this->assertSame(0, SubscriptionPayment::count());
        $this->post("/admin/paiements/{$order->uuid}/traite", ['note' => 'encore'])->assertStatus(422);
    }

    public function test_a_failed_event_can_be_replayed_but_not_a_processed_one()
    {
        $failed = PaymentWebhookEvent::create(['event_id' => 'evt_1', 'type' => 'webhook.test', 'livemode' => false, 'payload' => [], 'status' => 'failed']);
        $done = PaymentWebhookEvent::create(['event_id' => 'evt_2', 'type' => 'webhook.test', 'livemode' => false, 'payload' => [], 'status' => 'processed']);

        $this->actingAs($this->admin)->post("/admin/paiements/evenements/{$failed->id}/reprendre")->assertSessionHas('success');
        $this->assertSame('ignored', $failed->fresh()->status);
        $this->post("/admin/paiements/evenements/{$done->id}/reprendre")->assertStatus(422);
    }
}
