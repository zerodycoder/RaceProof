<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class OversellingDemoTest extends TestCase
{
    public function test_race_point_reproduces_overselling_and_the_atomic_fix_holds(): void
    {
        $script = __DIR__.'/../Fixtures/overselling-app/run-demo.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 45);
        $process->mustRun();

        /** @var array<string, mixed> $demo */
        $demo = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(3, $demo['broken']['result']['statuses']['201']);
        self::assertSame(-2, $demo['broken']['stock']);
        self::assertSame(3, $demo['broken']['orders']);

        $this->assertTheFailureReportShowsEveryReadBeforeTheRelease((string) $demo['broken']['failure']);

        self::assertSame(1, $demo['fixed']['result']['statuses']['201']);
        self::assertSame(2, $demo['fixed']['result']['statuses']['409']);
        self::assertSame(0, $demo['fixed']['stock']);
        self::assertSame(1, $demo['fixed']['orders']);
    }

    /**
     * The broken race's failure message comes from three real worker processes
     * and the timeline file they wrote. Each worker must reach the checkpoint
     * before the release and finish after it, which is the oversell itself.
     */
    private function assertTheFailureReportShowsEveryReadBeforeTheRelease(string $failure): void
    {
        self::assertStringContainsString('Expected status 201 1 time(s); observed 3.', $failure);
        self::assertStringContainsString('ms from the start of the run:', $failure);
        self::assertMatchesRegularExpression('/^  run  start [0-9.]+, oversell-read released ([0-9.]+), completed [0-9.]+$/m', $failure);
        preg_match('/^  run  .*oversell-read released ([0-9.]+)/m', $failure, $run);
        $released = (float) $run[1];

        foreach (['p1', 'p2', 'p3'] as $participant) {
            self::assertMatchesRegularExpression(
                "/^  {$participant}   ready [0-9.]+, reached oversell-read ([0-9.]+), finished ([0-9.]+) \\(201\\)$/m",
                $failure,
            );
            preg_match("/^  {$participant}   ready [0-9.]+, reached oversell-read ([0-9.]+), finished ([0-9.]+)/m", $failure, $row);
            self::assertLessThanOrEqual($released, (float) $row[1], "{$participant} reached the checkpoint after its release.");
            self::assertGreaterThanOrEqual($released, (float) $row[2], "{$participant} finished before the release.");
        }
    }
}
