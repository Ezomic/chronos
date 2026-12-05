<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Recurr\Rule;
use Recurr\Transformer\ArrayTransformer;
use Recurr\Transformer\ArrayTransformerConfig;
use Recurr\Transformer\Constraint\BetweenConstraint;

/**
 * Expands a local event's RRULE into concrete occurrences within a window.
 * The master's starts_at is the series anchor and its duration is applied to
 * each occurrence.
 *
 * Expansion happens in the event's own timezone, not in the UTC it is stored
 * in. A series repeats at a wall-clock time ("Mondays at 09:00"), not at a
 * fixed UTC offset, so expanding in UTC would shift every occurrence by an hour
 * once the zone crosses a DST boundary. Occurrences are converted back to UTC
 * on the way out, matching how single events are stored. All-day events carry
 * timezone 'UTC' and so keep their existing floating behaviour.
 */
class RecurrenceExpander
{
    public const FREQUENCIES = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /**
     * @return array<int, array{starts_at: CarbonInterface, ends_at: CarbonInterface}>
     */
    public function expand(Event $event, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (blank($event->rrule)) {
            return [['starts_at' => $event->starts_at, 'ends_at' => $event->ends_at]];
        }

        $timezone = $event->timezone;
        $start = CarbonImmutable::instance($event->starts_at)->setTimezone($timezone);
        $end = CarbonImmutable::instance($event->ends_at)->setTimezone($timezone);

        $rule = new Rule($event->rrule, $start->toDateTime(), $end->toDateTime(), $timezone);

        if (! in_array($rule->getFreqAsText(), self::FREQUENCIES, true)) {
            return [];
        }

        // Without a COUNT nothing before the window matters, and walking
        // every occurrence since an old DTSTART can take millions of steps.
        if ($rule->getCount() === null) {
            $anchor = $this->anchorNear($rule, $start, $from->setTimezone($timezone));

            if ($anchor->notEqualTo($start)) {
                $rule->setStartDate($anchor->toDateTime());
                $rule->setEndDate($anchor->add($start->diff($end))->toDateTime());
            }
        }

        $config = new ArrayTransformerConfig;
        $config->enableLastDayOfMonthFix();

        $recurrences = (new ArrayTransformer($config))->transform(
            $rule,
            new BetweenConstraint($from->toDateTime(), $to->toDateTime(), true),
            // Recurr counts occurrences before the window toward its 732 cap, so
            // an open-ended series older than two years would expand to nothing.
            // A COUNT rule needs them counted to know where it ends.
            countConstraintFailures: $rule->getCount() !== null,
        );

        $skipped = $this->skippedStarts($event);
        $occurrences = [];

        foreach ($recurrences as $occurrence) {
            $startsAt = CarbonImmutable::instance($occurrence->getStart())->utc();

            // The series no longer produces this one: either the user removed
            // it, or they edited it into an event of its own that is fetched
            // separately.
            if (isset($skipped[$this->key($startsAt)])) {
                continue;
            }

            $occurrences[] = [
                'starts_at' => $startsAt,
                'ends_at' => CarbonImmutable::instance($occurrence->getEnd())->utc(),
            ];
        }

        return $occurrences;
    }

    /**
     * The series start moved forward by whole periods of the rule (FREQ times
     * INTERVAL) to one period before the window, so the phase is unchanged.
     */
    private function anchorNear(Rule $rule, CarbonImmutable $start, CarbonImmutable $from): CarbonImmutable
    {
        $unit = match ($rule->getFreqAsText()) {
            'DAILY' => 'day',
            'WEEKLY' => 'week',
            'MONTHLY' => 'month',
            default => 'year',
        };

        // Recurr anchors these rules on the start's day of month, which adding
        // months or years past the 28th could shift.
        if (in_array($unit, ['month', 'year'], true) && $start->day > 28) {
            return $start;
        }

        $elapsed = match ($unit) {
            'day' => $start->diffInDays($from),
            'week' => $start->diffInWeeks($from),
            'month' => $start->diffInMonths($from),
            default => $start->diffInYears($from),
        };

        $step = $rule->getInterval();
        $periods = (intdiv((int) floor($elapsed), $step) - 1) * $step;

        return $periods > 0 ? $start->addUnit($unit, $periods) : $start;
    }

    /**
     * Occurrence starts this series should not generate, keyed for lookup.
     *
     * @return array<string, true>
     */
    private function skippedStarts(Event $event): array
    {
        $keys = [];

        foreach ($event->excluded_dates ?? [] as $excluded) {
            $keys[$this->key(CarbonImmutable::parse($excluded, 'UTC'))] = true;
        }

        foreach ($event->overrides as $override) {
            if ($override->overrides_starts_at !== null) {
                $keys[$this->key(CarbonImmutable::instance($override->overrides_starts_at))] = true;
            }
        }

        return $keys;
    }

    private function key(CarbonInterface $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s');
    }
}
