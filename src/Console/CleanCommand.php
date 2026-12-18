<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use RaceProof\Laravel\Contracts\CoordinatorStore;

final class CleanCommand extends Command
{
    protected $signature = 'raceproof:clean';

    protected $description = 'Remove retained RaceProof run artifacts, except runs that are still running';

    public function __construct(
        private readonly Container $container,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $removed = 0;
        $running = 0;
        $store = $this->container->make(CoordinatorStore::class);

        foreach ($store->retainedRunIds() as $runId) {
            if ($store->isRunning($runId)) {
                $running++;

                continue;
            }

            $store->cleanup($runId);
            $removed++;
        }

        $this->components->info("Removed {$removed} RaceProof run(s).");

        if ($running > 0) {
            $this->components->info("Kept {$running} run(s) that are still running.");
        }

        return self::SUCCESS;
    }
}
