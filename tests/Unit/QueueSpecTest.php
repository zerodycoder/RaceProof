<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\ParticipantSpec;
use RaceProof\Laravel\Data\QueueSpec;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Exceptions\RaceProofException;

final class QueueSpecTest extends TestCase
{
    public function test_it_round_trips_a_bounded_participant_queue_manifest(): void
    {
        $spec = new QueueSpec(
            connection: 'raceproof-redis',
            maxAttempts: 3,
            backoffSeconds: 2,
            jobClasses: [
                'p1' => QueueSpecFirstJob::class,
                'p2' => QueueSpecSecondJob::class,
            ],
        );
        $plan = new RacePlan(
            runId: str_repeat('a', 32),
            participants: 2,
            request: null,
            queue: $spec,
        );

        self::assertEquals($plan, RacePlan::fromArray(json_decode(
            json_encode($plan, JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )));
        self::assertSame('raceproof:'.str_repeat('a', 32).':p2', $spec->queueFor($plan->runId, 'p2'));
        self::assertSame(QueueSpecFirstJob::class, $spec->jobClassFor('p1'));
        self::assertSame('raceproof_database', $spec->withConnection('raceproof_database')->connection);
    }

    public function test_a_plan_requires_exactly_one_complete_workload(): void
    {
        $request = new RequestSpec('POST', '/checkout');
        $queue = new QueueSpec('database', jobClasses: [
            'p1' => QueueSpecFirstJob::class,
            'p2' => QueueSpecSecondJob::class,
        ]);

        foreach ([
            static fn () => new RacePlan(str_repeat('a', 32), 2, null),
            static fn () => new RacePlan(str_repeat('a', 32), 2, $request, queue: $queue),
            static fn () => new RacePlan(
                str_repeat('a', 32),
                2,
                null,
                participantSpecs: ['p1' => new ParticipantSpec(payload: ['unsafe' => true])],
                queue: $queue,
            ),
            static fn () => new RacePlan(
                str_repeat('a', 32),
                2,
                null,
                participantSpecs: ['p1' => new ParticipantSpec(method: 'GET', uri: '/checkout')],
                queue: $queue,
            ),
            static fn () => new RacePlan(
                str_repeat('a', 32),
                3,
                null,
                queue: $queue,
            ),
        ] as $invalidPlan) {
            try {
                $invalidPlan();
                self::fail('Expected the invalid queue plan to be rejected.');
            } catch (InvalidRacePlan) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_queue_participant_results_require_exact_bounded_metadata(): void
    {
        $runId = str_repeat('a', 32);
        $valid = new ParticipantResult(
            runId: $runId,
            participantId: 'p1',
            status: 204,
            startedAtNs: 1,
            finishedAtNs: 2,
            execution: 'queue',
            attempts: 2,
            jobClass: QueueSpecFirstJob::class,
            queueConnection: 'raceproof_database',
            queueName: "raceproof:{$runId}:p1",
        );

        self::assertSame($valid->jsonSerialize(), ParticipantResult::fromArray($valid->jsonSerialize())->jsonSerialize());

        foreach ([
            ['attempts' => 6],
            ['jobClass' => 'App\\Jobs\\Job payload=secret'],
            ['queueConnection' => 'invalid connection'],
            ['queueName' => "raceproof:{$runId}:p2"],
        ] as $override) {
            try {
                new ParticipantResult(
                    runId: $runId,
                    participantId: 'p1',
                    status: 204,
                    startedAtNs: 1,
                    finishedAtNs: 2,
                    execution: 'queue',
                    attempts: $override['attempts'] ?? 1,
                    jobClass: $override['jobClass'] ?? QueueSpecFirstJob::class,
                    queueConnection: $override['queueConnection'] ?? 'raceproof_database',
                    queueName: $override['queueName'] ?? "raceproof:{$runId}:p1",
                );
                self::fail('Expected invalid queue participant metadata to be rejected.');
            } catch (RaceProofException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_inclusive_limits_are_accepted(): void
    {
        $longClass = 'A'.str_repeat('b', 254);

        foreach ([
            new QueueSpec(str_repeat('c', 64), 1, 0, ['p1' => $longClass]),
            new QueueSpec('database', 5, 60),
        ] as $spec) {
            $json = json_encode($spec, JSON_THROW_ON_ERROR);

            self::assertSame($json, json_encode(
                QueueSpec::fromArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR)),
                JSON_THROW_ON_ERROR,
            ));
        }

        self::assertSame($longClass, (new QueueSpec('database', jobClasses: ['p1' => $longClass]))->jobClassFor('p1'));
    }

    public function test_copies_keep_every_other_setting(): void
    {
        $spec = new QueueSpec('redis', 4, 7, ['p1' => QueueSpecFirstJob::class]);

        $connection = $spec->withConnection('database');
        $jobs = $spec->withJobClasses(['p1' => QueueSpecSecondJob::class]);

        self::assertSame(['database', 4, 7, ['p1' => QueueSpecFirstJob::class]], [
            $connection->connection,
            $connection->maxAttempts,
            $connection->backoffSeconds,
            $connection->jobClasses,
        ]);
        self::assertSame(['redis', 4, 7, ['p1' => QueueSpecSecondJob::class]], [
            $jobs->connection,
            $jobs->maxAttempts,
            $jobs->backoffSeconds,
            $jobs->jobClasses,
        ]);
    }

    /** @return iterable<string, array{callable(): mixed, string}> */
    public static function rejectionsWithTheirOwnMessage(): iterable
    {
        yield 'empty job class' => [static fn () => new QueueSpec('database', jobClasses: ['p1' => '']), 'The queue job class is invalid.'];
        yield 'job class of 256 bytes' => [static fn () => new QueueSpec('database', jobClasses: ['p1' => 'A'.str_repeat('b', 255)]), 'The queue job class is invalid.'];
        yield 'integer participant key' => [static fn () => new QueueSpec('database', jobClasses: [1 => QueueSpecFirstJob::class]), 'Queue jobs must map participant IDs to job classes.'];
        yield 'job count differs from participants' => [
            static fn () => (new QueueSpec('database', jobClasses: ['p1' => QueueSpecFirstJob::class]))->validateParticipants(2),
            'Queue races require exactly one job class per participant.',
        ];
        yield 'last generated participant missing' => [
            static fn () => (new QueueSpec('database', jobClasses: [
                'p1' => QueueSpecFirstJob::class,
                'p3' => QueueSpecSecondJob::class,
            ]))->validateParticipants(2),
            'Queue races require a job class for every generated participant.',
        ];
        yield 'first generated participant missing' => [
            static fn () => (new QueueSpec('database', jobClasses: [
                'p2' => QueueSpecFirstJob::class,
                'p3' => QueueSpecSecondJob::class,
            ]))->validateParticipants(2),
            'Queue races require a job class for every generated participant.',
        ];
        yield 'participant without a job' => [
            static fn () => (new QueueSpec('database', jobClasses: ['p1' => QueueSpecFirstJob::class]))->jobClassFor('p2'),
            'Queue participant [p2] has no job class.',
        ];
        yield 'uppercase run id' => [
            static fn () => (new QueueSpec('database'))->queueFor(str_repeat('A', 32), 'p1'),
            'Run ID must be a 32 character lowercase hex value.',
        ];
        yield 'malformed participant for a job' => [
            static fn () => (new QueueSpec('database', jobClasses: ['p1' => QueueSpecFirstJob::class]))->jobClassFor('participant-1'),
            'Invalid participant ID [participant-1]',
        ];
        yield 'malformed participant for a queue' => [
            static fn () => (new QueueSpec('database'))->queueFor(str_repeat('a', 32), 'participant-1'),
            'Invalid participant ID [participant-1]',
        ];
    }

    public function test_from_array_defaults_to_one_attempt_without_backoff(): void
    {
        $spec = QueueSpec::fromArray(['connection' => 'database', 'job_classes' => []]);

        self::assertSame([1, 0], [$spec->maxAttempts, $spec->backoffSeconds]);
        self::assertStringContainsString('"job_classes":{}', json_encode($spec, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('rejectionsWithTheirOwnMessage')]
    public function test_each_rejection_uses_its_own_check(callable $operation, string $message): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage($message);

        $operation();
    }

    public function test_every_generated_participant_with_a_job_is_valid(): void
    {
        $spec = new QueueSpec('database', jobClasses: [
            'p1' => QueueSpecFirstJob::class,
            'p2' => QueueSpecSecondJob::class,
            'p3' => QueueSpecFirstJob::class,
        ]);

        $spec->validateParticipants(3);

        self::assertSame(QueueSpecFirstJob::class, $spec->jobClassFor('p3'));
    }

    #[DataProvider('invalidSpecs')]
    public function test_it_rejects_unbounded_or_malformed_queue_specs(callable $factory): void
    {
        $this->expectException(InvalidRacePlan::class);

        $factory();
    }

    /** @return iterable<string, array{callable(): QueueSpec}> */
    public static function invalidSpecs(): iterable
    {
        yield 'connection' => [static fn () => new QueueSpec('bad connection')];
        yield 'attempt lower bound' => [static fn () => new QueueSpec('database', 0)];
        yield 'attempt upper bound' => [static fn () => new QueueSpec('database', 6)];
        yield 'backoff lower bound' => [static fn () => new QueueSpec('database', 1, -1)];
        yield 'backoff upper bound' => [static fn () => new QueueSpec('database', 1, 61)];
        yield 'participant key' => [static fn () => new QueueSpec(
            'database',
            jobClasses: ['participant-1' => QueueSpecFirstJob::class],
        )];
        yield 'job class' => [static fn () => new QueueSpec(
            'database',
            jobClasses: ['p1' => 'not a class name!'],
        )];
    }
}

final class QueueSpecFirstJob {}

final class QueueSpecSecondJob {}
