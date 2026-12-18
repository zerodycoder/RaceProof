<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs raceproof:clean in its own process next to a race test process, the
 * way a developer or a parallel CI job would.
 */
final class CleanWhileRunningTest extends TestCase
{
    private string $root;

    private string $storage;

    private string $coordinator;

    private string $hold;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = dirname(__DIR__, 2);
        $this->storage = $this->root.'/build/clean-while-running-'.bin2hex(random_bytes(4));
        $this->coordinator = $this->storage.'/framework/raceproof';
        $this->hold = $this->storage.'/hold';
        mkdir($this->hold, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->storage);

        parent::tearDown();
    }

    public function test_clean_leaves_a_running_race_alone_and_the_race_still_passes(): void
    {
        $race = $this->process(['tests/Fixtures/app/run-held-race.php', $this->hold], timeout: 90);
        $race->start();

        try {
            $this->waitUntil(fn (): bool => count(glob($this->hold.'/*.entered') ?: []) === 2, $race);
            $runs = $this->runEntries();
            self::assertCount(2, $runs, 'Expected one run directory and its lock file.');

            $clean = $this->clean();

            self::assertStringContainsString('Removed 0 RaceProof run(s).', $clean);
            self::assertStringContainsString('Kept 1 run(s) that are still running.', $clean);
            self::assertSame($runs, $this->runEntries());
            self::assertFileExists($runs[0].'/plan.json');

            touch($this->hold.'/release');
            $race->wait();

            self::assertSame(0, $race->getExitCode(), $race->getOutput().$race->getErrorOutput());

            /** @var array{statuses: array<string, int>, artifact_path: ?string, participants: list<array{worker_error: ?string, body: string}>} $result */
            $result = json_decode(trim($race->getOutput()), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(['200' => 2], $result['statuses']);
            self::assertNull($result['artifact_path']);

            foreach ($result['participants'] as $participant) {
                self::assertNull($participant['worker_error']);
                self::assertSame('{"released":true}', $participant['body']);
            }

            self::assertSame([], $this->runEntries(), 'The passing run removes its directory and its lock file.');
        } finally {
            touch($this->hold.'/release');
            $race->stop(0);
        }
    }

    public function test_clean_removes_the_run_of_a_test_process_that_died(): void
    {
        $owner = $this->process(['tests/Fixtures/app/create-run-and-wait.php'], timeout: 90);
        $owner->start();

        try {
            $this->waitUntil(fn (): bool => trim($owner->getOutput()) !== '', $owner);
            $runId = trim($owner->getOutput());

            $clean = $this->clean();

            self::assertStringContainsString('Removed 0 RaceProof run(s).', $clean);
            self::assertStringContainsString('Kept 1 run(s) that are still running.', $clean);
            self::assertDirectoryExists($this->coordinator.'/'.$runId);

            // Killed, as when a test process crashes: it never finishes the run.
            $owner->stop(0);
            self::assertFalse($owner->isRunning());

            $clean = $this->clean();

            self::assertStringContainsString('Removed 1 RaceProof run(s).', $clean);
            self::assertStringNotContainsString('still running', $clean);
            self::assertSame([], $this->runEntries());
        } finally {
            $owner->stop(0);
        }
    }

    private function clean(): string
    {
        $clean = $this->process(['tests/Fixtures/app/artisan', 'raceproof:clean', '--no-interaction'], timeout: 30);
        $clean->mustRun();

        return $clean->getOutput();
    }

    /** @param list<string> $arguments */
    private function process(array $arguments, int $timeout): Process
    {
        return new Process(
            [PHP_BINARY, ...$arguments],
            $this->root,
            ['LARAVEL_STORAGE_PATH' => $this->storage],
            timeout: $timeout,
        );
    }

    /** @param Closure(): bool $condition */
    private function waitUntil(Closure $condition, Process $process): void
    {
        $deadline = microtime(true) + 30;

        while (! $condition()) {
            if (! $process->isRunning()) {
                self::fail("The process exited early:\n".$process->getOutput().$process->getErrorOutput());
            }

            if (microtime(true) >= $deadline) {
                self::fail("Timed out waiting for the process:\n".$process->getOutput().$process->getErrorOutput());
            }

            usleep(20_000);
        }
    }

    /** @return list<string> run directories and lock files */
    private function runEntries(): array
    {
        $entries = glob($this->coordinator.'/*') ?: [];
        sort($entries);

        return $entries;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
