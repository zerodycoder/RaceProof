<?php

declare(strict_types=1);

return [
    'default' => env('QUEUE_CONNECTION', 'sync'),

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'raceproof_database' => [
            'driver' => 'database',
            'connection' => 'queue_sqlite',
            'table' => 'jobs',
            'queue' => 'default',
            // On PHP < 8.4 Laravel cannot start immediate SQLite transactions, so a
            // concurrent release can still fail with "database is locked" and leave
            // the job reserved. Each participant owns its queue, so a short
            // reservation lets that job return well inside the run timeout.
            'retry_after' => 2,
            'after_commit' => false,
        ],
    ],

    'failed' => [
        'driver' => 'null',
    ],
];
