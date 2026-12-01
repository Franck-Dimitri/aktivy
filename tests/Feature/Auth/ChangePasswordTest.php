<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_with_a_temporary_password_are_sent_to_the_change_password_page()
    {
        $user = User::factory()->fieldAgent()->mustChangePassword()->create();

        $this->actingAs($user)->get(route('terrain.home'))->assertRedirect(route('password.change'));
        $this->actingAs($user)->get(route('password.change'))->assertOk();
    }

    public function test_users_can_replace_their_temporary_password()
    {
        $user = User::factory()->fieldAgent()->mustChangePassword()->create();

        $this->actingAs($user)->put(route('password.change.update'), [
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertRedirect(route('terrain.home', absolute: false));

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('new-password1', $user->password));
        $this->actingAs($user)->get(route('terrain.home'))->assertOk();
    }

    public function test_the_new_password_must_differ_from_the_temporary_one()
    {
        $user = User::factory()->mustChangePassword()->create();

        $this->actingAs($user)->put(route('password.change.update'), [
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('password');

        $this->assertTrue($user->refresh()->must_change_password);
    }

    public function test_a_hostess_goes_from_login_to_her_space_by_typing_her_new_password_once()
    {
        $this->useProductionRules();
        $user = User::factory()->fieldAgent()->mustChangePassword()->create(['phone' => '+237690000011', 'password' => 'Akwa2026']);

        $this->post(route('login.store'), ['login' => '690000011', 'password' => 'Akwa2026'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->get($user->homeUrl())->assertRedirect(route('password.change'));
        $this->get(route('password.change'))->assertInertia(fn ($page) => $page->where('simple', true)->where('passwordRules', 'minlength: 8; required: lower; required: digit;'));

        $this->put(route('password.change.update'), ['password' => 'monchat2026'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('terrain.home', absolute: false));

        $this->assertTrue(Hash::check('monchat2026', $user->refresh()->password));
        $this->assertFalse($user->must_change_password);
    }

    public function test_a_hostess_cannot_choose_a_short_password_the_temporary_one_or_her_phone_number()
    {
        $this->useProductionRules();
        $user = User::factory()->fieldAgent()->mustChangePassword()->create(['phone' => '+237690000011', 'password' => 'Akwa2026']);

        foreach (['court1', 'monchatnoir', '12345678', 'Akwa2026', '690000011', '+237 690 000 011'] as $refused) {
            $this->actingAs($user)->put(route('password.change.update'), ['password' => $refused])
                ->assertSessionHasErrors('password');
        }

        $this->assertTrue($user->refresh()->must_change_password);
    }

    public function test_other_roles_keep_the_strict_rules_and_the_confirmation()
    {
        $this->useProductionRules();

        foreach (['supervisor', 'create'] as $kind) {
            $factory = User::factory()->mustChangePassword();
            $user = $kind === 'supervisor' ? $factory->role(Role::Supervisor)->create() : $factory->create();

            $this->actingAs($user)->get(route('password.change'))->assertInertia(fn ($page) => $page->where('simple', false));
            $this->put(route('password.change.update'), ['password' => 'monchatnoir', 'password_confirmation' => 'monchatnoir'])
                ->assertSessionHasErrors('password');
            $this->put(route('password.change.update'), ['password' => 'Motriks26'])
                ->assertSessionHasErrors('password');
        }
    }

    /** Règles de production ; la vérification des mots de passe piratés est simulée. */
    private function useProductionRules(): void
    {
        $this->app['env'] = 'production';
        $this->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class]);
        Http::fake();
    }

    public function test_users_without_a_temporary_password_are_sent_home()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('password.change'))->assertRedirect(route('dashboard', absolute: false));
    }
}
