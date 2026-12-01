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
            // Concurrent workers reserve, release and delete jobs in read-then-write
            // transactions, which fail at once in deferred mode. Laravel honours this
            // on PHP 8.4+; bootstrap/app.php binds a connector for older PHP.
            'transaction_mode' => 'IMMEDIATE',
        ],
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
