<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Inscription : case Cloudflare Turnstile « pas un robot », active dès que les clés sont configurées. */
class RegistrationTurnstileTest extends TestCase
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

    private function enable(): void
    {
        config(['services.turnstile.site_key' => '1x00000000000000000000AA', 'services.turnstile.secret_key' => 'secret']);
    }

    public function test_without_keys_the_check_is_off()
    {
        Http::fake();

        $this->post(route('register.store'), $this->form())->assertSessionHasNoErrors();

        $this->assertSame(1, Company::count());
        Http::assertNothingSent();
    }

    public function test_the_page_receives_the_site_key_only_when_enabled()
    {
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();

        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('turnstileSiteKey', null));

        $this->enable();
        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('turnstileSiteKey', '1x00000000000000000000AA'));
    }

    public function test_a_missing_token_is_refused()
    {
        $this->enable();

        $this->post(route('register.store'), $this->form())->assertSessionHasErrors('cf-turnstile-response');
        $this->assertSame(0, Company::count());
    }

    public function test_a_token_rejected_by_cloudflare_is_refused()
    {
        $this->enable();
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->post(route('register.store'), $this->form(['cf-turnstile-response' => 'faux']))->assertSessionHasErrors('cf-turnstile-response');
        $this->assertSame(0, Company::count());
    }

    public function test_a_valid_token_registers_and_is_checked_with_the_secret()
    {
        $this->enable();
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

        $this->post(route('register.store'), $this->form(['cf-turnstile-response' => 'bon']))->assertSessionHasNoErrors();

        $this->assertSame(1, Company::count());
        Http::assertSent(fn ($request) => $request['secret'] === 'secret' && $request['response'] === 'bon');
    }

    public function test_a_cloudflare_outage_does_not_block_customers()
    {
        $this->enable();
        Http::fake(['challenges.cloudflare.com/*' => Http::response('', 503)]);

        $this->post(route('register.store'), $this->form(['cf-turnstile-response' => 'jeton']))->assertSessionHasNoErrors();
        $this->assertSame(1, Company::count());
    }
}
