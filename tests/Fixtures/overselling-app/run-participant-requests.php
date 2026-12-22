<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RaceProof\Laravel\ParticipantBuilder;
use RaceProof\Laravel\Results\RaceResult;

// Races whose participants send different requests, and every HTTP method.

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

Schema::create('orders', function (Blueprint $table): void {
    $table->id();
    $table->string('status');
});

foreach (['payments', 'cancellations'] as $name) {
    Schema::create($name, function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('order_id');
    });
}

$payAgainstCancel = static function (string $variant): array {
    DB::table('payments')->delete();
    DB::table('cancellations')->delete();
    DB::table('orders')->delete();
    DB::table('orders')->insert(['id' => 1, 'status' => 'pending']);

    $result = race()
        ->participants(2)
        ->postJson("/api/orders/1/pay/{$variant}")
        ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant
            ->deleteJson("/api/orders/1/{$variant}"))
        ->holdBeforeWrites()
        ->run();

    return [
        'statuses' => $result->statuses(),
        'bodies' => bodies($result),
        'releases' => array_map(
            static fn ($event): array => ['checkpoint' => $event->checkpoint] + $event->data,
            $result->timeline?->ofType('checkpoint.released') ?? [],
        ),
        'payments' => DB::table('payments')->count(),
        'cancellations' => DB::table('cancellations')->count(),
    ];
};

/** @return array<string, mixed> */
function bodies(RaceResult $result): array
{
    $bodies = [];

    foreach ($result->participants as $participant) {
        $bodies[$participant->participantId] = json_decode($participant->body, true, 512, JSON_THROW_ON_ERROR);
    }

    ksort($bodies);

    return $bodies;
}

// Every run of the broken endpoints must do both, not most of them.
$broken = [];

for ($attempt = 1; $attempt <= 5; $attempt++) {
    $broken[] = $payAgainstCancel('broken');
}

$perParticipant = race()
    ->participants(5)
    ->postJson('/api/echo/post', ['from' => 'default'])
    ->withHeaders(['X-Race' => 'shared'])
    ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant->getJson('/api/echo/get?page=2'))
    ->forParticipant('p3', fn (ParticipantBuilder $participant) => $participant->putJson('/api/echo/put', ['from' => 'p3']))
    ->forParticipant('p4', fn (ParticipantBuilder $participant) => $participant->patchJson('/api/echo/patch', ['from' => 'p4']))
    ->forParticipant('p5', fn (ParticipantBuilder $participant) => $participant->deleteJson('/api/echo/delete'))
    ->run();

$shared = [
    'get' => race()->participants(2)->getJson('/api/echo/get?page=2')->run(),
    'put' => race()->participants(2)->putJson('/api/echo/put', ['from' => 'race'])->run(),
    'patch' => race()->participants(2)->patchJson('/api/echo/patch', ['from' => 'race'])->run(),
    'delete' => race()->participants(2)->deleteJson('/api/echo/delete', ['from' => 'race'])->run(),
];

echo json_encode([
    'broken' => $broken,
    'fixed' => $payAgainstCancel('fixed'),
    'per_participant' => bodies($perParticipant),
    'shared' => array_map(bodies(...), $shared),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
