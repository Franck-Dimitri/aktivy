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
use App\Notifications\LiveNotification;
use App\Support\Plans\PlanUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Profil commercial, lot 1 : portefeuille, visite de contrôle, fiches, hors ligne, droits. */
class CommercialTourTest extends TestCase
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
        Storage::fake('local');
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Business);
        $this->manager = $this->member('company_admin');
        $this->commercial = $this->member('commercial');
        $this->hostess = $this->member('field_agent');
        $this->site = $this->site('Magasin A');
        $this->other = $this->site('Magasin B');
        $this->assign($this->commercial, $this->site);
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

    private function start(array $with = [], ?User $as = null)
    {
        return $this->actingAs(($as ?? $this->commercial)->fresh())->post('/commercial/visites', ['uuid' => (string) Str::uuid(), 'site_id' => $this->site->id, ...$with]);
    }

    private function fiche(ControlVisit $visit, array $with = [])
    {
        return $this->actingAs($this->commercial->fresh())->post("/commercial/visites/{$visit->uuid}/fiches", [
            'uuid' => (string) Str::uuid(), 'hostess_id' => $this->hostess->id, 'presence' => 'present', 'outfit_ok' => '1', 'shelf_ok' => '0',
            'rating' => 4, 'comment' => 'Rayon à revoir', 'photo' => UploadedFile::fake()->image('rayon.jpg'), ...$with,
        ]);
    }

    public function test_the_tour_only_shows_the_portfolio_with_the_oldest_first()
    {
        $this->assign($this->commercial, $this->other);
        ControlVisit::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'user_id' => $this->commercial->id, 'checked_in_at' => now()->subDays(3), 'status' => 'completed']);
        $this->site('Hors portefeuille');

        $this->actingAs($this->commercial)->get('/commercial')->assertOk()->assertInertia(fn ($p) => $p
            ->component('commercial/home')->has('sites', 2)
            ->where('sites.0.name', 'Magasin B')->where('sites.0.overdue', true)
            ->where('sites.1.days_since', 3)->where('sites.1.overdue', false)
            ->where('sites.1.hostesses.0.name', $this->hostess->name));
    }

    public function test_a_full_visit_is_recorded_without_counting_as_a_hostess_visit()
    {
        $this->start(['latitude' => 4.05, 'longitude' => 9.70, 'accuracy' => 12])->assertSessionHasNoErrors();
        $visit = ControlVisit::sole();
        $this->fiche($visit)->assertSessionHasNoErrors();
        $this->patch("/commercial/visites/{$visit->uuid}/quitter")->assertRedirect();

        $control = HostessControl::sole();
        $this->assertSame(['present', true, false, 4], [$control->presence, $control->outfit_ok, $control->shelf_ok, $control->rating]);
        Storage::disk('local')->assertExists($control->photo_path);
        $this->assertSame('completed', $visit->fresh()->status);
        $this->assertLessThan(5, $visit->fresh()->distance_m);

        $this->assertSame(0, Visit::count());
        $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('stats.visits_today', 0)->where('stats.staff_on_site', 0));
        $this->actingAs($this->commercial->fresh())->get('/commercial/visites')->assertInertia(fn ($p) => $p->has('visits.data', 1)->where('visits.data.0.controls.0.rating', 4));
    }

    public function test_a_site_outside_the_portfolio_is_refused()
    {
        $this->start(['site_id' => $this->other->id])->assertForbidden();
        $stranger = Company::factory()->create();
        $foreign = $stranger->sites()->create(['name' => 'X', 'type' => 'supermarche', 'city' => 'Douala', 'created_by' => $this->manager->id]);
        $this->start(['site_id' => $foreign->id])->assertForbidden();
        $this->assertSame(0, ControlVisit::count());
    }

    public function test_the_same_action_sent_again_is_recorded_once()
    {
        $uuid = (string) Str::uuid();
        $headers = ['X-Motriks-Sync' => '1', 'Accept' => 'application/json'];
        foreach ([1, 2] as $i) {
            $this->actingAs($this->commercial->fresh())->post('/commercial/visites', ['uuid' => $uuid, 'site_id' => $this->site->id], $headers)
                ->assertOk()->assertJson(['ok' => true, 'visit' => $uuid]);
        }
        $visit = ControlVisit::sole();
        $sheet = (string) Str::uuid();
        $this->fiche($visit, ['uuid' => $sheet]);
        $this->fiche($visit, ['uuid' => $sheet, 'rating' => 1]);
        $this->assertSame(4, HostessControl::sole()->rating);

        // Refaite volontairement : la nouvelle remplace l'ancienne, photo comprise
        $old = HostessControl::sole()->photo_path;
        $this->fiche($visit, ['rating' => 2]);
        $this->assertSame(2, HostessControl::sole()->rating);
        Storage::disk('local')->assertMissing($old);

        $colleague = $this->member('commercial');
        $this->assign($colleague, $this->site);
        $this->start(['uuid' => $uuid], $colleague)->assertStatus(409);
    }

    public function test_one_visit_at_a_time_and_an_old_one_is_marked_incomplete()
    {
        $this->start();
        $this->start()->assertSessionHasErrors('visit');
        ControlVisit::query()->update(['checked_in_at' => now()->subDay()]);
        $this->start()->assertSessionHasNoErrors();
        $this->assertSame(['incomplete', 'in_progress'], ControlVisit::orderBy('id')->pluck('status')->all());
    }

    public function test_offline_times_are_kept_but_not_invented()
    {
        $at = now()->startOfDay()->addMinutes(1);
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->start(['checked_in_at' => $at->toIso8601String()])->assertSessionHasNoErrors();
        $this->assertSame($at->format('H:i'), ControlVisit::sole()->checked_in_at->format('H:i'));
        $this->assertNotNull(ControlVisit::sole()->synced_at);

        ControlVisit::query()->delete();
        $this->start(['checked_in_at' => now()->subDay()->toIso8601String()])->assertSessionHasErrors('checked_in_at');
        $this->start(['checked_in_at' => now()->addHour()->toIso8601String()])->assertSessionHasErrors('checked_in_at');
    }

    public function test_a_sheet_needs_a_photo_and_a_rating_unless_the_hostess_is_absent()
    {
        $this->start();
        $visit = ControlVisit::sole();
        $this->fiche($visit, ['photo' => null])->assertSessionHasErrors('photo');
        $this->fiche($visit, ['rating' => null])->assertSessionHasErrors('rating');
        $this->fiche($visit, ['rating' => 6])->assertSessionHasErrors('rating');
        $this->fiche($visit, ['photo' => UploadedFile::fake()->create('virus.php', 10)])->assertSessionHasErrors('photo');

        $this->fiche($visit, ['presence' => 'absent', 'photo' => null, 'rating' => 5])->assertSessionHasNoErrors();
        $this->assertNull(HostessControl::sole()->rating, 'une absente n’a pas de note');
    }

    public function test_only_hostesses_of_that_site_and_only_on_ones_own_visit()
    {
        $this->start();
        $visit = ControlVisit::sole();
        $elsewhere = $this->member('field_agent');
        $this->assign($elsewhere, $this->other);
        $this->fiche($visit, ['hostess_id' => $elsewhere->id])->assertStatus(422);
        $this->fiche($visit, ['hostess_id' => $this->manager->id])->assertStatus(422);

        $colleague = $this->member('commercial');
        $this->actingAs($colleague)->patch("/commercial/visites/{$visit->uuid}/quitter")->assertNotFound();
        ControlVisit::query()->update(['checked_in_at' => now()->subDays(3)]);
        $this->fiche($visit)->assertStatus(422);
    }

    public function test_the_hostess_sees_her_rating_but_never_the_comment_or_the_photo()
    {
        $this->start();
        $this->fiche(ControlVisit::sole());
        $control = HostessControl::sole();

        $this->actingAs($this->hostess->fresh())->get('/terrain/controles')->assertOk()
            ->assertInertia(fn ($p) => $p->component('terrain/controles')->where('average', 4)->where('controls.data.0.rating', 4)->missing('controls.data.0.comment')->missing('controls.data.0.photo'))
            ->assertDontSee('Rayon à revoir');
        $this->get("/controles/{$control->uuid}/photo")->assertForbidden();
        $this->get('/controles')->assertForbidden();

        $colleague = $this->member('field_agent');
        $this->actingAs($colleague)->get('/terrain/controles')->assertInertia(fn ($p) => $p->has('controls.data', 0)->where('average', null));
    }

    public function test_the_manager_sees_the_controls_and_filters_them()
    {
        $this->start();
        $this->fiche(ControlVisit::sole());

        $this->actingAs($this->manager->fresh())->get('/controles')->assertOk()->assertInertia(fn ($p) => $p->component('controls/index')
            ->has('controls.data', 1)->where('controls.data.0.comment', 'Rayon à revoir')->where('summary.visits', 1)->where('summary.rating', 4)
            ->where('by_hostess.0.name', $this->hostess->name));
        foreach (['constat=absent' => 0, 'constat=low' => 0, "hotesse={$this->hostess->id}" => 1, "site={$this->other->id}" => 0, 'du='.today()->addDay()->toDateString().'&au='.today()->addDays(2)->toDateString() => 0] as $query => $n) {
            $this->get("/controles?{$query}")->assertInertia(fn ($p) => $p->has('controls.data', $n));
        }
        $this->get('/controles/'.HostessControl::sole()->uuid.'/photo')->assertOk();
    }

    public function test_a_supervisor_only_sees_the_own_sites_and_other_companies_see_nothing()
    {
        $this->start();
        $this->fiche(ControlVisit::sole());
        $uuid = HostessControl::sole()->uuid;

        $elsewhere = $this->member('supervisor');
        $this->assign($elsewhere, $this->other);
        $this->actingAs($elsewhere)->get('/controles')->assertInertia(fn ($p) => $p->has('controls.data', 0)->has('by_hostess', 0)->has('options.sites', 1)->where('summary.visits', 0));
        $this->get("/controles/{$uuid}/photo")->assertForbidden();

        $here = $this->member('supervisor');
        $this->assign($here, $this->site);
        $this->actingAs($here)->get('/controles')->assertInertia(fn ($p) => $p->has('controls.data', 1));
        $this->get("/controles/{$uuid}/photo")->assertOk();

        $stranger = User::factory()->create(['company_id' => Company::factory()->create()->id, 'role' => 'company_admin']);
        $this->actingAs($stranger)->get('/controles')->assertInertia(fn ($p) => $p->has('controls.data', 0)->where('summary.visits', 0));
        $this->get("/controles/{$uuid}/photo")->assertNotFound();

        $colleague = $this->member('commercial');
        $this->actingAs($colleague)->get("/controles/{$uuid}/photo")->assertForbidden();
        $this->actingAs($this->commercial->fresh())->get("/controles/{$uuid}/photo")->assertOk();
    }

    public function test_notifications_go_to_the_hostess_and_alerts_to_the_site_managers_once()
    {
        $supervisor = $this->member('supervisor');
        $this->assign($supervisor, $this->site);
        $elsewhere = $this->member('supervisor');
        $this->assign($elsewhere, $this->other);
        $this->start();
        $visit = ControlVisit::sole();
        $alert = fn ($n) => $n->type === 'control_alert';

        $this->fiche($visit);
        Notification::assertSentTo($this->hostess, LiveNotification::class, fn ($n) => $n->type === 'hostess_controlled' && ! str_contains($n->body(), 'revoir'));
        Notification::assertNotSentTo($this->manager, LiveNotification::class, $alert);

        $this->fiche($visit, ['rating' => 2]);
        $this->fiche($visit, ['rating' => 2, 'comment' => 'Même note']);
        foreach ([$this->manager, $supervisor] as $user) {
            $this->assertCount(1, Notification::sent($user, LiveNotification::class, $alert));
        }
        Notification::assertNotSentTo($elsewhere, LiveNotification::class, $alert);

        $this->fiche($visit, ['presence' => 'absent', 'photo' => null]);
        $this->assertCount(2, Notification::sent($this->manager, LiveNotification::class, $alert));
        $this->assertCount(3, Notification::sent($this->hostess, LiveNotification::class));
    }

    public function test_every_screen_opens_with_several_controls()
    {
        $second = $this->member('field_agent');
        $this->assign($second, $this->site);
        $this->assign($this->commercial, $this->other);
        $this->start();
        $visit = ControlVisit::sole();
        $this->fiche($visit);
        $this->fiche($visit, ['hostess_id' => $second->id, 'rating' => 1]);
        $this->patch("/commercial/visites/{$visit->uuid}/quitter");
        $this->start(['site_id' => $this->other->id]);
        HostessControl::create(['company_id' => $this->company->id, 'control_visit_id' => ControlVisit::latest('id')->first()->id, 'site_id' => $this->other->id, 'user_id' => $this->commercial->id, 'hostess_id' => $this->hostess->id, 'presence' => 'absent']);

        $this->actingAs($this->manager->fresh())->get('/controles')->assertOk()->assertInertia(fn ($p) => $p->has('controls.data', 3)->where('summary.absent', 1)->where('by_hostess.0.name', $second->name));
        $this->actingAs($this->hostess->fresh())->get('/terrain/controles')->assertOk()->assertInertia(fn ($p) => $p->has('controls.data', 2));
        $this->actingAs($this->commercial->fresh())->get('/commercial/visites')->assertOk()->assertInertia(fn ($p) => $p->has('visits.data', 2));
        $this->get('/commercial')->assertOk()->assertInertia(fn ($p) => $p->has('sites', 2)->has('current.controls', 1));
    }

    public function test_the_commercial_opens_nothing_outside_the_own_space()
    {
        $allowed = ['commercial', 'notifications', 'settings', 'aide', 'app', 'user', 'push', 'email', 'password', 'two-factor', 'passkeys', 'logout', 'sante', 'contact', 'tarifs', 'conditions', 'confidentialite', 'accueil', 'sitemap.xml', 'up', 'storage', '.well-known', 'mes-donnees', 'onboarding', '/', 'login', 'register', 'forgot-password', 'reset-password', 'robots.txt', 'manifest.webmanifest', 'invitation', '_boost'];
        $opened = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! in_array('GET', $route->methods(), true) || str_contains($uri, '{') || in_array(explode('/', $uri)[0] ?: '/', $allowed, true)) {
                continue;
            }
            $status = $this->actingAs($this->commercial->fresh())->get('/'.$uri)->status();
            if ($status === 200) {
                $opened[] = $uri;
            }
        }
        $this->assertSame([], $opened);
        $this->actingAs($this->commercial->fresh())->get('/mes-donnees')->assertForbidden();
    }

    public function test_the_other_roles_do_not_enter_the_commercial_space()
    {
        foreach (['company_admin', 'supervisor', 'field_agent', 'accountant'] as $role) {
            $this->actingAs($this->member($role))->get('/commercial')->assertForbidden();
        }
    }

    public function test_commercials_have_their_own_quota()
    {
        $this->assertSame([0, 1, 3, null], array_map(fn (Plan $p) => $p->limits()['commercials'], Plan::cases()));
        $this->member('commercial');
        $this->member('commercial');
        $this->assertStringContainsString('3 commerciaux', (string) PlanUsage::exceeded($this->company, 'commercials'));
        $this->assertNull(PlanUsage::exceeded($this->company, 'supervisors'));

        $this->actingAs($this->manager)->post('/personnel', ['name' => 'Quatre', 'phone' => '690123456', 'role' => 'commercial', 'password' => 'abcd1234', 'password_confirmation' => 'abcd1234'])
            ->assertSessionHasErrors('role');
    }

    public function test_the_manager_gives_several_sites_but_a_supervisor_cannot_manage_commercials()
    {
        $this->actingAs($this->manager)->post(route('affectations.store'), ['user_id' => $this->commercial->id, 'site_ids' => [$this->site->id, $this->other->id], 'starts_on' => today()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->site->id, $this->other->id], $this->commercial->fresh()->managedSiteIds());

        $supervisor = $this->member('supervisor');
        $this->assign($supervisor, $this->site);
        $this->assertFalse($this->commercial->isManageableBy($supervisor));
        $this->assertTrue($this->commercial->isManageableBy($this->manager));
    }
}
