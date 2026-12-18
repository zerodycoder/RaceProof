<?php

declare(strict_types=1);

namespace RaceProof\Laravel;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Queue\Worker;
use Illuminate\Support\ServiceProvider;
use RaceProof\Laravel\Console\CleanCommand;
use RaceProof\Laravel\Console\DoctorCommand;
use RaceProof\Laravel\Console\InstallCommand;
use RaceProof\Laravel\Console\MakeRaceTestCommand;
use RaceProof\Laravel\Console\WorkerCommand;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Contracts\ParticipantExecutor;
use RaceProof\Laravel\Contracts\RaceClock;
use RaceProof\Laravel\Contracts\RaceRunner;
use RaceProof\Laravel\Contracts\RequestExecutor;
use RaceProof\Laravel\Contracts\WorkerProcessFactory;
use RaceProof\Laravel\Coordination\FileCoordinatorStore;
use RaceProof\Laravel\Execution\KernelRequestExecutor;
use RaceProof\Laravel\Execution\ParticipantExecutorResolver;
use RaceProof\Laravel\Execution\QueryCheckpoints;
use RaceProof\Laravel\Execution\RaceContext;
use RaceProof\Laravel\Execution\RaceOrchestrator;
use RaceProof\Laravel\Execution\SymfonyWorkerProcessFactory;
use RaceProof\Laravel\Queue\QueueConnectionGuard;
use RaceProof\Laravel\Queue\QueueJobExecutor;
use RaceProof\Laravel\Queue\QueueJobValidator;
use RaceProof\Laravel\Queue\QueueRaceDispatcher;
use RaceProof\Laravel\Support\ConfigValue;
use RaceProof\Laravel\Support\SystemRaceClock;

final class RaceProofServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/raceproof.php', 'raceproof');

        $this->app->singleton(FileCoordinatorStore::class, fn (): FileCoordinatorStore => new FileCoordinatorStore(
            ConfigValue::string($this->app->make(Config::class), 'raceproof.coordinator.path'),
        ));
        $this->app->singleton(
            CoordinatorStore::class,
            fn (): CoordinatorStore => $this->app->make(FileCoordinatorStore::class),
        );

        $this->app->singleton(RaceContext::class);
        $this->app->singleton(RacePoint::class);
        $this->app->singleton(QueryCheckpoints::class, fn (): QueryCheckpoints => new QueryCheckpoints(
            $this->app->make('db'),
            $this->app->make('events'),
            $this->app->make(RacePoint::class),
            $this->app->make(Config::class),
        ));
        $this->app->singleton(RaceClock::class, SystemRaceClock::class);
        $this->app->singleton(WorkerProcessFactory::class, SymfonyWorkerProcessFactory::class);
        $this->app->singleton(QueueConnectionGuard::class);
        $this->app->singleton(QueueJobExecutor::class);
        $this->app->singleton(QueueJobValidator::class);
        $this->app->singleton(QueueRaceDispatcher::class);
        $this->app->bind(Worker::class, fn (): Worker => $this->app->make('queue.worker'));
        $this->app->bind(RequestExecutor::class, KernelRequestExecutor::class);
        $this->app->bind(ParticipantExecutor::class, ParticipantExecutorResolver::class);
        $this->app->bind(RaceRunner::class, RaceOrchestrator::class);
        $this->app->bind(RaceBuilder::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/raceproof.php' => config_path('raceproof.php'),
        ], 'raceproof-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                WorkerCommand::class,
                InstallCommand::class,
                DoctorCommand::class,
                CleanCommand::class,
                MakeRaceTestCommand::class,
            ]);
        }
    }
}
