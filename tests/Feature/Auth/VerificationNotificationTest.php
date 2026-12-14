<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\QueuedVerifyEmail as VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tests\TestCase;

class VerificationNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::emailVerification());
    }

    public function test_sends_verification_notification(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->post(route('verification.send'))
            ->assertRedirect(route('home'));

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_does_not_send_verification_notification_if_email_is_verified(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('verification.send'))
            ->assertRedirect(route('dashboard', absolute: false));

        Notification::assertNothingSent();
    }

    public function test_verification_email_uses_the_branded_template(): void
    {
        $user = User::factory()->unverified()->create(['name' => 'Awa Diop']);

        $mail = (new VerifyEmail)->toMail($user);
        $html = (string) $mail->render();

        // Version HTML et version texte
        $this->assertSame(['emails.verify-email', 'emails.text.verify-email'], $mail->view);
        $this->assertStringContainsString('Confirmez votre adresse e-mail', $mail->subject);
        $this->assertStringContainsString('Bonjour Awa Diop', $html);
        // Le nom de l’entreprise, saisi librement à l’inscription, n’est pas repris (spam, 14/12/2026)
        $this->assertStringNotContainsString(e($user->company->name), $html);
        $this->assertStringContainsString(e($mail->viewData['url']), $html);
        $this->assertStringContainsString('/email/verify/'.$user->id.'/', $mail->viewData['url']);
    }
}
