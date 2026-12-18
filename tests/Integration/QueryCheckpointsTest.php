<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Support\Facades\DB;
use RaceProof\Laravel\Data\QueryCheckpoint;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Execution\QueryCheckpoints;
use RaceProof\Runtime\Contracts\CheckpointHandler;

/**
 * Runs real queries through Laravel's SQLite connections. Only the handler
 * that would wait for the other workers is replaced, by one that records the
 * checkpoint and the rows the database held at that moment.
 */
final class QueryCheckpointsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.connections.other', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['testing', 'other'] as $connection) {
            DB::connection($connection)->statement('create table products (id integer primary key, stock integer)');
            DB::connection($connection)->table('products')->insert(['id' => 1, 'stock' => 1]);
        }
    }

    public function test_a_worker_stops_once_just_before_the_first_matching_query(): void
    {
        $handler = new StockRecordingHandler;
        $checkpoints = $this->checkpoints($handler);
        $checkpoints->activate($this->plan(new QueryCheckpoint('stock-write', 'update products')));

        $stock = DB::table('products')->where('id', 1)->value('stock');
        self::assertSame([], $handler->synced);

        DB::table('products')->where('id', 1)->decrement('stock');
        DB::table('products')->where('id', 1)->decrement('stock');

        self::assertSame(1, $stock);
        self::assertSame(['stock-write'], $handler->synced);
        self::assertSame([1], $handler->stockAtSync, 'The checkpoint ran after the update instead of before it.');
        self::assertSame(-1, DB::table('products')->where('id', 1)->value('stock'));
    }

    public function test_it_watches_connections_opened_before_and_after_activation(): void
    {
        $handler = new StockRecordingHandler;
        $checkpoints = $this->checkpoints($handler);
        $this->app?->make('db')->purge('other');
        self::assertArrayNotHasKey('other', $this->app?->make('db')->getConnections() ?? []);

        $checkpoints->activate($this->plan(
            new QueryCheckpoint('default-write', 'update products'),
            new QueryCheckpoint('other-insert', 'insert into orders'),
        ));

        DB::table('products')->where('id', 1)->update(['stock' => 0]);
        DB::connection('other')->statement('create table orders (id integer primary key)');
        DB::connection('other')->table('orders')->insert(['id' => 1]);

        self::assertSame(['default-write', 'other-insert'], $handler->synced);
    }

    public function test_one_query_can_reach_several_checkpoints_in_registration_order(): void
    {
        $handler = new StockRecordingHandler;
        $checkpoints = $this->checkpoints($handler);
        $checkpoints->activate($this->plan(
            new QueryCheckpoint('table-write', 'update products'),
            new QueryCheckpoint('stock-write', 'set stock'),
        ));

        DB::table('products')->where('id', 1)->update(['stock' => 5]);

        self::assertSame(['table-write', 'stock-write'], $handler->synced);
    }

    public function test_it_does_nothing_before_activation_after_deactivation_or_without_query_checkpoints(): void
    {
        $handler = new StockRecordingHandler;
        $checkpoints = $this->checkpoints($handler);

        $checkpoints->activate($this->plan());
        DB::table('products')->where('id', 1)->update(['stock' => 2]);

        $checkpoints->activate($this->plan(new QueryCheckpoint('stock-write', 'update products')));
        $checkpoints->deactivate();
        DB::table('products')->where('id', 1)->update(['stock' => 3]);

        $checkpoints->activate($this->plan(new QueryCheckpoint('stock-write', 'update products')));
        $checkpoints->activate($this->plan(new QueryCheckpoint('stock-write', 'update products')));
        DB::table('products')->where('id', 1)->update(['stock' => 4]);

        self::assertSame(['stock-write'], $handler->synced, 'Activating twice must not hook a connection twice.');
        self::assertSame(4, DB::table('products')->where('id', 1)->value('stock'));
    }

    public function test_the_container_builds_it_with_the_race_point_handler(): void
    {
        self::assertInstanceOf(QueryCheckpoints::class, $this->app?->make(QueryCheckpoints::class));
        self::assertSame(
            $this->app?->make(QueryCheckpoints::class),
            $this->app?->make(QueryCheckpoints::class),
        );
    }

    private function checkpoints(CheckpointHandler $handler): QueryCheckpoints
    {
        return new QueryCheckpoints($this->app?->make('db'), $this->app?->make('events'), $handler, $this->app?->make('config'));
    }

    private function plan(QueryCheckpoint ...$queryCheckpoints): RacePlan
    {
        return new RacePlan(
            runId: str_repeat('a', 32),
            participants: 2,
            request: new RequestSpec('POST', '/checkout'),
            checkpoints: array_map(
                static fn (QueryCheckpoint $queryCheckpoint): string => $queryCheckpoint->checkpoint,
                $queryCheckpoints,
            ),
            queryCheckpoints: array_values($queryCheckpoints),
        );
    }
}

final class StockRecordingHandler implements CheckpointHandler
{
    /** @var list<string> */
    public array $synced = [];

    /** @var list<mixed> */
    public array $stockAtSync = [];

    public function sync(string $name, ?int $timeoutMs = null): void
    {
        $this->synced[] = $name;
        $this->stockAtSync[] = DB::table('products')->where('id', 1)->value('stock');
    }
}
