<?php

use App\Actions\DeleteEventAction;
use App\Actions\DeleteOccurrenceAction;
use App\Actions\OverrideOccurrenceAction;
use App\Actions\RestoreEventAction;
use App\Actions\SyncEventRemindersAction;
use App\Actions\UpdateEventAction;
use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;

function standupSeries(): Event
{
    return Event::factory()->create([
        'starts_at' => CarbonImmutable::parse('2026-07-06 09:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-07-06 10:00:00', 'UTC'),
        'rrule' => 'FREQ=WEEKLY',
    ]);
}

function overrideOf(Event $series, string $occurrenceStart): Event
{
    return app(OverrideOccurrenceAction::class)->handle(
        $series,
        CarbonImmutable::parse($occurrenceStart, 'UTC'),
        [
            'calendar_id' => $series->calendar_id,
            'title' => 'Moved standup',
            'starts_at' => CarbonImmutable::parse($occurrenceStart, 'UTC')->addHour(),
            'ends_at' => CarbonImmutable::parse($occurrenceStart, 'UTC')->addHours(2),
            'all_day' => false,
            'timezone' => 'UTC',
        ],
        [15],
    );
}

it('re-arms every reminder when an update moves the start', function () {
    $event = Event::factory()->create();
    $event->reminders()->createMany([
        ['minutes_before' => 10, 'sent_at' => now(), 'sent_for' => $event->starts_at],
        ['minutes_before' => 30, 'sent_at' => now()],
    ]);

    app(UpdateEventAction::class)->handle($event, [
        'starts_at' => CarbonImmutable::instance($event->starts_at)->addDay(),
        'ends_at' => CarbonImmutable::instance($event->ends_at)->addDay(),
    ]);

    expect($event->reminders()->whereNotNull('sent_at')->count())->toBe(0)
        ->and($event->reminders()->whereNotNull('sent_for')->count())->toBe(0);
});

it('keeps delivery state when an update leaves the start where it was', function () {
    $event = Event::factory()->create();
    $event->reminders()->create(['minutes_before' => 10, 'sent_at' => now()]);

    app(UpdateEventAction::class)->handle($event, [
        'title' => 'Renamed',
        'starts_at' => CarbonImmutable::instance($event->starts_at),
        'ends_at' => CarbonImmutable::instance($event->ends_at)->addHour(),
    ]);

    expect($event->fresh()->title)->toBe('Renamed')
        ->and($event->reminders()->firstOrFail()->sent_at)->not->toBeNull();
});

it('leaves the reminder set alone when an update does not name one', function () {
    $event = Event::factory()->create();
    $event->reminders()->createMany([['minutes_before' => 10], ['minutes_before' => 30]]);

    app(UpdateEventAction::class)->handle($event, ['title' => 'Renamed']);

    expect($event->reminders()->pluck('minutes_before')->sort()->values()->all())->toBe([10, 30]);
});

it('replaces the reminder set and keeps delivery state for survivors', function () {
    $event = Event::factory()->create();
    $event->reminders()->createMany([
        ['minutes_before' => 10, 'sent_at' => now()],
        ['minutes_before' => 30, 'sent_at' => now()],
    ]);

    app(SyncEventRemindersAction::class)->handle($event, [30, 60], moved: false);

    $reminders = $event->reminders()->get()->keyBy('minutes_before');

    expect($reminders->keys()->sort()->values()->all())->toBe([30, 60])
        ->and($reminders[30]->sent_at)->not->toBeNull()
        ->and($reminders[60]->sent_at)->toBeNull();
});

it('does not re-arm reminders when an API patch repeats the same times', function () {
    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->default()->create();
    $event = Event::factory()->for($calendar)->create([
        'starts_at' => CarbonImmutable::parse('2026-07-20T09:00:00Z'),
        'ends_at' => CarbonImmutable::parse('2026-07-20T09:30:00Z'),
        'timezone' => 'Europe/Amsterdam',
        'source_app' => 'zero',
        'source_type' => 'email',
        'source_id' => 'MSG-1',
    ]);
    $event->reminders()->create(['minutes_before' => 15, 'sent_at' => now()]);

    $this->withToken($user->createToken('test', ['events:manage', 'app:zero'])->plainTextToken)
        ->patchJson("/api/events/{$event->id}", [
            'title' => 'Renamed',
            'starts_at' => '2026-07-20T11:00:00+02:00',
            'ends_at' => '2026-07-20T11:30:00+02:00',
        ])
        ->assertOk();

    expect($event->reminders()->firstOrFail()->sent_at)->not->toBeNull();
});

it('does not re-arm reminders when a web update keeps the start', function () {
    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();
    $event = Event::factory()->for($calendar)->create([
        'starts_at' => CarbonImmutable::parse('2026-07-20T09:00:00Z'),
        'ends_at' => CarbonImmutable::parse('2026-07-20T09:30:00Z'),
    ]);
    $event->reminders()->create(['minutes_before' => 15, 'sent_at' => now()]);

    $this->actingAs($user)
        ->patch(route('events.update', $event), [
            'calendar_id' => $calendar->id,
            'title' => 'Renamed',
            'all_day' => false,
            'timezone' => 'Europe/Amsterdam',
            'starts_at' => '2026-07-20T11:00',
            'ends_at' => '2026-07-20T12:00',
        ])
        ->assertRedirect();

    expect($event->reminders()->firstOrFail()->sent_at)->not->toBeNull();
});

it('stores an occurrence override with re-armed reminders and no rule', function () {
    $series = standupSeries();

    $override = overrideOf($series, '2026-07-13 09:00:00');
    $override->reminders()->update(['sent_at' => now()]);

    $again = overrideOf($series, '2026-07-13 09:00:00');

    expect($again->id)->toBe($override->id)
        ->and($again->rrule)->toBeNull()
        ->and($again->overrides_event_id)->toBe($series->id)
        ->and($again->reminders()->pluck('minutes_before')->all())->toBe([15])
        ->and($again->reminders()->firstOrFail()->sent_at)->toBeNull();
});

it('reuses a deleted override for the same occurrence', function () {
    $series = standupSeries();
    $override = overrideOf($series, '2026-07-13 09:00:00');
    $override->delete();

    $again = overrideOf($series, '2026-07-13 09:00:00');

    expect($again->id)->toBe($override->id)
        ->and($again->trashed())->toBeFalse();
});

it('excludes the occurrence when an override is deleted', function () {
    $series = standupSeries();
    $override = overrideOf($series, '2026-07-13 09:00:00');

    app(DeleteEventAction::class)->handle($override);

    expect($override->fresh()->trashed())->toBeTrue()
        ->and($series->fresh()->excluded_dates)->toBe(['2026-07-13 09:00:00']);
});

it('takes the overrides along when a series is deleted', function () {
    $series = standupSeries();
    $override = overrideOf($series, '2026-07-13 09:00:00');

    app(DeleteEventAction::class)->handle($series);

    expect($series->fresh()->trashed())->toBeTrue()
        ->and($override->fresh()->trashed())->toBeTrue()
        ->and($series->fresh()->excluded_dates)->toBeNull();
});

it('drops one occurrence and its override for good', function () {
    $series = standupSeries();
    $override = overrideOf($series, '2026-07-13 09:00:00');

    app(DeleteOccurrenceAction::class)->handle($series, CarbonImmutable::parse('2026-07-13 09:00:00', 'UTC'));

    expect(Event::withTrashed()->find($override->id))->toBeNull()
        ->and($series->fresh()->trashed())->toBeFalse()
        ->and($series->fresh()->excluded_dates)->toBe(['2026-07-13 09:00:00']);
});

it('restores the overrides that went down with the series only', function () {
    $series = standupSeries();
    $kept = overrideOf($series, '2026-07-13 09:00:00');
    $dropped = overrideOf($series, '2026-07-20 09:00:00');

    app(DeleteEventAction::class)->handle($dropped);
    app(DeleteEventAction::class)->handle($series->fresh());
    app(RestoreEventAction::class)->handle($series->fresh());

    expect($series->fresh()->trashed())->toBeFalse()
        ->and($kept->fresh()->trashed())->toBeFalse()
        ->and($dropped->fresh()->trashed())->toBeTrue();
});
