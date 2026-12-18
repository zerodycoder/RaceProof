<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class QueuedKernelRunnerTest extends TestCase
{
    public function test_real_database_queue_jobs_checkpoint_retry_and_exhaust_through_independent_workers(): void
    {
        $script = __DIR__.'/../Fixtures/app/run-queue-race.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 60);
        $process->mustRun();

        /** @var array<string, mixed> $evidence */
        $evidence = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        // On failure, show every participant's outcome instead of a bare row count.
        $context = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertSame(3, $evidence['rows']['checkpointed'], $context);
        self::assertSame(2, $evidence['rows']['retried'], $context);
        self::assertSame(0, $evidence['rows']['remaining_jobs'], $context);
        self::assertSame(['204' => 3], $evidence['checkpointed']['statuses'], $context);
        self::assertSame(['204' => 2], $evidence['retried']['statuses'], $context);
        self::assertSame([], $evidence['exhausted']['statuses'], $context);
        self::assertSame([
            'message' => 'Checkpoint [never-reached] was reached by 0/3 participants, so it was never released. '
                .'Check that race_point() still runs with that name, and that every participant gets that far: '
                .'the statuses below show where they stopped.',
            'statuses' => ['204' => 3],
            'artifacts_kept' => true,
            'remaining_jobs' => 0,
        ], $evidence['unreleased'], $context);

        self::assertSame([
            'statuses' => ['204' => 3],
            'counter' => 1,
            'reached' => 3,
            'released' => 1,
            'remaining_jobs' => 0,
        ], $evidence['query_checkpoint'], $context);

        // Held before the counter write only, not before the queue's own
        // reads and deletes of the jobs table.
        self::assertSame([
            'statuses' => ['204' => 3],
            'counter' => 1,
            'releases' => [[
                'checkpoint' => 'write.queue_counters.1',
                'reason' => 'all_reached',
                'reached' => 3,
                'expected' => 3,
            ]],
            'remaining_jobs' => 0,
        ], $evidence['write_hold'], $context);

        foreach ($evidence['checkpointed']['participants'] as $participant) {
            self::assertSame('queue', $participant['execution'], $context);
            self::assertSame(1, $participant['attempts'], $context);
            self::assertNull($participant['worker_error'], $context);
            self::assertNull($participant['exception_class'], $context);
        }

        foreach ($evidence['retried']['participants'] as $participant) {
            self::assertSame('queue', $participant['execution'], $context);
            self::assertSame(2, $participant['attempts'], $context);
            self::assertNull($participant['worker_error'], $context);
            self::assertNull($participant['exception_class'], $context);
        }

        foreach ($evidence['exhausted']['participants'] as $participant) {
            self::assertSame('queue', $participant['execution'], $context);
            self::assertSame(2, $participant['attempts'], $context);
            self::assertNull($participant['worker_error'], $context);
            self::assertSame(\RuntimeException::class, $participant['exception_class'], $context);
            self::assertStringContainsString('Expected exhausted queue job failure.', $participant['exception_message'], $context);
        }

        $checkpointEvents = array_column($evidence['checkpointed']['timeline']['events'], 'type');
        $retryEvents = array_column($evidence['retried']['timeline']['events'], 'type');
        self::assertContains('checkpoint.released', $checkpointEvents);
        self::assertSame(2, count(array_filter(
            $retryEvents,
            static fn (string $type): bool => $type === 'queue.attempt_failed',
        )));
        self::assertSame(2, count(array_filter(
            $retryEvents,
            static fn (string $type): bool => $type === 'queue.attempt_completed',
        )));
    }
}
