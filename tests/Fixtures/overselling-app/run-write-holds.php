<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;

// holdBeforeWrites() against the overselling endpoints, which have no
// race_point() call, with no checkpoint name or query text in the test.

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

$run = static function (string $endpoint) use ($reset): array {
    $reset();
    $started = microtime(true);
    $result = race()
        ->participants(3)
        ->postJson('/api/query/oversell/'.$endpoint)
        ->holdBeforeWrites()
        ->run();
    $seconds = microtime(true) - $started;

    try {
        $result->assertStatusCount(201, 1);
        $failure = null;
    } catch (RaceAssertionFailed $exception) {
        $failure = $exception->getMessage();
    }

    return [
        'result' => $result,
        'failure' => $failure,
        'seconds' => round($seconds, 3),
        'releases' => array_map(
            static fn ($event): array => ['checkpoint' => $event->checkpoint] + $event->data,
            $result->timeline?->ofType('checkpoint.released') ?? [],
        ),
        'stock' => (int) DB::table('products')->where('id', 1)->value('stock'),
        'orders' => DB::table('orders')->count(),
    ];
};

// Every run of the broken endpoint must oversell, not most of them.
$broken = [];

for ($attempt = 1; $attempt <= 5; $attempt++) {
    $broken[] = $run('broken');
}

echo json_encode([
    'broken' => $broken,
    'fixed' => $run('fixed'),
    'cache_locked' => $run('cache-locked'),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
