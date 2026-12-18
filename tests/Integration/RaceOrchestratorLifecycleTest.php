<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Contracts\RaceClock;
use RaceProof\Laravel\Contracts\WorkerProcess;
use RaceProof\Laravel\Contracts\WorkerProcessFactory;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\QueryCheckpoint;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\EnvironmentRejected;
use RaceProof\Laravel\Exceptions\RaceExecutionFailed;
use RaceProof\Laravel\Exceptions\RaceProofException;
use RaceProof\Laravel\Execution\RaceOrchestrator;
use RaceProof\Laravel\Results\RaceTimeline;
use RaceProof\Laravel\Support\DatabaseSafety;
use RaceProof\Laravel\Support\EnvironmentGuard;
use RaceProof\Laravel\Support\SensitiveDataRedactor;
use RuntimeException;

final class RaceOrchestratorLifecycleTest extends TestCase
{
    public function test_clean_workers_are_waited_reaped_and_then_cleaned_up(): void
    {
        $plan = $this->plan(checkpoints: ['after-read']);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->checkpointReached = 2;
        $store->storedResults = [
            $this->participant($plan, 'p2', 200),
            $this->participant($plan, 'p1', 200),
        ];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $result = $this->orchestrator($store, new LifecycleProcessFactory($processes), new LifecycleClock([0]))
            ->run($plan);

        self::assertNull($result->artifactPath);
        self::assertSame($plan, $store->createdPlan);
        self::assertSame([$plan->runId], $store->cleanedRuns);
        self::assertSame([$plan->runId], $store->finishedRuns);
        self::assertSame(['after-read'], $store->releasedCheckpoints);
        self::assertSame(1, $store->releaseStartCalls);
        self::assertSame(['p1', 'p2'], array_map(
            static fn (ParticipantResult $participant): string => $participant->participantId,
            $result->participants,
        ));
        self::assertSame(1, $processes['p1']->startCalls);
        self::assertSame(1, $processes['p2']->startCalls);
        self::assertSame(1, $processes['p1']->waitCalls);
        self::assertSame(1, $processes['p2']->waitCalls);
        self::assertSame(0, $processes['p1']->stopCalls);
        self::assertSame([
            'participant.spawned',
            'participant.spawned',
            'participant.exited',
            'participant.exited',
            'run.completed',
            'run.cleanup_started',
        ], $this->eventTypes($result->timeline));
        self::assertSame([
            [
                'participant_id' => 'p1',
                'data' => [
                    'exit_code' => 0,
                    'reason' => 'completed',
                    'output' => '',
                ],
            ],
            [
                'participant_id' => 'p2',
                'data' => [
                    'exit_code' => 0,
                    'reason' => 'completed',
                    'output' => '',
                ],
            ],
        ], array_map(
            static fn (TimelineEvent $event): array => [
                'participant_id' => $event->participantId,
                'data' => $event->data,
            ],
            $result->timeline?->ofType('participant.exited') ?? [],
        ));
        self::assertSame([[
            'timed_out' => false,
            'result_count' => 2,
            'failure_count' => 0,
        ]], array_map(
            static fn (TimelineEvent $event): array => $event->data,
            $result->timeline?->ofType('run.completed') ?? [],
        ));
        self::assertSame([['reason' => 'successful_run']], array_map(
            static fn (TimelineEvent $event): array => $event->data,
            $result->timeline?->ofType('run.cleanup_started') ?? [],
        ));
    }

    public function test_a_timeline_warning_retains_an_otherwise_clean_run(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->timelineWarnings = ['Timeline line 2 is malformed and was ignored.'];
        $store->storedResults = [
            $this->participant($plan, 'p1', 200),
            $this->participant($plan, 'p2', 200),
        ];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $result = $this->orchestrator(
            $store,
            new LifecycleProcessFactory($processes),
            new LifecycleClock([0]),
        )->run($plan);

        self::assertSame('/raceproof-artifacts/'.$plan->runId, $result->artifactPath);
        self::assertSame([], $store->cleanedRuns);
        self::assertSame([$plan->runId], $store->finishedRuns);
        self::assertSame($store->timelineWarnings, $result->timeline?->warnings);
        self::assertNotContains('run.cleanup_started', $this->eventTypes($result->timeline));
    }

    public function test_checkpoint_is_not_released_before_the_complete_cohort_arrives(): void
    {
        $plan = $this->plan(checkpoints: ['after-read'], runTimeoutMs: 1);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->checkpointReached = 1;
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
            'p2' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
        ];

        $result = $this->orchestrator(
            $store,
            new LifecycleProcessFactory($processes),
            new LifecycleClock([0, 0, 1_000_000]),
        )->run($plan);

        self::assertTrue($result->timedOut);
        self::assertSame([], $store->releasedCheckpoints);
    }

    public function test_a_checkpoint_not_every_participant_reached_fails_the_run_and_keeps_its_evidence(): void
    {
        $plan = $this->plan(checkpoints: ['after-read', 'after-write']);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->checkpointReached = 1;
        $store->storedResults = [
            $this->participant($plan, 'p1', 200),
            $this->participant($plan, 'p2', 200),
        ];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        try {
            $this->orchestrator($store, new LifecycleProcessFactory($processes), new LifecycleClock([0]))
                ->run($plan);
            self::fail('A run with an unreleased checkpoint passed.');
        } catch (RaceExecutionFailed $exception) {
            self::assertStringStartsWith(
                'Checkpoint [after-read] was reached by 1/2 participants, so it was never released. '
                .'Checkpoint [after-write] was reached by 1/2 participants, so it was never released. '
                .'Check that race_point() still runs with that name, and that every participant gets that far: '
                .'the statuses below show where they stopped.'."\n\n"
                ."RaceProof run {$plan->runId}",
                $exception->getMessage(),
            );
            self::assertStringContainsString('after-read never released', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertSame('/raceproof-artifacts/'.$plan->runId, $exception->result->artifactPath);
            self::assertSame([200 => 2], $exception->result->statuses());
            self::assertSame([
                'participant.spawned',
                'participant.spawned',
                'participant.exited',
                'participant.exited',
                'checkpoint.unreleased',
                'checkpoint.unreleased',
                'run.completed',
            ], $this->eventTypes($exception->result->timeline));
            self::assertSame(
                [
                    ['after-read', ['reached' => 1, 'expected' => 2]],
                    ['after-write', ['reached' => 1, 'expected' => 2]],
                ],
                array_map(
                    static fn (TimelineEvent $event): array => [$event->checkpoint, $event->data],
                    $exception->result->timeline?->ofType('checkpoint.unreleased') ?? [],
                ),
            );
        }

        self::assertSame([], $store->releasedCheckpoints);
        self::assertSame([], $store->cleanedRuns);
        self::assertSame([$plan->runId], $store->finishedRuns);
        self::assertSame(1, $processes['p1']->waitCalls);
        self::assertSame(1, $processes['p2']->waitCalls);
    }

    public function test_an_unreleased_query_checkpoint_names_the_query_it_waited_for(): void
    {
        foreach ([
            'query only' => [
                ['stock-write'],
                'Checkpoint [stock-write] (before a query matching [update products]) was reached by 0/2 participants, '
                .'so it was never released. Check that a matching query still runs, and that every participant gets '
                .'that far: the statuses below show where they stopped.',
            ],
            'query and race_point()' => [
                ['stock-read', 'stock-write'],
                'Checkpoint [stock-read] was reached by 0/2 participants, so it was never released. '
                .'Checkpoint [stock-write] (before a query matching [update products]) was reached by 0/2 participants, '
                .'so it was never released. Check that race_point() still runs with that name, or that a matching '
                .'query still runs, and that every participant gets that far: the statuses below show where they stopped.',
            ],
        ] as $case => [$checkpoints, $message]) {
            $plan = $this->plan(
                checkpoints: $checkpoints,
                queryCheckpoints: [new QueryCheckpoint('stock-write', 'update products')],
            );
            $store = new LifecycleCoordinatorStore;
            $store->ready = 2;
            $store->storedResults = [
                $this->participant($plan, 'p1', 201),
                $this->participant($plan, 'p2', 201),
            ];
            $processes = [
                'p1' => new LifecycleWorkerProcess(running: false),
                'p2' => new LifecycleWorkerProcess(running: false),
            ];

            try {
                $this->orchestrator($store, new LifecycleProcessFactory($processes), new LifecycleClock([0]))
                    ->run($plan);
                self::fail("{$case}: a run with an unreleased query checkpoint passed.");
            } catch (RaceExecutionFailed $exception) {
                self::assertStringStartsWith($message."\n\nRaceProof run {$plan->runId}", $exception->getMessage(), $case);
            }
        }
    }

    public function test_a_numeric_checkpoint_name_is_reported_unreleased_as_a_string(): void
    {
        $plan = $this->plan(checkpoints: ['123']);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->storedResults = [
            $this->participant($plan, 'p1', 200),
            $this->participant($plan, 'p2', 200),
        ];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        try {
            $this->orchestrator($store, new LifecycleProcessFactory($processes), new LifecycleClock([0]))
                ->run($plan);
            self::fail('A run with an unreleased checkpoint passed.');
        } catch (RaceExecutionFailed $exception) {
            self::assertStringStartsWith(
                'Checkpoint [123] was reached by 0/2 participants, so it was never released.',
                $exception->getMessage(),
            );
            self::assertNull($exception->getPrevious());
            self::assertSame(
                ['123'],
                array_map(
                    static fn (TimelineEvent $event): ?string => $event->checkpoint,
                    $exception->result->timeline?->ofType('checkpoint.unreleased') ?? [],
                ),
            );
        }
    }

    public function test_a_checkpoint_every_participant_reached_after_the_last_poll_is_not_reported_unreleased(): void
    {
        $plan = $this->plan(checkpoints: ['after-read']);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->checkpointCounts = [1, 2];
        $store->storedResults = [
            $this->participant($plan, 'p1', 200),
            $this->participant($plan, 'p2', 200),
        ];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $result = $this->orchestrator($store, new LifecycleProcessFactory($processes), new LifecycleClock([0]))
            ->run($plan);

        self::assertSame([], $store->releasedCheckpoints);
        self::assertSame([], $store->checkpointCounts);
        self::assertNotContains('checkpoint.unreleased', $this->eventTypes($result->timeline));
    }

    public function test_a_write_hold_is_released_once_every_participant_reached_it(): void
    {
        $plan = $this->plan(runTimeoutMs: 1000, writeHoldWaitMs: 100);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->participantsAtCheckpoint = ['write.products.1' => ['p1', 'p2']];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $this->orchestrator($store, new LifecycleProcessFactory($processes), new SteppingClock)->run($plan);

        self::assertSame(['write.products.1'], $store->releasedCheckpoints);
        self::assertSame(
            ['reason' => 'all_reached', 'reached' => 2, 'expected' => 2],
            $store->releaseData['write.products.1'],
        );
    }

    public function test_a_write_hold_is_released_when_the_others_have_finished(): void
    {
        $plan = $this->plan(runTimeoutMs: 1000, participants: 3, writeHoldWaitMs: 100);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 3;
        $store->participantsAtCheckpoint = ['write.products.1' => ['p2']];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            // Still running: it is waiting at the hold.
            'p2' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
            'p3' => new LifecycleWorkerProcess(running: false),
        ];
        $clock = new SteppingClock;
        $store->clock = $clock;

        $this->orchestrator($store, new LifecycleProcessFactory($processes), $clock)->run($plan);

        self::assertSame(
            ['reason' => 'others_finished', 'reached' => 1, 'expected' => 3],
            $store->releaseData['write.products.1'],
        );
        self::assertSame(0, $store->releasedAtNs['write.products.1'], 'It waited although no one else could come.');
    }

    public function test_a_write_hold_waits_for_the_next_participant_before_it_is_released(): void
    {
        $plan = $this->plan(runTimeoutMs: 300, participants: 3, writeHoldWaitMs: 100);
        $clock = new SteppingClock;
        $store = new LifecycleCoordinatorStore;
        $store->clock = $clock;
        $store->ready = 3;
        // p2 arrives 60 ms after p1, which starts the wait again; p3 never does,
        // as a worker waiting for a lock the held worker keeps.
        $store->arrivals = ['write.products.1' => ['p1' => 0, 'p2' => 60_000_000]];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
            'p2' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
            'p3' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
        ];

        $result = $this->orchestrator($store, new LifecycleProcessFactory($processes), $clock)->run($plan);

        self::assertTrue($result->timedOut);
        self::assertSame(['write.products.1'], $store->releasedCheckpoints);
        self::assertSame(
            ['reason' => 'wait_ended', 'reached' => 2, 'expected' => 3],
            $store->releaseData['write.products.1'],
        );
        self::assertSame(160_000_000, $store->releasedAtNs['write.products.1']);
    }

    public function test_write_holds_are_left_alone_unless_the_race_holds_before_writes(): void
    {
        $plan = $this->plan(checkpoints: ['after-read'], runTimeoutMs: 1000);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->checkpointReached = 2;
        $store->participantsAtCheckpoint = ['write.products.1' => ['p1']];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $this->orchestrator($store, new LifecycleProcessFactory($processes), new SteppingClock)->run($plan);

        self::assertSame(['after-read'], $store->releasedCheckpoints);
    }

    public function test_early_exit_is_bounded_and_all_other_workers_are_stopped_and_waited(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $first = new LifecycleWorkerProcess(
            running: false,
            exitCode: 7,
            output: str_repeat('o', 40),
            errorOutput: 'Authorization: Bearer secret-token',
        );
        $second = new LifecycleWorkerProcess(running: true);
        $this->app['config']->set('raceproof.capture.worker_output_bytes', 32);

        try {
            $this->orchestrator(
                $store,
                new LifecycleProcessFactory(['p1' => $first, 'p2' => $second]),
                new LifecycleClock([0]),
            )->run($plan);
            self::fail('Expected an early worker exit.');
        } catch (RaceExecutionFailed $exception) {
            $expectedOutput = $this->app->make(SensitiveDataRedactor::class)->workerOutput(
                'Authorization: Bearer secret-token',
                str_repeat('o', 40),
            );
            self::assertSame(
                "Worker [p1] exited before the start barrier with exit code 7: {$expectedOutput}",
                $exception->getPrevious()?->getMessage(),
            );
            self::assertStringContainsString('exited before the start barrier with exit code 7', $exception->getMessage());
            self::assertStringContainsString('[truncated]', $exception->getMessage());
            self::assertStringNotContainsString(str_repeat('o', 40), $exception->getMessage());
            self::assertStringNotContainsString('secret-token', $exception->getMessage());
            $earlyExit = $exception->result->timeline?->ofType('participant.early_exit') ?? [];
            self::assertCount(1, $earlyExit);
            self::assertSame('p1', $earlyExit[0]->participantId);
            self::assertSame(7, $earlyExit[0]->data['exit_code']);
            self::assertArrayHasKey('output', $earlyExit[0]->data);
            self::assertStringContainsString('[truncated]', (string) $earlyExit[0]->data['output']);
            self::assertStringNotContainsString('secret-token', (string) $earlyExit[0]->data['output']);
            $failure = $exception->result->timeline?->ofType('run.failed') ?? [];
            self::assertCount(1, $failure);
            self::assertSame(RaceProofException::class, $failure[0]->data['exception_class']);
            self::assertSame(0, $failure[0]->data['secondary_failure_count']);
            self::assertSame(
                'Worker [p1] exited before the start barrier with exit code 7: Authorization: [REDACTED]',
                $failure[0]->data['message'],
            );
            self::assertSame([
                'participant.spawned',
                'participant.spawned',
                'participant.early_exit',
                'participant.exited',
                'participant.exited',
                'run.failed',
            ], $this->eventTypes($exception->result->timeline));
        }

        self::assertSame(1, $first->waitCalls);
        self::assertSame(1, $second->stopCalls);
        self::assertSame(1, $second->waitCalls);
    }

    public function test_spawn_timeout_uses_the_injected_clock_without_real_sleep(): void
    {
        $plan = $this->plan(spawnTimeoutMs: 1);
        $store = new LifecycleCoordinatorStore;
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: true),
            'p2' => new LifecycleWorkerProcess(running: true),
        ];
        $clock = new LifecycleClock([0, 1_000_000]);

        try {
            $this->orchestrator($store, new LifecycleProcessFactory($processes), $clock)->run($plan);
            self::fail('Expected the spawn timeout.');
        } catch (RaceExecutionFailed $exception) {
            self::assertInstanceOf(RaceProofException::class, $exception->getPrevious());
            self::assertStringContainsString('spawn timeout', $exception->getMessage());
            $timeouts = $exception->result->timeline?->ofType('run.spawn_timed_out') ?? [];
            self::assertCount(1, $timeouts);
            self::assertSame([
                'ready_count' => 0,
                'expected_count' => 2,
                'timeout_ms' => 1,
            ], $timeouts[0]->data);
        } finally {
            self::assertSame([], $clock->sleeps);
            self::assertSame(1, $processes['p1']->stopCalls);
            self::assertSame(1, $processes['p2']->waitCalls);
        }
    }

    public function test_run_timeout_stops_and_reaps_workers_and_returns_structured_failures(): void
    {
        $plan = $this->plan(runTimeoutMs: 1);
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
            'p2' => new LifecycleWorkerProcess(running: true, exitAfterStop: 143),
        ];

        $result = $this->orchestrator(
            $store,
            new LifecycleProcessFactory($processes),
            new LifecycleClock([0, 0, 1_000_000]),
        )->run($plan);

        self::assertTrue($result->timedOut);
        self::assertSame('/raceproof-artifacts/'.$plan->runId, $result->artifactPath);
        self::assertCount(2, $result->participants);
        self::assertStringContainsString(
            'terminated after the run timeout with exit code 143',
            (string) $result->participant('p1')?->workerError,
        );
        self::assertSame(1, $processes['p1']->stopCalls);
        self::assertSame(1, $processes['p1']->waitCalls);
        $timeouts = $result->timeline?->ofType('run.timed_out') ?? [];
        self::assertCount(1, $timeouts);
        self::assertSame(['timeout_ms' => 1], $timeouts[0]->data);
        self::assertSame([
            [
                'exit_code' => 143,
                'reason' => 'run_timeout',
                'output' => '',
            ],
            [
                'exit_code' => 143,
                'reason' => 'run_timeout',
                'output' => '',
            ],
        ], array_map(
            static fn (TimelineEvent $event): array => $event->data,
            $result->timeline?->ofType('participant.exited') ?? [],
        ));
        self::assertSame([[
            'timed_out' => true,
            'result_count' => 2,
            'failure_count' => 2,
        ]], array_map(
            static fn (TimelineEvent $event): array => $event->data,
            $result->timeline?->ofType('run.completed') ?? [],
        ));
        self::assertSame([
            'participant.spawned',
            'participant.spawned',
            'run.timed_out',
            'participant.exited',
            'participant.exited',
            'run.completed',
        ], $this->eventTypes($result->timeline));
    }

    public function test_missing_result_is_distinct_from_timeout_and_retains_artifacts(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->storedResults = [$this->participant($plan, 'p1', 201)];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false, exitCode: 0),
            'p2' => new LifecycleWorkerProcess(running: false, exitCode: 5, output: 'worker stdout'),
        ];

        $result = $this->orchestrator(
            $store,
            new LifecycleProcessFactory($processes),
            new LifecycleClock([0]),
        )->run($plan);

        self::assertFalse($result->timedOut);
        self::assertSame(
            'Worker exited without a result with exit code 5. worker stdout',
            $result->participant('p2')?->workerError,
        );
        self::assertSame('/raceproof-artifacts/'.$plan->runId, $result->artifactPath);
        self::assertSame([], $store->cleanedRuns);
        self::assertSame([[
            'timed_out' => false,
            'result_count' => 2,
            'failure_count' => 1,
        ]], array_map(
            static fn (TimelineEvent $event): array => $event->data,
            $result->timeline?->ofType('run.completed') ?? [],
        ));
    }

    public function test_missing_result_without_an_exit_code_has_no_invented_status_or_output(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $store->ready = 2;
        $store->storedResults = [$this->participant($plan, 'p2', 200)];
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false, exitCode: null),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];

        $result = $this->orchestrator(
            $store,
            new LifecycleProcessFactory($processes),
            new LifecycleClock([0]),
        )->run($plan);

        self::assertSame(
            'Worker exited without a result.',
            $result->participant('p1')?->workerError,
        );
        self::assertSame(['p1', 'p2'], array_map(
            static fn (ParticipantResult $participant): string => $participant->participantId,
            $result->participants,
        ));
    }

    public function test_environment_refusal_prevents_run_creation_and_worker_start(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];
        $this->app['config']->set('raceproof.enabled', false);

        try {
            $this->orchestrator(
                $store,
                new LifecycleProcessFactory($processes),
                new LifecycleClock([0]),
            )->run($plan);
            self::fail('Expected the disabled environment to be rejected.');
        } catch (EnvironmentRejected $exception) {
            self::assertStringContainsString('RaceProof is disabled', $exception->getMessage());
        }

        self::assertNull($store->createdPlan);
        self::assertSame(0, $processes['p1']->startCalls);
        self::assertSame(0, $processes['p2']->startCalls);
    }

    public function test_database_refusal_prevents_run_creation_and_worker_start(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $processes = [
            'p1' => new LifecycleWorkerProcess(running: false),
            'p2' => new LifecycleWorkerProcess(running: false),
        ];
        $this->app['config']->set('raceproof.database.reject_in_memory_sqlite', false);
        $this->app['config']->set('raceproof.database.require_allowlist', true);
        $this->app['config']->set('raceproof.database.allowed_names', ['dedicated-raceproof-test']);

        try {
            $this->orchestrator(
                $store,
                new LifecycleProcessFactory($processes),
                new LifecycleClock([0]),
            )->run($plan);
            self::fail('Expected the database allowlist to reject the run.');
        } catch (EnvironmentRejected $exception) {
            self::assertStringContainsString('is not in RACEPROOF_ALLOWED_DATABASES', $exception->getMessage());
        }

        self::assertNull($store->createdPlan);
        self::assertSame([], $store->finishedRuns);
        self::assertSame(0, $processes['p1']->startCalls);
        self::assertSame(0, $processes['p2']->startCalls);
    }

    public function test_factory_failure_still_stops_and_waits_already_started_workers(): void
    {
        $plan = $this->plan();
        $store = new LifecycleCoordinatorStore;
        $first = new LifecycleWorkerProcess(running: true);
        $factory = new LifecycleProcessFactory(['p1' => $first], failParticipant: 'p2');

        try {
            $this->orchestrator($store, $factory, new LifecycleClock([0]))->run($plan);
            self::fail('Expected a wrapped execution failure.');
        } catch (RaceExecutionFailed $exception) {
            self::assertStringContainsString('factory failed for p2', $exception->getMessage());
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            self::assertSame('/raceproof-artifacts/'.$plan->runId, $exception->result->artifactPath);
        } finally {
            self::assertSame(1, $first->stopCalls);
            self::assertSame(1, $first->waitCalls);
            self::assertSame([$plan->runId], $store->finishedRuns);
        }
    }

    private function orchestrator(
        CoordinatorStore $store,
        WorkerProcessFactory $factory,
        RaceClock $clock,
    ): RaceOrchestrator {
        return new RaceOrchestrator(
            $this->app['config'],
            $store,
            $this->app->make(EnvironmentGuard::class),
            $this->app->make(DatabaseSafety::class),
            $factory,
            $clock,
            $this->app->make(SensitiveDataRedactor::class),
        );
    }

    /** @param list<string> $checkpoints */
    /** @param list<QueryCheckpoint> $queryCheckpoints */
    private function plan(
        array $checkpoints = [],
        int $spawnTimeoutMs = 10,
        int $runTimeoutMs = 10,
        array $queryCheckpoints = [],
        int $participants = 2,
        ?int $writeHoldWaitMs = null,
    ): RacePlan {
        return new RacePlan(
            runId: str_repeat('a', 32),
            participants: $participants,
            request: new RequestSpec('POST', '/checkout'),
            checkpoints: $checkpoints,
            spawnTimeoutMs: $spawnTimeoutMs,
            runTimeoutMs: $runTimeoutMs,
            pollIntervalMs: 1,
            queryCheckpoints: $queryCheckpoints,
            writeHoldWaitMs: $writeHoldWaitMs,
        );
    }

    private function participant(RacePlan $plan, string $participantId, int $status): ParticipantResult
    {
        return new ParticipantResult($plan->runId, $participantId, $status, 1, 2);
    }

    /** @return list<string> */
    private function eventTypes(?RaceTimeline $timeline): array
    {
        self::assertNotNull($timeline);

        return array_map(
            static fn (TimelineEvent $event): string => $event->type,
            $timeline->events,
        );
    }
}

final class LifecycleCoordinatorStore implements CoordinatorStore
{
    public int $ready = 0;

    public int $checkpointReached = 0;

    /**
     * Counts returned one per call, before falling back to $checkpointReached.
     *
     * @var list<int>
     */
    public array $checkpointCounts = [];

    /** @var list<ParticipantResult> */
    public array $storedResults = [];

    /** @var list<string> */
    public array $cleanedRuns = [];

    /** @var list<string> */
    public array $finishedRuns = [];

    /** @var array<string, list<string>> participants at each reached checkpoint */
    public array $participantsAtCheckpoint = [];

    /** @var array<string, array<string, bool|float|int|string|null>> */
    public array $releaseData = [];

    /** @var array<string, int> */
    public array $releasedAtNs = [];

    /** @var array<string, array<string, int>> when each participant reaches a checkpoint, on */
    public array $arrivals = [];

    public ?RaceClock $clock = null;

    /** @var list<string> */
    public array $releasedCheckpoints = [];

    /** @var list<TimelineEvent> */
    public array $events = [];

    /** @var list<string> */
    public array $timelineWarnings = [];

    public int $releaseStartCalls = 0;

    public ?RacePlan $createdPlan = null;

    public function healthCheck(): void {}

    public function retainedRunIds(): array
    {
        return [];
    }

    public function artifactReference(string $runId): string
    {
        return '/raceproof-artifacts/'.$runId;
    }

    public function createRun(RacePlan $plan): void
    {
        $this->createdPlan = $plan;
    }

    public function isRunning(string $runId): bool
    {
        return $this->createdPlan !== null && $this->finishedRuns === [];
    }

    public function finishRun(string $runId): void
    {
        $this->finishedRuns[] = $runId;
    }

    public function plan(string $runId): RacePlan
    {
        return $this->createdPlan ?? throw new RuntimeException('No plan was created.');
    }

    public function markReady(string $runId, string $participantId): void {}

    public function readyCount(string $runId): int
    {
        return $this->ready;
    }

    public function releaseStart(string $runId): void
    {
        $this->releaseStartCalls++;
    }

    public function waitForStart(string $runId, int $timeoutMs): void {}

    public function reachCheckpoint(string $runId, string $participantId, string $checkpoint): void {}

    public function checkpointCount(string $runId, string $checkpoint): int
    {
        if ($this->checkpointCounts !== []) {
            return array_shift($this->checkpointCounts);
        }

        return $this->checkpointReached;
    }

    public function reachedCheckpoints(string $runId): array
    {
        return array_values(array_unique([
            ...array_keys($this->participantsAtCheckpoint),
            ...array_keys($this->arrivals),
        ]));
    }

    public function participantsAt(string $runId, string $checkpoint): array
    {
        if (! isset($this->arrivals[$checkpoint])) {
            return $this->participantsAtCheckpoint[$checkpoint] ?? [];
        }

        $now = $this->clock?->nowNs() ?? 0;

        return array_keys(array_filter(
            $this->arrivals[$checkpoint],
            static fn (int $arrivedAtNs): bool => $arrivedAtNs <= $now,
        ));
    }

    public function releaseCheckpoint(string $runId, string $checkpoint, array $data = []): void
    {
        $this->releasedCheckpoints[] = $checkpoint;
        $this->releaseData[$checkpoint] = $data;
        $this->releasedAtNs[$checkpoint] = $this->clock?->nowNs() ?? 0;
    }

    public function waitForCheckpoint(string $runId, string $checkpoint, int $timeoutMs): void {}

    public function storeResult(ParticipantResult $result): void
    {
        $this->storedResults[] = $result;
    }

    public function results(string $runId): array
    {
        return $this->storedResults;
    }

    public function recordEvent(TimelineEvent $event): void
    {
        $this->events[] = $event;
    }

    public function timeline(string $runId): RaceTimeline
    {
        return new RaceTimeline($runId, $this->events, $this->timelineWarnings);
    }

    public function cleanup(string $runId): void
    {
        $this->cleanedRuns[] = $runId;
    }
}

final class LifecycleProcessFactory implements WorkerProcessFactory
{
    /** @param array<string, LifecycleWorkerProcess> $processes */
    public function __construct(
        private readonly array $processes,
        private readonly ?string $failParticipant = null,
    ) {}

    public function create(string $runId, string $participantId): WorkerProcess
    {
        if ($participantId === $this->failParticipant) {
            throw new RuntimeException("factory failed for {$participantId}");
        }

        return $this->processes[$participantId] ?? throw new RuntimeException("No fake process for {$participantId}");
    }
}

final class LifecycleWorkerProcess implements WorkerProcess
{
    public int $startCalls = 0;

    public int $stopCalls = 0;

    public int $waitCalls = 0;

    public function __construct(
        private bool $running,
        private ?int $exitCode = 0,
        private readonly string $output = '',
        private readonly string $errorOutput = '',
        private readonly ?int $exitAfterStop = null,
    ) {}

    public function start(): void
    {
        $this->startCalls++;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function stop(float $timeoutSeconds): void
    {
        $this->stopCalls++;
        $this->running = false;
        $this->exitCode = $this->exitAfterStop ?? $this->exitCode;
    }

    public function wait(): int
    {
        $this->waitCalls++;
        $this->running = false;

        return $this->exitCode ?? 0;
    }

    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    public function output(): string
    {
        return $this->output;
    }

    public function errorOutput(): string
    {
        return $this->errorOutput;
    }
}

final class LifecycleClock implements RaceClock
{
    /** @var list<int> */
    private array $times;

    /** @var list<int> */
    public array $sleeps = [];

    /** @param list<int> $times */
    public function __construct(array $times)
    {
        $this->times = $times;
    }

    public function nowNs(): int
    {
        if (count($this->times) > 1) {
            return (int) array_shift($this->times);
        }

        return $this->times[0] ?? 0;
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->sleeps[] = $milliseconds;
    }
}

/** Time moves only when the orchestrator sleeps, so waits are exact. */
final class SteppingClock implements RaceClock
{
    private int $now = 0;

    public function nowNs(): int
    {
        return $this->now;
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->now += $milliseconds * 1_000_000;
    }
}
