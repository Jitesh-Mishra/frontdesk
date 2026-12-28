<?php

namespace App\Services\Ghl;

use Illuminate\Support\Carbon;

/**
 * Checks run before asking GHL to phone someone. Returns the reason for a
 * refusal, or null when the call may go ahead.
 *
 * GHL applies its own limits as well (calling hours, one call per number per
 * day); checking here gives the person an explanation in Slack instead.
 */
class OutboundCallGuard
{
    /** @param array{name: string, phone?: string, dnd_call?: bool} $contact */
    public function refusalFor(array $contact): ?string
    {
        if ($contact['dnd_call'] ?? false) {
            return "{$contact['name']} has Do Not Disturb on for calls in GHL, so no call was started.";
        }

        if (trim((string) ($contact['phone'] ?? '')) === '') {
            return "{$contact['name']} has no phone number in GHL, so no call was started.";
        }

        $timezone = config('services.ghl.timezone');
        $window = config('services.ghl.call_window');
        $now = Carbon::now($timezone);

        if ($now->hour < $window['start_hour'] || $now->hour >= $window['end_hour']) {
            return sprintf(
                'Calls only go out between %s and %s (%s). It is %s now, so no call was started.',
                Carbon::createFromTime($window['start_hour'])->format('g A'),
                Carbon::createFromTime($window['end_hour'])->format('g A'),
                $timezone,
                $now->format('g:i A'),
            );
        }

        return null;
    }
}
