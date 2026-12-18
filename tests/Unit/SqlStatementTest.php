<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Support\SqlStatement;

final class SqlStatementTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function reads(): iterable
    {
        yield 'mysql' => ['select `stock` from `products` where `id` = ? limit 1', ['products']];
        yield 'postgres and sqlite' => ['select "stock" from "products" where "id" = ? limit 1', ['products']];
        yield 'sql server' => ['select top 1 [stock] from [products] where [id] = ?', ['products']];
        yield 'locking read' => ['select * from `products` where `id` = ? limit 1 for update', ['products']];
        yield 'joins' => [
            'select * from "orders" inner join "products" on "products"."id" = "orders"."product_id" left join "users" on 1 = 1',
            ['orders', 'products', 'users'],
        ];
        yield 'schema prefix' => ['select * from "public"."products"', ['products']];
        yield 'aliases' => ['select * from products as p join orders o on o.product_id = p.id', ['products', 'orders']];
        yield 'common table expression' => ['WITH totals AS (SELECT * FROM orders) SELECT * FROM totals', ['orders', 'totals']];
        yield 'union' => ['(select * from "a") union (select * from "b")', ['a', 'b']];
        yield 'case and whitespace' => ["SELECT *\n\tFROM   Products", ['products']];
        yield 'same table twice' => ['select * from products where id in (select id from products)', ['products']];
        yield 'subquery in from' => ['select * from (select 1) as t', []];
        yield 'insert select' => ['insert into "orders" select * from "products"', []];
        yield 'update' => ['update "products" set "stock" = 0', []];
        yield 'not a query' => ['pragma foreign_keys = on', []];
    }

    /** @param list<string> $tables */
    #[DataProvider('reads')]
    public function test_it_finds_the_tables_a_select_reads(string $sql, array $tables): void
    {
        self::assertSame($tables, SqlStatement::readTables($sql));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function writes(): iterable
    {
        yield 'mysql update' => ['update `products` set `stock` = `stock` - 1 where `id` = ?', 'products'];
        yield 'postgres update' => ['update "products" set "stock" = "stock" - 1 where "id" = ?', 'products'];
        yield 'sql server update' => ['update [products] set [stock] = ?', 'products'];
        yield 'insert' => ['insert into "orders" ("product_id") values (?)', 'orders'];
        yield 'mysql insert ignore' => ['insert ignore into `orders` (`product_id`) values (?)', 'orders'];
        yield 'sqlite insert or ignore' => ['insert or ignore into "orders" ("product_id") values (?)', 'orders'];
        yield 'upsert' => ['insert into "orders" ("id") values (?) on conflict ("id") do update set "id" = excluded."id"', 'orders'];
        yield 'replace' => ['replace into `orders` (`id`) values (?)', 'orders'];
        yield 'delete' => ['delete from "products" where "id" = ?', 'products'];
        yield 'mysql delete with a join' => [
            'delete `products` from `products` inner join `orders` on `orders`.`product_id` = `products`.`id` where `orders`.`id` = ?',
            'products',
        ];
        yield 'mysql delete with a join and an alias' => [
            'delete `p` from `products` as `p` inner join `orders` on `orders`.`product_id` = `p`.`id`',
            'products',
        ];
        yield 'delete from a table named like a keyword' => ['delete from `from` where `id` = ?', 'from'];
        yield 'mysql update ignore' => ['update ignore `products` set `stock` = 0', 'products'];
        yield 'schema prefix' => ['update "public"."products" set "stock" = 0', 'products'];
        yield 'upper case' => ['UPDATE products SET stock = 0', 'products'];
        yield 'select' => ['select * from "products"', null];
        yield 'locking read' => ['select * from "products" for update', null];
        yield 'not a query' => ['savepoint trans2', null];
    }

    #[DataProvider('writes')]
    public function test_it_finds_the_table_a_statement_writes(string $sql, ?string $table): void
    {
        self::assertSame($table, SqlStatement::writtenTable($sql));
    }

    public function test_normalizing_removes_quotes_case_and_repeated_whitespace(): void
    {
        self::assertSame(
            'update products set stock = 1',
            SqlStatement::normalize("  UPDATE `products`\n  SET [stock] =   1 "),
        );
    }
}
