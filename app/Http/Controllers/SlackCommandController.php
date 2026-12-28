<?php

namespace App\Http\Controllers;

use App\Jobs\ResolveSlackCommand;
use App\Models\Event;
use App\Services\Ghl\Appointments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Handles /call (also typed as /ava_call), /text, /today, /upcoming and /cancel.
 *
 * Slack requires a response within 3 seconds, so this validates the input,
 * records the command and queues a job. The job talks to GHL and replies later
 * through the response_url.
 */
class SlackCommandController extends Controller
{
    private const USAGE = [
        '/call' => "Usage:\n/ava_call Maria Lopez | confirm your AC tune-up  (the reason after | is optional)\n/ava_call A7K2 reschedule  (code from /upcoming, then reschedule, cancel or details, then optional extra text)",
        '/text' => 'Usage: /text Maria Lopez: your technician is on the way',
        '/today' => 'Usage: /today',
        '/upcoming' => 'Usage: /upcoming  (booked appointments in the next 14 days, each with a short code)',
        '/cancel' => 'Usage: /cancel A7K2  (code from /upcoming) or /cancel Maria Lopez  (name or phone number)',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'command' => ['required', 'in:/call,/ava_call,/text,/today,/upcoming,/cancel'],
            'text' => ['nullable', 'string', 'max:2000'],
            'user_id' => ['required', 'string'],
            'trigger_id' => ['required', 'string', 'max:200'],   // unique per command typed
            'response_url' => ['required', 'string', 'url'],
        ]);

        $command = $data['command'] === '/ava_call' ? '/call' : $data['command'];
        $target = trim(str_replace('`', '', $data['text'] ?? ''));
        $message = null;
        $reason = null;
        $purpose = null;

        // "/text Maria Lopez: on our way": split at the first colon.
        if ($command === '/text') {
            [$target, $message] = array_map('trim', explode(':', $target, 2) + [1 => '']);
        }

        if ($command === '/call') {
            // "/ava_call A7K2 reschedule <extra>": appointment code, purpose, optional extra text.
            $words = preg_split('/\s+/', $target, 3, PREG_SPLIT_NO_EMPTY);

            if (! str_contains($target, '|')
                && count($words) >= 2
                && Appointments::looksLikeCode($words[0])
                && in_array(strtolower($words[1]), Appointments::PURPOSES, true)) {
                $target = $words[0];
                $purpose = strtolower($words[1]);
                $reason = isset($words[2]) ? Str::limit($words[2], 200, '') : null;
            } else {
                // "/ava_call Maria Lopez | confirm your AC tune-up": split at the first pipe.
                [$target, $reason] = array_map('trim', explode('|', $target, 2) + [1 => '']);
                $reason = $reason === '' ? null : Str::limit($reason, 200, '');
            }
        }

        if (! in_array($command, ['/today', '/upcoming'], true) && $target === '' || ($command === '/text' && $message === '')) {
            return $this->reply(self::USAGE[$command]);
        }

        $isNew = DB::transaction(function () use ($data, $command, $target, $message, $reason, $purpose) {
            // Idempotency: Slack redelivers a command with the same trigger_id.
            $event = Event::createOrFirst(
                ['source' => 'slack', 'external_id' => $data['trigger_id']],
                [
                    'type' => 'command_'.ltrim($command, '/'),
                    // The message text is intentionally not stored.
                    'payload' => ['slack_user_id' => $data['user_id']],
                ],
            );

            if ($event->wasRecentlyCreated) {
                ResolveSlackCommand::dispatch($event, $data['response_url'], $target, $message, $reason, $purpose);
            }

            return $event->wasRecentlyCreated;
        });

        return $this->reply($isNew ? 'Working on it...' : 'Already received, not running it again.');
    }

    private function reply(string $text): JsonResponse
    {
        return response()->json(['response_type' => 'ephemeral', 'text' => $text]);
    }
}
