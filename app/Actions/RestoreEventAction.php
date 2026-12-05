<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;

class RestoreEventAction
{
    /**
     * Bring a deleted event back, with the overrides that went down with the
     * series, and leave the ones the user had already deleted on their own.
     *
     * Told apart by the exclusion list rather than by when they were deleted:
     * deleting an override always excludes its occurrence, and two deletes a
     * moment apart share a timestamp.
     */
    public function handle(Event $event): void
    {
        $event->restore();

        $excluded = $event->excluded_dates ?? [];

        $event->overrides()->onlyTrashed()->get()
            ->reject(fn (Event $override): bool => in_array(
                $override->overrides_starts_at?->utc()->format('Y-m-d H:i:s'),
                $excluded,
                true,
            ))
            ->each(fn (Event $override) => $override->restore());
    }
}
