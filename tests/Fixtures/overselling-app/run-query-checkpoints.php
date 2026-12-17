<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;
use RaceProof\Laravel\Exceptions\RaceExecutionFailed;

putenv('APP_ENV=testing');
putenv('APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
putenv('RACEPROOF_ENABLED=true');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$_ENV['RACEPROOF_ENABLED'] = $_SERVER['RACEPROOF_ENABLED'] = 'true';

require dirname(__DIR__, 3).'/vendor/autoload.php';

$database = __DIR__.'/storage/database.sqlite';

if (! is_dir(dirname($database))) {
    mkdir(dirname($database), 0700, true);
}

if (is_file($database)) {
    unlink($database);
}

touch($database);

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set('raceproof.runner.cleanup_successful_runs', true);
config()->set('raceproof.runner.spawn_timeout_ms', 10_000);
config()->set('raceproof.runner.run_timeout_ms', 10_000);

Schema::create('products', function (Blueprint $table): void {
    $table->id();
    $table->integer('stock');
});
Schema::create('orders', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('product_id');
});

$reset = static function (): void {
    DB::table('orders')->delete();
    DB::table('products')->delete();
    DB::table('products')->insert(['id' => 1, 'stock' => 1]);
};

$state = static fn (): array => [
    'stock' => (int) DB::table('products')->where('id', 1)->value('stock'),
    'orders' => DB::table('orders')->count(),
];

// Every run of the broken endpoint must oversell, not most of them.
$broken = [];

for ($run = 1; $run <= 5; $run++) {
    $reset();
    $result = race()
        ->participants(3)
        ->postJson('/api/query/oversell/broken')
        ->releaseWhenAllReach('stock-write', beforeQuery: 'update products')
        ->run();

    try {
        $result->assertStatusCount(201, 1);
        $failure = null;
    } catch (RaceAssertionFailed $exception) {
        $failure = $exception->getMessage();
    }

    $broken[] = ['result' => $result, 'failure' => $failure] + $state();
}

$reset();
$fixed = race()
    ->participants(3)
    ->postJson('/api/query/oversell/fixed')
    ->releaseWhenAllReach('stock-write', beforeQuery: 'update products')
    ->run();
$fixedState = ['result' => $fixed] + $state();

// A typo in the query text: no worker runs a matching query, so the run fails
// instead of passing without a race.
$reset();
$typo = null;

try {
    race()
        ->participants(3)
        ->postJson('/api/query/oversell/broken')
        ->releaseWhenAllReach('stock-write', beforeQuery: 'update product')
        ->run();
} catch (RaceExecutionFailed $exception) {
    $typo = [
        'message' => strtok($exception->getMessage(), "\n"),
        'statuses' => $exception->result->statuses(),
    ];
    app(CoordinatorStore::class)->cleanup($exception->result->runId);
}

echo json_encode([
    'broken' => $broken,
    'fixed' => $fixedState,
    'typo' => $typo,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
