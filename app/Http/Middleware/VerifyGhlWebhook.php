<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates GHL webhooks with the shared secret sent in X-Webhook-Secret.
 */
class VerifyGhlWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.ghl.webhook_secret');
        $given = (string) $request->header('X-Webhook-Secret');

        // Constant-time comparison. An unset secret rejects every request.
        if ($expected === '' || ! hash_equals($expected, $given)) {
            abort(401, 'Invalid webhook secret.');
        }

        // If this moves to marketplace app webhooks, verify the X-GHL-Signature
        // header here instead (Ed25519 signature of the raw body).

        return $next($request);
    }
}
