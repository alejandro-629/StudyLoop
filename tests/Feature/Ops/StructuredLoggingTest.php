<?php

declare(strict_types=1);

use App\Http\Middleware\AssignRequestId;
use App\Support\Logging\RedactSensitiveData;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

final class LogsFromQueue implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Log::info('queued work', ['material_version_id' => 9]);
    }
}

/**
 * Sends the json channel to a temporary file and returns a reader for the
 * decoded lines.
 *
 * @return Closure(): list<array<string, mixed>>
 */
function jsonLog(): Closure
{
    $path = tempnam(sys_get_temp_dir(), 'studyloop-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $path, 'logging.channels.json.level' => 'debug']);
    Log::forgetChannel('json');

    return function () use ($path): array {
        $lines = array_filter(explode("\n", (string) file_get_contents($path)));

        return array_values(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    };
}

beforeEach(function (): void {
    Route::get('/_test/log', function () {
        Log::info('Signed in ana@example.edu', ['user_id' => 4, 'password' => 'hunter2', 'answer' => 'no-store']);
        LogsFromQueue::dispatch();

        return response('ok');
    });
});

it('writes one redacted JSON object per line with the request id', function (): void {
    $read = jsonLog();

    $response = $this->get('/_test/log')->assertOk();
    $id = $response->headers->get(AssignRequestId::HEADER);
    [$line] = array_values(array_filter($read(), fn (array $line): bool => str_starts_with($line['message'], 'Signed in')));

    expect($id)->toMatch('/\A[0-9a-z]{26}\z/')
        ->and($line['message'])->toBe('Signed in [email]')
        ->and($line['context'])->toBe(['user_id' => 4, 'password' => '[redacted]', 'answer' => '[redacted]'])
        ->and($line['extra']['request_id'])->toBe($id)
        ->and($line['level_name'])->toBe('INFO');
});

it('carries the request id into jobs the request dispatched', function (): void {
    $read = jsonLog();

    $this->withHeader(AssignRequestId::HEADER, 'edge-4f2a9c1d')->get('/_test/log')->assertOk();
    [$line] = array_values(array_filter($read(), fn (array $line): bool => $line['message'] === 'queued work'));

    expect($line['extra']['request_id'])->toBe('edge-4f2a9c1d')
        ->and($line['extra']['queue_job'])->toMatchArray(['name' => LogsFromQueue::class, 'attempt' => 1]);
});

it('keeps a well-formed incoming request id and replaces anything else', function (string $incoming, bool $kept): void {
    $id = $this->withHeader(AssignRequestId::HEADER, $incoming)->get('/health')->headers->get(AssignRequestId::HEADER);

    expect($id === $incoming)->toBe($kept)
        ->and($id)->toMatch('/\A[A-Za-z0-9._:=\-]{8,64}\z/');
})->with([
    'load balancer id' => ['Root=1-67891233-abcdef012345678912345678', true],
    'uuid' => ['3f2504e0-4f89-11d3-9a0c-0305e82c3301', true],
    'too short' => ['abc', false],
    'too long' => [str_repeat('a', 65), false],
    'log injection' => ["abcdefgh\nlevel=ERROR", false],
    'markup' => ['<script>alert(1)</script>', false],
]);

it('does not leak one request id into the next request', function (): void {
    $first = $this->get('/health')->headers->get(AssignRequestId::HEADER);
    $second = $this->get('/health')->headers->get(AssignRequestId::HEADER);

    expect($first)->not->toBe($second);
});

it('taps every file and stream channel with the redactor', function (): void {
    foreach (['single', 'daily', 'stderr', 'json'] as $channel) {
        expect(config("logging.channels.{$channel}.tap"))->toBe([RedactSensitiveData::class]);
    }
});
