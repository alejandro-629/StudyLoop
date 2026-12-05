<?php

declare(strict_types=1);

use App\Actions\Items\UpdateItem;
use App\Actions\Reviews\IdempotencyKeyReused;
use App\Actions\Reviews\ItemNotReviewable;
use App\Actions\Reviews\StaleReviewState;
use App\Actions\Reviews\SubmitReview;
use App\Enums\CohortRole;
use App\Enums\RecallRating;
use App\Models\Cohort;
use App\Models\ItemReviewState;
use App\Models\ReviewLog;
use App\Support\Reviews\AnswerGrader;
use App\Support\Reviews\ImmutableReviewLog;
use App\Support\Reviews\InvalidReviewResponse;
use App\Support\Reviews\ReviewLogReplayer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-04 15:00:00', 'UTC'));
});

it('stores the first answer with its log and schedules the card for tomorrow', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $key = reviewKey();

    $outcome = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Good, $key, 4200);

    expect($outcome->replayed)->toBeFalse()
        ->and($outcome->correct())->toBeTrue()
        ->and($outcome->dueOn())->toBe('2026-12-05')
        ->and($outcome->stateVersion())->toBe(1);

    $log = ReviewLog::query()->sole();
    expect($log)
        ->idempotency_key->toBe($key)
        ->state_version->toBe(0)
        ->grade->toBe(4)
        ->grading_rules->toBe(AnswerGrader::RULES_VERSION)
        ->item_version->toBe($mc->version)
        ->response->toBe(['choice' => 1])
        ->timezone->toBe('UTC')
        ->elapsed_ms->toBe(4200)
        ->algorithm->toBe('sm2')
        ->and($log->study_day->format('Y-m-d'))->toBe('2026-12-04');

    $state = ItemReviewState::query()->sole();
    expect($state)
        ->version->toBe(1)
        ->repetitions->toBe(1)
        ->interval_days->toBe(1)
        ->ease_hundredths->toBe(250)
        ->and($state->due_on?->format('Y-m-d'))->toBe('2026-12-05');
});

it('returns the first result for a repeated submit and stores one log', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'short' => $short] = reviewDeck($instructor, $cohort);
    $submit = app(SubmitReview::class);
    $key = reviewKey();

    $first = $submit->handle($learner, $cohort, $version->id, $short->id, 0, ['text' => '200'], null, $key);
    // The retry still carries the version the card had when it was shown.
    $again = $submit->handle($learner, $cohort, $version->id, $short->id, 0, ['text' => ' 200 '], null, $key);

    expect($again->replayed)->toBeTrue()
        ->and($again->log->id)->toBe($first->log->id)
        ->and($again->dueOn())->toBe($first->dueOn())
        ->and($again->expected)->toBe(['304'])
        ->and(ReviewLog::query()->count())->toBe(1)
        ->and(ItemReviewState::query()->sole()->version)->toBe(1);

    // Days later, after another review, the key still answers with the original result.
    $this->travel(2)->days();
    $submit->handle($learner, $cohort, $version->id, $short->id, 1, ['text' => '304'], RecallRating::Easy, reviewKey());
    $late = $submit->handle($learner, $cohort, $version->id, $short->id, 0, ['text' => '200'], null, $key);

    expect($late->replayed)->toBeTrue()
        ->and($late->dueOn())->toBe('2026-12-05')
        ->and(ReviewLog::query()->count())->toBe(2);
});

it('refuses a key reused for a different answer', function (array $change): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc, 'short' => $short] = reviewDeck($instructor, $cohort);
    $submit = app(SubmitReview::class);
    $key = reviewKey();

    $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Good, $key);

    $args = [
        'item' => $mc->id,
        'version' => 1,
        'response' => ['choice' => 1],
        'rating' => RecallRating::Good,
        ...($change === ['item' => 'short'] ? ['item' => $short->id, 'version' => 0, 'response' => ['text' => '304']] : $change),
    ];

    expect(fn () => $submit->handle($learner, $cohort, $version->id, $args['item'], $args['version'], $args['response'], $args['rating'], $key))
        ->toThrow(IdempotencyKeyReused::class);

    expect(ReviewLog::query()->count())->toBe(1)
        ->and(ItemReviewState::query()->where('item_id', $mc->id)->sole()->version)->toBe(1);
})->with([
    'other response' => [['response' => ['choice' => 0], 'rating' => null]],
    'other rating' => [['rating' => RecallRating::Easy]],
    'other card' => [['item' => 'short']],
]);

it('lets only one of two tabs answer the same card', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $submit = app(SubmitReview::class);
    [$tabA, $tabB] = [reviewKey(), reviewKey()];

    // Both tabs showed the card at version 0.
    $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Easy, $tabA);

    try {
        $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 0], null, $tabB);
        $this->fail('The second tab should have been refused.');
    } catch (StaleReviewState $stale) {
        expect($stale->currentVersion)->toBe(1);
    }

    expect(ReviewLog::query()->count())->toBe(1)
        ->and(ReviewLog::query()->sole()->idempotency_key)->toBe($tabA)
        ->and(ItemReviewState::query()->sole())->version->toBe(1)->ease_hundredths->toBe(260);

    // The winning tab's retry is still a replay, not a conflict.
    expect($submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], RecallRating::Easy, $tabA)->replayed)->toBeTrue();
});

it('backs the state version up with a unique index', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $outcome = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, reviewKey());

    $copy = $outcome->log->replicate()->fill(['idempotency_key' => reviewKey()]);

    expect(fn () => $copy->save())->toThrow(UniqueConstraintViolationException::class);
});

it('keeps review logs append-only', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $log = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, reviewKey())->log;

    expect(fn () => $log->update(['grade' => 5]))->toThrow(ImmutableReviewLog::class)
        ->and(fn () => $log->delete())->toThrow(ImmutableReviewLog::class);
});

it('dates answers by the learner’s 04:00 study day', function (string $timezone, string $utc, string $studyDay, string $dueOn): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $learner->update(['timezone' => $timezone]);
    $this->travelTo(Carbon::parse($utc, 'UTC'));

    $outcome = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, reviewKey());

    expect($outcome->log->study_day->format('Y-m-d'))->toBe($studyDay)
        ->and($outcome->log->timezone)->toBe($timezone)
        ->and($outcome->dueOn())->toBe($dueOn);
})->with([
    'Bogotá 03:59 counts as the day before' => ['America/Bogota', '2026-12-05 08:59:00', '2026-12-04', '2026-12-05'],
    'Bogotá 04:00 starts the new day' => ['America/Bogota', '2026-12-05 09:00:00', '2026-12-05', '2026-12-06'],
    'Tokyo New Year 01:30 is still 31 December' => ['Asia/Tokyo', '2026-12-31 16:30:00', '2026-12-31', '2027-01-01'],
    'Madrid on the spring clock change' => ['Europe/Madrid', '2027-03-28 02:30:00', '2027-03-28', '2027-03-29'],
    'UTC late evening' => ['UTC', '2026-12-04 23:59:59', '2026-12-04', '2026-12-05'],
]);

it('never dates an answer before the previous one after a timezone change', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $submit = app(SubmitReview::class);

    $learner->update(['timezone' => 'Asia/Tokyo']);
    $this->travelTo(Carbon::parse('2026-12-04 20:00:00', 'UTC')); // 05:00 on 5 December in Tokyo
    $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, reviewKey());

    $learner->update(['timezone' => 'America/Bogota']);
    $this->travel(1)->hour(); // 16:00 on 4 December in Bogotá
    $second = $submit->handle($learner, $cohort, $version->id, $mc->id, 1, ['choice' => 1], null, reviewKey());

    expect($second->log->study_day->format('Y-m-d'))->toBe('2026-12-05')
        ->and($second->dueOn())->toBe('2026-12-11');
});

it('grades against the published snapshot, not later edits', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'short' => $short] = reviewDeck($instructor, $cohort);

    app(UpdateItem::class)->handle($instructor, $short, $short->version, ['prompt' => $short->prompt, 'accepted_answers' => ['304 only']]);

    $outcome = app(SubmitReview::class)->handle($learner, $cohort, $version->id, $short->id, 0, ['text' => '304'], null, reviewKey());

    expect($outcome->correct())->toBeTrue()
        ->and($outcome->log->item_version)->toBe(1);
});

it('refuses cards outside the cohort’s decks and malformed input', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort, 'course' => $course] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc] = reviewDeck($instructor, $cohort);
    $otherCohort = Cohort::factory()->for($course)->create();
    $otherCohort->members()->attach($instructor, ['role' => CohortRole::Instructor->value]);
    ['version' => $otherVersion, 'mc' => $otherItem] = reviewDeck($instructor, $otherCohort, 'Other');
    $submit = app(SubmitReview::class);

    expect(fn () => $submit->handle($learner, $cohort, $otherVersion->id, $otherItem->id, 0, ['choice' => 1], null, reviewKey()))->toThrow(ItemNotReviewable::class)
        ->and(fn () => $submit->handle($learner, $cohort, $version->id, $otherItem->id, 0, ['choice' => 1], null, reviewKey()))->toThrow(ItemNotReviewable::class)
        ->and(fn () => $submit->handle($learner, $cohort, 999_999, $mc->id, 0, ['choice' => 1], null, reviewKey()))->toThrow(ItemNotReviewable::class)
        ->and(fn () => $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 9], null, reviewKey()))->toThrow(InvalidReviewResponse::class)
        ->and(fn () => $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, 'short'))->toThrow(InvalidReviewResponse::class)
        ->and(fn () => $submit->handle($learner, $cohort, $version->id, $mc->id, 0, ['choice' => 1], null, str_repeat('k', 16).'/'))->toThrow(InvalidReviewResponse::class);

    expect(ReviewLog::query()->count())->toBe(0)
        ->and(ItemReviewState::query()->count())->toBe(0);
});

it('rebuilds every stored state from the logs', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['version' => $version, 'mc' => $mc, 'cloze' => $cloze, 'short' => $short] = reviewDeck($instructor, $cohort);
    $learner->update(['timezone' => 'America/Bogota']);
    $submit = app(SubmitReview::class);

    // Three weeks of mixed answers at varying local times, including after midnight.
    $answers = [
        [$mc->id, ['choice' => 1], RecallRating::Good],
        [$cloze->id, ['blanks' => ['ETag', 'refresh']], null],
        [$short->id, ['text' => '304'], RecallRating::Hard],
        [$mc->id, ['choice' => 0], null],
        [$cloze->id, ['blanks' => ['entity tag', 'revalidate']], RecallRating::Easy],
        [$short->id, ['text' => ''], null],
        [$mc->id, ['choice' => 1], RecallRating::Easy],
    ];
    $versions = [];
    $start = Carbon::parse('2026-12-04 05:30:00', 'UTC'); // 00:30 in Bogotá → still 3 December
    for ($day = 0; $day < 21; $day++) {
        [$itemId, $response, $rating] = $answers[$day % count($answers)];
        $this->travelTo($start->copy()->addDays($day)->addHours(($day * 5) % 24));
        $versions[$itemId] ??= 0;
        $submit->handle($learner, $cohort, $version->id, $itemId, $versions[$itemId], $response, $rating, reviewKey());
        $versions[$itemId]++;
    }

    $replayer = app(ReviewLogReplayer::class);
    expect(ReviewLog::query()->count())->toBe(21)
        ->and($replayer->mismatches())->toBe([]);

    foreach (ItemReviewState::query()->get() as $state) {
        expect($replayer->rebuild($learner->id, $cohort->id, $state->item_id)->toArray())->toBe($state->toSchedulerState()->toArray())
            ->and($state->version)->toBe(ReviewLog::query()->where('item_id', $state->item_id)->count());
    }

    $this->artisan('reviews:verify')->assertExitCode(0);

    // A state edited behind the logs' back is reported.
    ItemReviewState::query()->where('item_id', $mc->id)->update(['interval_days' => 99]);
    expect($replayer->mismatches())->toHaveCount(1);
    $this->artisan('reviews:verify', ['--user' => $learner->id])->assertExitCode(1);
});
