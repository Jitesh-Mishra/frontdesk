<?php

use App\Services\Ghl\FakeGhlClient;
use App\Services\Ghl\GhlClient;
use App\Services\Ghl\GhlException;
use App\Services\Ghl\RealGhlClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const BASE = 'https://services.leadconnectorhq.com';
const TOKEN = 'test-token-do-not-leak';

beforeEach(function () {
    Cache::flush();
    config([
        'services.ghl.token' => TOKEN,
        'services.ghl.location_id' => 'loc_1',
        'services.ghl.calendar_id' => 'cal_1',
        'services.ghl.outbound_workflow_id' => 'wf_1',
        'services.ghl.timezone' => 'America/Los_Angeles',
    ]);
});

function ghl(): RealGhlClient
{
    return new RealGhlClient;
}

/** Every request carries the token and the Version header. */
function assertAllRequestsAuthenticated(): void
{
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.TOKEN)
        && $r->hasHeader('Version', 'v3')
        && str_starts_with($r->url(), BASE));
}

// ---- choosing the client

it('uses the fake client by default and the real one when GHL_DRIVER=real', function (string $driver, string $class) {
    config(['services.ghl.driver' => $driver]);

    expect(app(GhlClient::class))->toBeInstanceOf($class);
})->with([['fake', FakeGhlClient::class], ['real', RealGhlClient::class]]);

// ---- findContacts

it('searches contacts in our location and maps the result', function () {
    Http::fake([BASE.'/contacts/search' => Http::response(['contacts' => [
        ['id' => 'c1', 'contactName' => 'maria lopez', 'phone' => '+13105550101', 'dnd' => false],
        ['id' => 'c2', 'firstName' => 'Sam', 'lastName' => 'Rivera', 'phone' => '+13105550105', 'dnd' => true],
        ['id' => 'c3', 'contactName' => 'Dee', 'dndSettings' => ['Call' => ['status' => 'active']]],
        ['id' => 'c4', 'contactName' => 'Lee', 'dndSettings' => ['call' => ['status' => 'permanent']]],
        ['id' => 'c5', 'contactName' => 'Kim', 'dndSettings' => ['SMS' => ['status' => 'active'], 'Call' => ['status' => 'inactive']]],
    ], 'total' => 5])]);

    $contacts = ghl()->findContacts('maria');

    expect($contacts)->toHaveCount(5)
        ->and($contacts[0])->toBe(['id' => 'c1', 'name' => 'Maria Lopez', 'phone' => '+13105550101', 'dnd_call' => false])
        ->and($contacts[1]['name'])->toBe('Sam Rivera')
        ->and(array_column($contacts, 'dnd_call'))->toBe([false, true, true, true, false]);

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r->url() === BASE.'/contacts/search'
        && $r['locationId'] === 'loc_1'
        && $r['query'] === 'maria'
        && $r['pageLimit'] === 10);
    assertAllRequestsAuthenticated();
});

it('shortens search text to the 75 characters GHL allows', function () {
    Http::fake(['*' => Http::response(['contacts' => []])]);

    ghl()->findContacts(str_repeat('a', 200));

    Http::assertSent(fn (Request $r) => strlen($r['query']) === 75);
});

// ---- startOutboundCall

function fakeCallEndpoints(?array $fields = null): void
{
    Http::fake([
        BASE.'/locations/loc_1/customFields*' => Http::response(['customFields' => $fields ?? [
            ['id' => 'f_other', 'name' => 'Something Else'],
            ['id' => 'f_reason', 'name' => 'Call Reason'],
        ]]),
        BASE.'/contacts/c1' => Http::response(['succeeded' => true]),
        BASE.'/contacts/c1/workflow/wf_1' => Http::response(['succeeded' => true]),
    ]);
}

it('sets the Call Reason field first, then adds the contact to the workflow', function () {
    fakeCallEndpoints();

    ghl()->startOutboundCall('c1', '  confirm your AC tune-up ');

    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->method().' '.str_replace(BASE, '', strtok($pair[0]->url(), '?')))->all();
    expect($sent)->toBe([
        'GET /locations/loc_1/customFields',
        'PUT /contacts/c1',
        'POST /contacts/c1/workflow/wf_1',
    ]);

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r['customFields'] === [['id' => 'f_reason', 'fieldValue' => 'confirm your AC tune-up']]);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r['model'] === 'contact');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/workflow/wf_1') && $r->body() === '{}');
    assertAllRequestsAuthenticated();
});

it('uses the default reason when none is given', function (?string $reason) {
    fakeCallEndpoints();

    ghl()->startOutboundCall('c1', $reason);

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r['customFields'][0]['fieldValue'] === 'your recent service request');
})->with([[null], [''], ['   ']]);

it('looks the field ID up once and caches it', function () {
    fakeCallEndpoints();

    ghl()->startOutboundCall('c1', 'a');
    ghl()->startOutboundCall('c1', 'b');

    $lookups = Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'customFields'));
    expect($lookups)->toHaveCount(1);
});

it('explains how to fix a missing Call Reason field, and does not cache the miss', function () {
    fakeCallEndpoints([['id' => 'x', 'name' => 'Other']]);

    expect(fn () => ghl()->startOutboundCall('c1', 'a'))
        ->toThrow(GhlException::class, 'no contact custom field named "Call Reason"');

    // Nothing was written to the contact and no call was started.
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' || str_contains($r->url(), '/workflow/'));
    expect(Cache::has('ghl.call_reason_field_id'))->toBeFalse();
});

it('fails if GHL does not confirm the workflow was joined', function () {
    Http::fake([
        '*customFields*' => Http::response(['customFields' => [['id' => 'f', 'name' => 'Call Reason']]]),
        BASE.'/contacts/c1' => Http::response(['succeeded' => true]),
        '*workflow*' => Http::response(['succeeded' => false]),
    ]);

    expect(fn () => ghl()->startOutboundCall('c1'))->toThrow(GhlException::class, 'did not confirm');
});

it('does not add the contact to the workflow if setting the reason fails', function () {
    Http::fake([
        '*customFields*' => Http::response(['customFields' => [['id' => 'f', 'name' => 'Call Reason']]]),
        BASE.'/contacts/c1' => Http::response(['message' => 'bad'], 422),
    ]);

    expect(fn () => ghl()->startOutboundCall('c1'))->toThrow(GhlException::class);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/workflow/'));
});

it('needs the workflow ID to be configured', function () {
    config(['services.ghl.outbound_workflow_id' => '']);
    Http::fake();

    expect(fn () => ghl()->startOutboundCall('c1'))->toThrow(GhlException::class, 'GHL_OUTBOUND_WORKFLOW_ID');
    Http::assertNothingSent();
});

// ---- sendSms / sendEmail

it('sends an SMS through the conversations endpoint', function () {
    Http::fake(['*' => Http::response(['conversationId' => 'conv', 'messageId' => 'm1'])]);

    ghl()->sendSms('c1', 'Your technician is on the way');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r->url() === BASE.'/conversations/messages'
        && $r->data() === ['type' => 'SMS', 'contactId' => 'c1', 'message' => 'Your technician is on the way']);
    assertAllRequestsAuthenticated();
});

it('sends an email through the conversations endpoint', function () {
    Http::fake(['*' => Http::response(['conversationId' => 'conv', 'messageId' => 'm2', 'emailMessageId' => 'm2'])]);

    ghl()->sendEmail('c1', 'Your appointment', '<p>See you Tuesday</p>');

    Http::assertSent(fn (Request $r) => $r->url() === BASE.'/conversations/messages'
        && $r->data() === ['type' => 'Email', 'contactId' => 'c1', 'subject' => 'Your appointment', 'html' => '<p>See you Tuesday</p>']);
    assertAllRequestsAuthenticated();
});

// ---- todaysAppointments

it('lists todays events for our calendar in the business time zone', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 15:00', 'America/Los_Angeles'));
    Http::fake([
        BASE.'/calendars/events*' => Http::response(['events' => [
            ['id' => 'e2', 'contactId' => 'c2', 'title' => 'Late', 'startTime' => '2026-12-08T15:00:00-08:00', 'appointmentStatus' => 'confirmed'],
            ['id' => 'e1', 'contactId' => 'c1', 'title' => 'Early', 'startTime' => '2026-12-08T09:00:00-08:00', 'appointmentStatus' => 'new'],
            ['id' => 'e3', 'contactId' => 'c1', 'title' => 'Gone', 'startTime' => '2026-12-08T10:00:00-08:00', 'appointmentStatus' => 'cancelled', 'deleted' => true],
        ]]),
        BASE.'/contacts/c1' => Http::response(['contact' => ['id' => 'c1', 'name' => 'maria lopez']]),
        BASE.'/contacts/c2' => Http::response(['message' => 'not found'], 404),
    ]);

    $appointments = ghl()->todaysAppointments();

    expect($appointments)->toHaveCount(2)
        ->and($appointments[0])->toBe([
            'id' => 'e1', 'contact_id' => 'c1', 'contact_name' => 'Maria Lopez',
            'title' => 'Early', 'notes' => null, 'start_time' => '2026-12-08T09:00:00-08:00', 'status' => 'new',
        ])
        ->and($appointments[1]['contact_name'])->toBe('Unknown contact');   // one 404 does not break the list

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), BASE.'/calendars/events')
        && $r['locationId'] === 'loc_1'
        && $r['calendarId'] === 'cal_1'
        && (int) $r['startTime'] === Carbon::parse('2026-12-08 00:00', 'America/Los_Angeles')->getTimestampMs()
        && (int) $r['endTime'] === Carbon::parse('2026-12-09 00:00', 'America/Los_Angeles')->getTimestampMs() - 1);
    assertAllRequestsAuthenticated();
});

it('looks each contact up only once', function () {
    Http::fake([
        BASE.'/calendars/events*' => Http::response(['events' => [
            ['id' => 'e1', 'contactId' => 'c1', 'title' => 'A', 'startTime' => '2026-12-08T09:00:00-08:00', 'appointmentStatus' => 'new'],
            ['id' => 'e2', 'contactId' => 'c1', 'title' => 'B', 'startTime' => '2026-12-08T11:00:00-08:00', 'appointmentStatus' => 'new'],
        ]]),
        BASE.'/contacts/c1' => Http::response(['contact' => ['name' => 'Maria']]),
    ]);

    ghl()->todaysAppointments();

    expect(Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/contacts/c1')))->toHaveCount(1);
});

// ---- cancelAppointment

it('cancels an appointment by setting its status', function () {
    Http::fake(['*' => Http::response(['id' => 'e1', 'appointmentStatus' => 'cancelled'])]);

    ghl()->cancelAppointment('e1');

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r->url() === BASE.'/calendars/events/appointments/e1'
        && $r->data() === ['appointmentStatus' => 'cancelled']);
    assertAllRequestsAuthenticated();
});

// ---- errors

it('turns GHL errors into clear messages with no secrets', function (int $status, string $expected) {
    Http::fake(['*' => Http::response(['message' => 'Something <b>specific</b>', 'token' => TOKEN], $status)]);

    try {
        ghl()->cancelAppointment('e1');
        $this->fail('Expected a GhlException');
    } catch (GhlException $e) {
        expect($e->getMessage())->toContain($expected)
            ->not->toContain(TOKEN)
            ->not->toContain('leadconnectorhq')
            ->not->toContain('Bearer');
    }
})->with([
    '401' => [401, 'rejected the access token'],
    '403' => [403, 'not allowed'],
    '404' => [404, 'could not find'],
    '422' => [422, 'refused to cancel the appointment (422): Something specific'],
    '429' => [429, 'rate limiting'],
    '500' => [500, 'server error'],
    '418' => [418, 'HTTP 418'],
]);

it('says the action may not have happened when GHL cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error: could not resolve host with '.TOKEN));

    try {
        ghl()->sendSms('c1', 'hi');
        $this->fail('Expected a GhlException');
    } catch (GhlException $e) {
        expect($e->getMessage())->toContain('may or may not have gone through')->not->toContain(TOKEN);
    }
});

it('does not retry a failed request', function () {
    Http::fake(['*' => Http::response([], 500)]);

    expect(fn () => ghl()->sendSms('c1', 'hi'))->toThrow(GhlException::class);
    Http::assertSentCount(1);
});

it('refuses to send anything when the token or location is missing', function (string $key, string $message) {
    config([$key => '']);
    Http::fake();

    expect(fn () => ghl()->findContacts('x'))->toThrow(GhlException::class, $message);
    Http::assertNothingSent();
})->with([
    ['services.ghl.token', 'GHL_PRIVATE_TOKEN'],
    ['services.ghl.location_id', 'GHL_LOCATION_ID'],
]);

it('needs the calendar ID to list appointments', function () {
    config(['services.ghl.calendar_id' => '']);
    Http::fake();

    expect(fn () => ghl()->todaysAppointments())->toThrow(GhlException::class, 'GHL_CALENDAR_ID');
});

// ---- fake client parity

it('lets the fake client send email and flag Do Not Disturb', function () {
    $fake = new FakeGhlClient;

    $fake->sendEmail('contact_maria_lopez', 'Hi', '<p>Hi</p>');
    expect($fake->findContacts('Sam Rivera')[0]['dnd_call'])->toBeTrue()
        ->and($fake->findContacts('James')[0]['dnd_call'])->toBeFalse()
        ->and(fn () => $fake->sendEmail('nobody', 'Hi', '<p>Hi</p>'))->toThrow(GhlException::class);
});

// ---- upcomingAppointments and getContact

it('asks GHL for now through the next 14 days and returns only live future appointments, soonest first', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 18:00', 'America/Los_Angeles'));
    Http::fake([
        BASE.'/calendars/events*' => Http::response(['events' => [
            ['id' => 'later', 'contactId' => 'c1', 'title' => 'Service', 'notes' => 'AC tune-up', 'startTime' => '2026-12-29T11:00:00-08:00', 'appointmentStatus' => 'confirmed'],
            ['id' => 'earlier_today', 'contactId' => 'c1', 'title' => 'Past', 'startTime' => '2026-12-27T09:00:00-08:00', 'appointmentStatus' => 'confirmed'],
            ['id' => 'cancelled', 'contactId' => 'c1', 'title' => 'X', 'startTime' => '2026-12-30T09:00:00-08:00', 'appointmentStatus' => 'cancelled'],
            ['id' => 'deleted', 'contactId' => 'c1', 'title' => 'Y', 'startTime' => '2026-12-30T10:00:00-08:00', 'appointmentStatus' => 'confirmed', 'deleted' => true],
            ['id' => 'widened', 'contactId' => 'c1', 'title' => 'Beyond', 'startTime' => '2027-01-12T09:00:00-08:00', 'appointmentStatus' => 'confirmed'],
            // 11:30 AM Pacific: sorts before the Dec 29 booking despite the UTC string.
            ['id' => 'sooner', 'contactId' => 'c1', 'title' => 'Zed', 'notes' => '', 'startTime' => '2026-12-28T19:30:00+00:00', 'appointmentStatus' => 'new'],
        ]]),
        BASE.'/contacts/c1' => Http::response(['contact' => ['id' => 'c1', 'name' => 'jitesh mishra']]),
    ]);

    $appointments = ghl()->upcomingAppointments(14);

    expect(array_column($appointments, 'id'))->toBe(['sooner', 'later'])
        ->and($appointments[1])->toBe([
            'id' => 'later', 'contact_id' => 'c1', 'contact_name' => 'Jitesh Mishra', 'title' => 'Service',
            'notes' => 'AC tune-up', 'start_time' => '2026-12-29T11:00:00-08:00', 'status' => 'confirmed',
        ])
        ->and($appointments[0]['notes'])->toBeNull();   // an empty string becomes null

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), BASE.'/calendars/events')
        && $r['calendarId'] === 'cal_1'
        && (int) $r['startTime'] === now()->getTimestampMs()
        && (int) $r['endTime'] === now()->addDays(14)->getTimestampMs());
    assertAllRequestsAuthenticated();
});

it('does not look up the same contact twice for upcoming appointments', function () {
    Http::fake([
        BASE.'/calendars/events*' => Http::response(['events' => [
            ['id' => 'a', 'contactId' => 'c1', 'title' => 'A', 'startTime' => now()->addDay()->toIso8601String(), 'appointmentStatus' => 'confirmed'],
            ['id' => 'b', 'contactId' => 'c1', 'title' => 'B', 'startTime' => now()->addDays(2)->toIso8601String(), 'appointmentStatus' => 'confirmed'],
        ]]),
        BASE.'/contacts/c1' => Http::response(['contact' => ['name' => 'Ann Lee']]),
    ]);

    ghl()->upcomingAppointments(14);

    Http::assertSentCount(2);   // one events call, one contact call
});

it('limits the look-ahead to something sensible and needs a calendar', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 18:00', 'America/Los_Angeles'));
    Http::fake([BASE.'/calendars/events*' => Http::response(['events' => []])]);

    ghl()->upcomingAppointments(5000);
    Http::assertSent(fn (Request $r) => (int) $r['endTime'] === now()->addDays(60)->getTimestampMs());

    config(['services.ghl.calendar_id' => '']);
    expect(fn () => ghl()->upcomingAppointments(14))->toThrow(GhlException::class, 'GHL_CALENDAR_ID');
});

it('reads one contact by ID, including phone and call DND', function () {
    Http::fake([
        BASE.'/contacts/c9' => Http::response(['contact' => [
            'id' => 'c9', 'name' => 'sam rivera', 'phone' => '+13105550105',
            'dndSettings' => ['call' => ['status' => 'active']],
        ]]),
    ]);

    expect(ghl()->getContact('c9'))->toBe(['id' => 'c9', 'name' => 'Sam Rivera', 'phone' => '+13105550105', 'dnd_call' => true]);
    assertAllRequestsAuthenticated();
});

it('reports a missing contact clearly', function () {
    Http::fake([BASE.'/contacts/gone' => Http::response(['message' => 'nope'], 404)]);

    expect(fn () => ghl()->getContact('gone'))->toThrow(GhlException::class);
});

it('has the same new methods on the fake client', function () {
    $fake = new FakeGhlClient;

    expect($fake->upcomingAppointments(14))->not->toBeEmpty()
        ->and($fake->getContact('contact_sam_rivera')['dnd_call'])->toBeTrue()
        ->and(fn () => $fake->getContact('nope'))->toThrow(GhlException::class);
});
