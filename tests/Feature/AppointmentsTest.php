<?php

use App\Services\Ghl\Appointments;
use App\Services\Ghl\OutboundCallGuard;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config(['services.ghl.timezone' => 'America/Los_Angeles']);
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00', 'America/Los_Angeles'));
});

function appt(string $id, array $changes = []): array
{
    return $changes + [
        'id' => $id, 'contact_id' => 'c1', 'contact_name' => 'Jitesh Mishra', 'title' => 'Service Booking',
        'notes' => 'AC tune-up', 'start_time' => '2026-12-29T11:00:00-08:00', 'status' => 'confirmed',
    ];
}

it('uses the last 4 characters of the ID, uppercased, as the code', function () {
    $coded = Appointments::withCodes([appt('ocQHyuzHvysMo5N5a7k2'), appt('Zx9p3Wq1')]);

    expect(array_column($coded, 'code'))->toBe(['A7K2', '3WQ1']);
});

it('uses 6 characters only for the codes that collide', function () {
    $coded = Appointments::withCodes([appt('aaaa11a7k2'), appt('bbbb22a7k2'), appt('cccc33b8m3')]);

    expect(array_column($coded, 'code'))->toBe(['11A7K2', '22A7K2', 'B8M3']);
});

it('finds appointments by code, ignoring case, and treats a 4 character entry as ambiguous across 6 character codes', function () {
    $coded = Appointments::withCodes([appt('aaaa11a7k2'), appt('bbbb22a7k2'), appt('cccc33b8m3')]);

    expect(Appointments::findByCode($coded, 'b8m3'))->toHaveCount(1)
        ->and(Appointments::findByCode($coded, '22a7k2'))->toHaveCount(1)
        ->and(Appointments::findByCode($coded, 'A7K2'))->toHaveCount(2)   // two fit: the caller asks again
        ->and(Appointments::findByCode($coded, 'nope'))->toBe([])
        ->and(Appointments::findByCode($coded, 'Maria Lopez'))->toBe([]);   // a name is never a code
});

it('formats the date the way Slack shows it and the way the agent says it', function () {
    expect(Appointments::when(appt('x1')))->toBe('Tue Dec 29, 11:00 AM')
        ->and(Appointments::whenSpoken(appt('x1')))->toBe('Tue Dec 29 at 11:00 AM')
        // A time in another zone is converted to the business zone.
        ->and(Appointments::when(appt('x1', ['start_time' => '2026-12-29T19:00:00+00:00'])))->toBe('Tue Dec 29, 11:00 AM');
});

it('describes the visit with notes first, then title, and cleans the text', function () {
    expect(Appointments::service(appt('x1')))->toBe('AC tune-up')
        ->and(Appointments::service(appt('x1', ['notes' => null])))->toBe('Service Booking')
        ->and(Appointments::service(appt('x1', ['notes' => "  AC \n tune-up  "])))->toBe('AC tune-up')
        ->and(strlen(Appointments::service(appt('x1', ['notes' => str_repeat('a', 300)]))))->toBe(80)
        ->and(Appointments::service(appt('x1', ['notes' => '', 'title' => ''])))->toBe('');
});

it('builds the Call Reason for each purpose, with optional extra text', function () {
    $a = appt('x1');

    expect(Appointments::callReason($a, 'reschedule'))->toBe('rescheduling your AC tune-up on Tue Dec 29 at 11:00 AM')
        ->and(Appointments::callReason($a, 'cancel'))->toBe('your AC tune-up on Tue Dec 29 at 11:00 AM, which needs to be cancelled')
        ->and(Appointments::callReason($a, 'details'))->toBe('a few more details we need for your AC tune-up on Tue Dec 29 at 11:00 AM')
        ->and(Appointments::callReason($a, 'details', ' Please bring the old filter. '))->toEndWith('11:00 AM. Please bring the old filter.')
        ->and(Appointments::callReason(appt('x1', ['notes' => null, 'title' => '']), 'reschedule'))->toBe('rescheduling your appointment on Tue Dec 29 at 11:00 AM');
});

it('refuses a call to a contact without a phone number', function () {
    $guard = new OutboundCallGuard;

    expect($guard->refusalFor(['name' => 'Ann', 'phone' => '']))->toContain('has no phone number')
        ->and($guard->refusalFor(['name' => 'Ann']))->toContain('has no phone number')
        ->and($guard->refusalFor(['name' => 'Ann', 'phone' => '+13105550101']))->toBeNull();
});
