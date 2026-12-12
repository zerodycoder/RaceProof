<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Contracts\WorkerProcessFactory;
use RaceProof\Laravel\Coordination\FileCoordinatorStore;
use RaceProof\Laravel\Execution\RaceOrchestrator;
use RaceProof\Laravel\Execution\SymfonyWorkerProcessFactory;

final class CoordinatorSelectionTest extends TestCase
{
    public function test_parent_resolves_the_configured_file_backend(): void
    {
        $path = dirname(__DIR__, 2).'/build/coordinator-selection/'.bin2hex(random_bytes(8));
        $this->app['config']->set('raceproof.coordinator.path', $path);
        $this->forgetCoordinator();

        $store = $this->app->make(CoordinatorStore::class);

        self::assertInstanceOf(FileCoordinatorStore::class, $store);
        self::assertSame($store, $this->app->make(CoordinatorStore::class));
        self::assertSame($path.'/'.str_repeat('a', 32), $store->artifactReference(str_repeat('a', 32)));
    }

    public function test_workers_run_as_local_processes(): void
    {
        $this->forgetWorkerFactory();

        self::assertInstanceOf(SymfonyWorkerProcessFactory::class, $this->app->make(WorkerProcessFactory::class));
    }

    public function test_removed_coordinator_and_transport_settings_are_ignored(): void
    {
        $path = dirname(__DIR__, 2).'/build/coordinator-selection/'.bin2hex(random_bytes(8));
        $this->app['config']->set('raceproof.coordinator.path', $path);
        $this->app['config']->set('raceproof.coordinator.driver', 'redis');
        $this->app['config']->set('raceproof.coordinator.redis', ['connection' => 'default']);
        $this->app['config']->set('raceproof.worker_transport', ['driver' => 'remote']);
        $this->forgetCoordinator();
        $this->forgetWorkerFactory();

        $this->app->make(RaceOrchestrator::class);

        self::assertInstanceOf(FileCoordinatorStore::class, $this->app->make(CoordinatorStore::class));
        self::assertSame(
            $path.'/'.str_repeat('a', 32),
            $this->app->make(CoordinatorStore::class)->artifactReference(str_repeat('a', 32)),
        );
        self::assertInstanceOf(SymfonyWorkerProcessFactory::class, $this->app->make(WorkerProcessFactory::class));
    }

    private function forgetCoordinator(): void
    {
        $this->app->forgetInstance(FileCoordinatorStore::class);
        $this->app->forgetInstance(CoordinatorStore::class);
    }

    private function forgetWorkerFactory(): void
    {
        $this->app->forgetInstance(WorkerProcessFactory::class);
    }
}
