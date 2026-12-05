<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class ExcludeOccurrenceAction
{
    /**
     * Stop a series generating the occurrence that starts at the given moment.
     */
    public function handle(Event $series, CarbonInterface $startsAt): void
    {
        $excluded = $series->excluded_dates ?? [];
        $excluded[] = CarbonImmutable::instance($startsAt)->utc()->format('Y-m-d H:i:s');

        $series->forceFill(['excluded_dates' => array_values(array_unique($excluded))])->save();
    }
}
