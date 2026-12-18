<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class QueryCheckpointRaceTest extends TestCase
{
    public function test_a_query_checkpoint_reproduces_overselling_without_race_point_in_the_code(): void
    {
        $script = __DIR__.'/../Fixtures/overselling-app/run-query-checkpoints.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 90);
        $process->mustRun();

        /** @var array<string, mixed> $evidence */
        $evidence = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $context = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertCount(5, $evidence['broken'], $context);

        foreach ($evidence['broken'] as $run) {
            self::assertSame(['201' => 3], $run['result']['statuses'], $context);
            self::assertSame(-2, $run['stock'], $context);
            self::assertSame(3, $run['orders'], $context);
            $this->assertEveryWorkerReachedTheQueryBeforeTheRelease((string) $run['failure']);
        }

        self::assertSame(['201' => 1, '409' => 2], $evidence['fixed']['result']['statuses'], $context);
        self::assertSame(0, $evidence['fixed']['stock'], $context);
        self::assertSame(1, $evidence['fixed']['orders'], $context);

        self::assertSame(
            'Checkpoint [stock-write] (before a query matching [update product]) was reached by 0/3 participants, '
            .'so it was never released. Check that a matching query still runs, and that every participant gets '
            .'that far: the statuses below show where they stopped.',
            $evidence['typo']['message'],
            $context,
        );
    }

    /**
     * Each worker read the stock, stopped before its update until all three
     * were there, and finished after the release: the oversell itself.
     */
    private function assertEveryWorkerReachedTheQueryBeforeTheRelease(string $failure): void
    {
        self::assertStringContainsString('Expected status 201 1 time(s); observed 3.', $failure);
        self::assertStringContainsString('Coordination: ready 3/3; stock-write 3/3 released.', $failure);
        self::assertSame(1, preg_match('/^  run  start [0-9.]+, stock-write released ([0-9.]+), completed [0-9.]+$/m', $failure, $run), $failure);
        $released = (float) $run[1];

        foreach (['p1', 'p2', 'p3'] as $participant) {
            self::assertSame(1, preg_match(
                "/^  {$participant}   ready [0-9.]+, reached stock-write ([0-9.]+), finished ([0-9.]+) \\(201\\)$/m",
                $failure,
                $row,
            ), $failure);
            self::assertLessThanOrEqual($released, (float) $row[1], "{$participant} reached the checkpoint after its release.");
            self::assertGreaterThanOrEqual($released, (float) $row[2], "{$participant} finished before the release.");
        }
    }
}
