<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;
use Carbon\CarbonInterface;

class UpdateEventAction
{
    public function __construct(private readonly SyncEventRemindersAction $reminders) {}

    /**
     * Save changed fields on an event. Times are already resolved to UTC by the
     * caller, and only the fields given are touched, so a partial update leaves
     * the rest alone. Changing the start counts as a move and re-arms reminders.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int>|null  $reminderMinutes  Null leaves the reminders as they are.
     */
    public function handle(Event $event, array $attributes, ?array $reminderMinutes = null): Event
    {
        $startsAt = $attributes['starts_at'] ?? null;
        $moved = $startsAt instanceof CarbonInterface && ! $startsAt->equalTo($event->starts_at);

        if ($attributes !== []) {
            $event->forceFill($attributes)->save();
        }

        $this->reminders->handle($event, $reminderMinutes, $moved);

        return $event;
    }
}
