<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ListOccurrencesAction;
use App\Models\Event;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

class SendWeeklyDigestCommand extends Command
{
    protected $signature = 'chronos:weekly-digest';

    protected $description = 'Email each user a summary of the coming week\'s events';

    public function __construct(private readonly ListOccurrencesAction $listOccurrences)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);
        $weekEnd = $weekStart->addDays(7);

        $users = User::query()
            ->whereHas('calendars', fn ($query) => $query->where('is_visible', true))
            ->get();

        $sent = 0;

        foreach ($users as $user) {
            $items = $this->weekItems($user, $weekStart, $weekEnd);

            // Skip a quiet week; an empty digest is just noise.
            if ($items === []) {
                continue;
            }

            $user->notify(new WeeklyDigestNotification($weekStart, $items));
            $sent++;
        }

        $this->info("Sent {$sent} digest(s).");

        return self::SUCCESS;
    }

    /**
     * @return array<int, array{title: string, starts_at: CarbonInterface, all_day: bool, location: string|null, timezone: string}>
     */
    private function weekItems(User $user, CarbonImmutable $weekStart, CarbonImmutable $weekEnd): array
    {
        $items = array_map(
            fn (array $occurrence): array => $this->item($occurrence['event'], $occurrence['starts_at']),
            $this->listOccurrences->handle($user->id, $weekStart, $weekEnd),
        );

        usort($items, fn ($a, $b) => $a['starts_at']->getTimestamp() <=> $b['starts_at']->getTimestamp());

        return $items;
    }

    /**
     * @return array{title: string, starts_at: CarbonInterface, all_day: bool, location: string|null, timezone: string}
     */
    private function item(Event $event, CarbonInterface $startsAt): array
    {
        return [
            'title' => $event->title,
            'starts_at' => $startsAt,
            'all_day' => $event->all_day,
            'location' => $event->location,
            'timezone' => $event->timezone,
        ];
    }
}
