<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Enums\Role;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Jusqu'à 3 gérants par entreprise : le titulaire et deux co-gérants. */
class CoManagersTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Business);
        $this->owner = User::factory()->create(['company_id' => $this->company->id, 'role' => 'company_admin']);
    }

    private function addManager(string $email)
    {
        return $this->actingAs($this->owner)->post('/personnel', [
            'name' => 'Co-gérant', 'email' => $email, 'role' => 'company_admin',
            'password' => 'Motriks2026', 'password_confirmation' => 'Motriks2026',
        ]);
    }

    public function test_a_manager_adds_up_to_two_co_managers()
    {
        $this->addManager('co1@example.test')->assertSessionHasNoErrors();
        $this->addManager('co2@example.test')->assertSessionHasNoErrors();
        $this->addManager('co3@example.test')->assertSessionHasErrors('role');

        $this->assertSame(Company::MAX_MANAGERS, $this->company->users()->where('role', Role::CompanyAdmin)->count());
        $this->assertTrue(User::where('email', 'co1@example.test')->first()->must_change_password);
    }

    public function test_promoting_a_member_respects_the_limit()
    {
        User::factory()->count(2)->create(['company_id' => $this->company->id, 'role' => 'company_admin']);
        $supervisor = User::factory()->create(['company_id' => $this->company->id, 'role' => 'supervisor', 'email' => 'sup@example.test']);

        $this->actingAs($this->owner)->put("/personnel/{$supervisor->uuid}", [
            'name' => $supervisor->name, 'email' => 'sup@example.test', 'role' => 'company_admin', 'status' => 'active',
        ])->assertSessionHasErrors('role');

        $this->assertSame(Role::Supervisor, $supervisor->fresh()->role);
    }

    public function test_a_co_manager_is_managed_but_never_ones_own_account()
    {
        $co = User::factory()->create(['company_id' => $this->company->id, 'role' => 'company_admin']);

        $this->actingAs($this->owner)->get("/personnel/{$co->uuid}")->assertOk();
        $this->actingAs($this->owner)->get("/personnel/{$this->owner->uuid}")->assertForbidden();
        $this->actingAs($this->owner)->get('/personnel')->assertInertia(fn ($p) => $p
            ->where('counts.company_admin', 1)
            ->where('staff.data', fn ($rows) => collect($rows)->pluck('id')->doesntContain($this->owner->id)));
    }

    public function test_a_supervisor_still_can_not_create_a_manager()
    {
        $supervisor = User::factory()->create(['company_id' => $this->company->id, 'role' => 'supervisor']);

        $this->actingAs($supervisor)->post('/personnel', [
            'name' => 'X', 'email' => 'x@example.test', 'role' => 'company_admin',
            'password' => 'Motriks2026', 'password_confirmation' => 'Motriks2026',
        ])->assertSessionHasErrors('role');

        $this->assertNull(User::where('email', 'x@example.test')->first());
    }

    public function test_a_deleted_member_comes_back_as_co_manager_with_the_same_identifiers()
    {
        $former = User::factory()->create(['company_id' => $this->company->id, 'role' => 'supervisor', 'phone' => '+237656879754', 'email' => 'cedrick@example.test']);
        $this->actingAs($this->owner)->delete("/personnel/{$former->uuid}");
        $this->assertSoftDeleted($former);

        $this->actingAs($this->owner)->post('/personnel', [
            'name' => 'Cedrick Tchokote', 'phone' => '656879754', 'email' => 'cedrick@example.test', 'role' => 'company_admin',
            'password' => 'Kaliss@2026', 'password_confirmation' => 'Kaliss@2026',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $back = $former->fresh();
        $this->assertFalse($back->trashed());
        $this->assertSame(Role::CompanyAdmin, $back->role);
        $this->assertSame('Cedrick Tchokote', $back->name);
        $this->assertTrue($back->must_change_password);
        $this->assertSame(1, User::withTrashed()->where('email', 'cedrick@example.test')->count());
    }

    public function test_a_deleted_account_of_another_company_is_never_reused()
    {
        $elsewhere = User::factory()->create(['company_id' => Company::factory()->create()->id, 'role' => 'supervisor', 'email' => 'autre@example.test']);
        $elsewhere->delete();

        $this->addManager('autre@example.test')->assertSessionHasErrors('email');

        $this->assertTrue($elsewhere->fresh()->trashed());
    }

    public function test_the_last_manager_can_not_delete_the_account_but_a_co_manager_can()
    {
        $this->assertNotNull($this->owner->selfDeletionBlocker());

        User::factory()->create(['company_id' => $this->company->id, 'role' => 'company_admin']);

        $this->assertNull($this->owner->fresh()->selfDeletionBlocker());
    }
}
