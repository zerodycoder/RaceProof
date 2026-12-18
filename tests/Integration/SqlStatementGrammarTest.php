<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use RaceProof\Laravel\Support\SqlStatement;

/**
 * Reads the SQL that Laravel's own grammars write for the databases RaceProof
 * supports, including the forms with joins and aliases, instead of SQL typed
 * by hand.
 */
final class SqlStatementGrammarTest extends TestCase
{
    public function test_it_reads_the_sql_laravel_writes_for_each_supported_database(): void
    {
        $connection = DB::connection();
        self::assertInstanceOf(Connection::class, $connection);

        foreach ([
            'mysql' => new MySqlGrammar($connection),
            'pgsql' => new PostgresGrammar($connection),
            'sqlite' => new SQLiteGrammar($connection),
        ] as $driver => $grammar) {
            $select = $this->builder($connection, $grammar, 'products')
                ->join('orders', 'orders.product_id', '=', 'products.id')
                ->where('products.id', 1)
                ->lockForUpdate();
            self::assertSame(['products', 'orders'], SqlStatement::readTables($select->toSql()), $driver);

            foreach (['products', 'products as p'] as $from) {
                $joined = fn (): Builder => $this->builder($connection, $grammar, $from)
                    ->join('orders', 'orders.product_id', '=', str_contains($from, ' as ') ? 'p.id' : 'products.id')
                    ->where('orders.id', 1);

                self::assertSame(
                    'products',
                    SqlStatement::writtenTable($grammar->compileUpdate($joined(), ['stock' => 0])),
                    "{$driver} update from [{$from}] with a join",
                );
                self::assertSame(
                    'products',
                    SqlStatement::writtenTable($grammar->compileDelete($joined())),
                    "{$driver} delete from [{$from}] with a join",
                );
            }

            $plain = $this->builder($connection, $grammar, 'products')->where('id', 1);
            self::assertSame('products', SqlStatement::writtenTable($grammar->compileUpdate($plain, ['stock' => 0])), $driver);
            self::assertSame('products', SqlStatement::writtenTable($grammar->compileDelete($plain)), $driver);
            self::assertSame(
                'orders',
                SqlStatement::writtenTable($grammar->compileInsert($this->builder($connection, $grammar, 'orders'), [['product_id' => 1]])),
                $driver,
            );
            self::assertSame(
                'orders',
                SqlStatement::writtenTable($grammar->compileUpsert(
                    $this->builder($connection, $grammar, 'orders'),
                    [['id' => 1, 'product_id' => 1]],
                    ['id'],
                    ['product_id'],
                )),
                $driver,
            );
        }
    }

    private function builder(Connection $connection, Grammar $grammar, string $from): Builder
    {
        return (new Builder($connection, $grammar, $connection->getPostProcessor()))->from($from);
    }
}
