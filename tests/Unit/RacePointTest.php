<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Coordination\FileCoordinatorStore;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Execution\RaceContext;
use RaceProof\Laravel\RacePoint;
use RaceProof\Laravel\Support\RunId;

final class RacePointTest extends TestCase
{
    public function test_it_is_a_no_op_without_an_active_worker_context(): void
    {
        $point = new RacePoint(new RaceContext);
        $point->sync('not-registered', 1);

        self::assertTrue(true);
    }

    public function test_it_reaches_and_waits_on_a_registered_checkpoint(): void
    {
        $path = dirname(__DIR__, 2).'/build/racepoint-'.bin2hex(random_bytes(4));
        $store = new FileCoordinatorStore($path);
        $plan = new RacePlan(
            RunId::generate(),
            2,
            new RequestSpec('POST', '/checkout'),
            checkpoints: ['stock-read'],
        );
        $store->createRun($plan);
        $store->releaseCheckpoint($plan->runId, 'stock-read');
        $context = new RaceContext;
        $context->activate($plan, 'p1', $store);

        (new RacePoint($context))->sync('stock-read', 10);

        self::assertSame(1, $store->checkpointCount($plan->runId, 'stock-read'));
        $store->cleanup($plan->runId);
    }

    public function test_it_reaches_a_write_hold_only_when_the_race_holds_before_writes(): void
    {
        $path = dirname(__DIR__, 2).'/build/racepoint-'.bin2hex(random_bytes(4));
        $store = new FileCoordinatorStore($path);
        $holding = new RacePlan(RunId::generate(), 2, new RequestSpec('POST', '/checkout'), writeHoldWaitMs: 100);
        $notHolding = new RacePlan(RunId::generate(), 2, new RequestSpec('POST', '/checkout'));

        try {
            $store->createRun($holding);
            $store->releaseCheckpoint($holding->runId, 'write.products.1');
            $context = new RaceContext;
            $context->activate($holding, 'p1', $store);

            (new RacePoint($context))->sync('write.products.1', 10);

            self::assertSame(['p1'], $store->participantsAt($holding->runId, 'write.products.1'));
            self::assertSame(['write.products.1'], $store->reachedCheckpoints($holding->runId));

            $store->createRun($notHolding);
            $context->activate($notHolding, 'p1', $store);

            try {
                (new RacePoint($context))->sync('write.products.1', 10);
                self::fail('A write hold name was accepted without holdBeforeWrites().');
            } catch (InvalidRacePlan $exception) {
                self::assertStringContainsString('not registered', $exception->getMessage());
            }

            self::assertSame([], $store->reachedCheckpoints($notHolding->runId));
        } finally {
            $store->cleanup($holding->runId);
            $store->cleanup($notHolding->runId);
            @rmdir($path);
        }
    }
}
