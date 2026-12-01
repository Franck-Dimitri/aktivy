<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Payments\SubscriptionQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialPackTest extends TestCase
{
    use RefreshDatabase;

    private function company(Plan $plan, int $packs = 0): Company
    {
        $company = Company::factory()->create();
        $company->setPlan($plan, today()->addMonth(), commercialPacks: $packs);

        return $company->fresh();
    }

    public function test_a_pack_adds_one_commercial_for_1500_a_month(): void
    {
        $company = $this->company(Plan::Pro, 2);

        $this->assertSame(3, $company->planLimits()['commercials']);
        $this->assertSame(Plan::Pro->price() + 3000, $company->monthlyPrice());
        $this->assertSame(2, $company->planLimits()['supervisors']);
    }

    public function test_starter_and_entreprise_refuse_the_pack(): void
    {
        $this->assertSame(0, $this->company(Plan::Starter, 2)->plan_commercial_packs);

        $enterprise = $this->company(Plan::Entreprise, 2);
        $this->assertSame(0, $enterprise->plan_commercial_packs);
        $this->assertNull($enterprise->planLimits()['commercials']);
    }

    public function test_the_admin_sets_the_pack_and_a_renewal_quote_charges_it(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $company = $this->company(Plan::Business);

        $this->actingAs($admin)->put(route('admin.companies.plan.update', $company), [
            'plan' => 'business',
            'ends_on' => today()->addMonth()->toDateString(),
            'commercial_packs' => 1,
        ])->assertSessionHasNoErrors();

        $company->refresh();
        $this->assertSame(1, $company->plan_commercial_packs);
        $this->assertSame(4, $company->fresh()->planLimits()['commercials']);

        $quote = SubscriptionQuote::for($company->fresh(), Plan::Business, 'annual');
        $this->assertSame(1, $quote['commercial_packs']);
        $this->assertContains(['label' => '1 pack commercial, 1 an', 'amount' => 15000], $quote['lines']);

        // Changer de forfait sans toucher aux packs les garde
        $company->fresh()->setPlan(Plan::Pro, today()->addMonth());
        $this->assertSame(1, $company->fresh()->plan_commercial_packs);
    }

    public function test_a_recorded_payment_keeps_the_pack(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $company = $this->company(Plan::Pro);

        $this->actingAs($admin)->post(route('admin.subscriptions.payments.store', $company), [
            'plan' => 'pro',
            'amount' => Plan::Pro->price() + 1500,
            'method' => array_key_first(SubscriptionPayment::METHODS),
            'paid_at' => today()->toDateString(),
            'period_end' => today()->addMonth()->toDateString(),
            'commercial_packs' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('subscription_payments', ['company_id' => $company->id, 'commercial_packs' => 1]);
        $this->assertSame(1, $company->fresh()->plan_commercial_packs);
        $this->assertSame(2, $company->fresh()->planLimits()['commercials']);
    }
}
