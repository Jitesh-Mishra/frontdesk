<?php

namespace App\Services\Ghl;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * GoHighLevel API v2 client.
 *
 * Conventions:
 *   - One HTTP call per action and no automatic retries, so a customer is never
 *     called or texted twice.
 *   - Every failure becomes a GhlException that is safe to show in Slack: no
 *     token, URL or raw response body.
 */
class RealGhlClient implements GhlClient
{
    /** POST /contacts/search */
    public function findContacts(string $query): array
    {
        $response = $this->send('search contacts', fn () => $this->http()->post('/contacts/search', [
            'locationId' => $this->locationId(),
            'query' => Str::limit(trim($query), 75, ''),   // GHL allows 75 characters at most
            'pageLimit' => 10,
        ]));

        return collect($response->json('contacts', []))
            ->map(fn (array $contact) => [
                'id' => $contact['id'],
                'name' => $this->displayName($contact),
                'phone' => $contact['phone'] ?? '',
                'dnd_call' => $this->callIsBlocked($contact),
            ])
            ->values()
            ->all();
    }

    /**
     * Writes the reason to the contact's "Call Reason" field, then adds the
     * contact to the workflow that places the call. The workflow script reads the
     * field, so the order matters.
     */
    public function startOutboundCall(string $contactId, ?string $reason = null): void
    {
        $workflowId = (string) config('services.ghl.outbound_workflow_id');

        if ($workflowId === '') {
            throw new GhlException('GHL_OUTBOUND_WORKFLOW_ID is not set.');
        }

        $this->send('set the call reason', fn () => $this->http()->put("/contacts/{$contactId}", [
            'customFields' => [[
                'id' => $this->callReasonFieldId(),
                'fieldValue' => filled($reason) ? trim($reason) : 'your recent service request',
            ]],
        ]));

        // Raw body: an empty PHP array would serialize as [] instead of {}.
        $response = $this->send('add the contact to the call workflow', fn () => $this->http()
            ->withBody('{}', 'application/json')
            ->post("/contacts/{$contactId}/workflow/{$workflowId}"));

        if ($response->json('succeeded') !== true) {
            throw new GhlException('GHL did not confirm that the contact was added to the call workflow.');
        }
    }

    /** POST /conversations/messages, type SMS */
    public function sendSms(string $contactId, string $text): void
    {
        $this->send('send the text', fn () => $this->http()->post('/conversations/messages', [
            'type' => 'SMS',
            'contactId' => $contactId,
            'message' => $text,
        ]));
    }

    /** POST /conversations/messages, type Email (the body goes in "html") */
    public function sendEmail(string $contactId, string $subject, string $html): void
    {
        $this->send('send the email', fn () => $this->http()->post('/conversations/messages', [
            'type' => 'Email',
            'contactId' => $contactId,
            'subject' => $subject,
            'html' => $html,
        ]));
    }

    /** The whole of today in GHL_TIMEZONE. Cancelled appointments are included. */
    public function todaysAppointments(): array
    {
        $start = Carbon::now(config('services.ghl.timezone'))->startOfDay();
        // One millisecond before tomorrow (endOfDay() would round up to midnight).
        $end = $start->copy()->addDay()->startOfDay()->getTimestampMs() - 1;

        return $this->fetchAppointments($start->getTimestampMs(), $end);
    }

    /**
     * Now through $days days ahead. GHL widens the range to whole days, so
     * earlier events from today can come back and are dropped here.
     */
    public function upcomingAppointments(int $days): array
    {
        $days = max(1, min($days, 60));
        $now = Carbon::now(config('services.ghl.timezone'));
        $until = $now->copy()->addDays($days);

        return collect($this->fetchAppointments($now->getTimestampMs(), $until->getTimestampMs()))
            ->reject(fn (array $a) => strtolower($a['status']) === 'cancelled')
            ->filter(fn (array $a) => Carbon::parse($a['start_time'])->between($now, $until))
            ->values()
            ->all();
    }

    /** GET /contacts/{id} */
    public function getContact(string $contactId): array
    {
        $contact = $this->send('look up a contact', fn () => $this->http()->get("/contacts/{$contactId}"))->json('contact', []);

        return [
            'id' => $contact['id'] ?? $contactId,
            'name' => $this->displayName($contact),
            'phone' => $contact['phone'] ?? '',
            'dnd_call' => $this->callIsBlocked($contact),
        ];
    }

    /**
     * GET /calendars/events for a time range (epoch milliseconds), plus one
     * contact lookup per person for the display name. Sorted by start time.
     */
    private function fetchAppointments(int $startMs, int $endMs): array
    {
        $calendarId = (string) config('services.ghl.calendar_id');

        if ($calendarId === '') {
            throw new GhlException('GHL_CALENDAR_ID is not set.');
        }

        $response = $this->send('list appointments', fn () => $this->http()->get('/calendars/events', [
            'locationId' => $this->locationId(),
            'calendarId' => $calendarId,
            'startTime' => $startMs,   // epoch milliseconds
            'endTime' => $endMs,
        ]));

        $names = [];   // contact ID => name, so each contact is looked up once

        return collect($response->json('events', []))
            ->reject(fn (array $event) => ($event['deleted'] ?? false) === true)
            ->map(function (array $event) use (&$names) {
                $contactId = $event['contactId'] ?? '';
                $names[$contactId] ??= $this->contactName($contactId);

                return [
                    'id' => $event['id'],
                    'contact_id' => $contactId,
                    'contact_name' => $names[$contactId],
                    'title' => $event['title'] ?? 'Appointment',
                    'notes' => filled($event['notes'] ?? null) ? (string) $event['notes'] : null,
                    'start_time' => (string) $event['startTime'],
                    'status' => $event['appointmentStatus'] ?? 'unknown',
                ];
            })
            ->sortBy(fn (array $a) => Carbon::parse($a['start_time'])->getTimestamp())
            ->values()
            ->all();
    }

    /**
     * PUT /calendars/events/appointments/{id}. "toNotify" defaults to true, so
     * GHL's cancellation workflow runs and posts the Slack notification.
     */
    public function cancelAppointment(string $appointmentId): void
    {
        $this->send('cancel the appointment', fn () => $this->http()->put("/calendars/events/appointments/{$appointmentId}", [
            'appointmentStatus' => 'cancelled',
        ]));
    }

    /** A request with the base URL, bearer token and Version header applied. */
    private function http(): PendingRequest
    {
        $token = (string) config('services.ghl.token');

        if ($token === '') {
            throw new GhlException('GHL_PRIVATE_TOKEN is not set.');
        }

        return Http::baseUrl(config('services.ghl.base_url'))
            ->withToken($token)
            ->withHeaders(['Version' => config('services.ghl.api_version')])
            ->acceptJson()
            ->timeout(15);
    }

    private function locationId(): string
    {
        $id = (string) config('services.ghl.location_id');

        return $id !== '' ? $id : throw new GhlException('GHL_LOCATION_ID is not set.');
    }

    /**
     * Run one HTTP call and convert every failure into a GhlException.
     *
     * @param  callable(): Response  $call
     */
    private function send(string $action, callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            // The request may or may not have reached GHL.
            throw new GhlException("Could not reach GHL to {$action}. It may or may not have gone through, so check GHL before trying again.");
        }

        if ($response->successful()) {
            return $response;
        }

        $detail = $this->errorDetail($response);

        throw new GhlException(match (true) {
            $response->status() === 401 => "GHL rejected the access token while trying to {$action} (401). Check GHL_PRIVATE_TOKEN and its scopes.",
            $response->status() === 403 => "GHL says the token is not allowed to {$action} (403). Check the Private Integration scopes.",
            $response->status() === 404 => "GHL could not find what was needed to {$action} (404). The contact, appointment or workflow may have been deleted.",
            $response->status() === 422 => "GHL refused to {$action} (422){$detail}",
            $response->status() === 429 => "GHL is rate limiting us while trying to {$action} (429). Wait a minute and try again.",
            $response->serverError() => "GHL had a server error while trying to {$action} ({$response->status()}). Try again shortly.",
            default => "GHL returned HTTP {$response->status()} while trying to {$action}.",
        });
    }

    /** GHL's error text, shortened. It describes the request, not our credentials. */
    private function errorDetail(Response $response): string
    {
        $message = $response->json('message');

        if (is_array($message)) {
            $message = implode('; ', array_map('strval', $message));
        }

        return filled($message) ? ': '.Str::limit(strip_tags((string) $message), 200) : '.';
    }

    /** ID of the "Call Reason" contact custom field, cached for a day. */
    private function callReasonFieldId(): string
    {
        $name = (string) config('services.ghl.call_reason_field_name');

        return Cache::remember('ghl.call_reason_field_id', now()->addDay(), function () use ($name) {
            $response = $this->send('look up the custom fields', fn () => $this->http()
                ->get('/locations/'.$this->locationId().'/customFields', ['model' => 'contact']));

            $field = collect($response->json('customFields', []))
                ->first(fn (array $field) => strcasecmp($field['name'] ?? '', $name) === 0);

            // Throwing inside remember() caches nothing, so creating the field takes effect immediately.
            return $field['id'] ?? throw new GhlException("GHL has no contact custom field named \"{$name}\". Create it (Settings, Custom Fields) and try again.");
        });
    }

    private function contactName(string $contactId): string
    {
        if ($contactId === '') {
            return 'Unknown contact';
        }

        try {
            $contact = $this->send('look up a contact', fn () => $this->http()->get("/contacts/{$contactId}"))->json('contact', []);
        } catch (GhlException) {
            return 'Unknown contact';   // one missing name must not break the whole /today list
        }

        return $this->displayName($contact);
    }

    private function displayName(array $contact): string
    {
        $name = $contact['contactName'] ?? $contact['name'] ?? trim(($contact['firstName'] ?? '').' '.($contact['lastName'] ?? ''));

        return $name !== '' ? Str::title($name) : 'Unnamed contact';
    }

    /**
     * True when the contact must not be phoned: global DND, or the Call channel
     * set to active or permanent. Search results key the channel "Call" and
     * get-contact keys it "call", so both are checked.
     */
    private function callIsBlocked(array $contact): bool
    {
        if (($contact['dnd'] ?? false) === true) {
            return true;
        }

        $settings = $contact['dndSettings'] ?? [];
        $call = $settings['Call'] ?? $settings['call'] ?? [];

        return in_array($call['status'] ?? 'inactive', ['active', 'permanent'], true);
    }
}
