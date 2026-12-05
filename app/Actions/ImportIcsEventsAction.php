<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Calendar;
use App\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ImportIcsEventsAction
{
    public function __construct(
        private readonly RestoreEventAction $restore,
        private readonly OverrideOccurrenceAction $override,
    ) {}

    /**
     * Write parsed iCalendar events onto a writable calendar as ordinary
     * editable events, not as a read-only mirror.
     *
     * Re-importing the same file does not duplicate: the file's UID lands in
     * external_id, whose unique index per calendar is already the rule that one
     * source row means one event, in the spirit of CHRON-48. A moved occurrence
     * shares its series' UID and becomes an override of the series instead.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array{imported: int, skipped: int}
     */
    public function handle(Calendar $calendar, array $events): array
    {
        return DB::transaction(fn (): array => $this->import($calendar, $events));
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{imported: int, skipped: int}
     */
    private function import(Calendar $calendar, array $events): array
    {
        $imported = 0;
        $skipped = 0;
        $seen = [];
        /** @var array<string, Event> $written */
        $written = [];

        foreach ($this->seriesFirst($events) as $event) {
            $uid = is_string($event['uid'] ?? null) && $event['uid'] !== ''
                ? $event['uid']
                : null;
            $recurrenceId = $event['recurrence_id'] ?? null;

            if ($uid !== null && $recurrenceId instanceof CarbonImmutable && ($written[$uid] ?? null)?->rrule !== null) {
                $this->overrideOccurrence($written[$uid], $recurrenceId, $event);
                $imported++;

                continue;
            }

            if ($uid !== null && isset($seen[$uid])) {
                $skipped++;

                continue;
            }

            $existing = $uid !== null ? $this->alreadyHere($calendar, $uid) : null;

            if ($uid !== null) {
                $seen[$uid] = true;
            }

            if ($existing?->trashed() === true) {
                $this->restore->handle($existing);
                $imported++;

                continue;
            }

            if ($existing !== null) {
                $skipped++;

                continue;
            }

            $saved = $this->write($calendar, $event, $uid);

            if ($saved !== null && $uid !== null) {
                $written[$uid] = $saved;
            }

            $imported++;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * A file may list a moved occurrence before its series, which has to exist
     * first for the occurrence to attach to it.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array<int, array<string, mixed>>
     */
    private function seriesFirst(array $events): array
    {
        $isOccurrence = fn (array $event): bool => ($event['recurrence_id'] ?? null) !== null;

        return [
            ...array_filter($events, fn (array $event): bool => ! $isOccurrence($event)),
            ...array_filter($events, $isOccurrence),
        ];
    }

    /**
     * Deleted events count too: they keep their place in the unique index
     * until they are purged.
     */
    private function alreadyHere(Calendar $calendar, string $uid): ?Event
    {
        return $calendar->events()->withTrashed()->where('external_id', $uid)->first();
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function overrideOccurrence(Event $series, CarbonImmutable $occurrenceStart, array $event): void
    {
        $starts = $event['starts_at'];
        $ends = $event['ends_at'];

        if (! $starts instanceof CarbonImmutable || ! $ends instanceof CarbonImmutable) {
            return;
        }

        $this->override->handle($series, $occurrenceStart, [
            'calendar_id' => $series->calendar_id,
            'title' => $event['title'],
            'description' => $event['description'],
            'location' => $event['location'],
            'starts_at' => $starts,
            'ends_at' => $ends,
            'all_day' => $event['all_day'],
            'timezone' => $event['timezone'],
        ], null);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function write(Calendar $calendar, array $event, ?string $uid): ?Event
    {
        $starts = $event['starts_at'];
        $ends = $event['ends_at'];

        if (! $starts instanceof CarbonImmutable || ! $ends instanceof CarbonImmutable) {
            return null;
        }

        $saved = (new Event)->forceFill([
            'calendar_id' => $calendar->id,
            'title' => $event['title'],
            'description' => $event['description'],
            'location' => $event['location'],
            'starts_at' => $starts,
            'ends_at' => $ends,
            'all_day' => $event['all_day'],
            'timezone' => $event['timezone'],
            'rrule' => $event['rrule'],
            'external_id' => $uid,
        ]);

        $saved->save();

        return $saved;
    }
}
