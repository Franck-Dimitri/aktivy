<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Company;
use App\Models\User;
use App\Notifications\PlanExpiring;
use App\Support\Plans\PlanPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Page Tarifs et bloc « Mon abonnement » : une seule source (config/plans.php) et quatre états. */
class SubscriptionBlockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_status_follows_the_plan_and_its_end_date()
    {
        $company = Company::factory()->create();
        $cases = [
            ['active', Plan::Starter, null, false],
            ['active', Plan::Pro, null, false],
            ['active', Plan::Pro, 8, false],
            ['expiring', Plan::Pro, 7, false],
            ['expiring', Plan::Pro, 0, false],
            ['trial', Plan::Business, 20, true],
            ['trial', Plan::Business, 1, true],
            ['expired', Plan::Business, -1, true],
            // Tolérance de 3 jours pour un forfait payé, aucune pour un essai
            ['expiring', Plan::Pro, -1, false],
            ['expiring', Plan::Pro, -3, false],
            ['expired', Plan::Pro, -4, false],
        ];

        foreach ($cases as [$status, $plan, $days, $trial]) {
            $company->setPlan($plan, $days === null ? null : today()->addDays($days), trial: $trial);
            $this->assertSame($status, PlanPresenter::status($company->fresh()), "{$plan->value} {$days}");
        }
    }

    public function test_the_trial_period_shows_the_day_and_the_days_left()
    {
        $company = Company::factory()->create(['created_at' => now()->subDays(40)]);
        $company->setPlan(Plan::Business, today()->addDays(18), trial: true);
        $state = PlanPresenter::state($company->fresh());

        $this->assertSame(['day' => 12, 'total' => 30], $state['period']);
        $this->assertSame(18, $state['days_left']);
    }

    public function test_usage_above_starter_after_expiry_suggests_the_fitting_plan()
    {
        $company = Company::factory()->create();
        User::factory()->count(3)->create(['company_id' => $company->id, 'role' => 'field_agent']);
        $company->setPlan(Plan::Business, today()->subDay(), trial: true);

        $this->assertSame(['keys' => ['hostesses'], 'fit' => 'pro'], PlanPresenter::state($company->fresh())['over']);
        $this->assertSame(3, $company->users()->count());
    }

    public function test_the_pricing_page_follows_the_configuration()
    {
        config(['plans.plans.pro.price' => 15000]);

        $this->get('/tarifs')->assertOk()->assertInertia(fn ($page) => $page
            ->component('pricing')
            ->where('pricing.plans.1.price', 15000)
            ->where('pricing.recommended', 'business')
            ->has('pricing.features'));
        $this->assertSame(15000, Plan::Pro->price());
    }

    public function test_only_the_manager_receives_the_subscription_block()
    {
        $company = Company::factory()->create();
        $manager = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin']);
        $supervisor = User::factory()->create(['company_id' => $company->id, 'role' => 'supervisor']);

        $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('subscription.plan.status', 'active'));
        $this->actingAs($supervisor)->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('subscription', null));
    }

    public function test_trial_reminders_go_out_at_seven_three_and_one_days_but_not_thirty()
    {
        foreach ([30 => 0, 7 => 1, 3 => 1, 1 => 1] as $days => $expected) {
            Notification::fake();
            $company = Company::factory()->create();
            $manager = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin']);
            $company->setPlan(Plan::Business, today()->addDays($days), trial: true);

            $this->artisan('subscriptions:reminders');
            Notification::assertSentToTimes($manager, PlanExpiring::class, $expected);
        }
    }
}
