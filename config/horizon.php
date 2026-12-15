<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
| One supervisor per queue, so the queues never wait on each other:
|
| - `parsing`   material uploads → sections (ParseMaterialVersion)
| - `ai`        model calls (DraftItemsForSection); few processes, because
|               every call spends the organization's token budget
| - `analytics` reports and aggregates (session 6); `default` shares it
|
| Retries are set on each job class (`$tries`, `$backoff`, `$timeout`);
| the supervisor values below are the fallback for jobs that set none.
| Every supervisor `timeout` must stay below the Redis connection's
| `retry_after` (config/queue.php), otherwise a long job is handed to a
| second worker while the first one is still running it.
| See docs/operations/queues-and-logging.md.
*/

$queues = [
    'parsing' => (string) env('STUDYLOOP_QUEUE_PARSING', 'parsing'),
    'ai' => (string) env('STUDYLOOP_QUEUE_AI', 'ai'),
    'analytics' => (string) env('STUDYLOOP_QUEUE_ANALYTICS', 'analytics'),
];

return [

    'domain' => env('HORIZON_DOMAIN'),

    'path' => env('HORIZON_PATH', 'horizon'),

    'use' => 'default',

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug((string) env('APP_NAME', 'studyloop'), '_').'_horizon:'
    ),

    'middleware' => ['web'],

    // Seconds a queue may wait before Horizon raises a LongWaitDetected
    // notification.
    'waits' => [
        'redis:'.$queues['parsing'] => 120,
        'redis:'.$queues['ai'] => 300,
        'redis:'.$queues['analytics'] => 600,
        'redis:default' => 600,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,

    'memory_limit' => 64,

    'defaults' => [
        'supervisor-parsing' => [
            'connection' => 'redis',
            'queue' => [$queues['parsing']],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 256,
            'tries' => 3,
            'backoff' => [10, 60],
            'timeout' => 150,
            'nice' => 0,
        ],
        'supervisor-ai' => [
            'connection' => 'redis',
            'queue' => [$queues['ai']],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 200,
            'memory' => 128,
            'tries' => 3,
            'backoff' => [10, 60],
            'timeout' => 270,
            'nice' => 0,
        ],
        'supervisor-analytics' => [
            'connection' => 'redis',
            'queue' => [$queues['analytics'], 'default'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 500,
            'memory' => 256,
            'tries' => 2,
            'backoff' => [60],
            'timeout' => 270,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-parsing' => ['maxProcesses' => 3],
            'supervisor-ai' => ['maxProcesses' => 2],
            'supervisor-analytics' => ['maxProcesses' => 1],
        ],

        'staging' => [
            'supervisor-parsing' => ['maxProcesses' => 1],
            'supervisor-ai' => ['maxProcesses' => 1],
            'supervisor-analytics' => ['maxProcesses' => 1],
        ],

        'local' => [
            'supervisor-parsing' => ['maxProcesses' => 1],
            'supervisor-ai' => ['maxProcesses' => 1],
            'supervisor-analytics' => ['maxProcesses' => 1],
        ],
    ],
];
