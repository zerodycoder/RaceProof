<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use RaceProof\Laravel\Contracts\RaceRunner;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\QueueSpec;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Exceptions\EnvironmentRejected;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Exceptions\RaceExecutionFailed;
use RaceProof\Laravel\Exceptions\RaceProofException;
use RaceProof\Laravel\Queue\QueueConnectionGuard;
use RaceProof\Laravel\Queue\QueueJobValidator;
use RaceProof\Laravel\Queue\QueueRaceDispatcher;
use RaceProof\Laravel\Results\RaceResult;
use RaceProof\Laravel\Support\DatabaseSafety;
use RaceProof\Laravel\Support\EnvironmentGuard;
use RaceProof\Laravel\Support\SensitiveDataRedactor;
use RuntimeException;

final class QueueRaceDispatcherTest extends TestCase
{
    public function test_it_dispatches_one_job_per_run_scoped_queue_and_cleans_success(): void
    {
        $queue = new DispatcherFakeQueue;
        $runner = new DispatcherFakeRunner;
        $dispatcher = $this->dispatcher($queue, $runner);

        $result = $dispatcher->run(
            participants: 2,
            queueSpec: new QueueSpec('default'),
            jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob(
                $participantId,
            ),
            planFactory: $this->planFactory(),
        );

        self::assertSame($result, $runner->result);
        self::assertSame('raceproof_testing', $runner->plan?->queue?->connection);
        self::assertSame([
            "raceproof:{$result->runId}:p1",
            "raceproof:{$result->runId}:p2",
        ], $queue->pushedQueues);
        self::assertSame(4, $queue->clearCalls);
        self::assertSame([], $queue->jobs);
    }

    public function test_cleanup_failure_after_success_retains_the_result_and_is_redacted(): void
    {
        $queue = new DispatcherFakeQueue(failClearOn: 3);
        $runner = new DispatcherFakeRunner;
        $dispatcher = $this->dispatcher($queue, $runner);

        try {
            $dispatcher->run(
                participants: 2,
                queueSpec: new QueueSpec('raceproof_testing'),
                jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob(
                    $participantId,
                ),
                planFactory: $this->planFactory(),
            );
            self::fail('Expected cleanup failure to fail the queue race.');
        } catch (RaceExecutionFailed $exception) {
            self::assertSame($runner->result, $exception->result);
            self::assertStringContainsString('cleanup failed', strtolower($exception->getMessage()));
            self::assertStringContainsString('token=[REDACTED]', $exception->getMessage());
            self::assertStringNotContainsString('cleanup-secret', $exception->getMessage());
        }
    }

    public function test_primary_and_cleanup_failures_are_combined_without_retaining_raw_causes(): void
    {
        $queue = new DispatcherFakeQueue(failClearOn: 3);
        $runner = new DispatcherFakeRunner(new RaceProofException('token=primary-secret'));
        $dispatcher = $this->dispatcher($queue, $runner);

        try {
            $dispatcher->run(
                participants: 2,
                queueSpec: new QueueSpec('raceproof_testing'),
                jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob(
                    $participantId,
                ),
                planFactory: $this->planFactory(),
            );
            self::fail('Expected primary orchestration failure to be rethrown.');
        } catch (RaceProofException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringContainsString('token=[REDACTED]', $exception->getMessage());
            self::assertStringNotContainsString('primary-secret', $exception->getMessage());
            self::assertStringNotContainsString('cleanup-secret', $exception->getMessage());
        }
    }

    public function test_dispatch_cardinality_mismatch_fails_before_orchestration_and_still_cleans(): void
    {
        $queue = new DispatcherFakeQueue(duplicatePush: true);
        $runner = new DispatcherFakeRunner;
        $dispatcher = $this->dispatcher($queue, $runner);

        try {
            $dispatcher->run(
                participants: 2,
                queueSpec: new QueueSpec('raceproof_testing'),
                jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob(
                    $participantId,
                ),
                planFactory: $this->planFactory(),
            );
            self::fail('Expected dispatch cardinality mismatch to fail closed.');
        } catch (RaceProofException $exception) {
            self::assertStringContainsString('exactly one dispatched job', $exception->getMessage());
            self::assertNull($runner->plan);
            self::assertSame([], $queue->jobs);
        }
    }

    public function test_queue_backend_failures_are_redacted_without_a_raw_exception_chain(): void
    {
        $queue = new DispatcherFakeQueue(failPush: true);
        $runner = new DispatcherFakeRunner;
        $dispatcher = $this->dispatcher($queue, $runner);

        try {
            $dispatcher->run(
                participants: 2,
                queueSpec: new QueueSpec('raceproof_testing'),
                jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob(
                    $participantId,
                ),
                planFactory: $this->planFactory(),
            );
            self::fail('Expected the queue backend failure to fail closed.');
        } catch (RaceProofException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringContainsString('token=[REDACTED]', $exception->getMessage());
            self::assertStringNotContainsString('backend-secret', $exception->getMessage());
            self::assertNull($runner->plan);
        }
    }

    public function test_non_clearable_queue_connections_are_rejected_before_dispatch(): void
    {
        $config = $this->app->make(Config::class);
        $config->set('queue.connections.raceproof_testing', ['driver' => 'database']);
        $guard = new QueueConnectionGuard(
            $config,
            new DispatcherFakeQueueFactory($this->createStub(Queue::class)),
            $this->app->make(DatabaseSafety::class),
        );

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('clearable');

        $guard->resolve('raceproof_testing');
    }

    public function test_connection_resolution_failures_do_not_retain_backend_secrets(): void
    {
        $config = $this->app->make(Config::class);
        $config->set('queue.connections.raceproof_testing', ['driver' => 'redis']);
        $guard = new QueueConnectionGuard(
            $config,
            new DispatcherFailingQueueFactory,
            $this->app->make(DatabaseSafety::class),
        );

        try {
            $guard->resolve('raceproof_testing');
            self::fail('Expected the unavailable queue connection to fail closed.');
        } catch (RaceProofException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('connection-secret', $exception->getMessage());
            self::assertStringContainsString('unavailable or misconfigured', $exception->getMessage());
        }
    }

    public function test_database_queue_target_is_safety_checked_before_queue_resolution(): void
    {
        $config = $this->app->make(Config::class);
        $config->set('raceproof.database.reject_in_memory_sqlite', true);
        $config->set('database.connections.unsafe_queue', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $config->set('queue.connections.raceproof_testing', [
            'driver' => 'database',
            'connection' => 'unsafe_queue',
        ]);
        $factory = new DispatcherTrackingQueueFactory(new DispatcherFakeQueue);
        $guard = new QueueConnectionGuard(
            $config,
            $factory,
            $this->app->make(DatabaseSafety::class),
        );

        try {
            $guard->resolve('raceproof_testing');
            self::fail('Expected the unsafe queue database to be rejected.');
        } catch (EnvironmentRejected) {
            self::assertFalse($factory->resolved);
        }
    }

    public function test_malformed_database_queue_connection_is_rejected_before_resolution(): void
    {
        $config = $this->app->make(Config::class);
        $config->set('queue.connections.raceproof_testing', [
            'driver' => 'database',
            'connection' => 'invalid connection',
        ]);
        $factory = new DispatcherTrackingQueueFactory(new DispatcherFakeQueue);
        $guard = new QueueConnectionGuard(
            $config,
            $factory,
            $this->app->make(DatabaseSafety::class),
        );

        try {
            $guard->resolve('raceproof_testing');
            self::fail('Expected the malformed queue database connection to be rejected.');
        } catch (RaceProofException) {
            self::assertFalse($factory->resolved);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function participantCountsOutsideTheLimits(): iterable
    {
        yield 'one' => [1];
        yield 'one hundred and one' => [101];
    }

    #[DataProvider('participantCountsOutsideTheLimits')]
    public function test_participant_counts_outside_2_to_100_are_rejected_before_any_queue_work(int $participants): void
    {
        $queue = new DispatcherFakeQueue;
        $runner = new DispatcherFakeRunner;

        try {
            $this->runRace($this->dispatcher($queue, $runner), $participants);
            self::fail('Expected the participant count to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertSame('Participants must be between 2 and 100.', $exception->getMessage());
            self::assertSame(0, $queue->clearCalls);
            self::assertNull($runner->plan);
        }
    }

    public function test_one_hundred_participants_each_get_one_job_with_empty_payload_data(): void
    {
        $queue = new DispatcherFakeQueue;
        $result = $this->runRace($this->dispatcher($queue, new DispatcherFakeRunner), 100);

        self::assertCount(100, $result->participants);
        self::assertSame(array_fill(0, 100, ''), $queue->pushedData);
        self::assertSame("raceproof:{$result->runId}:p100", $queue->pushedQueues[99]);
    }

    public function test_a_disabled_environment_is_rejected_before_any_queue_work(): void
    {
        $this->app->make(Config::class)->set('raceproof.enabled', false);
        $queue = new DispatcherFakeQueue;

        try {
            $this->runRace($this->dispatcher($queue, new DispatcherFakeRunner, 'redis'));
            self::fail('Expected the disabled environment to be rejected.');
        } catch (EnvironmentRejected) {
            self::assertSame(0, $queue->clearCalls);
        }
    }

    public function test_an_unlisted_application_database_is_rejected_even_for_a_redis_queue(): void
    {
        $config = $this->app->make(Config::class);
        $config->set('raceproof.database.require_allowlist', true);
        $config->set('raceproof.database.allowed_names', ['some_other_database']);
        $queue = new DispatcherFakeQueue;

        try {
            $this->runRace($this->dispatcher($queue, new DispatcherFakeRunner, 'redis'));
            self::fail('Expected the application database to be rejected.');
        } catch (EnvironmentRejected $exception) {
            self::assertStringContainsString('is not in RACEPROOF_ALLOWED_DATABASES', $exception->getMessage());
            self::assertSame(0, $queue->clearCalls);
        }
    }

    public function test_a_plan_without_queue_configuration_fails_with_its_own_message(): void
    {
        $runner = new DispatcherFakeRunner;

        try {
            $this->dispatcher(new DispatcherFakeQueue, $runner)->run(
                participants: 2,
                queueSpec: new QueueSpec('raceproof_testing'),
                jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob($participantId),
                planFactory: static fn (QueueSpec $spec): RacePlan => new RacePlan(
                    runId: str_repeat('a', 32),
                    participants: 2,
                    request: new RequestSpec('POST', '/checkout'),
                ),
            );
            self::fail('Expected a plan without queue configuration to fail.');
        } catch (InvalidRacePlan $exception) {
            self::assertSame('Queue race plan is missing queue configuration.', $exception->getMessage());
            self::assertNull($runner->plan);
        }
    }

    public function test_a_raceproof_failure_without_cleanup_problems_is_rethrown_unchanged(): void
    {
        $failure = new RaceProofException('orchestration failed');

        try {
            $this->runRace($this->dispatcher(new DispatcherFakeQueue, new DispatcherFakeRunner($failure)));
            self::fail('Expected the orchestration failure to be rethrown.');
        } catch (RaceProofException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function test_a_foreign_failure_is_wrapped_and_redacted(): void
    {
        try {
            $this->runRace($this->dispatcher(
                new DispatcherFakeQueue,
                new DispatcherFakeRunner(new RuntimeException('token=runner-secret')),
            ));
            self::fail('Expected the foreign failure to be wrapped.');
        } catch (RaceProofException $exception) {
            self::assertSame('Queue race execution failed: token=[REDACTED]', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function test_exact_messages_name_the_first_cleanup_failure(): void
    {
        try {
            $this->runRace($this->dispatcher(
                new DispatcherFakeQueue(failClearOn: 3),
                new DispatcherFakeRunner(new RaceProofException('token=primary-secret')),
            ));
            self::fail('Expected the combined failure.');
        } catch (RaceProofException $exception) {
            self::assertSame(
                'token=[REDACTED] Queue cleanup also failed: token=[REDACTED] clear #3',
                $exception->getMessage(),
            );
        }

        $runner = new DispatcherFakeRunner;

        try {
            $this->runRace($this->dispatcher(new DispatcherFakeQueue(failClearOn: 3), $runner));
            self::fail('Expected the cleanup failure after success.');
        } catch (RaceExecutionFailed $exception) {
            self::assertStringStartsWith('Run-scoped queue cleanup failed: token=[REDACTED] clear #3
', $exception->getMessage());
            self::assertSame($runner->result, $exception->result);
        }
    }

    public function test_an_execution_failure_keeps_its_result_when_cleanup_also_fails(): void
    {
        $result = new RaceResult(str_repeat('a', 32), 2, []);

        try {
            $this->runRace($this->dispatcher(
                new DispatcherFakeQueue(failClearOn: 3),
                new DispatcherFakeRunner(new RaceExecutionFailed('participants failed', $result)),
            ));
            self::fail('Expected the execution failure.');
        } catch (RaceExecutionFailed $exception) {
            self::assertSame($result, $exception->result);
            // The primary message already carries its own failure report.
            self::assertStringStartsWith('participants failed', $exception->getMessage());
            self::assertStringContainsString(' Queue cleanup also failed: token=[REDACTED] clear #3
', $exception->getMessage());
            self::assertStringNotContainsString('clear #4', $exception->getMessage());
        }
    }

    private function runRace(QueueRaceDispatcher $dispatcher, int $participants = 2): RaceResult
    {
        return $dispatcher->run(
            participants: $participants,
            queueSpec: new QueueSpec('raceproof_testing'),
            jobFactory: static fn (string $participantId): DispatcherQueueJob => new DispatcherQueueJob($participantId),
            planFactory: $this->planFactory($participants),
        );
    }

    private function dispatcher(
        DispatcherFakeQueue $queue,
        DispatcherFakeRunner $runner,
        string $driver = 'database',
    ): QueueRaceDispatcher {
        $config = $this->app->make(Config::class);
        $config->set('queue.default', 'raceproof_testing');
        $config->set('queue.connections.raceproof_testing', ['driver' => $driver]);

        return new QueueRaceDispatcher(
            environment: $this->app->make(EnvironmentGuard::class),
            databaseSafety: $this->app->make(DatabaseSafety::class),
            connections: new QueueConnectionGuard(
                $config,
                new DispatcherFakeQueueFactory($queue),
                $this->app->make(DatabaseSafety::class),
            ),
            jobs: new QueueJobValidator,
            orchestrator: $runner,
            redactor: $this->app->make(SensitiveDataRedactor::class),
        );
    }

    /** @return \Closure(QueueSpec): RacePlan */
    private function planFactory(int $participants = 2): \Closure
    {
        return static fn (QueueSpec $queue): RacePlan => new RacePlan(
            runId: str_repeat('a', 32),
            participants: $participants,
            request: null,
            queue: $queue,
        );
    }
}

final class DispatcherFakeRunner implements RaceRunner
{
    public ?RacePlan $plan = null;

    public ?RaceResult $result = null;

    public function __construct(public readonly ?\Throwable $failure = null) {}

    public function run(RacePlan $plan): RaceResult
    {
        $this->plan = $plan;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $queue = $plan->queue;

        if ($queue === null) {
            throw new RuntimeException('Dispatcher fake received an HTTP plan.');
        }

        $participants = [];

        for ($number = 1; $number <= $plan->participants; $number++) {
            $participantId = 'p'.$number;
            $participants[] = new ParticipantResult(
                runId: $plan->runId,
                participantId: $participantId,
                status: 204,
                startedAtNs: $number,
                finishedAtNs: $number + 1,
                execution: 'queue',
                attempts: 1,
                jobClass: $queue->jobClassFor($participantId),
                queueConnection: $queue->connection,
                queueName: $queue->queueFor($plan->runId, $participantId),
            );
        }

        return $this->result = new RaceResult(
            runId: $plan->runId,
            expectedParticipants: $plan->participants,
            participants: $participants,
        );
    }
}

final class DispatcherFakeQueueFactory implements QueueFactory
{
    public function __construct(private readonly Queue $queue) {}

    public function connection($name = null): Queue
    {
        return $this->queue;
    }
}

final class DispatcherFailingQueueFactory implements QueueFactory
{
    public function connection($name = null): never
    {
        throw new RuntimeException('token=connection-secret');
    }
}

final class DispatcherTrackingQueueFactory implements QueueFactory
{
    public bool $resolved = false;

    public function __construct(private readonly Queue $queue) {}

    public function connection($name = null): Queue
    {
        $this->resolved = true;

        return $this->queue;
    }
}

final class DispatcherFakeQueue implements ClearableQueue, Queue
{
    /** @var array<string, list<mixed>> */
    public array $jobs = [];

    /** @var list<string> */
    public array $pushedQueues = [];

    /** @var list<mixed> */
    public array $pushedData = [];

    public int $clearCalls = 0;

    private string $connectionName = 'raceproof_testing';

    public function __construct(
        private readonly ?int $failClearOn = null,
        private readonly bool $duplicatePush = false,
        private readonly bool $failPush = false,
    ) {}

    public function size($queue = null): int
    {
        return count($this->jobs[(string) $queue] ?? []);
    }

    public function pendingSize($queue = null): int
    {
        return $this->size($queue);
    }

    public function delayedSize($queue = null): int
    {
        return 0;
    }

    public function reservedSize($queue = null): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null): ?int
    {
        return null;
    }

    public function push($job, $data = '', $queue = null): int
    {
        if ($this->failPush) {
            throw new RuntimeException('token=backend-secret');
        }

        $queue = (string) $queue;
        $this->pushedQueues[] = $queue;
        $this->pushedData[] = $data;
        $this->jobs[$queue][] = $job;

        if ($this->duplicatePush) {
            $this->jobs[$queue][] = $job;
        }

        return $this->size($queue);
    }

    public function pushOn($queue, $job, $data = ''): int
    {
        return $this->push($job, $data, $queue);
    }

    public function pushRaw($payload, $queue = null, array $options = []): int
    {
        return $this->push($payload, '', $queue);
    }

    public function later($delay, $job, $data = '', $queue = null): int
    {
        return $this->push($job, $data, $queue);
    }

    public function laterOn($queue, $delay, $job, $data = ''): int
    {
        return $this->later($delay, $job, $data, $queue);
    }

    public function bulk($jobs, $data = '', $queue = null): void
    {
        foreach ($jobs as $job) {
            $this->push($job, $data, $queue);
        }
    }

    public function pop($queue = null): mixed
    {
        $queue = (string) $queue;
        $jobs = $this->jobs[$queue] ?? [];
        $job = array_shift($jobs);
        $this->jobs[$queue] = $jobs;

        return $job;
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    public function setConnectionName($name): static
    {
        $this->connectionName = (string) $name;

        return $this;
    }

    public function clear($queue): int
    {
        $this->clearCalls++;

        if ($this->failClearOn !== null && $this->clearCalls >= $this->failClearOn) {
            throw new RuntimeException("token=cleanup-secret clear #{$this->clearCalls}");
        }

        $count = $this->size($queue);
        unset($this->jobs[(string) $queue]);

        return $count;
    }
}

final class DispatcherQueueJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $participantId) {}

    public function handle(): void {}
}
