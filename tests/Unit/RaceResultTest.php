<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;
use RaceProof\Laravel\Results\RaceResult;

final class RaceResultTest extends TestCase
{
    public function test_it_aggregates_and_asserts_participant_results(): void
    {
        $runId = str_repeat('a', 32);
        $result = new RaceResult($runId, 2, [
            new ParticipantResult($runId, 'p1', 201, 1_000_000, 2_000_000),
            new ParticipantResult($runId, 'p2', 409, 2_000_000, 4_000_000),
        ]);

        $result
            ->assertAllFinished()
            ->assertNoWorkerFailures()
            ->assertNoServerErrors()
            ->assertStatusCount(201, 1)
            ->assertStatusCount(409, 1)
            ->assertExactlySuccessful(1)
            ->assertStartSpreadBelow(2)
            ->assertNoTimeouts()
            ->assertInvariant(fn (): bool => true, 'must hold');

        self::assertSame([201 => 1, 409 => 1], $result->statuses());
        self::assertSame(1.0, $result->startSpreadMs());
        self::assertSame(3.0, $result->durationMs());
    }

    public function test_it_throws_a_clear_assertion_failure(): void
    {
        $this->expectException(RaceAssertionFailed::class);
        $this->expectExceptionMessage('Expected status 201 1 time(s); observed 0.');

        (new RaceResult(str_repeat('b', 32), 2, []))->assertStatusCount(201, 1);
    }

    public function test_each_passing_race_assertion_counts_once_for_the_test_runner(): void
    {
        $runId = str_repeat('c', 32);
        $result = new RaceResult($runId, 1, [
            new ParticipantResult($runId, 'p1', 201, 1_000_000, 2_000_000),
        ]);
        $before = Assert::getCount();

        $result
            ->assertAllFinished()
            ->assertStatusCount(201, 1)
            ->assertInvariant(fn (): bool => true, 'must hold');

        self::assertSame($before + 3, Assert::getCount());
    }

    public function test_a_failed_race_assertion_is_counted_and_keeps_its_own_failure(): void
    {
        $before = Assert::getCount();

        try {
            (new RaceResult(str_repeat('d', 32), 2, []))->assertStatusCount(201, 1);
        } catch (RaceAssertionFailed $failure) {
            self::assertSame($before + 1, Assert::getCount());
            self::assertStringContainsString('Expected status 201 1 time(s); observed 0.', $failure->getMessage());
            self::assertStringContainsString('Participants: 0/2 finished', $failure->getMessage());

            return;
        }

        self::fail('A failed race assertion must throw RaceAssertionFailed.');
    }
}
