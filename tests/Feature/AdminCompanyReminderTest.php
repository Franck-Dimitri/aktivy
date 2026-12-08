<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\CompanyReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** L'équipe Motriks rappelle une entreprise : le gérant est prévenu dans l'application et par e-mail. */
class AdminCompanyReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_super_admin_reminds_the_managers_in_app_and_by_mail()
    {
        Notification::fake();
        $manager = User::factory()->create(['email' => 'gerant@example.com']);
        $hostess = User::factory()->fieldAgent()->create(['company_id' => $manager->company_id]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->post(route('admin.companies.reminder', $manager->company), [
            'subject' => 'Votre abonnement',
            'message' => 'Pensez à renouveler.',
            'link' => 'abonnement',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        Notification::assertSentTo($manager, CompanyReminder::class, function (CompanyReminder $n, array $channels) use ($manager) {
            $data = $n->toArray($manager);

            return in_array('database', $channels, true) && in_array('mail', $channels, true)
                && $data['type'] === 'company_reminder' && $n->title() === 'Votre abonnement';
        });
        Notification::assertNotSentTo($hostess, CompanyReminder::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'company.reminder_sent']);
    }

    public function test_the_message_is_required_and_only_the_super_admin_can_send_it()
    {
        $manager = User::factory()->create();
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->post(route('admin.companies.reminder', $manager->company), ['subject' => '', 'message' => '', 'link' => 'x'])
            ->assertSessionHasErrors(['subject', 'message', 'link']);

        $this->actingAs($manager)->post(route('admin.companies.reminder', $manager->company), ['subject' => 'a', 'message' => 'b', 'link' => 'accueil'])
            ->assertForbidden();
    }
}
