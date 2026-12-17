<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * Reads a counter and writes back the value plus one, with no race_point():
 * the race holds the jobs before the update instead.
 */
final class StaleCounterQueueJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $participantId) {}

    public function handle(): void
    {
        $value = (int) DB::table('queue_counters')->where('id', 1)->value('value');

        DB::table('queue_counters')->where('id', 1)->update(['value' => $value + 1]);
    }
}
