<?php

declare(strict_types=1);

use App\Enums\DraftProblem;
use App\Enums\DraftRejectionReason;
use App\Enums\ExplanationFailureReason;
use App\Enums\ExplanationProblem;
use App\Enums\ExplanationStatus;

function draftDocText(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docs/'.$path);
}

it('documents every reviewer reason code with its label', function (): void {
    preg_match('/<!-- reason-codes:start -->(.*)<!-- reason-codes:end -->/s', draftDocText('ai/trust-boundary.md'), $block);
    preg_match_all('/^\| `([a-z_]+)` \| ([^|]+) \|/m', $block[1] ?? '', $rows, PREG_SET_ORDER);

    $documented = [];
    foreach ($rows as [, $code, $label]) {
        $documented[$code] = trim($label);
    }

    $expected = [];
    foreach (DraftRejectionReason::cases() as $reason) {
        $expected[$reason->value] = $reason->label();
    }

    expect($documented)->toBe($expected);
});

it('documents every draft validation rule', function (): void {
    preg_match('/## Validation rules(.*?)\n## /s', draftDocText('ai/item-drafts.md'), $section);
    preg_match_all('/^\| `([a-z_]+)` \|/m', $section[1] ?? '', $rows);

    expect($rows[1])->toBe(array_map(fn (DraftProblem $problem): string => $problem->value, [
        DraftProblem::Malformed,
        DraftProblem::TooMany,
        DraftProblem::TypeNotRequested,
        DraftProblem::SpanOutOfRange,
        DraftProblem::SpanMismatch,
        DraftProblem::Prompt,
        DraftProblem::Choices,
        DraftProblem::AnswerKey,
        DraftProblem::AcceptedAnswers,
        DraftProblem::NearDuplicate,
    ]))->and(count($rows[1]))->toBe(count(DraftProblem::cases()));
});

it('documents every explanation rule and failure reason', function (): void {
    $doc = draftDocText('ai/explanations.md');

    preg_match('/## Schema and checks(.*?)\n## /s', $doc, $section);
    preg_match_all('/^\| `([a-z_]+)` \|/m', $section[1] ?? '', $rows);

    expect($rows[1])->toBe(array_map(fn (ExplanationProblem $problem): string => $problem->value, ExplanationProblem::cases()));

    foreach (ExplanationFailureReason::cases() as $reason) {
        expect($doc)->toContain('`'.$reason->value.'`');
    }
    foreach (ExplanationStatus::cases() as $status) {
        expect($doc)->toContain('| `'.$status->value.'` |');
    }
});
