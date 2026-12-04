<?php

declare(strict_types=1);

use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\InvalidReviewInput;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\Scheduler;
use StudyLoop\Scheduler\Sm2;
use StudyLoop\Scheduler\StudyDay;

function sm2Review(int $grade, string $day): Review
{
    return new Review(Grade::fromInt($grade), StudyDay::fromDate($day));
}

describe('ease factor', function (): void {
    it('changes by the SM-2 formula for each grade', function (int $grade, int $expected): void {
        expect(Sm2::nextEase(250, Grade::fromInt($grade)))->toBe($expected);
    })->with([
        'blackout −0.80' => [0, 170],
        'incorrect −0.54' => [1, 196],
        'familiar −0.32' => [2, 218],
        'difficult −0.14' => [3, 236],
        'hesitation ±0' => [4, 250],
        'perfect +0.10' => [5, 260],
    ]);

    it('never drops below 1.30', function (int $grade): void {
        expect(Sm2::nextEase(130, Grade::fromInt($grade)))->toBe(130)
            ->and(Sm2::nextEase(140, Grade::fromInt($grade)))->toBe(130);
    })->with([0, 1, 2, 3]);

    it('has no upper limit', function (): void {
        expect(Sm2::nextEase(400, Grade::Perfect))->toBe(410);
    });
});

describe('reviews', function (): void {
    it('starts new items with ease 2.50 and no due date, due at once', function (): void {
        $state = ReviewState::initial();

        expect($state->isNew())->toBeTrue()
            ->and($state->easeFactor())->toBe('2.50')
            ->and($state->dueOn)->toBeNull()
            ->and($state->isDueOn(StudyDay::fromDate('2026-11-20')))->toBeTrue();
    });

    it('is due on and after its due day only', function (): void {
        $state = (new Sm2)->review(ReviewState::initial(), sm2Review(4, '2026-11-20'));

        expect($state->isDueOn(StudyDay::fromDate('2026-11-20')))->toBeFalse()
            ->and($state->isDueOn(StudyDay::fromDate('2026-11-21')))->toBeTrue()
            ->and($state->isDueOn(StudyDay::fromDate('2026-12-01')))->toBeTrue();
    });

    it('rounds the interval half up', function (): void {
        $state = new ReviewState(9, 185, 130, StudyDay::fromDate('2028-06-05'), StudyDay::fromDate('2027-12-03'), 9);

        expect((new Sm2)->review($state, sm2Review(3, '2028-06-05'))->intervalDays)->toBe(241);
    });

    it('allows several reviews on the same study day', function (): void {
        $state = (new Sm2)->replay([sm2Review(5, '2026-11-20'), sm2Review(5, '2026-11-20')]);

        expect($state->repetitions)->toBe(2)
            ->and($state->dueOn?->toString())->toBe('2026-11-26');
    });

    it('refuses a review dated before the previous one and leaves the state alone', function (): void {
        $scheduler = new Sm2;
        $state = $scheduler->review(ReviewState::initial(), sm2Review(4, '2026-11-20'));
        $before = $state->toArray();

        expect(fn () => $scheduler->review($state, sm2Review(4, '2026-11-19')))
            ->toThrow(InvalidReviewInput::class, 'cannot follow')
            ->and($state->toArray())->toBe($before);
    });

    it('refuses an out-of-order history on replay', function (): void {
        expect(fn () => (new Sm2)->replay([sm2Review(4, '2026-11-20'), sm2Review(4, '2026-11-18')]))
            ->toThrow(InvalidReviewInput::class);
    });

    it('replays an empty history to a new item', function (): void {
        expect((new Sm2)->replay([])->equals(ReviewState::initial()))->toBeTrue();
    });

    it('gives the same result for the same history every time', function (): void {
        $history = [sm2Review(5, '2026-11-01'), sm2Review(2, '2026-11-02'), sm2Review(4, '2026-11-03'), sm2Review(5, '2026-11-04')];
        $scheduler = new Sm2;

        expect($scheduler->replay($history)->toArray())->toBe($scheduler->replay($history)->toArray());
    });

    it('is a Scheduler identified as sm2', function (): void {
        expect(new Sm2)->toBeInstanceOf(Scheduler::class)
            ->and((new Sm2)->algorithm())->toBe('sm2');
    });
});

describe('state validation', function (): void {
    it('rejects impossible states', function (Closure $make, string $message): void {
        expect($make)->toThrow(InvalidReviewInput::class, $message);
    })->with([
        'negative interval' => [fn () => new ReviewState(0, -1, 250, null, null, 0), 'negative'],
        'ease below the floor' => [fn () => new ReviewState(0, 0, 129, null, null, 0), '1.29'],
        'due date without a review' => [fn () => new ReviewState(0, 0, 250, StudyDay::fromDate('2026-11-20'), null, 0), 'exactly when'],
        'reviews without dates' => [fn () => new ReviewState(1, 1, 250, null, null, 1), 'exactly when'],
    ]);

    it('prints the ease with two decimals', function (int $hundredths, string $expected): void {
        $state = new ReviewState(1, 1, $hundredths, StudyDay::fromDate('2026-11-21'), StudyDay::fromDate('2026-11-20'), 1);

        expect($state->easeFactor())->toBe($expected);
    })->with([[130, '1.30'], [205, '2.05'], [250, '2.50'], [1000, '10.00']]);
});
