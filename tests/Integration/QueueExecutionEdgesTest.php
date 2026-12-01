<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Data\ParticipantContext;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\QueueSpec;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Queue\QueueConnectionGuard;
use RaceProof\Laravel\Queue\QueueJobExecutor;
use RaceProof\Laravel\Results\RaceTimeline;

final class QueueExecutionEdgesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('queue.default', 'raceproof_testing');
        $this->app['config']->set('queue.connections.raceproof_testing', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 30,
            'after_commit' => false,
        ]);
        $this->app['config']->set('queue.failed.driver', 'null');

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public function test_it_prepares_and_executes_one_native_queue_job(): void
    {
        $plan = $this->plan(QueueEdgeSuccessJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeSuccessJob, '', $queueName);
        $executor = $this->app->make(QueueJobExecutor::class);
        $context = new ParticipantContext($plan->runId, 'p1');

        $executor->prepare($plan, $context);
        $result = $executor->execute($plan, $context);

        self::assertTrue($result->successful());
        self::assertSame('queue', $result->execution);
        self::assertSame(1, $result->attempts);
        self::assertSame(0, $queue->size($queueName));
        self::assertSame(1, count($store->timeline($plan->runId)->ofType('queue.job_reserved')));
        $store->cleanup($plan->runId);
    }

    public function test_default_connection_token_resolves_to_the_laravel_queue_default(): void
    {
        $guard = $this->app->make(QueueConnectionGuard::class);

        self::assertSame('raceproof_testing', $guard->name('default'));
        self::assertSame($guard->resolve('raceproof_testing'), $guard->resolve('default'));

        try {
            $guard->name('invalid connection');
            self::fail('Expected the malformed queue connection name to be rejected.');
        } catch (InvalidRacePlan) {
            self::addToAssertionCount(1);
        }
    }

    public function test_missing_queue_job_fails_during_preparation(): void
    {
        $plan = $this->plan(QueueEdgeSuccessJob::class, spawnTimeoutMs: 5);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);

        try {
            $this->app->make(QueueJobExecutor::class)->prepare(
                $plan,
                new ParticipantContext($plan->runId, 'p1'),
            );
            self::fail('Expected a missing queue job to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertStringContainsString('No queued job', $exception->getMessage());
            $timeout = $this->reservationTimeout($store->timeline($plan->runId));
            self::assertGreaterThanOrEqual(1, $timeout['polls']);
            self::assertSame(
                ['attempts' => 0, 'pop_failures' => 0, 'last_pop_failure' => null, 'queue_jobs' => 0, 'pending_jobs' => 0, 'delayed_jobs' => 0, 'reserved_jobs' => 0],
                array_diff_key($timeout, ['polls' => true]),
            );
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    public function test_failing_reservations_are_counted_and_redacted_in_the_timeout_evidence(): void
    {
        $plan = $this->plan(QueueEdgeSuccessJob::class, spawnTimeoutMs: 5);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        Schema::drop('jobs');

        try {
            $this->app->make(QueueJobExecutor::class)->prepare($plan, new ParticipantContext($plan->runId, 'p1'));
            self::fail('Expected the failing reservation to be rethrown.');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('no such table', $exception->getMessage());
            $timeout = $this->reservationTimeout($store->timeline($plan->runId));
            self::assertSame($timeout['polls'], $timeout['pop_failures']);
            self::assertIsString($timeout['last_pop_failure']);
            self::assertStringContainsString('no such table', $timeout['last_pop_failure']);
            self::assertSame(
                [null, null, null, null],
                [$timeout['queue_jobs'], $timeout['pending_jobs'], $timeout['delayed_jobs'], $timeout['reserved_jobs']],
            );
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    public function test_worker_rejects_an_unexpected_job_class_without_executing_it(): void
    {
        $plan = $this->plan(QueueEdgeSuccessJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeUnexpectedJob, '', $queueName);

        try {
            $this->app->make(QueueJobExecutor::class)->prepare(
                $plan,
                new ParticipantContext($plan->runId, 'p1'),
            );
            self::fail('Expected the unexpected queue job to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertStringContainsString('unexpected job class', $exception->getMessage());
            self::assertSame(0, $queue->size($queueName));
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    public function test_worker_rejects_job_owned_retry_policy_even_if_parent_validation_is_bypassed(): void
    {
        $plan = $this->plan(QueueEdgeOwnedPolicyJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeOwnedPolicyJob, '', $queueName);

        try {
            $this->app->make(QueueJobExecutor::class)->prepare(
                $plan,
                new ParticipantContext($plan->runId, 'p1'),
            );
            self::fail('Expected the job-owned retry policy to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertStringContainsString('job-owned retry policy', $exception->getMessage());
            self::assertSame(0, $queue->size($queueName));
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    public function test_worker_rejects_delete_on_missing_policy_if_parent_validation_is_bypassed(): void
    {
        $plan = $this->plan(QueueEdgeDeleteMissingModelsJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeDeleteMissingModelsJob, '', $queueName);

        try {
            $this->app->make(QueueJobExecutor::class)->prepare(
                $plan,
                new ParticipantContext($plan->runId, 'p1'),
            );
            self::fail('Expected the job-owned policy to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertStringContainsString('job-owned retry policy', $exception->getMessage());
            self::assertSame(0, $queue->size($queueName));
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    public function test_worker_rejects_a_delete_on_missing_attribute_if_parent_validation_is_bypassed(): void
    {
        $this->assertWorkerRejectsJobOwnedPolicy(QueueEdgeDeleteMissingModelsAttributeJob::class, false);
    }

    /**
     * Laravel 12 payloads carry no deleteWhenMissingModels key; its queue handler
     * reads the job class instead, so the worker must do the same.
     *
     * @param  class-string<ShouldQueue>  $jobClass
     */
    #[DataProvider('deleteOnMissingJobs')]
    public function test_worker_reads_the_delete_on_missing_policy_from_the_class_when_the_payload_omits_it(
        string $jobClass,
    ): void {
        $this->assertWorkerRejectsJobOwnedPolicy($jobClass, true);
    }

    /** @return array<string, array{class-string<ShouldQueue>}> */
    public static function deleteOnMissingJobs(): array
    {
        return [
            'property' => [QueueEdgeDeleteMissingModelsJob::class],
            'attribute' => [QueueEdgeDeleteMissingModelsAttributeJob::class],
        ];
    }

    public function test_a_payload_without_the_delete_on_missing_key_still_runs_an_ordinary_job(): void
    {
        $plan = $this->plan(QueueEdgeSuccessJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $this->pushWithoutDeleteOnMissingKey(new QueueEdgeSuccessJob, $queueName);
        $executor = $this->app->make(QueueJobExecutor::class);
        $context = new ParticipantContext($plan->runId, 'p1');

        $executor->prepare($plan, $context);
        $result = $executor->execute($plan, $context);

        self::assertTrue($result->successful());
        self::assertSame(0, $this->queue()->size($queueName));
        $store->cleanup($plan->runId);
    }

    public function test_a_job_that_fails_itself_cannot_be_reported_as_successful(): void
    {
        $plan = $this->plan(QueueEdgeSelfFailJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeSelfFailJob, '', $queueName);
        $executor = $this->app->make(QueueJobExecutor::class);
        $context = new ParticipantContext($plan->runId, 'p1');

        $executor->prepare($plan, $context);
        $result = $executor->execute($plan, $context);

        self::assertFalse($result->successful());
        self::assertSame(1, $result->attempts);
        self::assertStringContainsString('must not fail themselves', (string) $result->workerError);
        $store->cleanup($plan->runId);
    }

    public function test_a_job_that_releases_itself_cannot_escape_the_bounded_retry_policy(): void
    {
        $plan = $this->plan(QueueEdgeSelfReleaseJob::class);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queue = $this->queue();
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $queue->push(new QueueEdgeSelfReleaseJob, '', $queueName);
        $executor = $this->app->make(QueueJobExecutor::class);
        $context = new ParticipantContext($plan->runId, 'p1');

        $executor->prepare($plan, $context);
        $result = $executor->execute($plan, $context);

        self::assertFalse($result->successful());
        self::assertSame(1, $result->attempts);
        self::assertStringContainsString('must not release themselves', (string) $result->workerError);
        $store->cleanup($plan->runId);
    }

    /** @param class-string $jobClass */
    /** @return array<string, array{class-string<ShouldQueue>}> */
    public static function payloadPolicyJobs(): array
    {
        return [
            'backoff' => [QueueEdgeBackoffPolicyJob::class],
            'fail on timeout' => [QueueEdgeFailOnTimeoutPolicyJob::class],
        ];
    }

    /**
     * These policies reach the worker only through the payload, so the worker
     * check is the last line of defence when parent validation is bypassed.
     *
     * @param  class-string<ShouldQueue>  $jobClass
     */
    #[DataProvider('payloadPolicyJobs')]
    public function test_worker_rejects_payload_policies_if_parent_validation_is_bypassed(string $jobClass): void
    {
        $this->assertWorkerRejectsJobOwnedPolicy($jobClass, false);
    }

    public function test_a_retried_participant_records_its_complete_bounded_evidence(): void
    {
        QueueEdgeFailsOnceJob::$attempts = 0;
        $plan = $this->retryPlan(QueueEdgeFailsOnceJob::class, maxAttempts: 2, backoffSeconds: 0);
        [$store, $queueName, $result] = $this->runParticipant($plan, new QueueEdgeFailsOnceJob);
        $events = $store->timeline($plan->runId);

        self::assertTrue($result->successful());
        self::assertSame(
            [204, 2, null, null, null, QueueEdgeFailsOnceJob::class, 'raceproof_testing', $queueName],
            [
                $result->status,
                $result->attempts,
                $result->exceptionClass,
                $result->exceptionMessage,
                $result->workerError,
                $result->jobClass,
                $result->queueConnection,
                $result->queueName,
            ],
        );
        self::assertSame([[
            'connection' => 'raceproof_testing',
            'queue' => $queueName,
            'job_class' => QueueEdgeFailsOnceJob::class,
        ]], $this->eventData($events, 'queue.job_reserved'));
        self::assertSame([[
            'connection' => 'raceproof_testing',
            'queue' => $queueName,
            'job_class' => QueueEdgeFailsOnceJob::class,
            'max_attempts' => 2,
            'backoff_seconds' => 0,
        ]], $this->eventData($events, 'queue.participant_started'));
        self::assertSame([
            ['attempt' => 1, 'job_class' => QueueEdgeFailsOnceJob::class],
            ['attempt' => 2, 'job_class' => QueueEdgeFailsOnceJob::class],
        ], $this->eventData($events, 'queue.attempt_started'));
        self::assertSame([[
            'attempt' => 1,
            'exception_class' => \RuntimeException::class,
            'message' => 'token=[REDACTED]',
            'released' => true,
            'failed' => false,
        ]], $this->eventData($events, 'queue.attempt_failed'));
        self::assertSame([['attempt' => 2]], $this->eventData($events, 'queue.attempt_completed'));
        self::assertSame([['outcome' => 'success', 'attempts' => 2]], $this->eventData($events, 'queue.participant_completed'));
        $store->cleanup($plan->runId);
    }

    public function test_exhausted_attempts_report_the_redacted_application_exception(): void
    {
        $plan = $this->retryPlan(QueueEdgeAlwaysFailsJob::class, maxAttempts: 2, backoffSeconds: 0);
        [$store, $queueName, $result] = $this->runParticipant($plan, new QueueEdgeAlwaysFailsJob);
        $events = $store->timeline($plan->runId);

        self::assertFalse($result->successful());
        self::assertSame(
            [null, 2, \RuntimeException::class, 'token=[REDACTED]', null],
            [$result->status, $result->attempts, $result->exceptionClass, $result->exceptionMessage, $result->workerError],
        );
        self::assertSame(
            [[false, true]],
            array_map(
                static fn (array $data): array => [$data['released'], $data['failed']],
                array_slice($this->eventData($events, 'queue.attempt_failed'), 1),
            ),
        );
        self::assertSame([], $this->eventData($events, 'queue.attempt_completed'));
        self::assertSame(
            [['outcome' => 'application_exception', 'attempts' => 2]],
            $this->eventData($events, 'queue.participant_completed'),
        );
        self::assertSame(0, $this->queue()->size($queueName));
        $store->cleanup($plan->runId);
    }

    public function test_a_backoff_longer_than_the_run_deadline_is_a_worker_error_not_an_application_exception(): void
    {
        QueueEdgeFailsOnceJob::$attempts = 0;
        $plan = $this->retryPlan(QueueEdgeFailsOnceJob::class, maxAttempts: 2, backoffSeconds: 5, runTimeoutMs: 300);
        [$store, , $result] = $this->runParticipant($plan, new QueueEdgeFailsOnceJob);

        self::assertSame(
            [null, 1, null, null, 'A released queue job did not become available before the run deadline.'],
            [$result->status, $result->attempts, $result->exceptionClass, $result->exceptionMessage, $result->workerError],
        );
        self::assertSame(
            [['outcome' => 'worker_error', 'attempts' => 1]],
            $this->eventData($store->timeline($plan->runId), 'queue.participant_completed'),
        );
        self::assertSame(
            ['attempts' => 1, 'pop_failures' => 0, 'last_pop_failure' => null, 'queue_jobs' => 1, 'pending_jobs' => 0, 'delayed_jobs' => 1, 'reserved_jobs' => 0],
            array_diff_key($this->reservationTimeout($store->timeline($plan->runId)), ['polls' => true]),
        );
        $store->cleanup($plan->runId);
    }

    public function test_a_self_released_job_is_a_worker_error_without_exception_details(): void
    {
        $plan = $this->retryPlan(QueueEdgeSelfReleaseJob::class, maxAttempts: 2, backoffSeconds: 0);
        [$store, , $result] = $this->runParticipant($plan, new QueueEdgeSelfReleaseJob);

        self::assertSame(
            [null, 1, null, null, 'Queue jobs must not release themselves during a queue race.'],
            [$result->status, $result->attempts, $result->exceptionClass, $result->exceptionMessage, $result->workerError],
        );
        self::assertSame(
            [['outcome' => 'worker_error', 'attempts' => 1]],
            $this->eventData($store->timeline($plan->runId), 'queue.participant_completed'),
        );
        $store->cleanup($plan->runId);
    }

    /**
     * @param  class-string<ShouldQueue>  $jobClass
     */
    private function retryPlan(string $jobClass, int $maxAttempts, int $backoffSeconds, int $runTimeoutMs = 15_000): RacePlan
    {
        return new RacePlan(
            runId: bin2hex(random_bytes(16)),
            participants: 2,
            request: null,
            spawnTimeoutMs: 1_000,
            runTimeoutMs: $runTimeoutMs,
            pollIntervalMs: 1,
            queue: new QueueSpec(
                connection: 'raceproof_testing',
                maxAttempts: $maxAttempts,
                backoffSeconds: $backoffSeconds,
                jobClasses: ['p1' => $jobClass, 'p2' => $jobClass],
            ),
        );
    }

    /** @return array{CoordinatorStore, string, ParticipantResult} */
    private function runParticipant(RacePlan $plan, object $job): array
    {
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);
        $this->queue()->push($job, '', $queueName);
        $executor = $this->app->make(QueueJobExecutor::class);
        $context = new ParticipantContext($plan->runId, 'p1');
        $executor->prepare($plan, $context);

        return [$store, $queueName, $executor->execute($plan, $context)];
    }

    /** @return array<string, mixed> */
    private function reservationTimeout(RaceTimeline $timeline): array
    {
        $events = $this->eventData($timeline, 'queue.reservation_timed_out');
        self::assertCount(1, $events);

        return $events[0];
    }

    /** @return list<array<string, mixed>> */
    private function eventData(RaceTimeline $timeline, string $type): array
    {
        return array_map(static fn ($event): array => $event->data, $timeline->ofType($type));
    }

    private function plan(string $jobClass, int $spawnTimeoutMs = 100): RacePlan
    {
        return new RacePlan(
            runId: bin2hex(random_bytes(16)),
            participants: 2,
            request: null,
            spawnTimeoutMs: $spawnTimeoutMs,
            pollIntervalMs: 1,
            queue: new QueueSpec(
                connection: 'raceproof_testing',
                jobClasses: [
                    'p1' => $jobClass,
                    'p2' => $jobClass,
                ],
            ),
        );
    }

    private function queue(): Queue
    {
        return $this->app->make(QueueFactory::class)->connection('raceproof_testing');
    }

    /** @param class-string<ShouldQueue> $jobClass */
    private function assertWorkerRejectsJobOwnedPolicy(string $jobClass, bool $withoutPayloadKey): void
    {
        $plan = $this->plan($jobClass);
        $store = $this->app->make(CoordinatorStore::class);
        $store->createRun($plan);
        $queueName = $plan->queue?->queueFor($plan->runId, 'p1');
        self::assertNotNull($queueName);

        if ($withoutPayloadKey) {
            $this->pushWithoutDeleteOnMissingKey(new $jobClass, $queueName);
        } else {
            $this->queue()->push(new $jobClass, '', $queueName);
        }

        try {
            $this->app->make(QueueJobExecutor::class)->prepare(
                $plan,
                new ParticipantContext($plan->runId, 'p1'),
            );
            self::fail('Expected the job-owned policy to be rejected.');
        } catch (InvalidRacePlan $exception) {
            self::assertStringContainsString('job-owned retry policy', $exception->getMessage());
            self::assertSame(0, $this->queue()->size($queueName));
        } finally {
            $store->cleanup($plan->runId);
        }
    }

    /** Stores the job with the payload shape Laravel 12 produces. */
    private function pushWithoutDeleteOnMissingKey(object $job, string $queueName): void
    {
        $this->queue()->push($job, '', $queueName);
        $row = DB::connection('testing')->table('jobs')->where('queue', $queueName)->sole();
        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        unset($payload['deleteWhenMissingModels']);
        DB::connection('testing')->table('jobs')->where('id', $row->id)->update([
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }
}

final class QueueEdgeSuccessJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

final class QueueEdgeUnexpectedJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new \RuntimeException('This unexpected job must not execute.');
    }
}

final class QueueEdgeOwnedPolicyJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function handle(): void {}
}

final class QueueEdgeDeleteMissingModelsJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function handle(): void {}
}

#[DeleteWhenMissingModels]
final class QueueEdgeDeleteMissingModelsAttributeJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

final class QueueEdgeSelfFailJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        $this->fail(new \RuntimeException('Expected self-failed job.'));
    }
}

final class QueueEdgeSelfReleaseJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        $this->release();
    }
}

final class QueueEdgeFailsOnceJob implements ShouldQueue
{
    use Queueable;

    public static int $attempts = 0;

    public function handle(): void
    {
        if (++self::$attempts === 1) {
            throw new \RuntimeException('token=first-attempt-secret');
        }
    }
}

final class QueueEdgeAlwaysFailsJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new \RuntimeException('token=every-attempt-secret');
    }
}

final class QueueEdgeBackoffPolicyJob implements ShouldQueue
{
    use Queueable;

    public int $backoff = 3;

    public function handle(): void {}
}

final class QueueEdgeFailOnTimeoutPolicyJob implements ShouldQueue
{
    use Queueable;

    public bool $failOnTimeout = true;

    public function handle(): void {}
}
