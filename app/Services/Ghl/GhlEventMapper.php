<?php

namespace App\Services\Ghl;

use App\Models\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The only place that knows the shape of the GHL webhook payload: the JSON body
 * configured in each workflow's Custom Webhook action. A change in what GHL
 * sends should only require a change here.
 */
class GhlEventMapper
{
    /** GHL "event_type" value => our internal event name. */
    private const TYPES = [
        'call_ended' => Event::CALL_ENDED,
        'appointment_booked' => Event::APPOINTMENT_BOOKED,
        'appointment_cancelled' => Event::APPOINTMENT_CANCELLED,
        'customer_replied' => Event::CUSTOMER_REPLIED,
    ];

    /** Validation rules for the incoming body. */
    public function rules(): array
    {
        return [
            'event_type' => ['required', 'string', Rule::in(array_keys(self::TYPES))],
            'contact_id' => ['required', 'string', 'max:100'],
            'contact_name' => ['nullable', 'string', 'max:200'],
            'direction' => ['nullable', Rule::in(['inbound', 'outbound'])],
            'call_id' => ['required_if:event_type,call_ended', 'nullable', 'string', 'max:100'],
            'appointment_id' => ['required_if:event_type,appointment_booked,appointment_cancelled', 'nullable', 'string', 'max:100'],
            'appointment_time' => ['required_if:event_type,appointment_booked', 'nullable', 'string', 'max:100'],
            'message' => ['required_if:event_type,customer_replied', 'nullable', 'string', 'max:5000'],
            'message_id' => ['nullable', 'string', 'max:100'],
            'occurred_at' => ['nullable', 'string', 'max:100'],
            'outcome' => ['nullable', 'string', 'max:200'],
            'issue' => ['nullable', 'string', 'max:500'],
            'summary' => ['nullable', 'string', 'max:10000'],
        ];
    }

    /** Turn a validated body into the columns of an events row. */
    public function map(array $data): array
    {
        $type = self::TYPES[$data['event_type']];

        // For a customer reply, the message itself is the summary.
        $summary = $type === Event::CUSTOMER_REPLIED ? $data['message'] : ($data['summary'] ?? null);

        return [
            'source' => 'ghl',
            'type' => $type,
            'external_id' => $this->externalId($type, $data),
            'direction' => $data['direction'] ?? null,
            'contact_id' => $data['contact_id'],
            'contact_name' => $data['contact_name'] ?? null,
            // Truncated to what the Slack message needs.
            'summary' => $summary === null ? null : Str::limit($summary, 1000),
            // Allow-list of stored fields: transcripts, phone numbers and any
            // other data GHL sends are deliberately dropped.
            'payload' => array_filter([
                'appointment_id' => $data['appointment_id'] ?? null,
                'appointment_time' => $data['appointment_time'] ?? null,
                'issue' => $data['issue'] ?? null,
                'outcome' => $data['outcome'] ?? null,
            ]),
        ];
    }

    /**
     * A stable ID for idempotency: identical for a redelivery, different for a
     * new occurrence. Workflow webhooks carry no delivery ID of their own.
     */
    private function externalId(string $type, array $data): string
    {
        $key = match ($type) {
            Event::CALL_ENDED => $data['call_id'],
            // Includes the time so a rescheduled appointment is announced again.
            Event::APPOINTMENT_BOOKED => $data['appointment_id'].':'.$data['appointment_time'],
            Event::APPOINTMENT_CANCELLED => $data['appointment_id'],
            // Without a message_id, hash the content. occurred_at keeps two
            // identical replies ("yes") from collapsing into one event.
            Event::CUSTOMER_REPLIED => $data['message_id']
                ?? hash('sha256', $data['contact_id'].'|'.$data['message'].'|'.($data['occurred_at'] ?? '')),
        };

        return $type.':'.$key;
    }
}
