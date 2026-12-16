<?php

declare(strict_types=1);

use App\Support\Analytics\FirstAttempt;
use App\Support\Analytics\ItemFigures;
use App\Support\Analytics\ItemStatisticsCalculator;

/**
 * Attempts from a grid: item id => [learner id => correct].
 *
 * @param  array<int, array<int, bool>>  $grid
 * @return list<FirstAttempt>
 */
function attemptsFrom(array $grid, int $version = 1): array
{
    $attempts = [];
    foreach ($grid as $item => $learners) {
        foreach ($learners as $learner => $correct) {
            $attempts[] = new FirstAttempt($learner, $item, $version, $correct);
        }
    }

    return $attempts;
}

/**
 * Five learners (1–5) and three items of falling first-try success.
 *
 * @return array<int, array<int, bool>>
 */
function workedGrid(): array
{
    return [
        1 => [1 => true, 2 => true, 3 => true, 4 => false, 5 => false],
        2 => [1 => true, 2 => true, 3 => false, 4 => false, 5 => false],
        3 => [1 => true, 2 => false, 3 => false, 4 => false, 5 => false],
    ];
}

it('computes difficulty and corrected point-biserial discrimination for the worked example', function (): void {
    // Hand-computed in docs/analytics/item-statistics.md.
    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom(workedGrid()));

    expect(array_map(fn (ItemFigures $f): array => [$f->itemId, $f->learners, $f->firstCorrect, $f->difficultyPermille, $f->discriminationMilli, $f->discriminationLearners, $f->discriminationNote], $figures))
        ->toBe([
            [1, 5, 3, 600, 612, 5, null],
            [2, 5, 2, 400, 764, 5, null],
            [3, 5, 1, 200, 559, 5, null],
        ]);
});

it('does not depend on the order of the attempts', function (): void {
    $attempts = attemptsFrom(workedGrid());
    $calculator = new ItemStatisticsCalculator(5);
    $expected = $calculator->calculate($attempts);

    mt_srand(7);
    for ($i = 0; $i < 10; $i++) {
        shuffle($attempts);
        expect($calculator->calculate($attempts))->toEqual($expected);
    }
});

it('gives negative discrimination when stronger learners miss the item', function (): void {
    $grid = workedGrid();
    $grid[4] = [1 => false, 2 => false, 3 => true, 4 => true, 5 => true];

    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom($grid));

    expect($figures[3]->itemId)->toBe(4)
        ->and($figures[3]->difficultyPermille)->toBe(600)
        ->and($figures[3]->discriminationMilli)->toBeLessThan(-500);
});

it('suppresses groups below the minimum and derives nothing from them', function (): void {
    $grid = workedGrid();
    unset($grid[1][5]);

    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom($grid));

    expect($figures[0])->toEqual(new ItemFigures(1, 1, 4, 3, true, null, null, 0, ItemStatisticsCalculator::NOTE_SUPPRESSED))
        ->and($figures[1]->suppressed)->toBeFalse();
});

it('shows a group of exactly the minimum size', function (): void {
    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom(workedGrid()));
    $smaller = (new ItemStatisticsCalculator(6))->calculate(attemptsFrom(workedGrid()));

    expect($figures[0]->suppressed)->toBeFalse()
        ->and($smaller[0]->suppressed)->toBeTrue();
});

it('rounds difficulty half up', function (): void {
    // 1 of 8 = 125 exactly; 1 of 6 = 166.67 → 167; 5 of 6 = 833.33 → 833.
    $eight = attemptsFrom([1 => array_fill_keys(range(1, 8), false)]);
    $eight[0] = new FirstAttempt(1, 1, 1, true);
    $six = attemptsFrom([1 => [1 => true, 2 => false, 3 => false, 4 => false, 5 => false, 6 => false]]);
    $five = attemptsFrom([1 => [1 => true, 2 => true, 3 => true, 4 => true, 5 => true, 6 => false]]);

    $calculator = new ItemStatisticsCalculator(5);

    expect($calculator->calculate($eight)[0]->difficultyPermille)->toBe(125)
        ->and($calculator->calculate($six)[0]->difficultyPermille)->toBe(167)
        ->and($calculator->calculate($five)[0]->difficultyPermille)->toBe(833);
});

it('explains why discrimination is missing', function (array $grid, string $note): void {
    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom($grid));

    expect($figures[0]->discriminationMilli)->toBeNull()
        ->and($figures[0]->discriminationNote)->toBe($note)
        ->and($figures[0]->difficultyPermille)->not->toBeNull();
})->with([
    'only one item' => [[1 => [1 => true, 2 => true, 3 => false, 4 => false, 5 => false]], ItemStatisticsCalculator::NOTE_TOO_FEW_WITH_OTHER_ITEMS],
    'everyone correct' => [[1 => array_fill_keys(range(1, 5), true), 2 => [1 => true, 2 => false, 3 => true, 4 => false, 5 => true]], ItemStatisticsCalculator::NOTE_NO_VARIATION],
    'equal rest scores' => [[1 => [1 => true, 2 => true, 3 => false, 4 => false, 5 => false], 2 => array_fill_keys(range(1, 5), true)], ItemStatisticsCalculator::NOTE_EQUAL_OTHER_SCORES],
]);

it('leaves learners who answered no other item out of discrimination only', function (): void {
    $grid = workedGrid();
    $grid[1][6] = true;

    $figures = (new ItemStatisticsCalculator(5))->calculate(attemptsFrom($grid));

    expect($figures[0]->learners)->toBe(6)
        ->and($figures[0]->difficultyPermille)->toBe(667)
        ->and($figures[0]->discriminationLearners)->toBe(5)
        ->and($figures[0]->discriminationMilli)->toBe(612);
});

it('leaves every version of the same item out of the rest score', function (): void {
    // Version 2 of item 1 must not count as "another item" for version 1.
    $attempts = [...attemptsFrom(workedGrid()), ...attemptsFrom([1 => [1 => false, 2 => false, 3 => false, 4 => true, 5 => true]], 2)];

    $figures = (new ItemStatisticsCalculator(5))->calculate($attempts);

    expect([$figures[0]->itemId, $figures[0]->itemVersion, $figures[0]->discriminationMilli])->toBe([1, 1, 612])
        ->and([$figures[1]->itemId, $figures[1]->itemVersion])->toBe([1, 2]);
});

it('refuses two first attempts for one learner and item version', function (): void {
    (new ItemStatisticsCalculator(5))->calculate([new FirstAttempt(1, 1, 1, true), new FirstAttempt(1, 1, 1, false)]);
})->throws(InvalidArgumentException::class);

it('refuses a minimum group below two', function (): void {
    new ItemStatisticsCalculator(1);
})->throws(InvalidArgumentException::class);
