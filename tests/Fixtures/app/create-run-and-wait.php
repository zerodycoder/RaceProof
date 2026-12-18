<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Support\RunId;

// Creates a run the way a race test does, prints its ID and waits to be
// killed, so the test can see what is left of a test process that died.

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$plan = new RacePlan(RunId::generate(), 2, new RequestSpec('POST', '/api/held'));
app(CoordinatorStore::class)->createRun($plan);

echo $plan->runId.PHP_EOL;

sleep(60);
