<?php

declare(strict_types=1);

use App\Enums\RecallRating;
use App\Support\Reviews\AnswerGrader;
use App\Support\Reviews\InvalidReviewResponse;
use StudyLoop\Scheduler\Grade;

$mc = ['type' => 'multiple_choice', 'prompt' => 'Pick', 'choices' => ['no-cache', 'no-store'], 'answer' => ['correct_index' => 1]];
$cloze = ['type' => 'cloze', 'prompt' => 'An {{ETag|entity tag}} lets a cache {{revalidate}}.', 'choices' => null, 'answer' => ['blanks' => [['ETag', 'entity tag'], ['revalidate']]]];
$short = ['type' => 'short_answer', 'prompt' => 'Code?', 'choices' => null, 'answer' => ['accepted' => ['304', '304 Not Modified']]];

it('grades multiple choice by the key index', function () use ($mc): void {
    $grader = new AnswerGrader;

    expect($grader->grade($mc, ['choice' => 1])->grade)->toBe(Grade::CorrectAfterHesitation)
        ->and($grader->grade($mc, ['choice' => '1'], RecallRating::Easy)->grade)->toBe(Grade::Perfect)
        ->and($grader->grade($mc, ['choice' => 0], RecallRating::Easy))
        ->correct->toBeFalse()
        ->grade->toBe(Grade::Incorrect)
        ->expected->toBe(['no-store']);
});

it('refuses multiple-choice responses without a valid choice', function (array $response) use ($mc): void {
    expect(fn () => (new AnswerGrader)->grade($mc, $response))->toThrow(InvalidReviewResponse::class);
})->with([
    'nothing picked' => [[]],
    'out of range' => [['choice' => 2]],
    'negative' => [['choice' => -1]],
    'not a number' => [['choice' => 'no-store']],
]);

it('grades cloze gaps against every alternative', function () use ($cloze): void {
    $grader = new AnswerGrader;

    expect($grader->grade($cloze, ['blanks' => [' entity tag ', 'Revalidate']])->correct)->toBeTrue()
        ->and($grader->grade($cloze, ['blanks' => ['ETag', 'refresh']]))
        ->correct->toBeFalse()
        ->grade->toBe(Grade::Incorrect)
        ->expected->toBe(['ETag', 'revalidate'])
        ->and($grader->grade($cloze, ['blanks' => ['', '  ']])->grade)->toBe(Grade::Blackout);

    expect(fn () => $grader->grade($cloze, ['blanks' => ['ETag']]))->toThrow(InvalidReviewResponse::class)
        ->and(fn () => $grader->grade($cloze, ['blanks' => ['ETag', ['x']]]))->toThrow(InvalidReviewResponse::class);
});

it('grades short answers against the accepted list', function () use ($short): void {
    $grader = new AnswerGrader;

    expect($grader->grade($short, ['text' => '304 not modified.'])->correct)->toBeTrue()
        ->and($grader->grade($short, ['text' => '200'])->grade)->toBe(Grade::Incorrect)
        ->and($grader->grade($short, ['text' => '  '])->grade)->toBe(Grade::Blackout)
        ->and($grader->grade($short, ['text' => ' 304 '])->response)->toBe(['text' => '304']);

    expect(fn () => $grader->grade($short, ['text' => str_repeat('a', AnswerGrader::MAX_TEXT + 1)]))->toThrow(InvalidReviewResponse::class);
});
