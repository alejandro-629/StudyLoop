<?php

declare(strict_types=1);

use App\Support\Logging\RedactSensitiveData;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

/*
| Logging. Every channel below is tapped with RedactSensitiveData, so
| passwords, tokens, course content, answers and e-mail addresses never
| reach a log line, whichever channel is in use. Each line carries the
| request ID (`extra.request_id`, also sent back as `X-Request-Id`), and
| queued jobs log with the ID of the request that dispatched them.
|
| Staging and production use `LOG_CHANNEL=json`: one JSON object per line
| on stderr, for the platform's log collector. Channels not listed here
| (slack, syslog, …) come from the framework defaults without the tap.
| See docs/operations/queues-and-logging.md.
*/

return [

    'default' => env('LOG_CHANNEL', 'stack'),

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    'channels' => [

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
            'tap' => [RedactSensitiveData::class],
        ],

        'json' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'info'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => env('LOG_JSON_STREAM', 'php://stderr'),
            ],
            'formatter' => JsonFormatter::class,
            'formatter_with' => [
                'batchMode' => JsonFormatter::BATCH_MODE_NEWLINES,
                'appendNewline' => true,
                'includeStacktraces' => false,
            ],
            'tap' => [RedactSensitiveData::class],
        ],

    ],

];
