<?php

declare(strict_types=1);

use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\Sm2;
use StudyLoop\Scheduler\StudyDay;

/**
 * @return array{algorithm: string, rules: list<string>, cases: list<array{name: string, description: string, timezone: string, reviews: list<array{at: string, grade: int, expect: array<string, int|string>}>}>}
 */
function sm2GoldenFixture(): array
{
    $json = file_get_contents(__DIR__.'/fixtures/sm2-golden.json');

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, array{0: array{name: string, description: string, timezone: string, reviews: list<array{at: string, grade: int, expect: array<string, int|string>}>}}>
 */
function sm2GoldenCases(): array
{
    $cases = [];

    foreach (sm2GoldenFixture()['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

/**
 * @param  array{timezone: string, reviews: list<array{at: string, grade: int, expect: array<string, int|string>}>}  $case
 * @return list<Review>
 */
function sm2GoldenReviews(array $case): array
{
    $timezone = new DateTimeZone($case['timezone']);

    return array_map(
        fn (array $review): Review => new Review(
            Grade::fromInt($review['grade']),
            StudyDay::at(new DateTimeImmutable($review['at']), $timezone),
        ),
        $case['reviews'],
    );
}

it('is a fixture for this algorithm with at least one review per case', function (): void {
    $fixture = sm2GoldenFixture();

    expect($fixture['algorithm'])->toBe((new Sm2)->algorithm())
        ->and($fixture['cases'])->not->toBeEmpty()
        ->and(array_unique(array_column($fixture['cases'], 'name')))->toHaveCount(count($fixture['cases']));

    foreach ($fixture['cases'] as $case) {
        expect($case['reviews'])->not->toBeEmpty();
    }
});

it('matches every golden step exactly', function (array $case): void {
    $scheduler = new Sm2;
    $state = ReviewState::initial();

    foreach (sm2GoldenReviews($case) as $index => $review) {
        $state = $scheduler->review($state, $review);
        $expected = $case['reviews'][$index]['expect'];

        expect([
            'studyDay' => $review->reviewedOn->toString(),
            'repetitions' => $state->repetitions,
            'intervalDays' => $state->intervalDays,
            'ease' => $state->easeFactor(),
            'dueOn' => $state->dueOn?->toString(),
        ])->toBe($expected, sprintf('%s, review %d', $case['name'], $index + 1))
            ->and($state->reviewCount)->toBe($index + 1);
    }
})->with(sm2GoldenCases());

it('rebuilds the final golden state by replaying the history', function (array $case): void {
    $scheduler = new Sm2;
    $reviews = sm2GoldenReviews($case);

    $stepped = ReviewState::initial();
    foreach ($reviews as $review) {
        $stepped = $scheduler->review($stepped, $review);
    }

    $replayed = $scheduler->replay($reviews);

    expect($replayed->equals($stepped))->toBeTrue()
        ->and($replayed->dueOn?->toString())->toBe(end($case['reviews'])['expect']['dueOn'])
        ->and($scheduler->replay(new ArrayIterator($reviews))->equals($replayed))->toBeTrue();
})->with(sm2GoldenCases());
