<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Enums\Plan;
use App\Models\ActionPlan;
use App\Models\Company;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use App\Notifications\LiveNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Commercial : réassort des magasins de son portefeuille, plan d'action hebdomadaire. */
class CommercialStockAndPlanTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    private User $commercial;

    private User $hostess;

    private Site $site;

    private Site $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        Notification::fake();
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Business);
        $this->manager = $this->member('company_admin');
        $this->commercial = $this->member('commercial');
        $this->hostess = $this->member('field_agent');
        $this->site = $this->site('Supermarché A');
        $this->other = $this->site('Hors portefeuille');
        $this->assign($this->commercial, $this->site);
        $this->assign($this->hostess, $this->site);
    }

    private function member(string $role): User
    {
        return User::factory()->create(['company_id' => $this->company->id, 'role' => $role]);
    }

    private function site(string $name): Site
    {
        return $this->company->sites()->create(['name' => $name, 'type' => 'supermarche', 'city' => 'Douala', 'created_by' => $this->manager->id]);
    }

    private function assign(User $user, Site $site): void
    {
        $this->company->affectations()->create(['user_id' => $user->id, 'site_id' => $site->id, 'status' => AffectationStatus::Active, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDays(5)->toDateString()]);
    }

    private function stock(Site $site, int $quantity = 10): SiteProduct
    {
        $product = $this->company->products()->create(['name' => 'Savon '.$site->id, 'unit' => 'pièce', 'price' => 500, 'is_active' => true, 'created_by' => $this->manager->id]);

        return SiteProduct::create(['company_id' => $this->company->id, 'site_id' => $site->id, 'product_id' => $product->id, 'current_stock' => $quantity, 'alert_threshold' => 20, 'critical_threshold' => 5]);
    }

    public function test_the_commercial_sees_the_stock_of_the_portfolio_only()
    {
        $this->stock($this->site, 3);
        $this->stock($this->other);

        $this->actingAs($this->commercial)->get('/commercial/stock')->assertOk()->assertInertia(fn ($p) => $p
            ->component('commercial/stock')
            ->has('sites', 1)
            ->where('sites.0.name', 'Supermarché A')
            ->where('sites.0.products.0.stock', 3)
            ->where('sites.0.products.0.status', 'critical'));
    }

    public function test_the_commercial_restocks_a_portfolio_store_and_the_hostesses_are_told()
    {
        $inventory = $this->stock($this->site, 4);

        $this->actingAs($this->commercial)->post("/commercial/stock/{$inventory->uuid}/reassort", ['quantity' => 24])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame(28, $inventory->fresh()->current_stock);
        Notification::assertSentTo($this->hostess, LiveNotification::class, fn ($n) => $n->type === 'restocked');
    }

    public function test_the_commercial_can_not_restock_outside_the_portfolio()
    {
        $inventory = $this->stock($this->other, 4);

        $this->actingAs($this->commercial)->post("/commercial/stock/{$inventory->uuid}/reassort", ['quantity' => 5])->assertForbidden();
        $this->actingAs($this->commercial)->post("/commercial/stock/{$this->stock($this->site)->uuid}/reassort", ['quantity' => 0])->assertSessionHasErrors('quantity');

        $this->assertSame(4, $inventory->fresh()->current_stock);
    }

    public function test_the_commercial_sends_the_plan_of_next_week_and_the_managers_are_told()
    {
        CarbonImmutable::setTestNow('2026-12-05 09:00'); // un samedi

        $this->actingAs($this->commercial)->get('/commercial/plan')->assertOk()->assertInertia(fn ($p) => $p
            ->component('commercial/plan')->where('week.start', '2026-12-07')->where('plan', null)->has('sites', 1));

        $this->actingAs($this->commercial)->post('/commercial/plan', [
            'days' => ['mon' => ['site_ids' => [$this->site->id], 'note' => 'Mise en rayon'], 'wed' => ['site_ids' => [$this->site->id]]],
            'objectives' => 'Relancer le rayon savons',
        ])->assertRedirect()->assertSessionHas('success');

        $plan = ActionPlan::sole();
        $this->assertSame('2026-12-07', $plan->week_start->toDateString());
        $this->assertSame([$this->site->id], $plan->days['mon']['site_ids']);
        $this->assertSame('Mise en rayon', $plan->days['mon']['note']);
        $this->assertNotNull($plan->submitted_at);
        Notification::assertSentTo($this->manager, LiveNotification::class, fn ($n) => $n->type === 'action_plan');

        // Renvoyé modifié : la même ligne, pas un doublon
        $this->actingAs($this->commercial)->post('/commercial/plan', ['days' => ['fri' => ['site_ids' => [$this->site->id]]]])->assertSessionHas('success');
        $this->assertSame(1, ActionPlan::count());
        $this->assertSame([], ActionPlan::sole()->days['mon']['site_ids']);

        // Le gérant le voit
        $this->actingAs($this->manager)->get('/plans-action')->assertOk()->assertInertia(fn ($p) => $p
            ->component('action-plans/index')
            ->where('commercials.0.name', $this->commercial->name)
            ->where('commercials.0.plan.visits', 1)
            ->where('commercials.0.plan.days.fri.sites.0', 'Supermarché A'));

        CarbonImmutable::setTestNow();
    }

    public function test_a_plan_only_holds_portfolio_stores_and_is_not_empty()
    {
        $this->actingAs($this->commercial)->post('/commercial/plan', ['days' => ['mon' => ['site_ids' => [$this->other->id]]]])
            ->assertSessionHasErrors('days.mon.site_ids.0');
        $this->actingAs($this->commercial)->post('/commercial/plan', ['days' => ['mon' => ['site_ids' => []]]])
            ->assertSessionHasErrors('days');

        $this->assertSame(0, ActionPlan::count());
    }

    public function test_only_managers_and_supervisors_open_the_plans()
    {
        $this->actingAs($this->member('accountant'))->get('/plans-action')->assertForbidden();
        $this->actingAs($this->commercial)->get('/plans-action')->assertForbidden();
        $this->actingAs($this->hostess)->get('/commercial/plan')->assertForbidden();
    }

    public function test_on_saturday_the_commercials_without_a_plan_are_reminded()
    {
        $late = $this->member('commercial');
        ActionPlan::create(['company_id' => $this->company->id, 'user_id' => $this->commercial->id, 'week_start' => ActionPlan::upcomingWeek(), 'days' => [], 'submitted_at' => now()]);

        $this->artisan('plans:remind')->assertSuccessful();

        Notification::assertSentTo($late, LiveNotification::class, fn ($n) => $n->type === 'action_plan_reminder');
        Notification::assertNotSentTo($this->commercial, LiveNotification::class, fn ($n) => $n->type === 'action_plan_reminder');
    }
}
