<?php

declare(strict_types=1);

use App\Models\ReviewLog;
use App\Support\Reviews\DueQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use StudyLoop\Scheduler\StudyDay;

require_once __DIR__.'/../Analytics/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
});

/**
 * SQLite's plan for each statement the callback runs.
 *
 * @return array<string, list<string>> statement => plan steps
 */
function queryPlans(Closure $callback): array
{
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[$query->sql] = $query->bindings;
    });
    $callback();

    $plans = [];
    foreach ($statements as $sql => $bindings) {
        $plans[$sql] = array_map(fn (object $row): string => (string) $row->detail, DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings));
    }

    return $plans;
}

it('answers every review page query from an index, never a table scan', function (): void {
    $staff = cohortWithStaff();
    $deck = reviewDeck($staff['instructor'], $staff['cohort']);
    answerCard($staff['learner'], $staff['cohort'], $deck['version'], $deck['mc'], true);
    $today = StudyDay::fromDate('2026-12-16');

    $plans = queryPlans(function () use ($staff, $today): void {
        DueQueue::for($staff['learner'], $staff['cohort'], $today);
        DueQueue::reviewedOn($staff['learner'], $staff['cohort'], $today);
    });

    expect($plans)->not->toBeEmpty();
    foreach ($plans as $sql => $steps) {
        foreach ($steps as $step) {
            expect($step)->not->toMatch('/^SCAN \w+$/', $sql);
        }
    }

    // The day's count narrows the index by the study day too, not only
    // by learner and cohort (DATE(study_day) = ? would stop at those two).
    $count = collect($plans)->first(fn (array $steps, string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'review_logs'));
    expect(implode("\n", $count))->toContain('study_day>? AND study_day<?');
});

it('counts only the answers given on the study day', function (): void {
    $staff = cohortWithStaff();
    $deck = reviewDeck($staff['instructor'], $staff['cohort']);
    $learner = $staff['learner'];
    $cohort = $staff['cohort'];

    // 03:59 belongs to the day before (study days start at 04:00).
    $this->travelTo(Carbon::parse('2026-12-16 03:59:00', 'UTC'));
    answerCard($learner, $cohort, $deck['version'], $deck['mc'], true);
    $this->travelTo(Carbon::parse('2026-12-16 04:00:00', 'UTC'));
    answerCard($learner, $cohort, $deck['version'], $deck['cloze'], true);
    $this->travelTo(Carbon::parse('2026-12-17 03:59:59', 'UTC'));
    answerCard($learner, $cohort, $deck['version'], $deck['short'], true);
    $this->travelTo(Carbon::parse('2026-12-17 04:00:00', 'UTC'));
    answerCard($learner, $cohort, $deck['version'], $deck['mc'], true, 1);

    expect(ReviewLog::query()->count())->toBe(4)
        ->and(DueQueue::reviewedOn($learner, $cohort, StudyDay::fromDate('2026-12-15')))->toBe(1)
        ->and(DueQueue::reviewedOn($learner, $cohort, StudyDay::fromDate('2026-12-16')))->toBe(2)
        ->and(DueQueue::reviewedOn($learner, $cohort, StudyDay::fromDate('2026-12-17')))->toBe(1)
        ->and(DueQueue::reviewedOn($learner, $cohort, StudyDay::fromDate('2026-12-18')))->toBe(0);
});

it('runs the load test on a small synthetic cohort and reconciles it', function (): void {
    $this->artisan('reviews:load-test', ['--learners' => 6, '--items' => 3, '--reviews' => 2, '--samples' => 3])
        ->expectsOutputToContain('Inserting 18 review states and 36 review logs')
        ->expectsOutputToContain('SEARCH review_logs USING COVERING INDEX review_logs_user_id_cohort_id_study_day_index')
        ->assertExitCode(0);

    expect(ReviewLog::query()->count())->toBe(36)
        ->and(DB::table('item_statistics')->sum('reviews'))->toBe(36);
});

it('refuses to load-test staging or production', function (string $environment): void {
    config(['app.env' => $environment]);

    $this->artisan('reviews:load-test', ['--learners' => 1, '--items' => 1, '--reviews' => 1, '--samples' => 1]);
})->with(['staging', 'production'])->throws(RuntimeException::class, 'scratch database only');
