<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WriteHoldRaceTest extends TestCase
{
    public function test_holding_before_writes_reproduces_overselling_and_passes_both_fixes(): void
    {
        $script = __DIR__.'/../Fixtures/overselling-app/run-write-holds.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 120);
        $process->mustRun();

        /** @var array<string, mixed> $evidence */
        $evidence = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $context = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertCount(5, $evidence['broken'], $context);

        // No race_point() in the endpoint and no query text in the test: every
        // worker read the stock and was held before its update.
        foreach ($evidence['broken'] as $run) {
            self::assertSame(['201' => 3], $run['result']['statuses'], $context);
            self::assertSame(-2, $run['stock'], $context);
            self::assertSame(3, $run['orders'], $context);
            self::assertSame([[
                'checkpoint' => 'write.products.1',
                'reason' => 'all_reached',
                'reached' => 3,
                'expected' => 3,
            ]], $run['releases'], $context);
            self::assertStringContainsString(
                'Coordination: ready 3/3; write.products.1 3/3 released.',
                (string) $run['failure'],
            );
        }

        // The conditional update reads nothing first, so nothing is held.
        self::assertSame(['201' => 1, '409' => 2], $evidence['fixed']['result']['statuses'], $context);
        self::assertSame(0, $evidence['fixed']['stock'], $context);
        self::assertSame(1, $evidence['fixed']['orders'], $context);
        self::assertSame([], $evidence['fixed']['releases'], $context);
        self::assertNull($evidence['fixed']['failure'], $context);

        // The worker holding the cache lock is held before its update; the
        // others wait for the lock and never get there, so the hold ends after
        // its wait instead of timing out the run.
        self::assertSame(['201' => 1, '409' => 2], $evidence['cache_locked']['result']['statuses'], $context);
        self::assertSame(0, $evidence['cache_locked']['stock'], $context);
        self::assertSame(1, $evidence['cache_locked']['orders'], $context);
        self::assertSame([[
            'checkpoint' => 'write.products.1',
            'reason' => 'wait_ended',
            'reached' => 1,
            'expected' => 3,
        ]], $evidence['cache_locked']['releases'], $context);
        self::assertFalse($evidence['cache_locked']['result']['timed_out'], $context);
        self::assertGreaterThanOrEqual(1.0, $evidence['cache_locked']['seconds'], $context);
    }
}
