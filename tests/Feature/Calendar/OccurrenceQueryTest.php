<?php

use App\Actions\ListOccurrencesAction;
use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use App\Services\Calendar\RecurrenceExpander;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('stores when a series ends', function (string $rrule, ?string $endsAt) {
    $event = Event::factory()->create([
        'timezone' => 'UTC',
        'starts_at' => CarbonImmutable::parse('2026-01-05 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-01-05 10:00:00'),
        'rrule' => $rrule,
    ]);

    expect($event->fresh()->recurrence_ends_at?->toDateTimeString())->toBe($endsAt);
})->with([
    'count' => ['FREQ=DAILY;COUNT=3', '2026-01-07 10:00:00'],
    'until, padded a day' => ['FREQ=DAILY;UNTIL=20260110T235959Z', '2026-01-12 00:59:59'],
    'open ended' => ['FREQ=WEEKLY', null],
]);

it('backfills the series end of existing events without touching updated_at', function () {
    $migration = require database_path('migrations/2026_12_04_000001_add_recurrence_ends_at_to_events.php');
    $migration->down();

    $calendar = Calendar::factory()->create();
    $row = [
        'calendar_id' => $calendar->id,
        'title' => 'Old series',
        'timezone' => 'UTC',
        'starts_at' => '2026-01-05 09:00:00',
        'ends_at' => '2026-01-05 10:00:00',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ];
    DB::table('events')->insert([
        ['rrule' => 'FREQ=DAILY;COUNT=3', ...$row],
        ['rrule' => 'FREQ=DAILY', ...$row],
        ['rrule' => null, ...$row],
    ]);

    $migration->up();

    expect(DB::table('events')->orderBy('id')->pluck('recurrence_ends_at')->all())
        ->toBe(['2026-01-07 10:00:00', null, null])
        ->and(DB::table('events')->pluck('updated_at')->unique()->all())
        ->toBe(['2026-01-01 00:00:00']);
});

it('leaves single events without a series end', function () {
    expect(Event::factory()->create()->fresh()->recurrence_ends_at)->toBeNull();
});

it('keeps the series end in step when the rule changes', function () {
    $event = Event::factory()->create([
        'timezone' => 'UTC',
        'starts_at' => CarbonImmutable::parse('2026-01-05 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-01-05 10:00:00'),
        'rrule' => 'FREQ=DAILY;COUNT=3',
    ]);

    $event->update(['rrule' => 'FREQ=DAILY']);
    expect($event->fresh()->recurrence_ends_at)->toBeNull();

    $event->update(['rrule' => 'FREQ=DAILY;COUNT=2']);
    expect($event->fresh()->recurrence_ends_at?->toDateTimeString())->toBe('2026-01-06 10:00:00');
});

it('skips a series that ended before the window', function () {
    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();

    Event::factory()->for($calendar)->create([
        'title' => 'Ended',
        'starts_at' => CarbonImmutable::parse('2024-01-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2024-01-01 10:00:00'),
        'rrule' => 'FREQ=DAILY;COUNT=10',
    ]);
    Event::factory()->for($calendar)->create([
        'title' => 'Running',
        'starts_at' => CarbonImmutable::parse('2024-01-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2024-01-01 10:00:00'),
        'rrule' => 'FREQ=WEEKLY',
    ]);

    $expander = $this->partialMock(RecurrenceExpander::class);
    $expander->shouldReceive('expand')->once()->passthru();

    $occurrences = app(ListOccurrencesAction::class)->handle(
        $user->id,
        CarbonImmutable::parse('2026-08-01'),
        CarbonImmutable::parse('2026-08-15'),
    );

    expect(collect($occurrences)->pluck('event.title')->unique()->values()->all())->toBe(['Running']);
});

it('includes an occurrence that started before the window and is still running', function () {
    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();

    Event::factory()->for($calendar)->create([
        'timezone' => 'UTC',
        'starts_at' => CarbonImmutable::parse('2026-07-30 12:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-08-03 12:00:00'),
        'rrule' => 'FREQ=WEEKLY',
    ]);

    $occurrences = app(ListOccurrencesAction::class)->handle(
        $user->id,
        CarbonImmutable::parse('2026-08-09 09:00:00'),
        CarbonImmutable::parse('2026-08-11 09:00:00'),
    );

    expect(array_map(fn (array $occurrence): string => $occurrence['starts_at']->toDateTimeString(), $occurrences))
        ->toBe(['2026-08-06 12:00:00']);
});
