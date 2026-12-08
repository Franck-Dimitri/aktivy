<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ImpersonationController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mode hors ligne de l'application installée : chaque rôle de l'entreprise peut garder ses pages
 * sur l'appareil (les responsables en consultation seule), jamais le super administrateur.
 */
class OfflineAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_manager_keeps_his_main_pages_for_offline_reading()
    {
        $manager = User::factory()->create();

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('offline.enabled', true)
                ->where('offline.home', $manager->homeUrl())
                ->where('offline.warm', [
                    route('dashboard', absolute: false),
                    route('daily-reports.index', absolute: false),
                    route('reports.objectives', absolute: false),
                    route('personnel.index', absolute: false),
                ])
                ->whereType('offline.saved_at', 'integer'));
    }

    public function test_the_accountant_keeps_only_the_pages_he_can_open()
    {
        $manager = User::factory()->create();
        $accountant = User::factory()->accountant()->create(['company_id' => $manager->company_id]);

        $this->actingAs($accountant)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('offline.enabled', true)
                ->where('offline.warm', fn ($warm) => ! collect($warm)->contains(route('personnel.index', absolute: false))));
    }

    public function test_the_hostess_works_offline_without_preloading_manager_pages()
    {
        $manager = User::factory()->create();
        $hostess = User::factory()->fieldAgent()->create(['company_id' => $manager->company_id]);

        $this->actingAs($hostess)->get(route('terrain.home'))
            ->assertInertia(fn ($page) => $page
                ->where('offline.enabled', true)
                ->where('offline.warm', []));
    }

    public function test_the_super_admin_never_keeps_pages_on_the_device()
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('offline.enabled', false)
                ->where('offline.home', null)
                ->where('offline.warm', []));
    }

    public function test_nothing_is_kept_while_the_super_admin_acts_as_a_manager()
    {
        $manager = User::factory()->create();

        $this->actingAs($manager)
            ->withSession([ImpersonationController::SESSION_KEY => 999])
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('offline.enabled', false));
    }

    public function test_the_service_worker_keeps_manager_pages_only_when_allowed()
    {
        $sw = file_get_contents(public_path('sw.js'));

        // Pages des responsables gardées seulement si le compte y a droit, jamais l'espace admin
        $this->assertStringContainsString("type === 'offline-scope'", $sw);
        $this->assertStringContainsString('const keep = !isManager || (await readScope()).enabled;', $sw);
        $this->assertDoesNotMatchRegularExpression('/MANAGER_PAGES =\s*\/[^\n]*\badmin\b/', $sw);
    }
}
