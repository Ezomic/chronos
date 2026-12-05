<?php

use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

it('emails a weekly digest to a user with events this week', function () {
    Notification::fake();

    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();
    $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);
    Event::factory()->for($calendar)->create([
        'starts_at' => $weekStart->addDays(1)->setTime(9, 0),
        'ends_at' => $weekStart->addDays(1)->setTime(10, 0),
    ]);

    $this->artisan('chronos:weekly-digest')->assertSuccessful();

    Notification::assertSentTo($user, WeeklyDigestNotification::class);
});

it('includes a recurring occurrence in the digest', function () {
    Notification::fake();

    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();
    $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);
    Event::factory()->for($calendar)->create([
        'starts_at' => $weekStart->setTime(9, 0),
        'ends_at' => $weekStart->setTime(9, 15),
        'rrule' => 'FREQ=DAILY',
    ]);

    $this->artisan('chronos:weekly-digest')->assertSuccessful();

    Notification::assertSentTo($user, WeeklyDigestNotification::class);
});

it('queues the digest', function () {
    Queue::fake();

    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();
    $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);
    Event::factory()->for($calendar)->create([
        'starts_at' => $weekStart->addDays(1)->setTime(9, 0),
        'ends_at' => $weekStart->addDays(1)->setTime(10, 0),
    ]);

    $this->artisan('chronos:weekly-digest')->assertSuccessful();

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof WeeklyDigestNotification);
});

it('loads a user\'s series in a fixed number of queries', function () {
    Notification::fake();

    $user = User::factory()->create();
    $calendar = Calendar::factory()->for($user)->create();
    $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);

    $queriesFor = function () use ($calendar, $weekStart): int {
        Event::factory()->for($calendar)->create([
            'starts_at' => $weekStart->subWeeks(2)->setTime(9, 0),
            'ends_at' => $weekStart->subWeeks(2)->setTime(10, 0),
            'rrule' => 'FREQ=DAILY',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('chronos:weekly-digest')->assertSuccessful();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $withOne = $queriesFor();
    $queriesFor();
    $queriesFor();

    expect($queriesFor())->toBe($withOne);
});

it('does not send a digest when the week has no events', function () {
    Notification::fake();

    $user = User::factory()->create(); // default calendar, no events

    $this->artisan('chronos:weekly-digest')->assertSuccessful();

    Notification::assertNotSentTo($user, WeeklyDigestNotification::class);
});
