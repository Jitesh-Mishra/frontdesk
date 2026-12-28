<?php

use App\Jobs\ResolveSlackCommand;
use App\Jobs\SendSmsToContact;
use App\Jobs\StartOutboundCall;
use App\Models\Event;
use App\Services\Ghl\FakeGhlClient;
use App\Services\Ghl\GhlClient;
use App\Services\Ghl\GhlException;
use App\Services\Slack\SlackClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;

const RESPONSE_URL = 'https://hooks.slack.com/commands/T000/1/abc';

beforeEach(function () {
    // 10 AM Pacific, inside the calling window.
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00', 'America/Los_Angeles'));

    config([
        'services.slack.signing_secret' => 'test-signing-secret',
        'services.slack.allowed_user_ids' => ['U_ALLOWED'],
    ]);
    Http::fake();   // pretend Slack, so follow-up replies can be inspected
});

/** Send a slash command with a valid Slack signature. */
function slackCommand(string $command, string $text = '', array $options = []): TestResponse
{
    $fields = [
        'command' => $command,
        'text' => $text,
        'user_id' => $options['user_id'] ?? 'U_ALLOWED',
        'trigger_id' => $options['trigger_id'] ?? 'trigger-1',
        'response_url' => RESPONSE_URL,
    ];

    $body = http_build_query($fields);
    $timestamp = $options['timestamp'] ?? now()->timestamp;
    $secret = $options['secret'] ?? 'test-signing-secret';

    return test()->call('POST', '/slack/commands', $fields, [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", $secret),
    ], $body);
}

function assertSlackReplyContains(string $needle): void
{
    Http::assertSent(fn ($request) => $request->url() === RESPONSE_URL
        && str_contains($request['text'], $needle));
}

it('rejects a bad signature', function () {
    Bus::fake();

    slackCommand('/call', 'James', ['secret' => 'wrong'])->assertUnauthorized();

    expect(Event::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('rejects a request older than 5 minutes', function () {
    Bus::fake();

    slackCommand('/call', 'James', ['timestamp' => now()->subMinutes(6)->timestamp])->assertUnauthorized();

    expect(Event::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('refuses a Slack user who is not on the list', function () {
    Bus::fake();

    slackCommand('/call', 'James', ['user_id' => 'U_STRANGER'])
        ->assertOk()
        ->assertSee('not allowed');

    expect(Event::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('acknowledges right away and queues the work', function () {
    Bus::fake();

    slackCommand('/call', 'James')->assertOk()->assertJson(['text' => 'Working on it...']);

    Bus::assertDispatched(ResolveSlackCommand::class);
    expect(Event::sole()->type)->toBe('command_call');
});

it('asks for more detail, with a numbered list, when a name is ambiguous', function () {
    // Fake only the call job so the resolving job still runs.
    Bus::fake([StartOutboundCall::class]);

    slackCommand('/call', 'Maria')->assertOk();

    assertSlackReplyContains('More than one contact');
    assertSlackReplyContains('1. Maria Lopez (ends 0101)');
    assertSlackReplyContains('2. Maria Chen (ends 0102)');
    Bus::assertNotDispatched(StartOutboundCall::class);
});

it('dispatches the call job for a unique name', function () {
    Bus::fake([StartOutboundCall::class]);

    slackCommand('/call', 'Maria Lopez')->assertOk();

    Bus::assertDispatched(StartOutboundCall::class, fn (StartOutboundCall $job) => $job->event->contact_id === 'contact_maria_lopez');
});

it('does not start a second call when Slack delivers a command twice', function () {
    Bus::fake([StartOutboundCall::class]);

    slackCommand('/call', 'James Carter')->assertOk();
    slackCommand('/call', 'James Carter')->assertOk()->assertSee('Already received');

    Bus::assertDispatchedTimes(StartOutboundCall::class, 1);
    expect(Event::count())->toBe(1);
});

it('reports success after starting the call', function () {
    slackCommand('/call', 'James Carter')->assertOk();

    assertSlackReplyContains('Outbound call started for James Carter');
});

it('splits /text into who and message without storing the message', function () {
    Bus::fake([SendSmsToContact::class]);

    slackCommand('/text', 'Priya: on our way, ETA 3:00')->assertOk();

    Bus::assertDispatched(SendSmsToContact::class, fn (SendSmsToContact $job) => $job->message === 'on our way, ETA 3:00');
    expect(json_encode(Event::sole()->toArray()))->not->toContain('on our way');
});

it('lists today and cancels an appointment by name', function () {
    slackCommand('/today', '', ['trigger_id' => 't1'])->assertOk();
    slackCommand('/cancel', 'Priya Nair', ['trigger_id' => 't2'])->assertOk();   // her only booking today is 3 PM

    assertSlackReplyContains('9:00 AM  Maria Lopez: AC not cooling');
    assertSlackReplyContains('Cancelled: Priya Nair, Tue Dec 8, 3:00 PM (Thermostat install).');
});

it('never retries a job that contacts a customer, and reports the failure', function () {
    foreach ([StartOutboundCall::class, SendSmsToContact::class] as $job) {
        expect((new ReflectionClass($job))->getProperty('tries')->getDefaultValue())->toBe(1);
    }

    $ghl = Mockery::mock(GhlClient::class);
    $ghl->shouldReceive('startOutboundCall')->once()->andThrow(new GhlException('Calling is not enabled.'));

    $event = Event::create(['source' => 'slack', 'type' => 'command_call', 'external_id' => 't9', 'contact_id' => 'c1']);
    $job = new StartOutboundCall($event, RESPONSE_URL);

    // The queue worker calls failed() once the only attempt throws.
    expect(fn () => $job->handle($ghl, app(SlackClient::class)))->toThrow(GhlException::class);
    $job->failed(new GhlException('Calling is not enabled.'));

    assertSlackReplyContains('Failed: Calling is not enabled.');
});

it('splits /call into a name and an optional reason', function (string $text, string $name, ?string $reason) {
    Bus::fake([StartOutboundCall::class]);

    slackCommand('/call', $text)->assertOk();

    Bus::assertDispatched(StartOutboundCall::class, fn (StartOutboundCall $job) => $job->event->contact_name === $name
        && $job->reason === $reason);
})->with([
    'with a reason' => ['James Carter | confirm your AC tune-up', 'James Carter', 'confirm your AC tune-up'],
    'extra spaces' => ['  James Carter   |   confirm   ', 'James Carter', 'confirm'],
    'a pipe in the reason' => ['James Carter | a | b', 'James Carter', 'a | b'],
    'no reason' => ['James Carter', 'James Carter', null],
    'empty reason' => ['James Carter |', 'James Carter', null],
]);

it('passes the reason to GHL and falls back to the default when there is none', function () {
    $ghl = Mockery::mock(GhlClient::class);
    $ghl->shouldReceive('findContacts')->andReturnUsing(fn (string $query) => (new FakeGhlClient)->findContacts($query));
    $ghl->shouldReceive('startOutboundCall')->once()->with('contact_james_carter', 'confirm your AC tune-up');
    $ghl->shouldReceive('startOutboundCall')->once()->with('contact_priya_nair', null);
    app()->instance(GhlClient::class, $ghl);

    slackCommand('/call', 'James Carter | confirm your AC tune-up', ['trigger_id' => 'a'])->assertOk();
    slackCommand('/call', 'Priya Nair', ['trigger_id' => 'b'])->assertOk();
});

it('refuses to call a contact who has Do Not Disturb on', function () {
    Bus::fake([StartOutboundCall::class]);

    slackCommand('/call', 'Sam Rivera')->assertOk();

    assertSlackReplyContains('Do Not Disturb');
    Bus::assertNotDispatched(StartOutboundCall::class);
});

it('refuses to call outside 8 AM to 8 PM in the business time zone', function (string $localTime) {
    Bus::fake([StartOutboundCall::class]);
    Carbon::setTestNow(Carbon::parse("2026-12-08 {$localTime}", 'America/Los_Angeles'));

    slackCommand('/call', 'James Carter')->assertOk();

    assertSlackReplyContains('Calls only go out between 8 AM and 8 PM');
    Bus::assertNotDispatched(StartOutboundCall::class);
})->with(['too early' => ['07:59'], 'at closing time' => ['20:00'], 'late night' => ['23:30']]);

it('allows a call at the very start and end of the window', function (string $localTime) {
    Bus::fake([StartOutboundCall::class]);
    Carbon::setTestNow(Carbon::parse("2026-12-08 {$localTime}", 'America/Los_Angeles'));

    slackCommand('/call', 'James Carter')->assertOk();

    Bus::assertDispatched(StartOutboundCall::class);
})->with([['08:00'], ['19:59']]);

it('does not apply the calling hours to /text', function () {
    Bus::fake([SendSmsToContact::class]);
    Carbon::setTestNow(Carbon::parse('2026-12-08 23:30', 'America/Los_Angeles'));

    slackCommand('/text', 'Priya: hello')->assertOk();

    Bus::assertDispatched(SendSmsToContact::class);
});

it('shows usage when /call has no name', function () {
    Bus::fake();

    slackCommand('/call', ' | just a reason')->assertOk()->assertSee('Usage:');

    Bus::assertNothingDispatched();
});

// ---------------------------------------------------------------- /upcoming, /cancel, /ava_call <code>
// Sample data at the pinned time (Tue Dec 8, 10:00 AM): James 11:00 today (1002), Priya 3 PM today (1003),
// Maria Chen Thu Dec 10 10:00 (2001), James Sun Dec 13 2 PM (2002). Excluded: Maria Lopez 9 AM today (past),
// a cancelled booking (2003) and one 30 days out (2004).

/** The fake client wrapped in a Mockery mock, so a test can override a method or assert on calls. */
function spyOnGhl(array $overrides = []): MockInterface
{
    $fake = new FakeGhlClient;
    $ghl = Mockery::mock(GhlClient::class);

    foreach (['findContacts', 'upcomingAppointments', 'getContact', 'todaysAppointments'] as $method) {
        if (! isset($overrides[$method])) {
            $ghl->shouldReceive($method)->andReturnUsing(fn (...$args) => $fake->$method(...$args));
        }
    }

    foreach ($overrides as $method => $callback) {
        $ghl->shouldReceive($method)->andReturnUsing($callback);
    }

    app()->instance(GhlClient::class, $ghl);

    return $ghl;
}

it('lists upcoming appointments with codes, soonest first, without cancelled or out of range ones', function () {
    slackCommand('/upcoming')->assertOk();

    assertSlackReplyContains('`1002` Tue Dec 8, 11:00 AM  James Carter  (Furnace tune-up)');
    assertSlackReplyContains('`1003` Tue Dec 8, 3:00 PM  Priya Nair  (Thermostat install)');
    assertSlackReplyContains('`2001` Thu Dec 10, 10:00 AM  Maria Chen  (AC tune-up)');   // notes win over the title
    assertSlackReplyContains('`2002` Sun Dec 13, 2:00 PM  James Carter  (Duct cleaning)');

    Http::assertSent(function ($request) {
        $text = $request['text'] ?? '';

        return $request->url() === RESPONSE_URL
            && ! str_contains($text, '2003')                 // cancelled
            && ! str_contains($text, '2004')                 // 30 days away
            && ! str_contains($text, 'Maria Lopez')          // 9 AM today is already past
            && strpos($text, '`1002`') < strpos($text, '`2001`')
            && strpos($text, '`2001`') < strpos($text, '`2002`');
    });
});

it('says so when nothing is booked in the next 14 days', function () {
    spyOnGhl(['upcomingAppointments' => fn () => []]);

    slackCommand('/upcoming')->assertOk();

    assertSlackReplyContains('No appointments in the next 14 days.');
});

it('cancels by code, in any letter case, for an appointment that is not today', function () {
    $ghl = spyOnGhl();
    $ghl->shouldReceive('cancelAppointment')->once()->with('appt_2001');

    slackCommand('/cancel', '2001')->assertOk();

    assertSlackReplyContains('Cancelled: Maria Chen, Thu Dec 10, 10:00 AM (AC tune-up).');
    expect(Event::sole()->contact_name)->toBe('Maria Chen');
});

it('cancels the one appointment found for a name or phone', function () {
    $ghl = spyOnGhl();
    $ghl->shouldReceive('cancelAppointment')->once()->with('appt_2001');

    // "Maria" matches Maria Lopez and Maria Chen, but only Chen has an upcoming booking.
    slackCommand('/cancel', 'Maria')->assertOk();

    assertSlackReplyContains('Cancelled: Maria Chen, Thu Dec 10');
});

it('lists the matches with codes when a name has several appointments, and cancels nothing', function () {
    $ghl = spyOnGhl();
    $ghl->shouldNotReceive('cancelAppointment');

    slackCommand('/cancel', 'James Carter')->assertOk();

    assertSlackReplyContains('`1002` Tue Dec 8, 11:00 AM  James Carter');
    assertSlackReplyContains('`2002` Sun Dec 13, 2:00 PM  James Carter');
    assertSlackReplyContains('/cancel CODE');
});

it('says when a contact has no upcoming appointment, or nobody matches', function () {
    $ghl = spyOnGhl();
    $ghl->shouldNotReceive('cancelAppointment');

    slackCommand('/cancel', 'Sam Rivera', ['trigger_id' => 'a'])->assertOk();   // a contact, nothing booked
    slackCommand('/cancel', 'Nobody Here', ['trigger_id' => 'b'])->assertOk();

    assertSlackReplyContains('No appointments in the next 14 days for "Sam Rivera".');
    assertSlackReplyContains('No appointment code or contact matches "Nobody Here".');
});

it('asks for the code when two appointments share the last 4 characters', function () {
    $appointment = fn (string $id, string $name) => [
        'id' => $id, 'contact_id' => 'c_'.$id, 'contact_name' => $name, 'title' => 'Visit', 'notes' => null,
        'start_time' => now()->addDay()->toIso8601String(), 'status' => 'confirmed',
    ];

    $ghl = spyOnGhl(['upcomingAppointments' => fn () => [$appointment('aaaa1111XYZ9', 'Ann Lee'), $appointment('bbbb2222XYZ9', 'Bo Kim')]]);
    $ghl->shouldNotReceive('cancelAppointment');

    slackCommand('/cancel', 'xyz9')->assertOk();

    assertSlackReplyContains('`11XYZ9` ');   // the two colliding codes grow to 6 characters
    assertSlackReplyContains('`22XYZ9` ');
});

it('starts a call about an appointment and builds the Call Reason from it', function (string $typed, string $reason) {
    $ghl = spyOnGhl();
    $ghl->shouldReceive('startOutboundCall')->once()->with('contact_maria_chen', $reason);

    slackCommand('/ava_call', $typed)->assertOk();

    assertSlackReplyContains('Outbound call started for Maria Chen');
})->with([
    'reschedule' => ['2001 reschedule', 'rescheduling your AC tune-up on Thu Dec 10 at 10:00 AM'],
    'cancel' => ['2001 cancel', 'your AC tune-up on Thu Dec 10 at 10:00 AM, which needs to be cancelled'],
    'details' => ['2001 details', 'a few more details we need for your AC tune-up on Thu Dec 10 at 10:00 AM'],
    'purpose in capitals' => ['2001 RESCHEDULE', 'rescheduling your AC tune-up on Thu Dec 10 at 10:00 AM'],
    'extra text' => ['2001 details Please bring the old filter.', 'a few more details we need for your AC tune-up on Thu Dec 10 at 10:00 AM. Please bring the old filter.'],
]);

it('falls back to the appointment title when there are no notes', function () {
    $ghl = spyOnGhl();
    $ghl->shouldReceive('startOutboundCall')->once()->with('contact_james_carter', 'rescheduling your Duct cleaning on Sun Dec 13 at 2:00 PM');

    slackCommand('/ava_call', '2002 reschedule')->assertOk();
});

it('keeps the name form of /ava_call working', function () {
    $ghl = spyOnGhl();
    $ghl->shouldReceive('startOutboundCall')->once()->with('contact_james_carter', 'confirm your furnace visit');

    slackCommand('/ava_call', 'James Carter | confirm your furnace visit')->assertOk();
});

it('replies with usage for an unknown code, and for an unknown purpose after a real code', function () {
    $ghl = spyOnGhl();
    $ghl->shouldNotReceive('startOutboundCall');

    slackCommand('/ava_call', 'ZZZZ reschedule', ['trigger_id' => 'a'])->assertOk();
    slackCommand('/ava_call', '2001 resched', ['trigger_id' => 'b'])->assertOk();

    assertSlackReplyContains('No upcoming appointment has the code "ZZZZ". Run /upcoming to see the codes.');
    assertSlackReplyContains('The purpose must be reschedule, cancel or details. Example: /ava_call 2001 reschedule');
});

it('runs the same safety checks before calling about an appointment', function (string $problem) {
    $contact = fn (array $changes) => $changes + ['id' => 'contact_maria_chen', 'name' => 'Maria Chen', 'phone' => '+13105550102', 'dnd_call' => false];

    $ghl = spyOnGhl(['getContact' => fn () => $contact(match ($problem) {
        'dnd' => ['dnd_call' => true],
        'no phone' => ['phone' => ''],
        default => [],
    })]);
    $ghl->shouldNotReceive('startOutboundCall');

    if ($problem === 'after hours') {
        Carbon::setTestNow(Carbon::parse('2026-12-08 21:00', 'America/Los_Angeles'));
    }

    slackCommand('/ava_call', '2001 reschedule')->assertOk();

    assertSlackReplyContains(match ($problem) {
        'dnd' => 'Do Not Disturb',
        'no phone' => 'has no phone number',
        'after hours' => 'Calls only go out between 8 AM and 8 PM',
    });
})->with(['dnd', 'no phone', 'after hours']);

it('also refuses a name based call when the contact has no phone', function () {
    $ghl = spyOnGhl(['findContacts' => fn () => [['id' => 'c1', 'name' => 'No Phone', 'phone' => '', 'dnd_call' => false]]]);
    $ghl->shouldNotReceive('startOutboundCall');

    slackCommand('/call', 'No Phone')->assertOk();

    assertSlackReplyContains('No Phone has no phone number in GHL');
});

it('shows usage for /ava_call with no text', function () {
    slackCommand('/ava_call', '')->assertOk()->assertSee('/ava_call A7K2 reschedule', false);
});
