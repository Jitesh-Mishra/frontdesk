<?php

use App\Jobs\NotifySlackOfEvent;
use App\Models\Event;
use App\Services\Slack\SlackClient;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['services.slack.webhook_url' => 'https://hooks.slack.test/services/fake']));

function bookedEvent(array $overrides = []): Event
{
    return Event::create(array_merge([
        'source' => 'ghl',
        'type' => Event::APPOINTMENT_BOOKED,
        'external_id' => 'appointment_booked:appt_1',
        'direction' => 'inbound',
        'contact_id' => 'c1',
        'contact_name' => 'Maria Lopez',
        'summary' => 'Unit runs but blows warm air.',
        'payload' => ['issue' => 'AC not cooling', 'appointment_time' => 'Tue 9:00 AM'],
    ], $overrides));
}

it('posts a readable booking message and marks the event processed', function () {
    Http::fake();
    $event = bookedEvent();

    (new NotifySlackOfEvent($event))->handle(app(SlackClient::class));

    Http::assertSent(fn ($request) => $request['text'] === implode("\n", [
        '*📅 Appointment booked*',
        'Customer: Maria Lopez',
        'Issue: AC not cooling',
        'When: Tue 9:00 AM',
        'Source: inbound AI call',
        'Summary: Unit runs but blows warm air.',
    ]));
    expect($event->fresh()->processed_at)->not->toBeNull();
});

it('escapes customer text so it cannot ping the channel', function () {
    Http::fake();

    (new NotifySlackOfEvent(bookedEvent(['summary' => '<!channel> hi'])))->handle(app(SlackClient::class));

    Http::assertSent(fn ($request) => str_contains($request['text'], '&lt;!channel&gt; hi'));
});

it('throws when Slack fails, so the queue retries it', function () {
    Http::fake(['*' => Http::response('nope', 500)]);
    $event = bookedEvent();

    expect(fn () => (new NotifySlackOfEvent($event))->handle(app(SlackClient::class)))
        ->toThrow(RuntimeException::class, 'Slack returned HTTP 500.');

    expect($event->fresh()->processed_at)->toBeNull();
});
