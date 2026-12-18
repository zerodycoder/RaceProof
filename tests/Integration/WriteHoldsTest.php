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
 * Runs real queries through Laravel's SQLite connection. Only the handler that
 * would wait for the other workers is replaced, by one that records the hold
 * and the stock the database held at that moment.
 */
final class WriteHoldsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('create table products (id integer primary key, stock integer)');
        DB::statement('create table orders (id integer primary key, product_id integer)');
        DB::statement('create table jobs (id integer primary key, queue text)');
        DB::statement('create table custom_jobs (id integer primary key, queue text)');
        DB::statement('create table failed_jobs (id integer primary key, queue text)');
        DB::table('products')->insert(['id' => 1, 'stock' => 2]);
    }

    public function test_a_worker_is_held_before_each_write_to_a_table_it_read(): void
    {
        $handler = new WriteRecordingHandler;
        $this->hooks($handler)->activate($this->plan());

        $stock = DB::table('products')->where('id', 1)->value('stock');
        DB::table('products')->where('id', 1)->decrement('stock');
        DB::table('orders')->insert(['product_id' => 1]);
        DB::table('products')->where('id', 1)->decrement('stock');

        self::assertSame(2, $stock);
        self::assertSame(['write.products.1', 'write.products.2'], $handler->synced);
        self::assertSame([2, 1], $handler->stockAtSync, 'The hold ran after the update instead of before it.');
        self::assertSame(0, DB::table('products')->where('id', 1)->value('stock'));
    }

    public function test_a_write_to_a_table_not_read_before_is_not_held(): void
    {
        $handler = new WriteRecordingHandler;
        $this->hooks($handler)->activate($this->plan());

        DB::table('products')->where('id', 1)->where('stock', '>', 0)->decrement('stock');
        DB::table('orders')->where('product_id', 1)->exists();
        DB::table('products')->where('id', 1)->decrement('stock');

        self::assertSame([], $handler->synced);

        DB::table('orders')->insert(['product_id' => 1]);

        self::assertSame(['write.orders.1'], $handler->synced);
    }

    public function test_the_tables_of_laravels_queue_are_not_held(): void
    {
        $this->app?->make('config')->set('queue.connections.custom', ['driver' => 'database', 'table' => 'custom_jobs']);
        $handler = new WriteRecordingHandler;
        $this->hooks($handler)->activate($this->plan());

        foreach (['jobs', 'custom_jobs', 'failed_jobs'] as $table) {
            DB::table($table)->where('queue', 'default')->first();
            DB::table($table)->insert(['queue' => 'default']);
            DB::table($table)->where('queue', 'default')->delete();
        }

        self::assertSame([], $handler->synced);
    }

    public function test_a_query_can_reach_a_query_checkpoint_and_a_write_hold(): void
    {
        $handler = new WriteRecordingHandler;
        $this->hooks($handler)->activate($this->plan(new QueryCheckpoint('stock-write', 'update products')));

        DB::table('products')->where('id', 1)->value('stock');
        DB::table('products')->where('id', 1)->decrement('stock');

        self::assertSame(['stock-write', 'write.products.1'], $handler->synced);
    }

    public function test_nothing_is_held_without_hold_before_writes_or_after_deactivation(): void
    {
        $handler = new WriteRecordingHandler;
        $hooks = $this->hooks($handler);
        $readAndWrite = static function (): void {
            DB::table('products')->where('id', 1)->value('stock');
            DB::table('products')->where('id', 1)->decrement('stock');
        };

        $hooks->activate($this->plan(new QueryCheckpoint('order-write', 'insert into orders'), holding: false));
        $readAndWrite();
        $hooks->deactivate();

        $hooks->activate($this->plan());
        $hooks->deactivate();
        $readAndWrite();

        self::assertSame([], $handler->synced);

        // A new activation starts counting again and forgets earlier reads.
        $hooks->activate($this->plan());
        DB::table('products')->where('id', 1)->increment('stock');
        $readAndWrite();

        self::assertSame(['write.products.1'], $handler->synced);
    }

    private function hooks(CheckpointHandler $handler): QueryCheckpoints
    {
        return new QueryCheckpoints(
            $this->app?->make('db'),
            $this->app?->make('events'),
            $handler,
            $this->app?->make('config'),
        );
    }

    private function plan(?QueryCheckpoint $queryCheckpoint = null, bool $holding = true): RacePlan
    {
        return new RacePlan(
            runId: str_repeat('a', 32),
            participants: 2,
            request: new RequestSpec('POST', '/checkout'),
            checkpoints: $queryCheckpoint === null ? [] : [$queryCheckpoint->checkpoint],
            queryCheckpoints: $queryCheckpoint === null ? [] : [$queryCheckpoint],
            writeHoldWaitMs: $holding ? 1000 : null,
        );
    }
}

final class WriteRecordingHandler implements CheckpointHandler
{
    /** @var list<string> */
    public array $synced = [];

    /** @var list<mixed> */
    public array $stockAtSync = [];

    public function sync(string $name, ?int $timeoutMs = null): void
    {
        $this->synced[] = $name;
        // Straight through PDO, so the check is not a query the hooks see.
        $statement = DB::connection()->getPdo()->query('select stock from products where id = 1');
        $this->stockAtSync[] = $statement === false ? null : $statement->fetchColumn();
    }
}
