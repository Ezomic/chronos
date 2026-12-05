<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Event;
use App\Services\Calendar\RecurrenceEnd;

class EventObserver
{
    public function __construct(private readonly RecurrenceEnd $recurrenceEnd) {}

    public function saving(Event $event): void
    {
        if (! $event->isDirty(['rrule', 'starts_at', 'ends_at', 'timezone'])) {
            return;
        }

        $event->setAttribute('recurrence_ends_at', $event->rrule === null ? null : $this->recurrenceEnd->of(
            $event->rrule,
            $event->starts_at,
            $event->ends_at,
            $event->timezone,
        ));
    }
}
