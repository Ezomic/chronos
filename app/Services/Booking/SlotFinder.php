<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Actions\ListOccurrencesAction;
use App\Models\BookingType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Works out which start times a booking type can be booked at right now.
 *
 * The owner's whole calendar is the source of truth: any event of theirs that
 * is not marked free blocks the time around it, wherever it came from. Only
 * start times leave this class, never anything about the events themselves.
 */
class SlotFinder
{
    public function __construct(private readonly ListOccurrencesAction $listOccurrences) {}

    /**
     * @return Collection<int, CarbonImmutable>
     */
    public function slots(BookingType $type): Collection
    {
        $now = CarbonImmutable::now();
        $zone = $type->timezone;

        $firstDay = $now->setTimezone($zone)->startOfDay();
        $lastDay = $now->addDays($type->max_days_ahead)->setTimezone($zone)->startOfDay();

        return $this->open($type, $now, $this->candidates($type, $firstDay, $lastDay));
    }

    public function isBookable(BookingType $type, CarbonImmutable $startsAt): bool
    {
        $day = $startsAt->setTimezone($type->timezone)->startOfDay();

        return $this->open($type, CarbonImmutable::now(), $this->candidates($type, $day, $day))
            ->contains(fn (CarbonImmutable $slot) => $slot->getTimestamp() === $startsAt->getTimestamp());
    }

    /**
     * Every grid position inside the weekly hours of the days given, before
     * notice, horizon and conflicts are considered.
     *
     * @return Collection<int, CarbonImmutable>
     */
    private function candidates(BookingType $type, CarbonImmutable $firstDay, CarbonImmutable $lastDay): Collection
    {
        $windows = $type->windows()->get();
        $slots = [];

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()->startOfDay()) {
            foreach ($windows->where('weekday', $day->dayOfWeekIso) as $window) {
                $date = $day->format('Y-m-d');
                $closes = CarbonImmutable::parse($date.' '.$window->end_time, $type->timezone);
                $start = CarbonImmutable::parse($date.' '.$window->start_time, $type->timezone);

                while ($start->addMinutes($type->duration_minutes)->lessThanOrEqualTo($closes)) {
                    $slots[] = $start->utc();
                    $start = $start->addMinutes($type->slot_step_minutes);
                }
            }
        }

        return collect($slots);
    }

    /**
     * @param  Collection<int, CarbonImmutable>  $candidates
     * @return Collection<int, CarbonImmutable>
     */
    private function open(BookingType $type, CarbonImmutable $now, Collection $candidates): Collection
    {
        $earliest = $now->addMinutes($type->min_notice_minutes)->getTimestamp();
        $latest = $now->addDays($type->max_days_ahead)->getTimestamp();

        $inRange = $candidates
            ->filter(fn (CarbonImmutable $slot) => $slot->getTimestamp() >= $earliest && $slot->getTimestamp() <= $latest)
            ->values();

        if ($inRange->isEmpty()) {
            return $inRange;
        }

        $buffer = $type->buffer_minutes * 60;
        $length = $type->duration_minutes * 60;
        $busy = $this->busy(
            $type,
            CarbonImmutable::createFromTimestampUTC($inRange->first()->getTimestamp() - $buffer),
            CarbonImmutable::createFromTimestampUTC($inRange->last()->getTimestamp() + $length + $buffer),
        );

        return $inRange
            ->reject(function (CarbonImmutable $slot) use ($busy, $buffer, $length): bool {
                $from = $slot->getTimestamp();
                $to = $from + $length;

                foreach ($busy as [$busyFrom, $busyTo]) {
                    if ($from < $busyTo + $buffer && $to + $buffer > $busyFrom) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    /**
     * Unix start and end of everything that keeps the owner busy in the window.
     *
     * @return array<int, array{int, int}>
     */
    private function busy(BookingType $type, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // An all-day event is stored as a floating UTC date and blocks the
        // owner's local day, which can start a few hours either side of it.
        $occurrences = $this->listOccurrences->handle(
            $type->user_id,
            $from->subDay(),
            $to->addDay(),
            visibleOnly: false,
            scope: fn (Builder $query) => $query->where('is_free', false),
        );

        return array_map(
            fn (array $occurrence): array => $occurrence['event']->all_day
                ? $this->wholeDays($type, $occurrence['starts_at'], $occurrence['ends_at'])
                : [$occurrence['starts_at']->getTimestamp(), $occurrence['ends_at']->getTimestamp()],
            $occurrences,
        );
    }

    /**
     * @return array{int, int}
     */
    private function wholeDays(BookingType $type, CarbonImmutable $starts, CarbonImmutable $ends): array
    {
        return [
            CarbonImmutable::parse($starts->format('Y-m-d'), $type->timezone)->getTimestamp(),
            CarbonImmutable::parse($ends->format('Y-m-d'), $type->timezone)->getTimestamp(),
        ];
    }
}
