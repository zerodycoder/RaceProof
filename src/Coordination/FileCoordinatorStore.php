<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Coordination;

use FilesystemIterator;
use JsonException;
use JsonSerializable;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\CoordinationTimeout;
use RaceProof\Laravel\Exceptions\RaceProofException;
use RaceProof\Laravel\Results\RaceTimeline;
use RaceProof\Laravel\Support\Clock;
use RaceProof\Laravel\Support\Input;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use SplFileObject;
use Throwable;

final class FileCoordinatorStore implements CoordinatorStore
{
    private readonly string $basePath;

    /**
     * Lock handles of the runs this process created and has not finished.
     * Each run has a lock file next to its directory, locked while the run
     * runs. The operating system drops the lock when the process ends, so the
     * run of a test process that died counts as finished.
     *
     * @var array<string, resource>
     */
    private array $runLocks = [];

    public function __construct(string $basePath)
    {
        $normalized = rtrim($basePath, '/\\');
        $absolute = str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/D', $normalized) === 1
            || str_starts_with($normalized, '\\\\');

        if (
            $normalized === ''
            || preg_match('/^[A-Za-z]:$/D', $normalized) === 1
            || ! $absolute
        ) {
            throw new RaceProofException(
                'RaceProof coordinator path must be absolute and must not be a filesystem root.',
            );
        }

        $this->basePath = $normalized;
    }

    public function healthCheck(): void
    {
        $this->makeDirectory($this->basePath);

        if (! is_writable($this->basePath)) {
            throw new RaceProofException('RaceProof coordinator storage is not writable.');
        }

        $probe = $this->basePath.'/.health-'.bin2hex(random_bytes(8));

        try {
            $this->atomicWrite($probe, 'healthy');

            if (! @unlink($probe)) {
                throw new RaceProofException('RaceProof coordinator health probe could not be removed.');
            }
        } finally {
            @unlink($probe);
        }
    }

    public function retainedRunIds(): array
    {
        $base = rtrim($this->basePath, '/\\');
        $names = array_map(basename(...), glob($base.'/*', GLOB_ONLYDIR) ?: []);

        // A lock file without a directory is left when a process died between
        // locking a new run and creating its directory.
        foreach (glob($base.'/*.lock') ?: [] as $lock) {
            if (is_file($lock)) {
                $names[] = basename($lock, '.lock');
            }
        }

        $runIds = array_unique(array_filter(
            $names,
            static fn (string $name): bool => preg_match('/^[a-f0-9]{32}$/D', $name) === 1,
        ));
        sort($runIds, SORT_STRING);

        return $runIds;
    }

    public function artifactReference(string $runId): string
    {
        return $this->runDirectory($runId);
    }

    public function createRun(RacePlan $plan): void
    {
        $directory = $this->runDirectory($plan->runId);
        $this->makeDirectory($this->basePath);
        $this->lockRun($plan->runId);

        try {
            $this->makeDirectory($directory.'/participants');
            $this->makeDirectory($directory.'/checkpoints');
            $this->atomicWrite($directory.'/plan.json', $this->encode($plan));
            $this->recordEvent(TimelineEvent::make($plan->runId, 'run.created', data: [
                'participants' => $plan->participants,
                'checkpoint_count' => count($plan->checkpoints),
                'participant_override_count' => count($plan->participantSpecs),
            ] + ($plan->writeHoldWaitMs === null ? [] : ['write_hold_wait_ms' => $plan->writeHoldWaitMs])));
        } catch (Throwable $exception) {
            $this->finishRun($plan->runId);

            throw $exception;
        }
    }

    public function isRunning(string $runId): bool
    {
        if (isset($this->runLocks[$runId])) {
            return true;
        }

        $path = $this->lockPath($runId);

        if (! is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'r');

        if ($handle === false) {
            // Windows does not open a lock file that its run is deleting.
            return is_file($path);
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }

            flock($handle, LOCK_UN);

            return false;
        } finally {
            fclose($handle);
        }
    }

    public function finishRun(string $runId): void
    {
        $handle = $this->runLocks[$runId] ?? null;

        if ($handle === null) {
            return;
        }

        unset($this->runLocks[$runId]);
        // Deleted before the unlock, so no other process can lock the file
        // and leave it behind. Windows removes it when the handle closes.
        @unlink($this->lockPath($runId));
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function plan(string $runId): RacePlan
    {
        $path = $this->runDirectory($runId).'/plan.json';
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RaceProofException("Race plan [{$runId}] does not exist.");
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

            return RacePlan::fromArray(Input::mapValue($decoded, 'plan'));
        } catch (JsonException $exception) {
            throw new RaceProofException("Race plan [{$runId}] contains invalid JSON.", 0, $exception);
        }
    }

    public function markReady(string $runId, string $participantId): void
    {
        $this->atomicWrite($this->participantPath($runId, $participantId, 'ready'), 'ready');
        $this->recordEvent(TimelineEvent::make($runId, 'participant.ready', $participantId));
    }

    public function readyCount(string $runId): int
    {
        return count(glob($this->runDirectory($runId).'/participants/*.ready') ?: []);
    }

    public function releaseStart(string $runId): void
    {
        $releasedAt = Clock::nowNs();
        $this->atomicWrite($this->runDirectory($runId).'/start.release', (string) $releasedAt);
        $this->recordEvent(TimelineEvent::make($runId, 'barrier.start_released', occurredAtNs: $releasedAt));
    }

    public function waitForStart(string $runId, int $timeoutMs): void
    {
        $this->waitForFile(
            $this->runDirectory($runId).'/start.release',
            $timeoutMs,
            "Timed out waiting for the start barrier for run [{$runId}].",
        );
    }

    public function reachCheckpoint(string $runId, string $participantId, string $checkpoint): void
    {
        $directory = $this->checkpointDirectory($runId, $checkpoint);
        $reachedAt = Clock::nowNs();
        $this->makeDirectory($directory);
        $this->atomicWrite($directory.'/'.$this->safeParticipant($participantId).'.reached', (string) $reachedAt);
        $this->recordEvent(TimelineEvent::make($runId, 'checkpoint.reached', $participantId, $checkpoint, occurredAtNs: $reachedAt));
    }

    public function checkpointCount(string $runId, string $checkpoint): int
    {
        return count(glob($this->checkpointDirectory($runId, $checkpoint).'/*.reached') ?: []);
    }

    public function reachedCheckpoints(string $runId): array
    {
        $names = array_map(
            basename(...),
            glob($this->runDirectory($runId).'/checkpoints/*', GLOB_ONLYDIR) ?: [],
        );
        sort($names, SORT_STRING);

        return $names;
    }

    public function participantsAt(string $runId, string $checkpoint): array
    {
        $participants = array_map(
            static fn (string $path): string => basename($path, '.reached'),
            glob($this->checkpointDirectory($runId, $checkpoint).'/*.reached') ?: [],
        );
        sort($participants, SORT_STRING);

        return $participants;
    }

    public function releaseCheckpoint(string $runId, string $checkpoint, array $data = []): void
    {
        $directory = $this->checkpointDirectory($runId, $checkpoint);
        $releasedAt = Clock::nowNs();
        $this->makeDirectory($directory);
        $this->atomicWrite($directory.'/release', (string) $releasedAt);
        $this->recordEvent(TimelineEvent::make(
            $runId,
            'checkpoint.released',
            checkpoint: $checkpoint,
            data: $data,
            occurredAtNs: $releasedAt,
        ));
    }

    public function waitForCheckpoint(string $runId, string $checkpoint, int $timeoutMs): void
    {
        $this->waitForFile(
            $this->checkpointDirectory($runId, $checkpoint).'/release',
            $timeoutMs,
            "Timed out waiting for checkpoint [{$checkpoint}] in run [{$runId}].",
        );
    }

    public function storeResult(ParticipantResult $result): void
    {
        $this->atomicWrite(
            $this->participantPath($result->runId, $result->participantId, 'result.json'),
            $this->encode($result, substituteInvalidUtf8: true),
        );
        $outcome = $result->workerError !== null
            ? 'worker_error'
            : ($result->exceptionClass !== null ? 'exception' : 'response');
        $this->recordEvent(TimelineEvent::make(
            $result->runId,
            'participant.finished',
            $result->participantId,
            data: [
                'outcome' => $outcome,
                'status' => $result->status,
                'duration_ms' => $result->durationMs(),
                'exception_class' => $result->exceptionClass,
            ],
            occurredAtNs: $result->finishedAtNs,
        ));
    }

    public function results(string $runId): array
    {
        $results = [];

        foreach (glob($this->runDirectory($runId).'/participants/*.result.json') ?: [] as $path) {
            try {
                $contents = file_get_contents($path);
                if ($contents !== false) {
                    $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                    $results[] = ParticipantResult::fromArray(Input::mapValue($decoded, 'participant result'));
                }
            } catch (JsonException) {
                // The orchestrator reports a missing result as a worker failure.
            }
        }

        usort($results, fn (ParticipantResult $a, ParticipantResult $b): int => $a->participantId <=> $b->participantId);

        return $results;
    }

    public function recordEvent(TimelineEvent $event): void
    {
        $directory = $this->runDirectory($event->runId);

        if (! is_file($directory.'/plan.json')) {
            throw new RaceProofException("Cannot record timeline event for missing run [{$event->runId}].");
        }

        $path = $directory.'/timeline.jsonl';
        $line = $this->encodeLine($event);

        if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RaceProofException("Unable to append RaceProof timeline [{$path}].");
        }

        @chmod($path, 0600);
    }

    public function timeline(string $runId): RaceTimeline
    {
        $path = $this->runDirectory($runId).'/timeline.jsonl';

        if (! is_file($path)) {
            return new RaceTimeline($runId, warnings: ['Timeline file is missing.']);
        }

        $events = [];
        $warnings = [];
        $file = new SplFileObject($path, 'rb');
        $lineNumber = 0;

        while (! $file->eof()) {
            $line = $file->fgets();
            $lineNumber++;

            if (trim($line) === '') {
                continue;
            }

            try {
                $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                $event = TimelineEvent::fromArray(Input::mapValue($decoded, 'timeline event'));

                if ($event->runId !== $runId) {
                    throw new RaceProofException('Timeline event belongs to another run.');
                }

                $events[] = $event;
            } catch (Throwable) {
                $warnings[] = "Timeline line {$lineNumber} is malformed and was ignored.";
            }
        }

        return new RaceTimeline($runId, $events, $warnings);
    }

    public function cleanup(string $runId): void
    {
        $directory = $this->runDirectory($runId);

        if (is_dir($directory)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $entry) {
                if (! $entry instanceof SplFileInfo) {
                    throw new RaceProofException('Unexpected coordinator directory entry.');
                }

                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }

            @rmdir($directory);
        }

        // The run stays marked as running until its files are gone.
        $this->finishRun($runId);
        @unlink($this->lockPath($runId));
    }

    private function participantPath(string $runId, string $participantId, string $suffix): string
    {
        return $this->runDirectory($runId).'/participants/'.$this->safeParticipant($participantId).'.'.$suffix;
    }

    private function checkpointDirectory(string $runId, string $checkpoint): string
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $checkpoint)) {
            throw new RaceProofException("Invalid checkpoint name [{$checkpoint}].");
        }

        return $this->runDirectory($runId).'/checkpoints/'.$checkpoint;
    }

    private function lockRun(string $runId): void
    {
        $path = $this->lockPath($runId);
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new RaceProofException("Unable to create RaceProof run lock [{$path}].");
        }

        @chmod($path, 0600);

        if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            $this->runLocks[$runId] = $handle;

            return;
        }

        fclose($handle);

        if ($wouldBlock === 1) {
            throw new RaceProofException("RaceProof run [{$runId}] is already running.");
        }

        // The file system has no file locks. The run goes ahead unmarked, as
        // runs did before 1.1, and raceproof:clean cannot tell it is running.
        @unlink($path);
    }

    private function lockPath(string $runId): string
    {
        return $this->runDirectory($runId).'.lock';
    }

    private function runDirectory(string $runId): string
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $runId)) {
            throw new RaceProofException('Invalid run ID.');
        }

        return rtrim($this->basePath, '/\\').'/'.$runId;
    }

    private function safeParticipant(string $participantId): string
    {
        if (! preg_match('/^p[1-9][0-9]{0,2}$/', $participantId)) {
            throw new RaceProofException("Invalid participant ID [{$participantId}].");
        }

        return $participantId;
    }

    private function waitForFile(string $path, int $timeoutMs, string $message): void
    {
        $deadline = Clock::nowNs() + ($timeoutMs * 1_000_000);

        while (! is_file($path)) {
            if (Clock::nowNs() >= $deadline) {
                throw new CoordinationTimeout($message);
            }

            usleep(2_000);
        }
    }

    private function makeDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create RaceProof directory [{$directory}].");
        }
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $this->makeDirectory(dirname($path));
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
            @unlink($temporary);
            throw new RaceProofException("Unable to write RaceProof file [{$temporary}].");
        }

        @chmod($temporary, 0600);

        if (! @rename($temporary, $path)) {
            @unlink($path);
            if (! @rename($temporary, $path)) {
                @unlink($temporary);
                throw new RaceProofException("Unable to publish RaceProof file [{$path}].");
            }
        }
    }

    /**
     * Results substitute invalid UTF-8, so a binary or non-UTF-8 response body
     * does not turn a finished participant into a worker failure. Plans stay
     * strict: substituting there would send workers different input than the
     * test specified.
     */
    private function encode(JsonSerializable $value, bool $substituteInvalidUtf8 = false): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    | ($substituteInvalidUtf8 ? JSON_INVALID_UTF8_SUBSTITUTE : 0),
            );
        } catch (JsonException $exception) {
            throw new RaceProofException('Unable to encode RaceProof data.', 0, $exception);
        }
    }

    private function encodeLine(JsonSerializable $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        } catch (JsonException $exception) {
            throw new RaceProofException('Unable to encode RaceProof timeline event.', 0, $exception);
        }
    }
}
