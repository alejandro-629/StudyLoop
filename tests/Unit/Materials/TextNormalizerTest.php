<?php

declare(strict_types=1);

use App\Enums\MaterialFailureReason;
use App\Support\Materials\MaterialParseFailed;
use App\Support\Materials\TextNormalizer;

it('normalizes line endings, trailing spaces and blank runs', function (): void {
    $input = "\xEF\xBB\xBF\n\n# Title  \r\nLine one\t\rLine two\u{2028}\n\n\n\nEnd\n\n";

    expect((new TextNormalizer)->normalize($input))->toBe("# Title\nLine one\nLine two\n\nEnd");
});

it('composes Unicode to NFC so equivalent text hashes the same', function (): void {
    $decomposed = "Cafe\u{0301} cre\u{0300}me";

    expect((new TextNormalizer)->normalize($decomposed))->toBe("Caf\u{00E9} cr\u{00E8}me");
});

it('drops control characters and zero-width spaces but keeps joiners and emoji', function (): void {
    $input = "a\x00b\x07c\u{200B}d\u{FEFF}e \u{0085}f 👩\u{200D}💻 g\tтекст";

    expect((new TextNormalizer)->normalize($input))->toBe("abcde f 👩\u{200D}💻 g\tтекст");
});

it('rejects invalid UTF-8', function (): void {
    (new TextNormalizer)->normalize("valid start \xC3\x28 broken");
})->throws(MaterialParseFailed::class, MaterialFailureReason::InvalidEncoding->value);

it('is idempotent', function (): void {
    $normalizer = new TextNormalizer;
    $once = $normalizer->normalize("  Indented first line\r\n\r\n\r\nSecond  \n");

    expect($normalizer->normalize($once))->toBe($once)
        ->and($once)->toBe("  Indented first line\n\nSecond");
});

it('rejects byte sequences that only look like UTF-8', function (string $bytes): void {
    (new TextNormalizer)->normalize($bytes);
})->throws(MaterialParseFailed::class, MaterialFailureReason::InvalidEncoding->value)->with([
    'overlong slash' => ["a \xC0\xAF b"],
    'UTF-16 surrogate' => ["a \xED\xA0\x80 b"],
    'above U+10FFFF' => ["a \xF4\x90\x80\x80 b"],
    'truncated at the end' => ["text ends mid-character \xE2\x82"],
    'UTF-16LE with BOM' => ["\xFF\xFEa\x00b\x00"],
    'Latin-1' => ["Caf\xE9"],
]);

it('treats right-to-left text, CJK and astral characters as ordinary text', function (): void {
    $input = "שלום עולם\nمرحبا\n漢字かなカナ\n𝔘𝔫𝔦𝔠𝔬𝔡𝔢 🧬";

    expect((new TextNormalizer)->normalize($input))->toBe($input);
});

it('removes bidi-neutral zero-width spaces inside words but keeps the marks that change meaning', function (): void {
    // U+200B is invisible noise; U+200E/U+200F are direction marks and
    // U+00AD is a soft hyphen, which all stay.
    $input = "mito\u{200B}chondria \u{200F}עברית\u{200E} hy\u{00AD}phen";

    expect((new TextNormalizer)->normalize($input))->toBe("mitochondria \u{200F}עברית\u{200E} hy\u{00AD}phen");
});

it('makes CRLF, CR and LF copies of the same notes identical', function (): void {
    $normalizer = new TextNormalizer;
    $lf = "# Notes\nLine one\n\nLine two";

    expect($normalizer->normalize(str_replace("\n", "\r\n", $lf)))->toBe($lf)
        ->and($normalizer->normalize(str_replace("\n", "\r", $lf)))->toBe($lf)
        ->and($normalizer->normalize("\xEF\xBB\xBF".$lf."\n"))->toBe($lf);
});
