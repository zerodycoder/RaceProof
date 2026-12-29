<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Work that the request leaves for after its response.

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

Schema::create('after_response', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('pid');
    $table->string('source');
});

$result = race()->participants(2)->postJson('/api/after-response')->run();
$result->assertNoWorkerFailures()->assertExactlySuccessful(2);

$workers = [];

foreach ($result->participants as $participant) {
    $body = json_decode($participant->body, true, 512, JSON_THROW_ON_ERROR);
    $workers[$participant->participantId] = [
        'before_response' => $body['recorded'],
        'after_response' => DB::table('after_response')
            ->where('pid', $body['pid'])
            ->orderBy('source')
            ->pluck('source')
            ->all(),
    ];
}

ksort($workers);

echo json_encode($workers, JSON_THROW_ON_ERROR).PHP_EOL;
