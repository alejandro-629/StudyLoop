<?php

declare(strict_types=1);

use App\Actions\Reviews\SubmitReview;
use App\Enums\RecallRating;
use App\Models\ItemReviewState;
use App\Models\ReviewLog;
use App\Support\Reviews\ReviewLogReplayer;
use App\Support\Reviews\SchedulerRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use StudyLoop\Scheduler\Fsrs;
use StudyLoop\Scheduler\Scheduler;
use StudyLoop\Scheduler\Sm2;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-04 15:00:00', 'UTC'));
});

it('uses SM-2 unless the flag selects FSRS', function (): void {
    expect(app(Scheduler::class))->toBeInstanceOf(Sm2::class);

    config(['studyloop.scheduler.algorithm' => 'fsrs']);

    expect(app(Scheduler::class))->toBeInstanceOf(Fsrs::class)
        ->and(app(SchedulerRegistry::class)->for('sm2'))->toBeInstanceOf(Sm2::class);
});

it('refuses an unknown algorithm', function (): void {
    config(['studyloop.scheduler.algorithm' => 'anki']);

    app(SchedulerRegistry::class)->default();
})->throws(InvalidArgumentException::class, 'Unknown scheduling algorithm "anki"');

it('schedules new cards with FSRS and stores stability and difficulty', function (): void {
    config(['studyloop.scheduler.algorithm' => 'fsrs']);
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);

    $outcome = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Good, reviewKey());

    // First Good answer: stability w2 = 2.3065 days → a 2-day interval.
    expect($outcome->dueOn())->toBe('2026-12-06')
        ->and(ReviewLog::query()->sole()->algorithm)->toBe('fsrs');

    $state = ItemReviewState::query()->sole();
    expect($state)
        ->algorithm->toBe('fsrs')
        ->interval_days->toBe(2)
        ->stability_microdays->toBe(2_306_500)
        ->difficulty_millionths->toBe(2_118_104)
        ->ease_hundredths->toBe(250);
});

it('keeps each card on the algorithm it started with when the flag changes', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc, 'short' => $short] = reviewDeck($instructor, $cohort);
    $submit = fn (int $itemId, int $stateVersion, array $response, ?RecallRating $rating) => app(SubmitReview::class)
        ->handle($learner, $cohort, $version->id, $itemId, $stateVersion, $response, $rating, reviewKey());

    // Started under SM-2.
    $submit($mc->id, 0, ['choice' => 1], RecallRating::Good);

    config(['studyloop.scheduler.algorithm' => 'fsrs']);
    $this->travelTo(Carbon::parse('2026-12-05 15:00:00', 'UTC'));
    $submit($mc->id, 1, ['choice' => 1], RecallRating::Good);
    // A card first reviewed now starts on FSRS.
    $submit($short->id, 0, ['text' => '304'], RecallRating::Easy);

    config(['studyloop.scheduler.algorithm' => 'sm2']);
    $this->travelTo(Carbon::parse('2026-12-08 15:00:00', 'UTC'));
    $submit($short->id, 1, ['text' => '304'], RecallRating::Good);

    $mcState = ItemReviewState::query()->where('item_id', $mc->id)->sole();
    $shortState = ItemReviewState::query()->where('item_id', $short->id)->sole();

    expect($mcState)
        ->algorithm->toBe('sm2')
        ->interval_days->toBe(6)
        ->stability_microdays->toBeNull()
        ->and($shortState)
        ->algorithm->toBe('fsrs')
        ->stability_microdays->not->toBeNull()
        ->and(ReviewLog::query()->where('item_id', $mc->id)->pluck('algorithm')->all())->toBe(['sm2', 'sm2'])
        ->and(ReviewLog::query()->where('item_id', $short->id)->pluck('algorithm')->all())->toBe(['fsrs', 'fsrs']);

    // Replays use each card's own algorithm whatever the flag says.
    $replayer = app(ReviewLogReplayer::class);
    expect($replayer->mismatches())->toBe([])
        ->and($replayer->rebuild($learner->id, $cohort->id, $short->id)->toArray())->toBe($shortState->toSchedulerState()->toArray());

    config(['studyloop.scheduler.algorithm' => 'fsrs']);
    expect(app(ReviewLogReplayer::class)->mismatches())->toBe([]);
    $this->artisan('reviews:verify')->assertExitCode(0);
});

it('reports a card whose logs name another algorithm or whose memory was edited', function (): void {
    config(['studyloop.scheduler.algorithm' => 'fsrs']);
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc, 'short' => $short] = reviewDeck($instructor, $cohort);
    $submit = app(SubmitReview::class);
    $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Good, reviewKey());
    $submit->handle($learner, $cohort, $version->id, $short->id, 0, ['text' => '304'], RecallRating::Good, reviewKey());

    $replayer = app(ReviewLogReplayer::class);
    expect($replayer->mismatches())->toBe([]);

    ItemReviewState::query()->where('item_id', $mc->id)->update(['stability_microdays' => 9_000_000]);
    ReviewLog::query()->where('item_id', $short->id)->update(['algorithm' => 'sm2']);

    expect(collect($replayer->mismatches())->pluck('item_id')->sort()->values()->all())->toBe(collect([$mc->id, $short->id])->sort()->values()->all());
    $this->artisan('reviews:verify')->assertExitCode(1);
});
