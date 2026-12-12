<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use RaceProof\Laravel\Contracts\CoordinatorStore;

final class CleanCommand extends Command
{
    protected $signature = 'raceproof:clean';

    protected $description = 'Remove retained RaceProof run artifacts';

    public function __construct(
        private readonly Container $container,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $count = 0;
        $store = $this->container->make(CoordinatorStore::class);

        foreach ($store->retainedRunIds() as $runId) {
            $store->cleanup($runId);
            $count++;
        }

        $this->components->info("Removed {$count} RaceProof run(s).");

        return self::SUCCESS;
    }
}
