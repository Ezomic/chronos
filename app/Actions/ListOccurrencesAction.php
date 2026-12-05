<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;
use App\Services\Calendar\RecurrenceExpander;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ListOccurrencesAction
{
    public function __construct(private readonly RecurrenceExpander $expander) {}

    /**
     * Every occurrence of the user's events overlapping [from, to): single
     * events first, then expanded series, unsorted.
     *
     * @param  (Closure(Builder<Event>): mixed)|null  $scope  extra constraints on both queries
     * @param  array<int, string>  $with  relations to load on top of calendar
     * @return list<array{event: Event, starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    public function handle(
        int $userId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $visibleOnly = true,
        ?Closure $scope = null,
        array $with = [],
    ): array {
        $occurrences = [];

        $single = $this->events($userId, $to, $visibleOnly, $scope, $with)
            ->whereNull('rrule')
            ->where('ends_at', '>', $from)
            ->get();

        foreach ($single as $event) {
            $occurrences[] = $this->occurrence($event, $event->starts_at, $event->ends_at);
        }

        foreach ($this->series($userId, $from, $to, $visibleOnly, $scope, $with) as $master) {
            // The expander matches on an occurrence's start, so widen the window
            // by the series' duration to catch one that began before `from`.
            $duration = (int) $master->starts_at->diffInSeconds($master->ends_at, true);

            foreach ($this->expander->expand($master, $from->subSeconds($duration), $to) as $occurrence) {
                $occurrences[] = $this->occurrence($master, $occurrence['starts_at'], $occurrence['ends_at']);
            }
        }

        return $occurrences;
    }

    /**
     * @param  (Closure(Builder<Event>): mixed)|null  $scope
     * @param  array<int, string>  $with
     * @return Collection<int, Event>
     */
    private function series(int $userId, CarbonImmutable $from, CarbonImmutable $to, bool $visibleOnly, ?Closure $scope, array $with): Collection
    {
        return $this->events($userId, $to, $visibleOnly, $scope, [...$with, 'overrides'])
            ->whereNotNull('rrule')
            ->where(fn (Builder $query) => $query
                ->whereNull('recurrence_ends_at')
                ->orWhere('recurrence_ends_at', '>=', $from))
            ->get();
    }

    /**
     * @param  (Closure(Builder<Event>): mixed)|null  $scope
     * @param  array<int, string>  $with
     * @return Builder<Event>
     */
    private function events(int $userId, CarbonImmutable $to, bool $visibleOnly, ?Closure $scope, array $with): Builder
    {
        $query = Event::query()
            ->whereHas('calendar', fn (Builder $calendar) => $calendar
                ->where('user_id', $userId)
                ->when($visibleOnly, fn (Builder $visible) => $visible->where('is_visible', true)))
            ->where('starts_at', '<', $to)
            ->with(['calendar', ...$with]);

        if ($scope !== null) {
            $scope($query);
        }

        return $query;
    }

    /**
     * @return array{event: Event, starts_at: CarbonImmutable, ends_at: CarbonImmutable}
     */
    private function occurrence(Event $event, CarbonInterface $startsAt, CarbonInterface $endsAt): array
    {
        return [
            'event' => $event,
            'starts_at' => CarbonImmutable::instance($startsAt),
            'ends_at' => CarbonImmutable::instance($endsAt),
        ];
    }
}
