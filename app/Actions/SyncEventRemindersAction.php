<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;

class SyncEventRemindersAction
{
    /**
     * Replace an event's reminders with the requested set, keeping the delivery
     * state of any that survive so a saved event does not remind twice. A moved
     * event has to remind again rather than stay silent on a stamp from where it
     * used to be, so moving re-arms every reminder it keeps.
     *
     * @param  array<int, int>|null  $requested  Null leaves the set as it is.
     */
    public function handle(Event $event, ?array $requested, bool $moved): void
    {
        if ($requested !== null) {
            $this->replace($event, $requested);
        }

        if ($moved) {
            $event->reminders()->update(['sent_at' => null, 'sent_for' => null]);
        }
    }

    /**
     * @param  array<int, int>  $requested
     */
    private function replace(Event $event, array $requested): void
    {
        $event->reminders()->whereNotIn('minutes_before', $requested ?: [-1])->delete();

        /** @var array<int, int> $existing */
        $existing = $event->reminders()->pluck('minutes_before')->all();

        foreach (array_diff($requested, $existing) as $minutes) {
            $event->reminders()->create(['minutes_before' => $minutes]);
        }
    }
}
