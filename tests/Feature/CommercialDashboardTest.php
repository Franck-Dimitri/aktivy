<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Enums\Plan;
use App\Models\Company;
use App\Models\ControlVisit;
use App\Models\HostessControl;
use App\Models\Site;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tableau de bord du commercial : ses chiffres seulement, sur son portefeuille. */
class CommercialDashboardTest extends TestCase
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
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Business);
        $this->manager = $this->member('company_admin');
        $this->commercial = $this->member('commercial');
        $this->hostess = $this->member('field_agent');
        $this->site = $this->site('Magasin A');
        $this->other = $this->site('Magasin B');
        $this->assign($this->commercial, $this->site);
        $this->assign($this->commercial, $this->other);
        $this->assign($this->hostess, $this->site);
    }

    private function member(string $role): User
    {
        return User::factory()->create(['company_id' => $this->company->id, 'role' => $role]);
    }

    private function site(string $name): Site
    {
        return $this->company->sites()->create(['name' => $name, 'type' => 'supermarche', 'city' => 'Douala', 'latitude' => 4.05, 'longitude' => 9.70, 'created_by' => $this->manager->id]);
    }

    private function assign(User $user, Site $site): void
    {
        $this->company->affectations()->create(['user_id' => $user->id, 'site_id' => $site->id, 'status' => AffectationStatus::Active, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDays(5)->toDateString()]);
    }

    private function visit(User $by, Site $site, $at, string $status = 'completed'): ControlVisit
    {
        return ControlVisit::create(['company_id' => $this->company->id, 'site_id' => $site->id, 'user_id' => $by->id, 'checked_in_at' => $at, 'status' => $status]);
    }

    private function sheet(ControlVisit $visit, array $with = []): HostessControl
    {
        return $visit->controls()->create(['company_id' => $this->company->id, 'site_id' => $visit->site_id, 'user_id' => $visit->user_id, 'hostess_id' => $this->hostess->id,
            'presence' => 'present', 'outfit_ok' => true, 'shelf_ok' => false, 'rating' => 4, ...$with]);
    }

    public function test_the_dashboard_sums_up_the_commercial_own_work()
    {
        $today = $this->visit($this->commercial, $this->site, now(), 'in_progress');
        $this->sheet($today);
        $this->sheet($this->visit($this->commercial, $this->site, now()->subDay()), ['presence' => 'absent', 'outfit_ok' => null, 'shelf_ok' => null, 'rating' => null]);
        // Un autre commercial ne compte pas
        $this->visit($this->member('commercial'), $this->site, now());
        Visit::forceCreate(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'user_id' => $this->hostess->id, 'checked_in_at' => now(), 'status' => 'in_progress']);

        $this->actingAs($this->commercial)->get('/commercial/tableau-de-bord')->assertOk()->assertInertia(fn ($p) => $p
            ->component('commercial/dashboard')
            ->where('stats.sites_total', 2)
            ->where('stats.sites_overdue', 1)
            ->where('stats.sites_seen_week', 1)
            ->where('stats.hostesses_total', 1)
            ->where('stats.hostesses_checked_in', 1)
            ->where('stats.visits_today', 1)
            ->where('stats.sheets_month', now()->day === 1 ? 1 : 2)
            ->where('stats.outfit_ok_rate', 100)
            ->where('stats.shelf_ok_rate', 0)
            ->where('current.site', 'Magasin A')
            ->where('current.sheets', 1)
            ->has('trend', 7)
            ->where('trend.6.visits', 1)
            ->has('priority_sites', 1)
            ->where('priority_sites.0.name', 'Magasin B')
            ->where('priority_sites.0.days_since', null)
            ->has('recent_visits', 2)
            ->has('alerts', 1)
            ->where('alerts.0.presence', 'absent'));
    }

    public function test_the_dashboard_is_empty_without_portfolio()
    {
        $newcomer = $this->member('commercial');

        $this->actingAs($newcomer)->get('/commercial/tableau-de-bord')->assertOk()->assertInertia(fn ($p) => $p
            ->where('stats.sites_total', 0)
            ->where('stats.average_rating', null)
            ->where('stats.outfit_ok_rate', null)
            ->where('current', null)
            ->has('priority_sites', 0)
            ->has('recent_visits', 0)
            ->has('alerts', 0));
    }

    public function test_the_history_counts_all_the_visits_of_the_commercial()
    {
        $this->sheet($this->visit($this->commercial, $this->site, now()->subDay()), ['rating' => 3]);
        $this->visit($this->commercial, $this->other, now()->subDays(2), 'incomplete');
        $far = $this->visit($this->commercial, $this->site, now()->subDays(3));
        $far->update(['distance_m' => Visit::OFF_SITE_METERS + 1]);
        $this->visit($this->member('commercial'), $this->site, now());

        $this->actingAs($this->commercial)->get('/commercial/visites')->assertOk()->assertInertia(fn ($p) => $p
            ->component('commercial/visites')
            ->where('totals.visits', 3)
            ->where('totals.completed', 2)
            ->where('totals.off_site', 1)
            ->where('totals.sheets', 1)
            ->where('totals.average_rating', 3)
            ->where('visits.data.0.site', 'Magasin A')
            ->where('visits.data.0.city', 'Douala')
            ->has('visits.data.0.day')
            ->has('visits.data.0.month'));
    }

    public function test_only_commercials_open_it()
    {
        foreach (['company_admin', 'supervisor', 'field_agent', 'accountant'] as $role) {
            $this->actingAs($this->member($role))->get('/commercial/tableau-de-bord')->assertForbidden();
        }
    }

    public function test_the_commercial_lands_on_the_dashboard()
    {
        $this->assertSame('/commercial/tableau-de-bord', $this->commercial->homeUrl());
    }
}
