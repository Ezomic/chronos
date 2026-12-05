<?php

use App\Models\Event;
use App\Services\Calendar\RecurrenceEnd;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            // When a series' last occurrence ends, null while it runs forever.
            // Kept current by EventObserver.
            $table->timestamp('recurrence_ends_at')->nullable()->after('rrule');
            $table->index('recurrence_ends_at');
        });

        $recurrenceEnd = new RecurrenceEnd;

        Event::withTrashed()
            ->whereNotNull('rrule')
            ->chunkById(500, function (Collection $events) use ($recurrenceEnd): void {
                /** @var Event $event */
                foreach ($events as $event) {
                    $endsAt = $recurrenceEnd->of((string) $event->rrule, $event->starts_at, $event->ends_at, $event->timezone);

                    // Through the query builder so updated_at stays put: API
                    // clients poll for changes by it, and nothing has changed.
                    if ($endsAt !== null) {
                        DB::table('events')
                            ->where('id', $event->id)
                            ->update(['recurrence_ends_at' => $endsAt->format('Y-m-d H:i:s')]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['recurrence_ends_at']);
            $table->dropColumn('recurrence_ends_at');
        });
    }
};
