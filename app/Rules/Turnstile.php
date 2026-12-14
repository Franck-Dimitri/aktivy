<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile : le jeton du formulaire est vérifié auprès de Cloudflare.
 *
 * Si Cloudflare ne répond pas, l'inscription passe quand même (le piège à robots, le refus des liens
 * et les limites par heure restent actifs) : une panne chez Cloudflare ne doit pas bloquer les clients.
 */
class Turnstile implements ValidationRule
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function __construct(private ?string $ip = null) {}

    /** Actif seulement quand les deux clés sont renseignées. */
    public static function enabled(): bool
    {
        return filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key'));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = 'Confirmez que vous n’êtes pas un robot, puis réessayez.';

        if (! is_string($value) || $value === '') {
            $fail($message);

            return;
        }

        try {
            $response = Http::asForm()->timeout(8)->post(self::VERIFY_URL, array_filter([
                'secret' => config('services.turnstile.secret_key'),
                'response' => $value,
                'remoteip' => $this->ip,
            ]));
        } catch (ConnectionException $e) {
            Log::warning('Turnstile injoignable : inscription acceptée sans vérification.', ['error' => $e->getMessage()]);

            return;
        }

        if (! $response->successful()) {
            Log::warning('Turnstile : réponse inattendue, inscription acceptée sans vérification.', ['status' => $response->status()]);

            return;
        }

        if ($response->json('success') !== true) {
            $fail($message);
        }
    }
}
