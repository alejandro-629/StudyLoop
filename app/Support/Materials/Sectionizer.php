<?php

declare(strict_types=1);

namespace App\Support\Materials;

use App\Enums\MaterialFormat;

/**
 * Cuts normalized text into sections with code-point offsets.
 *
 *  - Markdown: every ATX heading (`#` to `######`) outside fenced code
 *    starts a section; text before the first heading is a level-0 section
 *    without a heading.
 *  - Plain text: one section without a heading.
 *  - PDF: one section per page that has text, headed "Page N".
 *
 * A section runs from its heading line to the next section and never ends
 * in line breaks. Sections longer than the configured limit are split at
 * the last paragraph break (else line break, else space) before the limit
 * and the parts are headed "<heading> (part N)". Without any break the cut
 * falls on the last grapheme cluster boundary before the limit, so an
 * emoji sequence or a letter with combining marks is never torn apart;
 * headings are shortened the same way. Offsets therefore only depend on
 * the normalized text and the limit. Generated headings are not
 * translated, so stored data never depends on the app locale.
 */
final class Sectionizer
{
    private const HEADING_MAX_CHARACTERS = 255;

    /**
     * How far past a limit to look so a grapheme cluster straddling it is
     * seen whole (emoji ZWJ sequences are well under this).
     */
    private const GRAPHEME_LOOKAHEAD = 32;

    public function __construct(private readonly int $maxSectionCharacters = 6000) {}

    /**
     * @param  list<string>  $pages  normalized text, one entry per PDF page (a single entry otherwise)
     */
    public function split(MaterialFormat $format, array $pages): ParsedMaterial
    {
        if ($format === MaterialFormat::Pdf) {
            return $this->splitPages($pages);
        }

        $text = implode("\n\n", array_filter($pages, fn (string $page): bool => $page !== ''));

        $boundaries = $format === MaterialFormat::Markdown
            ? $this->markdownBoundaries($text)
            : [['start' => 0, 'heading' => null, 'level' => 0]];

        return new ParsedMaterial($text, $this->sectionsFrom($text, $boundaries));
    }

    /**
     * @param  list<string>  $pages
     */
    private function splitPages(array $pages): ParsedMaterial
    {
        $text = '';
        $boundaries = [];

        foreach ($pages as $index => $page) {
            if ($page === '') {
                continue;
            }

            if ($text !== '') {
                $text .= "\n\n";
            }

            $boundaries[] = [
                'start' => mb_strlen($text, 'UTF-8'),
                'heading' => sprintf('Page %d', $index + 1),
                'level' => 1,
            ];
            $text .= $page;
        }

        return new ParsedMaterial($text, $this->sectionsFrom($text, $boundaries));
    }

    /**
     * @return list<array{start: int, heading: string|null, level: int}>
     */
    private function markdownBoundaries(string $text): array
    {
        $boundaries = [];
        $offset = 0;
        $fence = null;

        foreach (explode("\n", $text) as $line) {
            if ($fence !== null) {
                if (preg_match('/^ {0,3}(`{3,}|~{3,})[ \t]*$/', $line, $match) === 1
                    && $match[1][0] === $fence[0]
                    && strlen($match[1]) >= strlen($fence)) {
                    $fence = null;
                }
            } elseif (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = $match[1];
            } elseif (preg_match('/^ {0,3}(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/u', $line, $match) === 1
                && trim($match[2]) !== '') {
                $boundaries[] = [
                    'start' => $offset,
                    'heading' => $this->clip(trim($match[2]), self::HEADING_MAX_CHARACTERS),
                    'level' => strlen($match[1]),
                ];
            }

            $offset += mb_strlen($line, 'UTF-8') + 1;
        }

        if ($boundaries === [] || $boundaries[0]['start'] > 0) {
            array_unshift($boundaries, ['start' => 0, 'heading' => null, 'level' => 0]);
        }

        return $boundaries;
    }

    /**
     * @param  list<array{start: int, heading: string|null, level: int}>  $boundaries
     * @return list<SectionDraft>
     */
    private function sectionsFrom(string $text, array $boundaries): array
    {
        $length = mb_strlen($text, 'UTF-8');
        $sections = [];

        foreach ($boundaries as $index => $boundary) {
            $start = $boundary['start'];
            $end = $boundaries[$index + 1]['start'] ?? $length;
            $body = rtrim(mb_substr($text, $start, $end - $start, 'UTF-8'), "\n");

            if (trim($body) === '') {
                continue;
            }

            foreach ($this->splitLong($body) as $part => [$partStart, $partText]) {
                $heading = $boundary['heading'];

                if ($part > 0 && $heading !== null) {
                    $heading = $this->clip(sprintf('%s (part %d)', $heading, $part + 1), self::HEADING_MAX_CHARACTERS);
                }

                $sections[] = new SectionDraft(
                    heading: $heading,
                    level: $boundary['level'],
                    start: $start + $partStart,
                    end: $start + $partStart + mb_strlen($partText, 'UTF-8'),
                    textHash: TextHash::of($partText),
                );
            }
        }

        return $sections;
    }

    /**
     * @return list<array{0: int, 1: string}> pairs of (offset within $body, part text)
     */
    private function splitLong(string $body): array
    {
        $parts = [];
        $offset = 0;

        while (mb_strlen($body, 'UTF-8') > $this->maxSectionCharacters) {
            [$cut, $skip] = $this->cutPoint($body);

            $parts[] = [$offset, mb_substr($body, 0, $cut, 'UTF-8')];

            $offset += $cut + $skip;
            $body = mb_substr($body, $cut + $skip, null, 'UTF-8');

            // Paragraph breaks are at most "\n\n" after normalization, but a
            // part must not start with a line break either.
            $leading = mb_strlen($body, 'UTF-8') - mb_strlen(ltrim($body, "\n"), 'UTF-8');
            $offset += $leading;
            $body = ltrim($body, "\n");
        }

        if ($body !== '') {
            $parts[] = [$offset, $body];
        }

        return $parts;
    }

    /**
     * Where to end a part within the limit, and how many separator
     * characters to skip before the next part.
     *
     * @return array{0: int, 1: int}
     */
    private function cutPoint(string $body): array
    {
        $window = mb_substr($body, 0, $this->maxSectionCharacters, 'UTF-8');

        foreach (["\n\n", "\n", ' '] as $separator) {
            $position = mb_strrpos($window, $separator, 0, 'UTF-8');

            if ($position !== false && $position > 0) {
                return [$position, mb_strlen($separator, 'UTF-8')];
            }
        }

        return [$this->graphemePrefixLength($body, $this->maxSectionCharacters), 0];
    }

    /**
     * The text shortened to at most $limit code points without splitting a
     * grapheme cluster.
     */
    private function clip(string $text, int $limit): string
    {
        return mb_substr($text, 0, $this->graphemePrefixLength($text, $limit), 'UTF-8');
    }

    /**
     * The longest prefix length (in code points, at most $limit) that ends
     * on a grapheme cluster boundary. Falls back to $limit when a single
     * cluster is longer than the limit, so a cut always makes progress.
     */
    private function graphemePrefixLength(string $text, int $limit): int
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return mb_strlen($text, 'UTF-8');
        }

        $probe = mb_substr($text, 0, $limit + self::GRAPHEME_LOOKAHEAD, 'UTF-8');

        if (preg_match_all('/\X/u', $probe, $clusters) === false) {
            return $limit;
        }

        $length = 0;

        foreach ($clusters[0] as $cluster) {
            $next = $length + mb_strlen($cluster, 'UTF-8');

            if ($next > $limit) {
                break;
            }

            $length = $next;
        }

        return $length > 0 ? $length : $limit;
    }
}
