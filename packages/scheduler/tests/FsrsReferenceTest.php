<?php

declare(strict_types=1);

use StudyLoop\Scheduler\Fsrs;
use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\StudyDay;

/*
 * Cross-check against py-fsrs, the open-source reference implementation of
 * FSRS. tests/fixtures/fsrs-reference.json is written by
 * tools/fsrs_reference.py; every expected value comes from the reference,
 * none from this package.
 */

/**
 * @return array{algorithm: string, reference: array{package: string, version: string}, settings: array{parameters: list<float>, desiredRetention: float, maximumInterval: int, learningSteps: list<mixed>, relearningSteps: list<mixed>, fuzzing: bool}, cases: list<array{name: string, description: string, reviews: list<array{studyDay: string, rating: string, grade: int, expect: array{stability: float, difficulty: float, intervalDays: int, dueOn: string}}>}>}
 */
function fsrsReferenceFixture(): array
{
    $json = file_get_contents(__DIR__.'/fixtures/fsrs-reference.json');

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, array{0: array{name: string, description: string, reviews: list<array{studyDay: string, rating: string, grade: int, expect: array{stability: float, difficulty: float, intervalDays: int, dueOn: string}}>}}>
 */
function fsrsReferenceCases(): array
{
    $cases = [];

    foreach (fsrsReferenceFixture()['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

it('was produced by the reference with the settings this scheduler uses', function (): void {
    $fixture = fsrsReferenceFixture();

    expect($fixture['algorithm'])->toBe((new Fsrs)->algorithm())
        ->and($fixture['reference']['package'])->toContain('py-fsrs')
        ->and($fixture['settings']['parameters'])->toBe(Fsrs::PARAMETERS)
        ->and($fixture['settings']['desiredRetention'])->toBe(Fsrs::DESIRED_RETENTION)
        ->and($fixture['settings']['maximumInterval'])->toBe(Fsrs::MAX_INTERVAL_DAYS)
        ->and($fixture['settings']['learningSteps'])->toBe([])
        ->and($fixture['settings']['relearningSteps'])->toBe([])
        ->and($fixture['settings']['fuzzing'])->toBeFalse()
        ->and(count($fixture['cases']))->toBeGreaterThanOrEqual(30);
});

it('covers every rating, same-day, early, late and capped reviews', function (): void {
    $ratings = [];
    $sameDay = $early = $late = $capped = 0;

    foreach (fsrsReferenceFixture()['cases'] as $case) {
        $previous = null;
        foreach ($case['reviews'] as $review) {
            $ratings[$review['rating']] = true;
            if ($previous !== null) {
                $day = StudyDay::fromDate($review['studyDay']);
                $sameDay += (int) $day->equals(StudyDay::fromDate($previous['studyDay']));
                $early += (int) $day->isBefore(StudyDay::fromDate($previous['expect']['dueOn']));
                $late += (int) $day->isAfter(StudyDay::fromDate($previous['expect']['dueOn']));
            }
            $capped += (int) ($review['expect']['intervalDays'] === Fsrs::MAX_INTERVAL_DAYS);
            $previous = $review;
        }
    }

    expect(array_keys($ratings))->toEqualCanonicalizing(['again', 'hard', 'good', 'easy'])
        ->and($sameDay)->toBeGreaterThan(0)
        ->and($early)->toBeGreaterThan(0)
        ->and($late)->toBeGreaterThan(0)
        ->and($capped)->toBeGreaterThan(0);
});

it('matches the reference after every review', function (array $case): void {
    $fsrs = new Fsrs;
    $state = ReviewState::initial();

    foreach ($case['reviews'] as $index => $step) {
        $state = $fsrs->review($state, new Review(Grade::fromInt($step['grade']), StudyDay::fromDate($step['studyDay'])));
        $expect = $step['expect'];
        $where = sprintf('%s review %d', $case['name'], $index + 1);

        expect($state->memory)->not->toBeNull()
            // Stored values are rounded to millionths after each review while the
            // reference keeps full doubles, so the difference can build up over a
            // history: allowed up to 1e-5 (relative for stability). Intervals and
            // due days must match exactly.
            ->and(abs($state->memory->stability() - $expect['stability']))->toBeLessThanOrEqual(max(1e-5, $expect['stability'] * 1e-5), $where.' stability')
            ->and(abs($state->memory->difficulty() - $expect['difficulty']))->toBeLessThanOrEqual(1e-5, $where.' difficulty')
            ->and($state->intervalDays)->toBe($expect['intervalDays'], $where.' interval')
            ->and($state->dueOn?->toString())->toBe($expect['dueOn'], $where.' due day');
    }
})->with(fsrsReferenceCases());

it('replays each reference history to the same final state', function (array $case): void {
    $fsrs = new Fsrs;
    $reviews = array_map(
        fn (array $step): Review => new Review(Grade::fromInt($step['grade']), StudyDay::fromDate($step['studyDay'])),
        $case['reviews'],
    );

    $stepped = ReviewState::initial();
    foreach ($reviews as $review) {
        $stepped = $fsrs->review($stepped, $review);
    }

    expect($fsrs->replay($reviews)->toArray())->toBe($stepped->toArray());
})->with(fsrsReferenceCases());
