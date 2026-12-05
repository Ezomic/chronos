<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Event;
use Carbon\CarbonImmutable;

class DeleteOccurrenceAction
{
    public function __construct(private readonly ExcludeOccurrenceAction $exclude) {}

    /**
     * Drop one occurrence from a series, along with any edit the user had made
     * to it.
     */
    public function handle(Event $series, CarbonImmutable $occurrenceStart): void
    {
        $series->overrides()->where('overrides_starts_at', $occurrenceStart)->forceDelete();

        $this->exclude->handle($series, $occurrenceStart);
    }
}
