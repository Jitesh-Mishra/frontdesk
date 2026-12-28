<?php

namespace App\Services\Ghl;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * In-memory GHL stand-in with sample data, for local development and tests.
 * Makes no network calls.
 *
 * Stateless: a cancelled appointment is still listed afterwards. The 555-01xx
 * phone numbers are reserved for fictional use.
 */
class FakeGhlClient implements GhlClient
{
    /** Two contacts share the first name Maria to exercise the ambiguous-match path. */
    private const CONTACTS = [
        ['id' => 'contact_maria_lopez', 'name' => 'Maria Lopez', 'phone' => '+13105550101'],
        ['id' => 'contact_maria_chen', 'name' => 'Maria Chen', 'phone' => '+13105550102'],
        ['id' => 'contact_james_carter', 'name' => 'James Carter', 'phone' => '+13105550103'],
        ['id' => 'contact_priya_nair', 'name' => 'Priya Nair', 'phone' => '+13105550104'],
        // Do Not Disturb for calls.
        ['id' => 'contact_sam_rivera', 'name' => 'Sam Rivera', 'phone' => '+13105550105', 'dnd_call' => true],
    ];

    public function findContacts(string $query): array
    {
        $digits = preg_replace('/\D/', '', $query);   // keep only 0-9
        $looksLikePhone = strlen($digits) >= 7 && ! preg_match('/[a-z]/i', $query);
        $words = preg_split('/\s+/', strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);

        return collect(self::CONTACTS)
            ->filter(function (array $contact) use ($digits, $looksLikePhone, $words) {
                if ($looksLikePhone) {
                    return str_ends_with(preg_replace('/\D/', '', $contact['phone']), $digits);
                }

                // Every typed word must appear in the name.
                $name = strtolower($contact['name']);

                return $words !== [] && collect($words)->every(fn (string $word) => str_contains($name, $word));
            })
            ->map(fn (array $contact) => $contact + ['dnd_call' => false])
            ->values()
            ->all();
    }

    public function startOutboundCall(string $contactId, ?string $reason = null): void
    {
        $this->ensureContactExists($contactId);
        Log::info('[fake GHL] outbound call started', [
            'contact_id' => $contactId,
            'reason' => filled($reason) ? $reason : 'your recent service request',
        ]);
    }

    public function sendSms(string $contactId, string $text): void
    {
        $this->ensureContactExists($contactId);
        Log::info('[fake GHL] SMS sent', ['contact_id' => $contactId, 'length' => strlen($text)]);
    }

    public function sendEmail(string $contactId, string $subject, string $html): void
    {
        $this->ensureContactExists($contactId);
        Log::info('[fake GHL] email sent', ['contact_id' => $contactId, 'subject' => $subject]);
    }

    public function todaysAppointments(): array
    {
        return [
            $this->appointment('appt_1001', 'contact_maria_lopez', 'Maria Lopez', 'AC not cooling', 9),
            $this->appointment('appt_1002', 'contact_james_carter', 'James Carter', 'Furnace tune-up', 11),
            $this->appointment('appt_1003', 'contact_priya_nair', 'Priya Nair', 'Thermostat install', 15),
        ];
    }

    public function upcomingAppointments(int $days): array
    {
        $now = now(config('services.ghl.timezone'));

        $all = [
            ...$this->todaysAppointments(),
            $this->appointment('appt_2001', 'contact_maria_chen', 'Maria Chen', 'Heat pump check', 10, 2, 'AC tune-up'),
            $this->appointment('appt_2002', 'contact_james_carter', 'James Carter', 'Duct cleaning', 14, 5),
            $this->appointment('appt_2003', 'contact_priya_nair', 'Priya Nair', 'Filter swap', 9, 3, null, 'cancelled'),
            $this->appointment('appt_2004', 'contact_maria_lopez', 'Maria Lopez', 'Far away', 9, 30),
        ];

        return collect($all)
            ->reject(fn (array $a) => $a['status'] === 'cancelled')
            ->filter(fn (array $a) => Carbon::parse($a['start_time'])->between($now, $now->copy()->addDays($days)))
            ->sortBy('start_time')
            ->values()
            ->all();
    }

    public function getContact(string $contactId): array
    {
        $contact = collect(self::CONTACTS)->firstWhere('id', $contactId);

        if ($contact === null) {
            throw new GhlException('That contact was not found.');
        }

        return $contact + ['dnd_call' => false];
    }

    public function cancelAppointment(string $appointmentId): void
    {
        $ids = array_column($this->upcomingAppointments(60), 'id');
        $ids = [...$ids, ...array_column($this->todaysAppointments(), 'id')];

        if (! in_array($appointmentId, $ids, true)) {
            throw new GhlException('That appointment was not found.');
        }

        Log::info('[fake GHL] appointment cancelled', ['appointment_id' => $appointmentId]);
    }

    private function ensureContactExists(string $contactId): void
    {
        if (! in_array($contactId, array_column(self::CONTACTS, 'id'), true)) {
            throw new GhlException('That contact was not found.');
        }
    }

    private function appointment(string $id, string $contactId, string $name, string $title, int $hour, int $daysAhead = 0, ?string $notes = null, string $status = 'confirmed'): array
    {
        return [
            'id' => $id,
            'contact_id' => $contactId,
            'contact_name' => $name,
            'title' => $title,
            'notes' => $notes,
            'start_time' => now(config('services.ghl.timezone'))->addDays($daysAhead)->setTime($hour, 0)->toIso8601String(),
            'status' => $status,
        ];
    }
}
