<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Data\QueryCheckpoint;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Data\RequestSpec;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;

final class QueryCheckpointTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function queries(): iterable
    {
        // The SQL Laravel's grammars produce for the same decrement.
        yield 'mysql' => ['update products', 'update `products` set `stock` = `stock` - 1 where `id` = ?', true];
        yield 'pgsql and sqlite' => ['update products', 'update "products" set "stock" = "stock" - 1 where "id" = ?', true];
        yield 'sql server' => ['update products', 'update [products] set [stock] = [stock] - 1 where [id] = ?', true];
        yield 'case and whitespace' => ['UPDATE  Products', "update\n    `products` set `stock` = 0", true];
        yield 'quoted pattern' => ['update `products`', 'update "products" set "stock" = 0', true];
        yield 'inside the query' => ['from products', 'select "stock" from "products" where "id" = ? limit 1', true];
        yield 'qualified column' => ['products.stock', 'select "products"."stock" from "products"', true];
        yield 'longer table name' => ['update products', 'update "products_archive" set "stock" = 0', false];
        yield 'table name suffix' => ['update products', 'update "old_products" set "stock" = 0', false];
        yield 'shorter word' => ['update product', 'update "products" set "stock" = 0', false];
        yield 'other statement' => ['update products', 'select * from "products"', false];
        yield 'other table' => ['update products', 'update "orders" set "status" = ?', false];
    }

    #[DataProvider('queries')]
    public function test_it_matches_query_text_on_word_boundaries_whatever_the_quotes(
        string $beforeQuery,
        string $sql,
        bool $matches,
    ): void {
        self::assertSame($matches, (new QueryCheckpoint('stock-write', $beforeQuery))->matches($sql));
    }

    public function test_it_rejects_empty_query_text(): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('Checkpoint [stock-write] needs query text to match.');

        new QueryCheckpoint('stock-write', ' `` ');
    }

    public function test_it_rejects_query_text_longer_than_the_limit(): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('The query text for checkpoint [stock-write] is longer than 500 characters.');

        new QueryCheckpoint('stock-write', str_repeat('a', 501));
    }

    public function test_the_plan_round_trips_query_checkpoints_through_json(): void
    {
        $plan = $this->plan(
            checkpoints: ['stock-read', 'stock-write'],
            queryCheckpoints: [new QueryCheckpoint('stock-write', 'update products')],
        );

        $decoded = json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(
            [['checkpoint' => 'stock-write', 'before_query' => 'update products']],
            $decoded['query_checkpoints'],
        );

        $restored = RacePlan::fromArray($decoded);

        self::assertEquals($plan->queryCheckpoints, $restored->queryCheckpoints);
        self::assertSame('update products', $restored->queryCheckpoint('stock-write')?->beforeQuery);
        self::assertNull($restored->queryCheckpoint('stock-read'));
    }

    public function test_a_plan_without_query_checkpoints_reads_as_an_empty_list(): void
    {
        $data = json_decode(json_encode($this->plan(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        unset($data['query_checkpoints']);

        self::assertSame([], RacePlan::fromArray($data)->queryCheckpoints);
    }

    public function test_a_query_checkpoint_must_be_a_registered_checkpoint(): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('Query checkpoint [stock-write] is not a registered checkpoint.');

        $this->plan(queryCheckpoints: [new QueryCheckpoint('stock-write', 'update products')]);
    }

    public function test_a_checkpoint_has_at_most_one_query(): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('Checkpoint [stock-write] has more than one query.');

        $this->plan(
            checkpoints: ['stock-write'],
            queryCheckpoints: [
                new QueryCheckpoint('stock-write', 'update products'),
                new QueryCheckpoint('stock-write', 'insert into orders'),
            ],
        );
    }

    public function test_a_plan_accepts_only_query_checkpoint_objects(): void
    {
        $this->expectException(InvalidRacePlan::class);
        $this->expectExceptionMessage('Query checkpoints must be QueryCheckpoint instances.');

        /** @phpstan-ignore argument.type (the plan checks its input at runtime too) */
        $this->plan(checkpoints: ['stock-write'], queryCheckpoints: ['update products']);
    }

    public function test_query_checkpoints_in_plan_json_must_be_a_list_of_objects(): void
    {
        $data = json_decode(json_encode($this->plan(['stock-write']), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        foreach ([
            [['stock-write' => 'update products'], 'Field [query_checkpoints] must be a list.'],
            [['update products'], 'Field [query_checkpoints.0] must be an object.'],
            [[['checkpoint' => 'stock-write']], 'before_query'],
        ] as [$queryCheckpoints, $message]) {
            try {
                RacePlan::fromArray(array_replace($data, ['query_checkpoints' => $queryCheckpoints]));
                self::fail('A malformed query checkpoint list was accepted.');
            } catch (InvalidRacePlan $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * @param  list<string>  $checkpoints
     * @param  list<QueryCheckpoint>  $queryCheckpoints
     */
    private function plan(array $checkpoints = [], array $queryCheckpoints = []): RacePlan
    {
        return new RacePlan(
            runId: str_repeat('a', 32),
            participants: 2,
            request: new RequestSpec('POST', '/checkout'),
            checkpoints: $checkpoints,
            queryCheckpoints: $queryCheckpoints,
        );
    }
}
