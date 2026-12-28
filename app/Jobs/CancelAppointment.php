<?php

namespace App\Jobs;

use App\Jobs\Concerns\ReportsFailureToSlack;
use App\Models\Event;
use App\Services\Ghl\Appointments;
use App\Services\Ghl\GhlClient;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CancelAppointment implements ShouldQueue
{
    use Queueable, ReportsFailureToSlack;

    /** No retries: cancelling can make GHL text the customer. */
    public int $tries = 1;

    public function __construct(
        public Event $event,
        public string $responseUrl,
        public string $appointmentId,
        public ?array $appointment = null,   // what is being cancelled, for the confirmation text
    ) {}

    public function handle(GhlClient $ghl, SlackClient $slack): void
    {
        $ghl->cancelAppointment($this->appointmentId);
        $this->event->update(['processed_at' => now()]);

        $name = SlackClient::escape($this->event->contact_name);

        if ($this->appointment === null) {
            $slack->respond($this->responseUrl, "Cancelled today's appointment for {$name}.");

            return;
        }

        $service = Appointments::service($this->appointment);
        $slack->respond($this->responseUrl, sprintf(
            'Cancelled: %s, %s%s.',
            $name,
            Appointments::when($this->appointment),
            $service === '' ? '' : ' ('.SlackClient::escape($service).')',
        ));
    }
}
