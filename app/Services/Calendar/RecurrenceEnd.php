<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Exception;
use Recurr\Recurrence;
use Recurr\Rule;
use Recurr\Transformer\ArrayTransformer;
use Recurr\Transformer\ArrayTransformerConfig;

/**
 * When a series' last occurrence ends, so queries can skip series that are
 * over. Null means it never ends or the end cannot be worked out, and such a
 * series is always expanded. The value may run late, never early: a late one
 * only costs an expansion, an early one would hide occurrences.
 */
class RecurrenceEnd
{
    /** Recurr's own expansion cap; RecurrenceExpander yields nothing past it. */
    private const MAX_COUNT = 732;

    public function of(string $rrule, CarbonInterface $startsAt, CarbonInterface $endsAt, string $timezone): ?CarbonImmutable
    {
        try {
            $rule = new Rule(
                $rrule,
                $startsAt->setTimezone($timezone)->toDateTime(),
                $endsAt->setTimezone($timezone)->toDateTime(),
                $timezone,
            );

            return $this->fromUntil($rule, $startsAt, $endsAt) ?? $this->fromCount($rule);
        } catch (Exception) {
            return null;
        }
    }

    private function fromUntil(Rule $rule, CarbonInterface $startsAt, CarbonInterface $endsAt): ?CarbonImmutable
    {
        $until = $rule->getUntil();

        if ($until === null) {
            return null;
        }

        // A date-only UNTIL is read as midnight, which in the series' own zone
        // can fall up to a day before its last start. A day of slack covers it.
        return CarbonImmutable::instance($until)
            ->utc()
            ->addDay()
            ->addSeconds((int) $startsAt->diffInSeconds($endsAt, true));
    }

    private function fromCount(Rule $rule): ?CarbonImmutable
    {
        $count = $rule->getCount();

        if ($count === null || $count > self::MAX_COUNT) {
            return null;
        }

        $config = new ArrayTransformerConfig;
        $config->enableLastDayOfMonthFix();

        $last = (new ArrayTransformer($config))->transform($rule)->last();

        return $last instanceof Recurrence ? CarbonImmutable::instance($last->getEnd())->utc() : null;
    }
}
