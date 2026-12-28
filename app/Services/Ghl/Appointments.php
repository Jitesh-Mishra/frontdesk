<?php

namespace App\Services\Ghl;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Helpers for appointment arrays (shape documented on GhlClient).
 *
 * GHL IDs are too long to type in Slack, so each appointment gets a short code:
 * the last 4 characters of its ID, uppercased. Appointments in the same list
 * that would share a code use 6 characters instead.
 */
class Appointments
{
    /** Words accepted after a code, as in "/ava_call A7K2 reschedule". */
    public const PURPOSES = ['reschedule', 'cancel', 'details'];

    /** Adds a 'code' key to every appointment. */
    public static function withCodes(array $appointments): array
    {
        $short = fn (array $a) => Str::upper(substr($a['id'], -4));

        $counts = array_count_values(array_map($short, $appointments));

        return array_map(function (array $a) use ($short, $counts) {
            $code = $counts[$short($a)] > 1 ? Str::upper(substr($a['id'], -6)) : $short($a);

            return $a + ['code' => $code];
        }, $appointments);
    }

    /** True when a typed word could be a code (4 to 6 letters or digits). */
    public static function looksLikeCode(string $word): bool
    {
        return preg_match('/^[A-Za-z0-9]{4,6}$/', $word) === 1;
    }

    /**
     * Appointments whose code matches the typed text. A 4 character entry also
     * matches a 6 character code ending the same way, so more than one result
     * means the input is ambiguous.
     *
     * @param  array  $appointments  a list already passed through withCodes()
     */
    public static function findByCode(array $appointments, string $typed): array
    {
        $typed = Str::upper(trim($typed));

        if (! self::looksLikeCode($typed)) {
            return [];
        }

        return array_values(array_filter(
            $appointments,
            fn (array $a) => $a['code'] === $typed || str_ends_with($a['code'], $typed),
        ));
    }

    /** "Tue Dec 29, 11:00 AM", in the business time zone. */
    public static function when(array $appointment): string
    {
        return self::start($appointment)->format('D M j, g:i A');
    }

    /** "Tue Dec 29 at 11:00 AM", the wording used in a spoken Call Reason. */
    public static function whenSpoken(array $appointment): string
    {
        return self::start($appointment)->format('D M j \a\t g:i A');
    }

    /** What the visit is for: the booking notes if any, else the appointment title. */
    public static function service(array $appointment): string
    {
        $text = trim((string) ($appointment['notes'] ?? ''));

        if ($text === '') {
            $text = trim((string) ($appointment['title'] ?? ''));
        }

        // Single line, bounded: the text goes into Slack and into the agent's script.
        return Str::limit(preg_replace('/\s+/', ' ', $text), 80, '');
    }

    /**
     * The Call Reason the voice agent speaks, built from the appointment and the
     * purpose of the call.
     */
    public static function callReason(array $appointment, string $purpose, ?string $extra = null): string
    {
        $service = self::service($appointment);
        $what = $service === '' ? 'your appointment' : "your {$service}";
        $when = self::whenSpoken($appointment);

        $reason = match ($purpose) {
            'reschedule' => "rescheduling {$what} on {$when}",
            'cancel' => "{$what} on {$when}, which needs to be cancelled",
            'details' => "a few more details we need for {$what} on {$when}",
        };

        $extra = trim((string) $extra);

        return $extra === '' ? $reason : $reason.'. '.Str::limit($extra, 200, '');
    }

    private static function start(array $appointment): Carbon
    {
        return Carbon::parse($appointment['start_time'])->setTimezone(config('services.ghl.timezone'));
    }
}
