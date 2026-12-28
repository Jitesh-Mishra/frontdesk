<?php

namespace App\Services\Ghl;

/**
 * The operations the app needs from GoHighLevel. AppServiceProvider binds
 * RealGhlClient or FakeGhlClient depending on GHL_DRIVER.
 *
 * Methods take GHL IDs, not names, and throw GhlException on failure.
 *
 * Contact:     ['id', 'name', 'phone', 'dnd_call']
 * Appointment: ['id', 'contact_id', 'contact_name', 'title', 'notes', 'start_time', 'status']
 *              (start_time is ISO 8601, notes may be null)
 */
interface GhlClient
{
    /** Search contacts by name or phone number. */
    public function findContacts(string $query): array;

    /**
     * Have the voice agent call this contact. $reason is what the agent says the
     * call is about; empty falls back to "your recent service request".
     */
    public function startOutboundCall(string $contactId, ?string $reason = null): void;

    public function sendSms(string $contactId, string $text): void;

    public function sendEmail(string $contactId, string $subject, string $html): void;

    /** Today's appointments on the booking calendar, cancelled ones included. */
    public function todaysAppointments(): array;

    /**
     * Appointments from now through the next $days days, soonest first.
     * Cancelled and deleted ones are excluded.
     */
    public function upcomingAppointments(int $days): array;

    /** One contact by ID, in the shape findContacts returns. */
    public function getContact(string $contactId): array;

    public function cancelAppointment(string $appointmentId): void;
}
