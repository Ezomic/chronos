<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;
use Carbon\CarbonImmutable;

class OverrideOccurrenceAction
{
    public function __construct(private readonly SyncEventRemindersAction $reminders) {}

    /**
     * Store one occurrence of a series as an event of its own. The series keeps
     * its rule and stops generating that one, so the two never both appear.
     *
     * @param  array<string, mixed>  $attributes  The occurrence's own fields, times in UTC.
     * @param  array<int, int>|null  $reminderMinutes  Null leaves the occurrence without reminders.
     */
    public function handle(
        Event $series,
        CarbonImmutable $occurrenceStart,
        array $attributes,
        ?array $reminderMinutes,
    ): Event {
        // withTrashed: a deleted override still holds the unique slot for its
        // occurrence, so reuse it rather than colliding with it.
        $override = Event::withTrashed()->firstOrNew([
            'overrides_event_id' => $series->id,
            'overrides_starts_at' => $occurrenceStart,
        ]);

        $override->forceFill([
            ...$attributes,
            'deleted_at' => null,
            // An occurrence does not carry a rule of its own.
            'rrule' => null,
            'overrides_event_id' => $series->id,
            'overrides_starts_at' => $occurrenceStart,
        ])->save();

        $this->reminders->handle($override, $reminderMinutes ?? [], moved: true);

        return $override;
    }
}
