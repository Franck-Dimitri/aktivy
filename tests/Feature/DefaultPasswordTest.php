<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Mot de passe oublié : le responsable le remet par défaut (6 derniers chiffres du numéro). */
class DefaultPasswordTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $hostess;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        $this->manager = User::factory()->create();
        $this->hostess = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id, 'phone' => '690123456', 'password' => 'ancien123', 'password_help_requested_at' => now()]);
        $this->site = $this->manager->company->sites()->create(['name' => 'Akwa', 'type' => 'autre', 'city' => 'Douala', 'created_by' => $this->manager->id]);
        $this->manager->company->affectations()->create(['site_id' => $this->site->id, 'user_id' => $this->hostess->id, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDay()->toDateString(), 'status' => AffectationStatus::Active]);
    }

    public function test_the_default_password_is_the_last_six_digits_of_the_phone()
    {
        $this->assertSame('123456', $this->hostess->defaultPassword());
        $this->assertNull(User::factory()->make(['phone' => null])->defaultPassword());
    }

    public function test_the_manager_resets_then_the_hostess_logs_in_and_chooses_a_new_one()
    {
        $this->actingAs($this->manager)->post(route('personnel.password.reset', $this->hostess))->assertSessionHasNoErrors()->assertSessionHas('success');

        $hostess = $this->hostess->fresh();
        $this->assertTrue(Hash::check('123456', $hostess->password));
        $this->assertTrue($hostess->must_change_password);
        $this->assertNull($hostess->password_help_requested_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset_default']);

        auth()->logout();
        $this->post('/login', ['login' => '690123456', 'password' => '123456']);
        $this->assertAuthenticatedAs($hostess);
        $this->get('/app')->assertRedirect(route('password.change'));
    }

    public function test_a_supervisor_resets_only_the_hostesses_of_his_sites()
    {
        $supervisor = User::factory()->create(['company_id' => $this->manager->company_id, 'role' => 'supervisor']);
        $this->actingAs($supervisor)->post(route('personnel.password.reset', $this->hostess))->assertForbidden();

        $this->manager->company->affectations()->create(['site_id' => $this->site->id, 'user_id' => $supervisor->id, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDay()->toDateString(), 'status' => AffectationStatus::Active]);
        $this->actingAs($supervisor->fresh())->post(route('personnel.password.reset', $this->hostess))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('123456', $this->hostess->fresh()->password));
    }

    public function test_nobody_outside_resets_a_member()
    {
        $this->actingAs(User::factory()->create())->post(route('personnel.password.reset', $this->hostess))->assertForbidden();
        $this->actingAs($this->hostess)->post(route('personnel.password.reset', $this->hostess))->assertForbidden();
        $this->assertTrue(Hash::check('ancien123', $this->hostess->fresh()->password));
    }

    public function test_without_a_phone_the_manager_is_told_to_set_a_provisional_password()
    {
        $member = User::factory()->create(['company_id' => $this->manager->company_id, 'role' => 'accountant', 'phone' => null]);
        $this->actingAs($this->manager)->post(route('personnel.password.reset', $member))->assertSessionHasErrors('password');
    }

    public function test_the_personnel_pages_show_the_forgotten_password_and_the_reset_button()
    {
        $this->actingAs($this->manager)->get(route('personnel.index'))
            ->assertInertia(fn ($page) => $page->where('staff.data.0.password_help', true));

        $this->actingAs($this->manager)->get(route('personnel.show', $this->hostess))
            ->assertInertia(fn ($page) => $page->where('member.can_reset_password', true)->whereType('member.password_help_at', 'string'));
    }
}
