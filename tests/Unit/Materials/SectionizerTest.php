<?php

declare(strict_types=1);

use App\Enums\MaterialFormat;
use App\Support\Materials\SectionDraft;
use App\Support\Materials\Sectionizer;
use App\Support\Materials\TextHash;

/**
 * @return list<string>
 */
function sectionTexts(string $text, array $sections): array
{
    return array_map(
        fn (SectionDraft $section): string => mb_substr($text, $section->start, $section->end - $section->start, 'UTF-8'),
        $sections,
    );
}

it('splits Markdown at ATX headings with a preamble section', function (): void {
    $text = "Intro paragraph.\n\n# HTTP caching\nCaches store responses.\n\n## Cache-Control\nUse no-store for secrets. ##\n\n### Validators ###\nETag and Last-Modified.";

    $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, [$text]);

    expect(array_map(fn (SectionDraft $s): array => [$s->heading, $s->level], $parsed->sections))->toBe([
        [null, 0],
        ['HTTP caching', 1],
        ['Cache-Control', 2],
        ['Validators', 3],
    ])->and(sectionTexts($parsed->text, $parsed->sections))->toBe([
        'Intro paragraph.',
        "# HTTP caching\nCaches store responses.",
        "## Cache-Control\nUse no-store for secrets. ##",
        "### Validators ###\nETag and Last-Modified.",
    ]);
});

it('stores a hash of exactly the text each range selects', function (): void {
    $text = "# One\nalpha\n\n# Two\nbeta";
    $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, [$text]);

    foreach ($parsed->sections as $section) {
        $slice = mb_substr($parsed->text, $section->start, $section->end - $section->start, 'UTF-8');
        expect($section->textHash)->toBe(TextHash::of($slice));
    }
});

it('ignores headings inside fenced code and requires a space after the hashes', function (): void {
    $text = "# Real\n```bash\n# not a heading\n```\n#hashtag is text\n~~~~\n## also code\n~~~~\n\n# Next";

    $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, [$text]);

    expect(array_map(fn (SectionDraft $s): ?string => $s->heading, $parsed->sections))->toBe(['Real', 'Next']);
});

it('counts offsets in code points, not bytes', function (): void {
    $text = "# Ünïcödé 日本語\nПривет 👋 мир\n\n# Zwei\nÄrger";

    $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, [$text]);

    expect($parsed->sections[1]->start)->toBe(mb_strlen("# Ünïcödé 日本語\nПривет 👋 мир\n\n"))
        ->and(sectionTexts($parsed->text, $parsed->sections)[1])->toBe("# Zwei\nÄrger")
        ->and($parsed->sections[1]->end)->toBe(mb_strlen($text));
});

it('keeps plain text in one section', function (): void {
    $parsed = (new Sectionizer)->split(MaterialFormat::Text, ["# looks like a heading\nbut this is plain text"]);

    expect($parsed->sections)->toHaveCount(1)
        ->and($parsed->sections[0]->heading)->toBeNull()
        ->and($parsed->sections[0]->level)->toBe(0);
});

it('makes one section per PDF page with text and skips blank pages', function (): void {
    $parsed = (new Sectionizer)->split(MaterialFormat::Pdf, ['First page', '', 'Third page']);

    expect($parsed->text)->toBe("First page\n\nThird page")
        ->and(array_map(fn (SectionDraft $s): ?string => $s->heading, $parsed->sections))->toBe(['Page 1', 'Page 3'])
        ->and(sectionTexts($parsed->text, $parsed->sections))->toBe(['First page', 'Third page']);
});

it('splits long sections at paragraph breaks and numbers the parts', function (): void {
    $paragraph = str_repeat('word ', 7).'end.';
    $text = "# Long\n".implode("\n\n", array_fill(0, 4, $paragraph));

    $parsed = (new Sectionizer(80))->split(MaterialFormat::Markdown, [$text]);
    $texts = sectionTexts($parsed->text, $parsed->sections);

    expect(array_map(fn (SectionDraft $s): ?string => $s->heading, $parsed->sections))
        ->toBe(['Long', 'Long (part 2)', 'Long (part 3)'])
        ->and($texts[0])->toBe("# Long\n".$paragraph)
        ->and($texts[1])->toBe($paragraph)
        ->and($texts[2])->toBe($paragraph."\n\n".$paragraph);

    foreach ($parsed->sections as $section) {
        expect($section->end - $section->start)->toBeLessThanOrEqual(80);
    }
});

it('falls back to a hard cut when a section has no break at all', function (): void {
    $text = str_repeat('x', 25);

    $parsed = (new Sectionizer(10))->split(MaterialFormat::Text, [$text]);

    expect(array_map(fn (SectionDraft $s): array => [$s->start, $s->end], $parsed->sections))
        ->toBe([[0, 10], [10, 20], [20, 25]]);
});

it('is deterministic', function (): void {
    $text = "# A\none\n\n## B\ntwo\n\n# C\nthree";

    expect((new Sectionizer)->split(MaterialFormat::Markdown, [$text]))
        ->toEqual((new Sectionizer)->split(MaterialFormat::Markdown, [$text]));
});

describe('Unicode', function (): void {
    it('never splits a grapheme cluster on a hard cut', function (): void {
        // 8 letters, then two 3-code-point emoji ZWJ sequences: a plain
        // 10-code-point cut would land inside the first emoji.
        $coder = "👩\u{200D}💻";
        $text = str_repeat('a', 8).$coder.$coder;

        $parsed = (new Sectionizer(10))->split(MaterialFormat::Text, [$text]);

        expect(sectionTexts($text, $parsed->sections))->toBe([str_repeat('a', 8), $coder.$coder]);
    });

    it('keeps combining marks with their base letter', function (): void {
        // NFC has no precomposed form for "q" + U+0307, so it survives
        // normalization as two code points.
        $text = str_repeat('b', 9)."q\u{0307}".str_repeat('c', 5);

        $parsed = (new Sectionizer(10))->split(MaterialFormat::Text, [$text]);

        expect(sectionTexts($text, $parsed->sections))->toBe([str_repeat('b', 9), "q\u{0307}".str_repeat('c', 5)]);
    });

    it('still makes progress when one cluster is longer than the limit', function (): void {
        $flags = str_repeat("🏴\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F}", 2);

        $parsed = (new Sectionizer(4))->split(MaterialFormat::Text, [$flags]);

        expect(implode('', sectionTexts($flags, $parsed->sections)))->toBe($flags)
            ->and(count($parsed->sections))->toBeGreaterThan(1);
    });

    it('shortens long headings on a cluster boundary', function (): void {
        $heading = str_repeat('h', 254)."👩\u{200D}💻 tail";

        $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, ["# {$heading}\nbody"]);

        expect($parsed->sections[0]->heading)->toBe(str_repeat('h', 254));
    });

    it('reads headings and offsets in any script', function (): void {
        $text = "# Biología celular\nLa célula 🧫 es la unidad.\n\n## 细胞膜\n膜控制物质进出。\n\n## الخلية\nنص عربي قصير.";

        $parsed = (new Sectionizer)->split(MaterialFormat::Markdown, [$text]);

        expect(array_map(fn (SectionDraft $s): ?string => $s->heading, $parsed->sections))->toBe(['Biología celular', '细胞膜', 'الخلية'])
            ->and(sectionTexts($text, $parsed->sections))->toBe([
                "# Biología celular\nLa célula 🧫 es la unidad.",
                "## 细胞膜\n膜控制物质进出。",
                "## الخلية\nنص عربي قصير.",
            ])
            ->and($parsed->sections[1]->start)->toBe(mb_strpos($text, '## 细胞膜', 0, 'UTF-8'));

        foreach ($parsed->sections as $index => $section) {
            expect($section->textHash)->toBe(TextHash::of(sectionTexts($text, $parsed->sections)[$index]));
        }
    });
});

describe('offset drift', function (): void {
    it('keeps the hashes of unchanged sections when an earlier section is edited', function (): void {
        $before = "# One\nshort\n\n# Two\nunchanged text\n\n# Three\nalso unchanged";
        $after = "# One\na much longer first section with 🧪 in it\n\n# Two\nunchanged text\n\n# Three\nalso unchanged";

        $old = (new Sectionizer)->split(MaterialFormat::Markdown, [$before])->sections;
        $new = (new Sectionizer)->split(MaterialFormat::Markdown, [$after])->sections;

        expect($new[0]->textHash)->not->toBe($old[0]->textHash)
            ->and($new[1]->start)->toBeGreaterThan($old[1]->start)
            ->and([$new[1]->textHash, $new[2]->textHash])->toBe([$old[1]->textHash, $old[2]->textHash])
            ->and($new[1]->end - $new[1]->start)->toBe($old[1]->end - $old[1]->start);
    });

    it('covers every non-blank character exactly once with gaps of line breaks only', function (): void {
        $text = "Preamble ✨\n\n# A\n".str_repeat('word ', 40)."\n\n## B\n```\n# not a heading\n```\n\n### C\nend";

        $sections = (new Sectionizer(60))->split(MaterialFormat::Markdown, [$text])->sections;

        $cursor = 0;
        foreach ($sections as $section) {
            $gap = mb_substr($text, $cursor, $section->start - $cursor, 'UTF-8');
            expect(trim($gap, "\n "))->toBe('')
                ->and($section->end)->toBeGreaterThan($section->start);
            $cursor = $section->end;
        }

        expect($cursor)->toBe(mb_strlen($text, 'UTF-8'));
    });
});
