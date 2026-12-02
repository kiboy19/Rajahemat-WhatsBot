<?php

namespace App\Domains\Waha\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyWahaHmacMiddleware
{
    private const ALLOWED_ALGORITHMS = ['sha512', 'sha256'];

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('waha.webhook_hmac_secret', '');
        if ($secret === '') {
            Log::error('WAHA webhook rejected: webhook_hmac_secret is not configured.');

            return response()->json(['error' => 'Webhook misconfigured'], 500);
        }

        $algorithm = strtolower(trim((string) $request->header('X-Webhook-Hmac-Algorithm', 'sha512')));
        if (! in_array($algorithm, self::ALLOWED_ALGORITHMS, true)) {
            Log::warning('WAHA webhook rejected: disallowed HMAC algorithm.', ['algorithm' => $algorithm]);

            return response()->json(['error' => 'Invalid webhook signature'], 401);
        }

        $provided = strtolower(trim((string) $request->header('X-Webhook-Hmac', '')));
        if ($provided === '') {
            Log::warning('WAHA webhook rejected: missing HMAC header.');

            return response()->json(['error' => 'Invalid webhook signature'], 401);
        }

        $rawBody = $request->getContent();
        $expected = hash_hmac($algorithm, $rawBody, $secret);

        if (! hash_equals($expected, $provided)) {
            Log::warning('WAHA webhook rejected: HMAC signature mismatch.');

            return response()->json(['error' => 'Invalid webhook signature'], 401);
        }

        return $next($request);
    }
}
