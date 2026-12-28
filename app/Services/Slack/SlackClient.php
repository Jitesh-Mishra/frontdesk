<?php

namespace App\Services\Slack;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The two ways we send messages to Slack.
 *
 * Both URLs are secrets, so they are never written to logs or error messages.
 */
class SlackClient
{
    /** Post to the channel through the incoming webhook. Throws if it fails. */
    public function postToChannel(string $text, ?string $url = null): void
    {
        $url = $url ?: (string) config('services.slack.webhook_url');

        if ($url === '') {
            // Local development without a Slack app: log instead of failing.
            if (app()->isLocal()) {
                Log::info("[Slack not configured] channel message:\n".$text);

                return;
            }

            throw new RuntimeException('SLACK_WEBHOOK_URL is not set.');
        }

        $this->post($url, ['text' => $text]);
    }

    /**
     * Reply to a slash command through its response_url. Only the person who
     * typed the command sees it.
     *
     * Never throws: if this reply fails after a call or text already went out,
     * reporting the action as failed would invite a duplicate.
     */
    public function respond(string $responseUrl, string $text): void
    {
        // Only ever send to Slack's own address.
        if (! str_starts_with($responseUrl, 'https://hooks.slack.com/')) {
            if (app()->isLocal()) {
                Log::info("[local test] reply to slash command:\n".$text);
            }

            return;
        }

        try {
            $this->post($responseUrl, ['response_type' => 'ephemeral', 'text' => $text]);
        } catch (Throwable $e) {
            Log::warning('Could not send the Slack follow-up.', ['reason' => $e->getMessage()]);
        }
    }

    /**
     * Escape customer-supplied text before it goes into a Slack message, so a
     * value like "<!channel>" cannot ping the workspace.
     */
    public static function escape(?string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $text);
    }

    private function post(string $url, array $body): void
    {
        try {
            $response = Http::timeout(10)->post($url, $body);
        } catch (Throwable) {
            // The original exception message contains the webhook URL.
            throw new RuntimeException('Could not connect to Slack.');
        }

        if ($response->failed()) {
            throw new RuntimeException('Slack returned HTTP '.$response->status().'.');
        }
    }
}
