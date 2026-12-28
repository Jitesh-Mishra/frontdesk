<?php

namespace App\Jobs;

use App\Jobs\Concerns\ReportsFailureToSlack;
use App\Models\Event;
use App\Services\Ghl\GhlClient;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class StartOutboundCall implements ShouldQueue
{
    use Queueable, ReportsFailureToSlack;

    /** No retries: a customer must not be called twice. Failures are reported to Slack. */
    public int $tries = 1;

    public function __construct(
        public Event $event,
        public string $responseUrl,
        public ?string $reason = null,
    ) {}

    public function handle(GhlClient $ghl, SlackClient $slack): void
    {
        $ghl->startOutboundCall($this->event->contact_id, $this->reason);
        $this->event->update(['processed_at' => now()]);

        // "Started" only means GHL accepted the request; GHL decides when the phone rings.
        $name = SlackClient::escape($this->event->contact_name);
        $slack->respond($this->responseUrl, "Outbound call started for {$name}. GHL places it within the calling window (one call per number per day).");
    }
}
