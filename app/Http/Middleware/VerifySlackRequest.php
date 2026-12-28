<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks every slash command, in order:
 *   1. the timestamp is recent (rejects replays)
 *   2. the signature proves Slack sent it
 *   3. the user is on the allow list
 *
 * https://docs.slack.dev/authentication/verifying-requests-from-slack
 */
class VerifySlackRequest
{
    private const MAX_AGE_SECONDS = 300;   // 5 minutes

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.slack.signing_secret');
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $signature = (string) $request->header('X-Slack-Signature');

        if (! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            abort(401, 'Request is too old.');
        }

        // Slack signs "v0:<timestamp>:<raw body>" with the signing secret (HMAC SHA-256).
        $expected = 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$request->getContent()}", $secret);

        if ($secret === '' || ! hash_equals($expected, $signature)) {
            abort(401, 'Invalid Slack signature.');
        }

        $userId = (string) $request->input('user_id');

        if (! in_array($userId, config('services.slack.allowed_user_ids'), true)) {
            // Slack only displays the text of a 200 response. The command
            // itself does not run.
            return response()->json([
                'response_type' => 'ephemeral',
                'text' => 'You are not allowed to use this command. Your Slack user ID is '.preg_replace('/\W/', '', $userId).'.',
            ]);
        }

        return $next($request);
    }
}
