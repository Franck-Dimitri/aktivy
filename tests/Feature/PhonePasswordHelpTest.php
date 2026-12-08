<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Models\User;
use App\Notifications\LiveNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Mot de passe oublié par numéro : le responsable est prévenu, rien ne change sans lui. */
class PhonePasswordHelpTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $supervisor;

    private User $hostess;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        Notification::fake();
        $this->manager = User::factory()->create();
        $company = $this->manager->company;
        $site = $company->sites()->create(['name' => 'Akwa', 'type' => 'autre', 'city' => 'Douala', 'created_by' => $this->manager->id]);
        $other = $company->sites()->create(['name' => 'Bonapriso', 'type' => 'autre', 'city' => 'Douala', 'created_by' => $this->manager->id]);
        $this->hostess = User::factory()->fieldAgent()->create(['company_id' => $company->id, 'phone' => '690123456', 'password' => 'ancien123']);
        $this->supervisor = User::factory()->create(['company_id' => $company->id, 'role' => 'supervisor']);
        $far = User::factory()->create(['company_id' => $company->id, 'role' => 'supervisor']);
        foreach ([[$this->hostess, $site], [$this->supervisor, $site], [$far, $other]] as [$u, $s]) {
            $company->affectations()->create(['site_id' => $s->id, 'user_id' => $u->id, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDay()->toDateString(), 'status' => AffectationStatus::Active]);
        }
    }

    private function ask(string $phone)
    {
        return $this->from('/forgot-password')->post(route('password.phone'), ['phone' => $phone]);
    }

    public function test_the_hostess_managers_are_told_and_nothing_changes_yet()
    {
        $this->ask('690 12 34 56')->assertRedirect('/forgot-password')->assertSessionHas('status');

        $isHelp = fn ($n) => $n->type === 'password_help';
        Notification::assertSentTo([$this->manager, $this->supervisor], LiveNotification::class, $isHelp);
        Notification::assertNotSentTo($this->hostess, LiveNotification::class);
        $this->assertNotNull($this->hostess->fresh()->password_help_requested_at);
        $this->assertTrue(Hash::check('ancien123', $this->hostess->fresh()->password));

        // Une seule alerte par heure
        $this->ask('690123456');
        Notification::assertSentToTimes($this->manager, LiveNotification::class, 1);
    }

    public function test_an_unknown_number_gets_the_same_answer()
    {
        $this->ask('699999999')->assertSessionHas('status');
        $this->ask('abc')->assertSessionHas('status');
        $this->from('/forgot-password')->post(route('password.phone'), [])->assertSessionHasErrors('phone');
        Notification::assertNothingSent();
    }

    public function test_a_manager_number_is_not_handled_by_phone()
    {
        $this->manager->update(['phone' => '677000111']);
        $this->ask('677000111')->assertSessionHas('status');
        Notification::assertNothingSent();
    }

    public function test_a_supervisor_alerts_the_manager()
    {
        $this->supervisor->update(['phone' => '655000222']);
        $this->ask('655000222');
        Notification::assertSentTo($this->manager, LiveNotification::class, fn ($n) => $n->type === 'password_help');
        Notification::assertNotSentTo($this->supervisor, LiveNotification::class);
    }

    public function test_the_forgot_page_offers_the_phone()
    {
        $this->get('/forgot-password')->assertOk();
    }
}
