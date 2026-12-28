<?php

namespace App\Jobs;

use App\Models\Event;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts one event to Slack. Call summaries go to the call-logs channel when
 * one is configured.
 *
 * The only job with retries: a repeated notification is harmless, a repeated
 * call or text to a customer is not.
 */
class NotifySlackOfEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** Seconds to wait before the 2nd, 3rd and 4th attempt. */
    public array $backoff = [10, 60, 300];

    public function __construct(public Event $event) {}

    public function handle(SlackClient $slack): void
    {
        if ($this->event->processed_at !== null) {
            return;   // already posted (the job was delivered twice)
        }

        $url = $this->event->type === Event::CALL_ENDED
        ? config('services.slack.call_logs_webhook_url')
        : null;

        $slack->postToChannel($this->message(), $url);

        $this->event->update(['processed_at' => now()]);
    }

    private function message(): string
    {
        $event = $this->event;
        $payload = $event->payload ?? [];
        $customer = $event->contact_name ?: "contact {$event->contact_id}";
        $source = $event->direction ? "{$event->direction} AI call" : null;

        [$title, $fields] = match ($event->type) {
            Event::CALL_ENDED => ['📞 Call ended', [
                'Customer' => $customer,
                'Source' => $source,
                'Outcome' => $payload['outcome'] ?? null,
                'Summary' => $event->summary,
            ]],
            Event::APPOINTMENT_BOOKED => ['📅 Appointment booked', [
                'Customer' => $customer,
                'Issue' => $payload['issue'] ?? null,
                'When' => $payload['appointment_time'] ?? null,
                'Source' => $source,
                'Summary' => $event->summary,
            ]],
            Event::APPOINTMENT_CANCELLED => ['❌ Appointment cancelled', [
                'Customer' => $customer,
                'When' => $payload['appointment_time'] ?? null,
            ]],
            Event::CUSTOMER_REPLIED => ['💬 Customer replied', [
                'Customer' => $customer,
                'Message' => $event->summary,
            ]],
        };

        $lines = ["*{$title}*"];

        foreach ($fields as $label => $value) {
            if (filled($value)) {   // skip empty values
                $lines[] = "{$label}: ".SlackClient::escape($value);
            }
        }

        return implode("\n", $lines);
    }
}
