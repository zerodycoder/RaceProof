<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class AfterResponseRaceTest extends TestCase
{
    public function test_every_worker_runs_after_response_work_once_and_before_the_race_returns(): void
    {
        $script = __DIR__.'/../Fixtures/overselling-app/run-after-response.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 60);
        $process->mustRun();

        $worker = [
            'before_response' => 0,
            'after_response' => ['deferred', 'job', 'terminating callback', 'terminating event'],
        ];

        self::assertSame(
            ['p1' => $worker, 'p2' => $worker],
            json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
