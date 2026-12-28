<?php

use App\Jobs\NotifySlackOfEvent;
use App\Models\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.ghl.webhook_secret' => 'test-secret']);
    Queue::fake();   // record dispatched jobs instead of running them
});

function bookingPayload(array $overrides = []): array
{
    return array_merge([
        'event_type' => 'appointment_booked',
        'contact_id' => 'contact_maria_lopez',
        'contact_name' => 'Maria Lopez',
        'appointment_id' => 'appt_1001',
        'appointment_time' => 'Tue, Dec 8, 2026 9:00 AM',
        'direction' => 'inbound',
        'issue' => 'AC not cooling',
        'phone' => '+13105550101',   // extra field we must NOT store
    ], $overrides);
}

it('saves the event and dispatches the Slack job', function () {
    $this->postJson('/webhooks/ghl', bookingPayload(), ['X-Webhook-Secret' => 'test-secret'])
        ->assertOk()
        ->assertJson(['status' => 'accepted']);

    $event = Event::sole();   // exactly one row, or the test fails

    expect($event->source)->toBe('ghl')
        ->and($event->type)->toBe(Event::APPOINTMENT_BOOKED)
        ->and($event->direction)->toBe('inbound')
        ->and($event->payload['issue'])->toBe('AC not cooling')
        ->and($event->payload)->not->toHaveKey('phone');

    Queue::assertPushed(NotifySlackOfEvent::class, 1);
});

it('ignores a duplicate event', function () {
    $headers = ['X-Webhook-Secret' => 'test-secret'];

    $this->postJson('/webhooks/ghl', bookingPayload(), $headers)->assertOk();
    $this->postJson('/webhooks/ghl', bookingPayload(), $headers)
        ->assertOk()
        ->assertJson(['status' => 'duplicate']);

    expect(Event::count())->toBe(1);
    Queue::assertPushed(NotifySlackOfEvent::class, 1);
});

it('rejects a wrong or missing secret', function (array $headers) {
    $this->postJson('/webhooks/ghl', bookingPayload(), $headers)->assertUnauthorized();

    expect(Event::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'wrong secret' => [['X-Webhook-Secret' => 'nope']],
    'no header' => [[]],
]);

it('rejects an invalid payload with 422', function (array $payload, string $badField) {
    $this->postJson('/webhooks/ghl', $payload, ['X-Webhook-Secret' => 'test-secret'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($badField);

    expect(Event::count())->toBe(0);
})->with([
    'unknown type' => [['event_type' => 'something_else', 'contact_id' => 'c1'], 'event_type'],
    'call without call_id' => [['event_type' => 'call_ended', 'contact_id' => 'c1'], 'call_id'],
    'reply without message' => [['event_type' => 'customer_replied', 'contact_id' => 'c1'], 'message'],
]);
