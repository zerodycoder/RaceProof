<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Results\RaceResult;
use RaceProof\Laravel\Results\RaceTimeline;

final class WriteHoldPlanTest extends TestCase
{
    public function test_the_plan_round_trips_the_write_hold_wait_through_json(): void
    {
        $plan = $this->plan(writeHoldWaitMs: 250);
        $decoded = json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(250, $decoded['write_hold_wait_ms']);
        self::assertEquals($plan, RacePlan::fromArray($decoded));

        unset($decoded['write_hold_wait_ms']);
        self::assertNull(RacePlan::fromArray($decoded)->writeHoldWaitMs);

        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('Field [write_hold_wait_ms] must be an integer or null.');

        RacePlan::fromArray(['write_hold_wait_ms' => '250'] + $decoded);
    }

    public function test_the_wait_must_be_at_least_10_ms_and_shorter_than_the_run_timeout(): void
    {
        self::assertSame(10, $this->plan(writeHoldWaitMs: 10)->writeHoldWaitMs);
        self::assertSame(14_999, $this->plan(writeHoldWaitMs: 14_999)->writeHoldWaitMs);

        foreach ([9, 15_000] as $waitMs) {
            try {
                $this->plan(writeHoldWaitMs: $waitMs);
                self::fail("A {$waitMs} ms wait was accepted.");
            } catch (InvalidRacePlan $exception) {
                self::assertSame(
                    'The write hold wait must be at least 10 ms and shorter than the 15000 ms run timeout.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function test_registered_checkpoints_cannot_use_the_write_hold_prefix_while_holding_writes(): void
    {
        self::assertSame(['write.audit'], $this->plan(checkpoints: ['write.audit'])->checkpoints);
        self::assertSame(['writer'], $this->plan(checkpoints: ['writer'], writeHoldWaitMs: 100)->checkpoints);

        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage(
            'Checkpoint [write.audit] starts with [write.], which holdBeforeWrites() uses for its holds.',
        );

        $this->plan(checkpoints: ['write.audit'], writeHoldWaitMs: 100);
    }

    public function test_write_hold_names_are_valid_checkpoint_names(): void
    {
        self::assertSame('write.products.1', RacePlan::writeHoldName('products', 1));
        self::assertSame('write.order-lines.12', RacePlan::writeHoldName('order$lines', 12));
        self::assertSame('write.'.str_repeat('t', 100).'.3', RacePlan::writeHoldName(str_repeat('t', 300), 3));
        self::assertMatchesRegularExpression(
            '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/',
            RacePlan::writeHoldName(str_repeat('t', 300), 999_999),
        );
    }

    public function test_only_a_plan_that_holds_writes_has_write_holds(): void
    {
        self::assertTrue($this->plan(writeHoldWaitMs: 100)->isWriteHold('write.products.1'));
        self::assertFalse($this->plan(writeHoldWaitMs: 100)->isWriteHold('stock-write'));
        self::assertFalse($this->plan()->isWriteHold('write.products.1'));
    }

    public function test_the_report_says_when_a_hold_ended_after_its_wait_or_nothing_was_held(): void
    {
        $runId = str_repeat('a', 32);
        $created = TimelineEvent::make($runId, 'run.created', data: ['participants' => 2, 'write_hold_wait_ms' => 1000]);
        $held = $this->raceResult($runId, [
            $created,
            TimelineEvent::make($runId, 'checkpoint.reached', 'p1', 'write.products.1'),
            TimelineEvent::make($runId, 'checkpoint.released', checkpoint: 'write.products.1', data: ['reason' => 'wait_ended']),
            TimelineEvent::make($runId, 'checkpoint.reached', 'p1', 'write.orders.1'),
            TimelineEvent::make($runId, 'checkpoint.reached', 'p2', 'write.orders.1'),
            TimelineEvent::make($runId, 'checkpoint.released', checkpoint: 'write.orders.1', data: ['reason' => 'all_reached']),
        ]);

        self::assertStringContainsString(
            'Coordination: ready 0/2; write.products.1 1/2 released when no other participant came; '
            .'write.orders.1 2/2 released.',
            $held->failureReport(),
        );

        self::assertStringContainsString(
            'Coordination: ready 0/2; no write to a table read before was held.',
            $this->raceResult($runId, [$created])->failureReport(),
        );
        self::assertStringContainsString(
            'Coordination: ready 0/2.',
            $this->raceResult($runId, [TimelineEvent::make($runId, 'run.created', data: ['participants' => 2])])->failureReport(),
        );
    }

    /** @param list<TimelineEvent> $events */
    private function raceResult(string $runId, array $events): RaceResult
    {
        return new RaceResult(
            $runId,
            2,
            [
                new ParticipantResult($runId, 'p1', 201, 1, 2),
                new ParticipantResult($runId, 'p2', 201, 1, 2),
            ],
            timeline: new RaceTimeline($runId, $events),
        );
    }

    /** @param list<string> $checkpoints */
    private function plan(array $checkpoints = [], ?int $writeHoldWaitMs = null): RacePlan
    {
        return new RacePlan(
            str_repeat('a', 32),
            2,
            new RequestSpec('POST', '/checkout'),
            checkpoints: $checkpoints,
            writeHoldWaitMs: $writeHoldWaitMs,
        );
    }
}
