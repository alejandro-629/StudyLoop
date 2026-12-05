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
    ['Straße', 'strasse'],
    ['ΣΟΦΟΣ', 'σοφοσ'],
    ['İzmir', 'izmir'],
    ['Ørsted', 'orsted'],
    ['Łódź', 'lodz'],
    ['Œuvre', 'oeuvre'],
    ['Þór', 'thor'],
    ["co\u{00AD}operate", 'cooperate'],
    ["E\u{200B}Tag", 'etag'],
    ['３０４', '304'],
    ['C++', 'c++'],
    ['90°', '90°'],
    ['e-mail', 'e mail'],
]);

it('does not depend on the locale', function (): void {
    $previous = setlocale(LC_CTYPE, '0');
    setlocale(LC_CTYPE, 'tr_TR.UTF-8', 'C');

    try {
        expect(AnswerNormalizer::normalize('ISTANBUL'))->toBe('istanbul');
    } finally {
        setlocale(LC_CTYPE, (string) $previous);
    }
});

it('stays deterministic on invalid UTF-8', function (): void {
    expect(AnswerNormalizer::normalize("caf\xC3"))->toBe(AnswerNormalizer::normalize("caf\xC3"))
        ->and(AnswerNormalizer::normalize("ok\xFF"))->toBe('ok');
});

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
