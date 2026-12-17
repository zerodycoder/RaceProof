<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Execution;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use RaceProof\Laravel\Data\QueryCheckpoint;
use RaceProof\Laravel\Data\RacePlan;
use RaceProof\Runtime\Contracts\CheckpointHandler;
use WeakMap;

/**
 * Holds a worker at a query checkpoint just before the first query that
 * matches it, through the same handler that race_point() uses.
 *
 * Laravel cannot remove a beforeExecuting callback, so the callbacks stay on
 * the connections and do nothing once the worker deactivates.
 *
 * @internal
 */
final class QueryCheckpoints
{
    /** @var list<QueryCheckpoint>|null null while inactive */
    private ?array $pending = null;

    private bool $listening = false;

    /** @var WeakMap<Connection, true> */
    private WeakMap $hooked;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Dispatcher $events,
        private readonly CheckpointHandler $handler,
    ) {
        $this->hooked = new WeakMap;
    }

    public function activate(RacePlan $plan): void
    {
        if ($plan->queryCheckpoints === []) {
            return;
        }

        $this->pending = $plan->queryCheckpoints;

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
        $this->pending = null;
    }

    public function beforeQuery(string $sql): void
    {
        if ($this->pending === null || $this->pending === []) {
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
