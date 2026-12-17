<?php

declare(strict_types=1);

use App\Actions\Materials\UploadMaterialVersion;
use App\Enums\MaterialFormat;
use App\Jobs\DraftItemsForSection;
use App\Jobs\ParseMaterialVersion;
use App\Jobs\RollupCohortAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * @return array<string, array<string, mixed>>
 */
function supervisors(): array
{
    /** @var array<string, array<string, mixed>> $defaults */
    $defaults = config('horizon.defaults');

    return $defaults;
}

it('sends material parsing to the parsing queue', function (): void {
    Storage::fake('local');
    Queue::fake();
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    app(UploadMaterialVersion::class)->handle(
        $instructor, $course, UploadedFile::fake()->createWithContent('notes.md', "# A\nText."), MaterialFormat::Markdown, 'text/markdown', null, 'Notes',
    );

    Queue::assertPushedOn('parsing', ParseMaterialVersion::class);
});

it('sends AI drafting to the ai queue', function (): void {
    expect((new DraftItemsForSection(1))->queue)->toBe('ai')
        ->and((new ParseMaterialVersion(1))->queue)->toBe('parsing')
        ->and((new RollupCohortAnalytics(1, '2026-12-16T00:00:00+00:00'))->queue)->toBe('analytics');
});

it('follows renamed queues from the environment config', function (): void {
    config(['studyloop.queues.ai' => 'ai-eu']);

    expect((new DraftItemsForSection(1))->queue)->toBe('ai-eu');
});

it('runs one supervisor per queue and serves every queue a job uses', function (): void {
    $served = collect(supervisors())->flatMap(fn (array $supervisor): array => $supervisor['queue'])->all();

    expect(array_keys(supervisors()))->toBe(['supervisor-parsing', 'supervisor-ai', 'supervisor-analytics'])
        ->and($served)->toContain('parsing', 'ai', 'analytics', 'default')
        ->and(count($served))->toBe(count(array_unique($served)));

    foreach (['production', 'staging', 'local'] as $environment) {
        expect(array_keys(config("horizon.environments.{$environment}")))->toBe(array_keys(supervisors()));
    }
});

it('keeps job timeouts below supervisor timeouts and both below retry_after', function (): void {
    $retryAfter = (int) config('queue.connections.redis.retry_after');
    $supervisorFor = fn (string $queue): array => collect(supervisors())
        ->first(fn (array $supervisor): bool => in_array($queue, $supervisor['queue'], true));

    $jobs = [
        'parsing' => new ParseMaterialVersion(1),
        'ai' => new DraftItemsForSection(1),
        'analytics' => new RollupCohortAnalytics(1, '2026-12-16T00:00:00+00:00'),
    ];

    foreach ($jobs as $queue => $job) {
        $supervisor = $supervisorFor($queue);

        expect($job->timeout)->toBeLessThan($supervisor['timeout'])
            ->and($job->tries)->toBeGreaterThan(1)
            ->and($job->backoff)->not->toBeEmpty();
    }

    foreach (supervisors() as $supervisor) {
        expect($supervisor['timeout'])->toBeLessThan($retryAfter);
    }
});

it('gives the drafting job more time than the slowest model provider', function (): void {
    $slowest = collect(config('studyloop.ai.providers'))->max(fn (array $provider): int => (int) $provider['timeout_seconds']);

    expect((new DraftItemsForSection(1))->timeout)->toBeGreaterThan($slowest);
});
