<?php

namespace App\Jobs;

use App\Jobs\Concerns\ReportsFailureToSlack;
use App\Models\Event;
use App\Services\Ghl\GhlClient;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendSmsToContact implements ShouldQueue
{
    use Queueable, ReportsFailureToSlack;

    /** No retries: a customer must not be texted twice. Failures are reported to Slack. */
    public int $tries = 1;

    public function __construct(
        public Event $event,
        public string $responseUrl,
        public string $message,
    ) {}

    public function handle(GhlClient $ghl, SlackClient $slack): void
    {
        $ghl->sendSms($this->event->contact_id, $this->message);
        $this->event->update(['processed_at' => now()]);

        $name = SlackClient::escape($this->event->contact_name);
        $slack->respond($this->responseUrl, "Text sent to {$name}.");
    }
}
