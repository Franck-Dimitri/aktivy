<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\User;
use App\Notifications\Auth\QueuedVerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Inscriptions de robots : une publicité dans le nom de l'entreprise et l'adresse d'une victime,
 * pour que l'e-mail de confirmation de Motriks diffuse leur lien (14 décembre 2026).
 */
class RegistrationSpamTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $overrides = []): array
    {
        return [
            'company_name' => 'Distribution Dakar',
            'name' => 'Awa Ndiaye',
            'email' => 'awa@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            ...$overrides,
        ];
    }

    public static function spam(): array
    {
        return [
            'lien http' => ['* * * 🔥 Hey! get a sign-up $3000 bonus at http://toomat.ru/ebm/go-bvb.php?p5xxpi 🔑 * * *'],
            'lien https' => ['* * * SCAM SERVICE 24/7: https://myxa.cc/ * * *'],
            'www' => ['Promo www.exemple.com'],
            'domaine sans http' => ['Bonus casino-gratuit.xyz'],
            'chemin' => ['visitez bit.ly/abc'],
        ];
    }

    #[DataProvider('spam')]
    public function test_a_company_name_with_a_link_is_refused(string $name)
    {
        Notification::fake();

        $this->post(route('register.store'), $this->form(['company_name' => $name]))->assertSessionHasErrors('company_name');

        $this->assertSame(0, Company::count());
        Notification::assertNothingSent();
    }

    public function test_a_person_name_with_a_link_is_refused()
    {
        $this->post(route('register.store'), $this->form(['name' => 'https://myxa.cc']))->assertSessionHasErrors('name');
        $this->assertSame(0, User::count());
    }

    public function test_the_hidden_trap_field_stops_robots()
    {
        $this->post(route('register.store'), $this->form(['website' => 'http://spam.example']))->assertSessionHasErrors('email');
        $this->assertSame(0, Company::count());
    }

    public function test_ordinary_names_still_register_and_the_email_does_not_repeat_the_company_name()
    {
        Notification::fake();

        $this->post(route('register.store'), $this->form(['company_name' => 'Kalis’s expert S.A.R.L.', 'website' => '']))->assertSessionHasNoErrors();

        $user = User::where('email', 'awa@example.com')->firstOrFail();
        Notification::assertSentTo($user, QueuedVerifyEmail::class, function (QueuedVerifyEmail $n) use ($user) {
            $html = (string) $n->toMail($user)->render();

            return ! str_contains($html, 'Kalis’s expert');
        });
    }

    public function test_registrations_from_one_address_are_capped()
    {
        // La limite par minute ne doit pas fausser le test : seule la limite à l'heure compte ici
        RateLimiter::for('public-forms', fn () => Limit::none());
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('register.store'), $this->form(['company_name' => 'https://spam.ru', 'email' => "x{$i}@example.com"]));
        }

        $this->post(route('register.store'), $this->form())->assertStatus(429);
    }
}
