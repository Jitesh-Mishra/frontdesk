<?php

namespace App\Jobs;

use App\Jobs\Concerns\ReportsFailureToSlack;
use App\Models\Event;
use App\Services\Ghl\Appointments;
use App\Services\Ghl\GhlClient;
use App\Services\Ghl\OutboundCallGuard;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * First step of a slash command: resolve the typed name or appointment code to
 * GHL IDs, then queue the job that performs the action. Unclear input gets a
 * reply and nothing else. /today and /upcoming finish here.
 */
class ResolveSlackCommand implements ShouldQueue
{
    use Queueable, ReportsFailureToSlack;

    /** Look-ahead window for /upcoming, /cancel and appointment calls. */
    public const LOOKAHEAD_DAYS = 14;

    public int $tries = 1;   // never retried automatically

    public function __construct(
        public Event $event,
        public string $responseUrl,
        public string $target,
        public ?string $message = null,   // the text for /text
        public ?string $reason = null,    // why we are calling (/call), or the extra words after a purpose
        public ?string $purpose = null,   // reschedule | cancel | details: "/ava_call <code> <purpose>"
    ) {}

    public function handle(GhlClient $ghl, SlackClient $slack, OutboundCallGuard $guard): void
    {
        match ($this->event->type) {
            'command_today' => $this->finish($slack, $this->todayList($ghl)),
            'command_upcoming' => $this->finish($slack, $this->upcomingList($ghl)),
            'command_cancel' => $this->resolveCancel($ghl, $slack),
            'command_call' => $this->purpose !== null
                ? $this->resolveAppointmentCall($ghl, $slack, $guard)
                : $this->resolveContact($ghl, $slack, $guard),
            default => $this->resolveContact($ghl, $slack, $guard),   // command_text
        };
    }

    /** Reply in Slack and mark the command processed. */
    private function finish(SlackClient $slack, string $text): void
    {
        $slack->respond($this->responseUrl, $text);
        $this->event->update(['processed_at' => now()]);
    }

    /** /call <name> and /text: the name must match exactly one contact. */
    private function resolveContact(GhlClient $ghl, SlackClient $slack, OutboundCallGuard $guard): void
    {
        $contacts = $ghl->findContacts($this->target);

        if ($contacts === [] && $this->event->type === 'command_call' && $this->mentionsKnownCode($ghl)) {
            // A real appointment code followed by an unrecognized purpose.
            $this->finish($slack, 'The purpose must be reschedule, cancel or details. Example: /ava_call '.Str::upper(Str::before($this->target, ' ')).' reschedule');

            return;
        }

        if (count($contacts) !== 1) {
            $this->finish($slack, $this->askForDetail($contacts));

            return;
        }

        $contact = $contacts[0];
        $this->event->update(['contact_id' => $contact['id'], 'contact_name' => $contact['name']]);

        // Safety checks run before anything that could ring a phone.
        if ($this->event->type === 'command_call' && $refusal = $guard->refusalFor($contact)) {
            $this->finish($slack, SlackClient::escape($refusal));

            return;
        }

        match ($this->event->type) {
            'command_call' => StartOutboundCall::dispatch($this->event, $this->responseUrl, $this->reason),
            'command_text' => SendSmsToContact::dispatch($this->event, $this->responseUrl, $this->message),
        };
    }

    /**
     * /ava_call <code> <purpose> [extra]: build the Call Reason from the
     * appointment, apply the same safety checks, then start the call.
     */
    private function resolveAppointmentCall(GhlClient $ghl, SlackClient $slack, OutboundCallGuard $guard): void
    {
        $matches = Appointments::findByCode($this->upcoming($ghl), $this->target);

        if (count($matches) !== 1) {
            $this->finish($slack, $this->codeProblem($matches, '/ava_call CODE '.$this->purpose));

            return;
        }

        $appointment = $matches[0];
        // Looked up by ID rather than name so duplicate names cannot be confused.
        $contact = $ghl->getContact($appointment['contact_id']);
        $this->event->update(['contact_id' => $contact['id'], 'contact_name' => $contact['name']]);

        if ($refusal = $guard->refusalFor($contact)) {
            $this->finish($slack, SlackClient::escape($refusal));

            return;
        }

        StartOutboundCall::dispatch(
            $this->event,
            $this->responseUrl,
            Appointments::callReason($appointment, $this->purpose, $this->reason),
        );
    }

    /**
     * /cancel <code> cancels that appointment. /cancel <name or phone> searches
     * the look-ahead window: a single match is cancelled, several are listed.
     */
    private function resolveCancel(GhlClient $ghl, SlackClient $slack): void
    {
        $appointments = $this->upcoming($ghl);
        $matches = Appointments::findByCode($appointments, $this->target);
        $byCode = $matches !== [];

        if (! $byCode) {
            $contacts = $ghl->findContacts($this->target);

            if ($contacts === []) {
                $this->finish($slack, 'No appointment code or contact matches "'.SlackClient::escape($this->target).'". Try /upcoming to see the codes.');

                return;
            }

            $ids = array_column($contacts, 'id');
            $matches = array_values(array_filter($appointments, fn (array $a) => in_array($a['contact_id'], $ids, true)));

            if ($matches === []) {
                $this->finish($slack, 'No appointments in the next '.self::LOOKAHEAD_DAYS.' days for "'.SlackClient::escape($this->target).'".');

                return;
            }
        }

        if (count($matches) > 1) {
            $this->finish($slack, $this->codeProblem($matches, '/cancel CODE'));

            return;
        }

        $appointment = $matches[0];
        $this->event->update(['contact_id' => $appointment['contact_id'], 'contact_name' => $appointment['contact_name']]);

        CancelAppointment::dispatch($this->event, $this->responseUrl, $appointment['id'], $appointment);
    }

    /** Upcoming appointments with short codes. */
    private function upcoming(GhlClient $ghl): array
    {
        return Appointments::withCodes($ghl->upcomingAppointments(self::LOOKAHEAD_DAYS));
    }

    /** True when the first word is the code of an upcoming appointment. */
    private function mentionsKnownCode(GhlClient $ghl): bool
    {
        $first = Str::before($this->target, ' ');

        return Appointments::looksLikeCode($first)
            && str_contains($this->target, ' ')
            && Appointments::findByCode($this->upcoming($ghl), $first) !== [];
    }

    /** Unknown code, or a code that fits several appointments. */
    private function codeProblem(array $matches, string $example): string
    {
        if ($matches === []) {
            return 'No upcoming appointment has the code "'.SlackClient::escape(Str::upper($this->target)).'". Run /upcoming to see the codes. Usage: '.$example;
        }

        return "More than one appointment fits. Run {$example} with the code you want:\n".$this->appointmentLines($matches);
    }

    private function askForDetail(array $contacts): string
    {
        $target = SlackClient::escape($this->target);

        if ($contacts === []) {
            return "No contact matches \"{$target}\". Try the full name or the phone number.";
        }

        // Only the last 4 digits of the phone number are shown.
        $list = collect($contacts)
            ->values()
            ->map(fn (array $c, int $i) => ($i + 1).'. '.SlackClient::escape($c['name']).' (ends '.substr($c['phone'] ?? '', -4).')')
            ->implode("\n");

        return "More than one contact matches \"{$target}\":\n{$list}\nRun the command again with the full name or the phone number.";
    }

    /** One line per appointment: `A7K2` Tue Dec 29, 11:00 AM  Jitesh Mishra  (AC tune-up) */
    private function appointmentLines(array $appointments): string
    {
        return collect($appointments)->map(function (array $a) {
            $service = Appointments::service($a);

            return sprintf(
                '`%s` %s  %s%s',
                $a['code'],
                Appointments::when($a),
                SlackClient::escape($a['contact_name']),
                $service === '' ? '' : '  ('.SlackClient::escape($service).')',
            );
        })->implode("\n");
    }

    private function upcomingList(GhlClient $ghl): string
    {
        $appointments = $this->upcoming($ghl);

        if ($appointments === []) {
            return 'No appointments in the next '.self::LOOKAHEAD_DAYS.' days.';
        }

        return '*Upcoming appointments, next '.self::LOOKAHEAD_DAYS." days*\n".$this->appointmentLines($appointments)
            ."\nCancel one with /cancel CODE. Call about one with /ava_call CODE reschedule, cancel or details.";
    }

    private function todayList(GhlClient $ghl): string
    {
        $appointments = $ghl->todaysAppointments();

        if ($appointments === []) {
            return 'No appointments today.';
        }

        $timezone = config('services.ghl.timezone');

        $lines = collect($appointments)
            ->sortBy('start_time')
            ->map(fn (array $a) => sprintf(
                '• %s  %s: %s (%s)',
                Carbon::parse($a['start_time'])->setTimezone($timezone)->format('g:i A'),
                SlackClient::escape($a['contact_name']),
                SlackClient::escape($a['title']),
                $a['status'],
            ));

        return "*Today's appointments*\n".$lines->implode("\n");
    }
}
