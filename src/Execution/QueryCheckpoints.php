<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Execution;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use RaceProof\Laravel\Data\QueryCheckpoint;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Laravel\Support\SqlStatement;
use RaceProof\Runtime\Contracts\CheckpointHandler;
use WeakMap;

/**
 * Holds a worker at a query checkpoint just before the first query that
 * matches it, and with holdBeforeWrites() before each write to a table the
 * worker read before, through the same handler that race_point() uses.
 *
 * Laravel cannot remove a beforeExecuting callback, so the callbacks stay on
 * the connections and do nothing once the worker deactivates.
 *
 * @internal
 */
final class QueryCheckpoints
{
    private bool $active = false;

    /** @var list<QueryCheckpoint> */
    private array $pending = [];

    private bool $holdingWrites = false;

    /** @var array<string, true> tables this worker has read */
    private array $readTables = [];

    /** @var array<string, int> held writes so far, per table */
    private array $heldWrites = [];

    /** @var array<string, true> */
    private array $queueTables = [];

    private bool $listening = false;

    /** @var WeakMap<Connection, true> */
    private WeakMap $hooked;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Dispatcher $events,
        private readonly CheckpointHandler $handler,
        private readonly Config $config,
    ) {
        $this->hooked = new WeakMap;
    }

    public function activate(RacePlan $plan): void
    {
        if ($plan->queryCheckpoints === [] && $plan->writeHoldWaitMs === null) {
            return;
        }

        $this->active = true;
        $this->pending = $plan->queryCheckpoints;
        $this->holdingWrites = $plan->writeHoldWaitMs !== null;
        $this->readTables = [];
        $this->heldWrites = [];
        $this->queueTables = $this->holdingWrites ? $this->queueTables() : [];

        if ($this->listening) {
            return;
        }

        $this->listening = true;

        foreach ($this->database->getConnections() as $connection) {
            $this->hook($connection);
        }

        $this->events->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->hook($event->connection);
        });
    }

    public function deactivate(): void
    {
        $this->active = false;
        $this->pending = [];
        $this->holdingWrites = false;
    }

    public function beforeQuery(string $sql): void
    {
        if (! $this->active) {
            return;
        }

        $this->reachQueryCheckpoints($sql);

        if ($this->holdingWrites) {
            $this->holdBeforeWrite($sql);
        }
    }

    private function reachQueryCheckpoints(string $sql): void
    {
        if ($this->pending === []) {
            return;
        }

        $matched = [];
        $remaining = [];

        foreach ($this->pending as $queryCheckpoint) {
            if ($queryCheckpoint->matches($sql)) {
                $matched[] = $queryCheckpoint;
            } else {
                $remaining[] = $queryCheckpoint;
            }
        }

        // Once per worker: later matching queries, such as a retry or the next
        // row in a loop, run without stopping.
        $this->pending = $remaining;

        foreach ($matched as $queryCheckpoint) {
            $this->handler->sync($queryCheckpoint->checkpoint);
        }
    }

    /**
     * A write to a table this worker read before is where a read-then-write
     * race happens. Workers on the same path reach the same hold names, so
     * the orchestrator can release them together.
     */
    private function holdBeforeWrite(string $sql): void
    {
        $table = SqlStatement::writtenTable($sql);

        if ($table === null) {
            foreach (SqlStatement::readTables($sql) as $read) {
                $this->readTables[$read] = true;
            }

            return;
        }

        if (! isset($this->readTables[$table]) || isset($this->queueTables[$table])) {
            return;
        }

        $occurrence = $this->heldWrites[$table] = ($this->heldWrites[$table] ?? 0) + 1;
        $this->handler->sync(RacePlan::writeHoldName($table, $occurrence));
    }

    /**
     * The tables of Laravel's database queue, failed jobs and batches, with
     * the table prefix of the database connection each one is on, as they
     * appear in the SQL. The queue reads a job and then reserves or deletes
     * it, which is not a race in the application.
     *
     * @return array<string, true>
     */
    private function queueTables(): array
    {
        $tables = [
            [$this->config->get('queue.failed.database'), $this->config->get('queue.failed.table', 'failed_jobs')],
            [$this->config->get('queue.batching.database'), $this->config->get('queue.batching.table', 'job_batches')],
        ];
        $connections = $this->config->get('queue.connections', []);

        foreach (is_array($connections) ? $connections : [] as $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'database') {
                $tables[] = [$connection['connection'] ?? null, $connection['table'] ?? 'jobs'];
            }
        }

        $names = [];

        foreach ($tables as [$database, $table]) {
            if (is_string($table) && $table !== '') {
                // Laravel puts the prefix on the table, after any schema.
                $position = strrpos($table, '.');
                $name = $position === false ? $table : substr($table, $position + 1);
                $names[strtolower($this->tablePrefix($database).$name)] = true;
            }
        }

        return $names;
    }

    private function tablePrefix(mixed $database): string
    {
        $database = is_string($database) && $database !== ''
            ? $database
            : $this->config->get('database.default');
        $prefix = is_string($database)
            ? $this->config->get("database.connections.{$database}.prefix", '')
            : '';

        return is_string($prefix) ? $prefix : '';
    }

    private function hook(Connection $connection): void
    {
        if (isset($this->hooked[$connection])) {
            return;
        }

        $this->hooked[$connection] = true;
        $connection->beforeExecuting(function (mixed $query): void {
            if (is_string($query)) {
                $this->beforeQuery($query);
            }
        });
    }
}
