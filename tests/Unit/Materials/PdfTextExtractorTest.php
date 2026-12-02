<?php

declare(strict_types=1);

use App\Enums\MaterialFailureReason;
use App\Support\Materials\MaterialParseFailed;
use App\Support\Materials\PdfTextExtractor;
use App\Support\Materials\TextNormalizer;
use Tests\Support\MinimalPdf;

function extractPdf(string $bytes, int $maxPages = 300): array
{
    return (new PdfTextExtractor($maxPages))->pages($bytes);
}

it('rejects malformed PDFs as unreadable without leaking parser errors', function (Closure $bytes): void {
    try {
        extractPdf($bytes());
        $this->fail('Expected the PDF to be rejected.');
    } catch (MaterialParseFailed $failure) {
        expect($failure->reason)->toBe(MaterialFailureReason::UnreadablePdf)
            ->and($failure->getMessage())->toBe('Material parsing failed: unreadable_pdf');
    }
})->with([
    'header followed by plain text' => [fn (): string => "%PDF-1.4\nthis is not a PDF body at all\n%%EOF\n"],
    'header after more than 1 KiB of junk' => [fn (): string => str_repeat('J', 1100).MinimalPdf::withPages([['Hello']])],
    'cut off before the cross-reference table' => [fn (): string => strstr(MinimalPdf::withPages([['Hello']]), 'xref', true)],
    'cross-reference offset pointing nowhere' => [fn (): string => (string) preg_replace('/startxref\n\d+/', "startxref\n9", MinimalPdf::withPages([['Hello']]))],
    'encrypted' => [fn (): string => str_replace('/Root 1 0 R >>', '/Root 1 0 R /Encrypt 3 0 R >>', MinimalPdf::withPages([['Hello']]))],
    'page tree without pages' => [fn (): string => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"],
    'compressed stream that is not compressed' => [fn (): string => str_replace('<< /Length', '<< /Filter /FlateDecode /Length', MinimalPdf::withPages([['Hello']]))],
    'no PDF header at all' => [fn (): string => 'Hello, I am a text file.'],
    'empty' => [fn (): string => ''],
]);

it('tolerates a little junk before the header', function (): void {
    expect(extractPdf(str_repeat('J', 500).MinimalPdf::withPages([['Hello world']])))->toHaveCount(1)
        ->and(trim(extractPdf(str_repeat('J', 500).MinimalPdf::withPages([['Hello world']]))[0]))->toBe('Hello world');
});

it('decodes WinAnsi text to UTF-8', function (): void {
    // é, è, en dash and ï as single WinAnsiEncoding bytes.
    $pages = extractPdf(MinimalPdf::withPages([["Caf\xE9 cr\xE8me \x96 na\xEFve"]]));

    expect((new TextNormalizer)->normalize($pages[0]))->toBe('Café crème – naïve');
});

it('returns one entry per page, including blank ones, in page order', function (): void {
    $pages = extractPdf(MinimalPdf::withPages([['first'], [], ['third']]));

    expect(array_map(trim(...), $pages))->toBe(['first', '', 'third']);
});

it('checks the page limit before extracting text', function (): void {
    extractPdf(MinimalPdf::withPages([['one'], ['two'], ['three']]), maxPages: 2);
})->throws(MaterialParseFailed::class, MaterialFailureReason::TooManyPages->value);
