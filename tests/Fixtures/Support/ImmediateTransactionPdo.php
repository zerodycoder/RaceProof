<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Fixtures\Support;

use PDO;

/**
 * Starts every transaction with BEGIN IMMEDIATE.
 *
 * Laravel's database queue reserves, releases and deletes jobs with
 * read-then-write transactions. In SQLite's default deferred mode such a
 * transaction fails at once with "database is locked" when another worker
 * committed first, whatever the busy_timeout. Laravel can request immediate
 * transactions only on PHP 8.4 and newer, and PDO on older PHP rejects a
 * commit for a transaction it did not begin itself, so the fixture issues
 * the transaction statements here.
 */
final class ImmediateTransactionPdo extends PDO
{
    private bool $open = false;

    public function beginTransaction(): bool
    {
        $this->exec('BEGIN IMMEDIATE TRANSACTION');

        return $this->open = true;
    }

    public function commit(): bool
    {
        $this->exec('COMMIT');
        $this->open = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->exec('ROLLBACK');
        $this->open = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->open || parent::inTransaction();
    }
}
