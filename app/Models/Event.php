<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row of the events log: something that happened (a call ended, an
 * appointment was booked or cancelled, a Slack command was run).
 */
class Event extends Model
{
    // Internal event names. GhlEventMapper translates GHL payloads into these.
    public const CALL_ENDED = 'call_ended';

    public const APPOINTMENT_BOOKED = 'appointment_booked';

    public const APPOINTMENT_CANCELLED = 'appointment_cancelled';

    public const CUSTOMER_REPLIED = 'customer_replied';

    protected $fillable = [
        'source',
        'type',
        'external_id',
        'direction',
        'contact_id',
        'contact_name',
        'summary',
        'payload',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',  // text <-> date object
        ];
    }
}
