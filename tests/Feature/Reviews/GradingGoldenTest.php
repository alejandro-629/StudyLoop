<?php

declare(strict_types=1);

use App\Enums\RecallRating;
use App\Support\Items\AnswerNormalizer;
use App\Support\Reviews\AnswerGrader;

/**
 * @return array{gradingRules: int, rules: list<string>, cases: list<array<string, mixed>>}
 */
function gradingGolden(): array
{
    $json = file_get_contents(dirname(__DIR__, 2).'/fixtures/grading-golden.json');

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

it('pins the grading rules version the fixture was written for', function (): void {
    expect(gradingGolden()['gradingRules'])->toBe(AnswerGrader::RULES_VERSION)
        ->and(AnswerGrader::RULES_VERSION)->toBe(AnswerNormalizer::RULES_VERSION);
});

it('grades every golden case exactly as recorded', function (array $case): void {
    $rating = isset($case['rating']) ? RecallRating::from($case['rating']) : null;

    $graded = (new AnswerGrader)->grade($case['item'], $case['response'], $rating);

    expect($graded->correct)->toBe($case['expect']['correct'], $case['name'])
        ->and($graded->grade->value)->toBe($case['expect']['grade'], $case['name'])
        ->and($graded->response)->toBe($case['expect']['response'], $case['name']);
})->with(fn (): array => array_combine(
    array_column(gradingGolden()['cases'], 'name'),
    array_map(fn (array $case): array => [$case], gradingGolden()['cases']),
));

it('gives the same result when the same answer is graded again', function (): void {
    $grader = new AnswerGrader;

    foreach (gradingGolden()['cases'] as $case) {
        $rating = isset($case['rating']) ? RecallRating::from($case['rating']) : null;

        expect($grader->grade($case['item'], $case['response'], $rating))
            ->toEqual($grader->grade($case['item'], $case['response'], $rating));
    }
});
