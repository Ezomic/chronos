<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;

class DeleteEventAction
{
    public function __construct(private readonly ExcludeOccurrenceAction $exclude) {}

    /**
     * Soft delete an event, so it can be restored, together with whatever has
     * to go with it.
     */
    public function handle(Event $event): void
    {
        if ($event->overrides_event_id !== null) {
            $this->deleteOverride($event);

            return;
        }

        // A soft delete does not fire the foreign key cascade, so the series'
        // overrides have to come along by hand.
        $event->overrides()->delete();
        $event->delete();
    }

    /**
     * Deleting an override on its own would let its series generate the
     * occurrence again, so the original start is excluded as well.
     */
    private function deleteOverride(Event $override): void
    {
        $series = $override->overriddenSeries;

        if ($series !== null && $override->overrides_starts_at !== null) {
            $this->exclude->handle($series, $override->overrides_starts_at);
        }

        $override->delete();
    }
}
