<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Console;

use Illuminate\Console\Command;
use RaceProof\Laravel\Coordination\CoordinatorResolver;

final class CleanCommand extends Command
{
    protected $signature = 'raceproof:clean';

    protected $description = 'Remove retained RaceProof run artifacts';

    public function __construct(
        private readonly CoordinatorResolver $coordinator,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $count = 0;
        $store = $this->coordinator->resolve();

        foreach ($store->retainedRunIds() as $runId) {
            $store->cleanup($runId);
            $count++;
        }

        $this->components->info("Removed {$count} RaceProof run(s).");

        return self::SUCCESS;
    }
}
