<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signature des webhooks Mercy Pay : HMAC-SHA256 de « t.corps brut ». Plusieurs signatures v1 sont possibles
 * pendant la rotation du secret.
 */
class VerifyMercyPaySignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('mercypay.webhook_secret');
        // Secret absent ou provisoire : Mercy Pay réessaiera plus tard
        if (! str_starts_with($secret, 'whsec_')) {
            return response()->json(['error' => 'not_configured'], 503);
        }

        $time = null;
        $signatures = [];
        foreach (explode(',', (string) $request->header('MercyPay-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $time = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        $recent = $time !== null && ctype_digit($time) && abs(now()->timestamp - (int) $time) <= config('mercypay.tolerance');
        $expected = hash_hmac('sha256', $time.'.'.$request->getContent(), $secret);

        if (! $recent || ! collect($signatures)->contains(fn (string $s) => hash_equals($expected, $s))) {
            return response()->json(['error' => 'invalid_signature'], 400);
        }

        return $next($request);
    }
}
