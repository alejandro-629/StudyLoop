<?php

declare(strict_types=1);

use StudyLoop\Scheduler\Fsrs;
use StudyLoop\Scheduler\FsrsMemory;
use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\InvalidReviewInput;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\Sm2;
use StudyLoop\Scheduler\StudyDay;

function fsrsReview(int $grade, string $day): Review
{
    return new Review(Grade::fromInt($grade), StudyDay::fromDate($day));
}

it('maps grades to FSRS ratings', function (int $grade, int $rating): void {
    expect(Fsrs::rating(Grade::fromInt($grade)))->toBe($rating);
})->with([
    'blackout' => [0, 1],
    'incorrect' => [1, 1],
    'familiar miss' => [2, 1],
    'hard' => [3, 2],
    'good' => [4, 3],
    'easy' => [5, 4],
]);

it('treats every miss grade the same', function (): void {
    $fsrs = new Fsrs;

    $states = array_map(
        fn (int $grade): array => $fsrs->replay([fsrsReview(4, '2026-12-01'), fsrsReview($grade, '2026-12-04')])->toArray(),
        [0, 1, 2],
    );

    expect($states[1])->toBe($states[0])->and($states[2])->toBe($states[0]);
});

it('starts new items from the initial stability of the rating', function (): void {
    $state = (new Fsrs)->review(ReviewState::initial(), fsrsReview(4, '2026-12-01'));

    expect($state->toArray())->toBe([
        'repetitions' => 1,
        'intervalDays' => 2,
        'ease' => '2.50',
        'dueOn' => '2026-12-03',
        'lastReviewedOn' => '2026-12-01',
        'reviewCount' => 1,
        'stability' => '2.306500',
        'difficulty' => '2.118104',
    ]);
});

it('resets repetitions on a miss and counts consecutive correct answers', function (): void {
    $fsrs = new Fsrs;
    $state = $fsrs->replay([fsrsReview(4, '2026-12-01'), fsrsReview(5, '2026-12-03'), fsrsReview(3, '2026-12-20')]);
    expect($state->repetitions)->toBe(3);

    $missed = $fsrs->review($state, fsrsReview(1, '2027-01-30'));
    expect($missed->repetitions)->toBe(0)
        ->and($missed->memory?->stability())->toBeLessThan($state->memory?->stability() ?? 0.0);
});

it('rewards late successful reviews more than early ones', function (): void {
    $fsrs = new Fsrs;
    $state = $fsrs->replay([fsrsReview(4, '2026-12-01'), fsrsReview(4, '2026-12-03')]);
    $due = $state->dueOn;
    expect($due)->not->toBeNull();

    $early = $fsrs->review($state, new Review(Grade::CorrectAfterHesitation, $state->lastReviewedOn?->addDays(1) ?? $due));
    $onTime = $fsrs->review($state, new Review(Grade::CorrectAfterHesitation, $due));
    $late = $fsrs->review($state, new Review(Grade::CorrectAfterHesitation, $due->addDays(30)));

    expect($early->memory?->stability())->toBeLessThan($onTime->memory?->stability() ?? 0.0)
        ->and($onTime->memory?->stability())->toBeLessThan($late->memory?->stability() ?? 0.0);
});

it('never shortens stability on a same-day correct answer', function (int $grade): void {
    $fsrs = new Fsrs;
    $state = $fsrs->review(ReviewState::initial(), fsrsReview(4, '2026-12-01'));
    $again = $fsrs->review($state, fsrsReview($grade, '2026-12-01'));

    expect($again->memory?->stabilityMicrodays)->toBeGreaterThanOrEqual($state->memory?->stabilityMicrodays ?? PHP_INT_MAX)
        ->and($again->lastReviewedOn?->toString())->toBe('2026-12-01');
})->with([3, 4, 5]);

it('refuses a review dated before the previous one', function (): void {
    $fsrs = new Fsrs;
    $state = $fsrs->review(ReviewState::initial(), fsrsReview(4, '2026-12-05'));

    $fsrs->review($state, fsrsReview(4, '2026-12-04'));
})->throws(InvalidReviewInput::class, 'cannot follow');

it('refuses to continue a state that SM-2 scheduled', function (): void {
    $sm2State = (new Sm2)->review(ReviewState::initial(), fsrsReview(4, '2026-12-01'));

    (new Fsrs)->review($sm2State, fsrsReview(4, '2026-12-02'));
})->throws(InvalidReviewInput::class, 'not scheduled by FSRS');

it('keeps intervals between 1 day and the cap', function (): void {
    $fsrs = new Fsrs;

    expect($fsrs->nextInterval(0.001))->toBe(1)
        ->and($fsrs->nextInterval(1e9))->toBe(Fsrs::MAX_INTERVAL_DAYS)
        ->and($fsrs->retrievability(0, 5.0))->toBe(1.0)
        ->and($fsrs->retrievability(10, 10.0))->toEqualWithDelta(0.9, 1e-12);
});

it('validates and formats the memory state', function (): void {
    expect(FsrsMemory::fromFloats(0.0000001, 0.5)->toArray())->toBe(['stability' => '0.001000', 'difficulty' => '1.000000'])
        ->and(FsrsMemory::fromFloats(12.3456785, 11.0)->toArray())->toBe(['stability' => '12.345679', 'difficulty' => '10.000000']);

    expect(fn () => new FsrsMemory(999, 5_000_000))->toThrow(InvalidReviewInput::class)
        ->and(fn () => new FsrsMemory(1_000, 10_000_001))->toThrow(InvalidReviewInput::class)
        ->and(fn () => new ReviewState(0, 0, 250, null, null, 0, new FsrsMemory(1_000, 5_000_000)))->toThrow(InvalidReviewInput::class);
});
