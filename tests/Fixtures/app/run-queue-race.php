<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Exceptions\RaceExecutionFailed;
use RaceProof\Laravel\Tests\Fixtures\Jobs\CheckpointedQueueJob;
use RaceProof\Laravel\Tests\Fixtures\Jobs\ExhaustedQueueJob;
use RaceProof\Laravel\Tests\Fixtures\Jobs\RetryOnceQueueJob;
use RaceProof\Laravel\Tests\Fixtures\Jobs\StaleCounterQueueJob;

foreach ([
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'QUEUE_CONNECTION' => 'raceproof_database',
    'RACEPROOF_ENABLED' => 'true',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require dirname(__DIR__, 3).'/vendor/autoload.php';

$database = __DIR__.'/storage/database.sqlite';
$queueDatabase = __DIR__.'/storage/queue.sqlite';

if (! is_dir(dirname($database))) {
    mkdir(dirname($database), 0700, true);
}

foreach ([$database, $queueDatabase] as $databaseFile) {
    if (is_file($databaseFile)) {
        unlink($databaseFile);
    }

    touch($databaseFile);
}

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Schema::connection('queue_sqlite')->create('jobs', function (Blueprint $table): void {
    $table->id();
    $table->string('queue')->index();
    $table->longText('payload');
    $table->unsignedTinyInteger('attempts');
    $table->unsignedInteger('reserved_at')->nullable();
    $table->unsignedInteger('available_at');
    $table->unsignedInteger('created_at');
});
Schema::create('queue_results', function (Blueprint $table): void {
    $table->id();
    $table->string('participant_id');
    $table->string('kind');
});
Schema::create('queue_attempts', function (Blueprint $table): void {
    $table->string('participant_id')->primary();
    $table->unsignedInteger('attempts')->default(0);
});
Schema::create('queue_counters', function (Blueprint $table): void {
    $table->id();
    $table->unsignedInteger('value');
});

config()->set('raceproof.runner.cleanup_successful_runs', true);
config()->set('raceproof.runner.spawn_timeout_ms', 10_000);
config()->set('raceproof.runner.run_timeout_ms', 15_000);
config()->set('raceproof.runner.poll_interval_ms', 5);
config()->set('raceproof.database.reject_in_memory_sqlite', true);

$checkpointed = race()
    ->participants(3)
    ->queue(
        static fn (string $participantId): CheckpointedQueueJob => new CheckpointedQueueJob($participantId),
        'raceproof_database',
    )
    ->releaseWhenAllReach('inside-queue-job')
    ->run();

foreach (['p1', 'p2'] as $participantId) {
    DB::table('queue_attempts')->insert([
        'participant_id' => $participantId,
        'attempts' => 0,
    ]);
}

$retried = race()
    ->participants(2)
    ->queue(
        static fn (string $participantId): RetryOnceQueueJob => new RetryOnceQueueJob($participantId),
        'raceproof_database',
    )
    ->queueAttempts(2)
    ->run();

DB::table('queue_attempts')->update(['attempts' => 0]);

$exhausted = race()
    ->participants(2)
    ->queue(
        static fn (string $participantId): ExhaustedQueueJob => new ExhaustedQueueJob($participantId),
        'raceproof_database',
    )
    ->queueAttempts(2)
    ->run();

// Every checkpointed and retried participant must succeed. When one does not,
// keep that run's retained timeline as evidence of where it stopped.
$timelines = [];

foreach (['checkpointed' => $checkpointed, 'retried' => $retried] as $name => $result) {
    foreach ($result->participants as $participant) {
        if ($participant->status !== 204) {
            $timelines[$name] = array_map(
                static fn ($event): array => [$event->type, $event->participantId, $event->data],
                app(CoordinatorStore::class)->timeline($result->runId)->events,
            );

            break;
        }
    }
}

$rows = [
    'checkpointed' => DB::table('queue_results')->where('kind', 'checkpoint')->count(),
    'retried' => DB::table('queue_results')->where('kind', 'retried')->count(),
    'remaining_jobs' => DB::connection('queue_sqlite')->table('jobs')->count(),
];

// The jobs reach inside-queue-job but never a second registered checkpoint,
// so the run must fail instead of passing without that rendezvous.
$unreleased = null;

try {
    race()
        ->participants(3)
        ->queue(
            static fn (string $participantId): CheckpointedQueueJob => new CheckpointedQueueJob($participantId),
            'raceproof_database',
        )
        ->releaseWhenAllReach('inside-queue-job')
        ->releaseWhenAllReach('never-reached')
        ->run();
} catch (RaceExecutionFailed $exception) {
    $unreleased = [
        'message' => strtok($exception->getMessage(), "\n"),
        'statuses' => $exception->result->statuses(),
        'artifacts_kept' => $exception->result->artifactPath !== null && is_dir($exception->result->artifactPath),
        'remaining_jobs' => DB::connection('queue_sqlite')->table('jobs')->count(),
    ];
    app(CoordinatorStore::class)->cleanup($exception->result->runId);
}

// No race_point() in the job: every worker is held just before its update,
// after its read, so all of them write back the same stale value.
DB::table('queue_counters')->insert(['id' => 1, 'value' => 0]);

$queryCheckpointed = race()
    ->participants(3)
    ->queue(
        static fn (string $participantId): StaleCounterQueueJob => new StaleCounterQueueJob($participantId),
        'raceproof_database',
    )
    ->releaseWhenAllReach('counter-write', beforeQuery: 'update queue_counters')
    ->run();

$queryCheckpoint = [
    'statuses' => $queryCheckpointed->statuses(),
    'counter' => (int) DB::table('queue_counters')->where('id', 1)->value('value'),
    'reached' => count(array_filter(
        $queryCheckpointed->timeline?->ofType('checkpoint.reached') ?? [],
        static fn ($event): bool => $event->checkpoint === 'counter-write',
    )),
    'released' => count($queryCheckpointed->timeline?->ofType('checkpoint.released') ?? []),
    'remaining_jobs' => DB::connection('queue_sqlite')->table('jobs')->count(),
];

// No checkpoint name or query text either: holdBeforeWrites() holds every job
// before its update, because the job read queue_counters before.
DB::table('queue_counters')->where('id', 1)->update(['value' => 0]);

$writeHeld = race()
    ->participants(3)
    ->queue(
        static fn (string $participantId): StaleCounterQueueJob => new StaleCounterQueueJob($participantId),
        'raceproof_database',
    )
    ->holdBeforeWrites()
    ->run();

$writeHold = [
    'statuses' => $writeHeld->statuses(),
    'counter' => (int) DB::table('queue_counters')->where('id', 1)->value('value'),
    'releases' => array_map(
        static fn ($event): array => ['checkpoint' => $event->checkpoint] + $event->data,
        $writeHeld->timeline?->ofType('checkpoint.released') ?? [],
    ),
    'remaining_jobs' => DB::connection('queue_sqlite')->table('jobs')->count(),
];

echo json_encode([
    'query_checkpoint' => $queryCheckpoint,
    'write_hold' => $writeHold,
    'timelines' => $timelines,
    'checkpointed' => $checkpointed,
    'retried' => $retried,
    'exhausted' => $exhausted,
    'rows' => $rows,
    'unreleased' => $unreleased,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
