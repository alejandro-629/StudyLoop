<?php

declare(strict_types=1);

/*
| Only what differs from the framework defaults. Other connections
| (sync, database, sqs, …) are merged in from Laravel's own config.
|
| `retry_after` must be longer than the longest job timeout (the AI
| drafting job allows 240 seconds), or a still-running job is released
| to a second worker. Horizon's supervisor timeouts (config/horizon.php)
| sit between the two.
*/

return [

    'default' => env('QUEUE_CONNECTION', 'redis'),

    'connections' => [
        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 300),
            'block_for' => null,
            'after_commit' => false,
        ],
    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
