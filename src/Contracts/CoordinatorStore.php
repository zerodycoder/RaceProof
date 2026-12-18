<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Contracts;

use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Results\RaceTimeline;

interface CoordinatorStore
{
    public function healthCheck(): void;

    /** @return list<string> */
    public function retainedRunIds(): array;

    public function artifactReference(string $runId): string;

    /**
     * Creates the run and marks it running until finishRun() or cleanup().
     */
    public function createRun(RacePlan $plan): void;

    /**
     * Whether the process that created the run still runs it. A run whose
     * process died without finishing counts as not running.
     */
    public function isRunning(string $runId): bool;

    /**
     * Ends the running mark that createRun() set. The run's files stay until
     * cleanup().
     */
    public function finishRun(string $runId): void;

    public function plan(string $runId): RacePlan;

    public function markReady(string $runId, string $participantId): void;

    public function readyCount(string $runId): int;

    public function releaseStart(string $runId): void;

    public function waitForStart(string $runId, int $timeoutMs): void;

    public function reachCheckpoint(string $runId, string $participantId, string $checkpoint): void;

    public function checkpointCount(string $runId, string $checkpoint): int;

    /**
     * Names of the checkpoints any participant has reached, including the
     * write holds that holdBeforeWrites() names at run time.
     *
     * @return list<string>
     */
    public function reachedCheckpoints(string $runId): array;

    /** @return list<string> participant IDs, sorted */
    public function participantsAt(string $runId, string $checkpoint): array;

    /** @param array<string, bool|float|int|string|null> $data recorded with the release event */
    public function releaseCheckpoint(string $runId, string $checkpoint, array $data = []): void;

    public function waitForCheckpoint(string $runId, string $checkpoint, int $timeoutMs): void;

    public function storeResult(ParticipantResult $result): void;

    /** @return list<ParticipantResult> */
    public function results(string $runId): array;

    public function recordEvent(TimelineEvent $event): void;

    public function timeline(string $runId): RaceTimeline;

    public function cleanup(string $runId): void;
}
