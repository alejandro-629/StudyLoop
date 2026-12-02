<?php

declare(strict_types=1);

use App\Support\Items\AnswerNormalizer;
use App\Support\Items\ClozeText;

it('folds case, accents, punctuation and whitespace', function (string $input, string $expected): void {
    expect(AnswerNormalizer::normalize($input))->toBe($expected);
})->with([
    ['No-Store', 'no store'],
    ["  nó\tSTORE. ", 'no store'],
    ['Café', 'cafe'],
    ["cafe\u{0301}", 'cafe'],
    ['¿Qué?', 'que'],
    ['?!', ''],
    ['北京', '北京'],
]);

it('treats equivalent answers as equal', function (): void {
    expect(AnswerNormalizer::equivalent('ETag', 'etag!'))->toBeTrue()
        ->and(AnswerNormalizer::equivalent('ETag', 'E Tag'))->toBeFalse();
});

it('parses and masks cloze gaps', function (): void {
    $prompt = 'The {{no-store| no store }} directive; an {{ETag}}.';

    expect(ClozeText::gaps($prompt))->toBe(['no-store| no store ', 'ETag'])
        ->and(ClozeText::alternatives('no-store| no store '))->toBe(['no-store', 'no store'])
        ->and(ClozeText::masked($prompt))->toBe('The _____ directive; an _____.')
        ->and(ClozeText::hasStrayBraces($prompt))->toBeFalse()
        ->and(ClozeText::hasStrayBraces('{{a {{b}} c}}'))->toBeTrue();
});
