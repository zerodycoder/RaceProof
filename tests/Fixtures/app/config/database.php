<?php

declare(strict_types=1);

return [
    'default' => 'sqlite',

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => null,
            'database' => __DIR__.'/../storage/database.sqlite',
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'transaction_mode' => 'IMMEDIATE',
        ],
        'queue_sqlite' => [
            'driver' => 'sqlite',
            'url' => null,
            'database' => __DIR__.'/../storage/queue.sqlite',
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            // Concurrent workers release jobs with read-then-write transactions.
            // A deferred transaction fails at once with "database is locked" when
            // another worker committed first; an immediate one waits for busy_timeout.
            'transaction_mode' => 'IMMEDIATE',
        ],
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
