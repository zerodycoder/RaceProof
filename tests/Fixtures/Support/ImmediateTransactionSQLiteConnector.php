<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Fixtures\Support;

use Illuminate\Database\Connectors\SQLiteConnector;
use PDO;

/**
 * Gives the fixture's SQLite connections immediate transactions on every
 * supported PHP version. See ImmediateTransactionPdo.
 */
final class ImmediateTransactionSQLiteConnector extends SQLiteConnector
{
    /**
     * @param  string  $dsn
     * @param  string|null  $username
     * @param  string|null  $password
     * @param  array<int, mixed>  $options
     */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options): PDO
    {
        return new ImmediateTransactionPdo($dsn, $username, $password, $options);
    }
}
