# Course material: formats and text normalization

Items and (later) AI drafts cite course material by **code-point offsets into a version's normalized text**, each range backed by a SHA-256 of exactly that text. This page lists what can be uploaded, what happens to the text before offsets are computed, and how failures are reported. The code is in `app/Support/Materials`; the tests named below are the executable version of these rules.

## Supported formats

| Extension | Format | Detected MIME type must be | Notes |
|---|---|---|---|
| `.md`, `.markdown` | Markdown | any `text/*` | Must be UTF-8 (a BOM is allowed). |
| `.txt` | Plain text | any `text/*` | Must be UTF-8 (a BOM is allowed). One section. |
| `.pdf` | PDF | `application/pdf` | Only the text layer is read; one section per page. |

Extensions are matched case-insensitively (`NOTES.MARKDOWN` is fine). The MIME type is sniffed from the bytes with libmagic, never taken from the browser, so a PDF renamed to `.md` or a binary renamed to `.txt` is refused before anything is stored.

**Not supported:** Word/OpenDocument/HTML files, UTF-16 or Latin-1 text (convert to UTF-8 first), scanned PDFs without a text layer (no OCR), password-protected PDFs.

## Limits

| Check | When | Default | Setting |
|---|---|---|---|
| Upload size | before storing | 10 MiB | `STUDYLOOP_MATERIALS_MAX_UPLOAD_KB` |
| Empty file | before storing | – | – |
| PDF pages | while parsing | 300 | `STUDYLOOP_MATERIALS_MAX_PDF_PAGES` |
| Normalized text length | while parsing | 500,000 characters | `STUDYLOOP_MATERIALS_MAX_TEXT_CHARACTERS` |
| Section length | while sectioning | 6,000 characters | `STUDYLOOP_MATERIALS_MAX_SECTION_CHARACTERS` |

Changing the section limit only affects versions parsed afterwards; stored offsets never move.

## Versions and duplicates

- Every upload becomes a new, immutable version of a material. Old versions keep their text, sections and hashes.
- Files are stored once per course under their SHA-256 (`materials/<course id>/<sha256>.<ext>`).
- **Duplicates are detected by bytes, per course.** Uploading bytes that already exist anywhere in the course — under another file name, extension or material, or an older version of the same material — is refused with a message naming the stored version. The same file in another course is accepted.
- Because the check is byte-based, a copy that differs only in line endings or a BOM is accepted as a new version. Its `text_sha256` and section hashes are identical to the original's, so the two are recognisably the same text.
- A version that failed to parse still counts: re-uploading the same bytes is refused, because parsing them would fail the same way. Fix the file (for example, re-save it as UTF-8) and upload that.

## Normalization rules

Applied in this order by `TextNormalizer` (PDF pages one at a time). The output is deterministic and normalizing it again changes nothing.

1. Strip a leading UTF-8 byte order mark.
2. Reject invalid UTF-8 (`invalid_encoding`): Latin-1 bytes, UTF-16 files, overlong forms, encoded surrogates, code points above U+10FFFF, a character cut off at the end.
3. Unicode **NFC**, so "é" typed as one or two code points hashes the same.
4. CRLF, CR, U+2028 (line separator) and U+2029 (paragraph separator) become LF.
5. Remove C0/C1 control characters except LF and TAB, U+200B zero-width spaces and stray U+FEFF. Kept on purpose: zero-width joiners/non-joiners (emoji sequences, Indic and Persian text), left-to-right/right-to-left marks (U+200E/U+200F) and soft hyphens.
6. Remove trailing spaces and tabs on every line (leading indentation stays).
7. Collapse three or more line breaks into two.
8. Trim line breaks at the start and end.

PDF text in WinAnsi or other standard encodings is decoded to UTF-8 by the PDF library before these rules apply.

## Sections and offsets

- **Markdown:** each ATX heading (`#` … `######` followed by a space) starts a section that runs to the next heading. Text before the first heading is a section without a heading. Lines inside fenced code (```` ``` ```` or `~~~`) never start a section. Setext headings (underlined with `===`/`---`) are body text.
- **Plain text:** one section.
- **PDF:** one section per page that has text, headed `Page N` with the real page number; blank pages are skipped.
- **Long sections** are split at the last paragraph break before the limit, else the last line break, else the last space; parts are headed `<heading> (part N)`. With no break at all the cut falls on the last **grapheme cluster** boundary, so emoji sequences such as 👩‍💻 or letters with combining marks are never split. Headings longer than 255 characters are shortened the same way.
- `start` is inclusive, `end` exclusive, both counted in **Unicode code points** of the normalized text (not bytes, not UTF-16 units). In PHP: `mb_substr($text, $start, $end - $start, 'UTF-8')`; in JavaScript use `Array.from(text).slice(start, end).join('')`, not `text.slice`.
- Sections never end in line breaks; between sections there are only line breaks.
- Editing one section in a new version shifts the offsets of the sections after it, but their `text_hash` stays the same. Hashes, not offsets, say whether two versions contain the same passage.

## Detecting drift

`SourceSection::verifiedText()` cuts the range and compares it to the stored hash, throwing `SectionHashMismatch` when they differ. The section viewer shows "hash verified" or "hash mismatch" per section, and the JSON endpoint returns `verified: true|false`, so nothing that cites a range trusts offsets that no longer select the hashed text.

## Failure reasons

A version that cannot be parsed is kept with status `failed` and one of these reasons (shown to instructors, never containing file contents):

| Reason | Typical cause |
|---|---|
| `invalid_encoding` | Text file is not UTF-8 (Latin-1, UTF-16, corrupted bytes). |
| `unreadable_pdf` | Damaged, truncated or encrypted PDF; broken cross-reference table; no `%PDF-` header in the first KiB. |
| `too_many_pages` | More pages than `STUDYLOOP_MATERIALS_MAX_PDF_PAGES`. |
| `no_text` | Only whitespace, or a PDF without a text layer. |
| `too_long` | Normalized text longer than `STUDYLOOP_MATERIALS_MAX_TEXT_CHARACTERS`. |
| `file_missing` | Stored file missing or changed since upload (hash re-checked before parsing). |
| `parser_error` | Unexpected error after all retries. |

## Demo material

`DemoMaterialsSeeder` (part of `db:seed`) uploads synthetic notes for four courses through the same upload action and parses them immediately, without a queue worker:

| Course | Organization | Materials (versions) |
|---|---|---|
| BIO101 Introductory Cell Biology | Northwind | The cell membrane (2), Organelles at a glance (1, plain text) |
| SPA201 Intermediate Spanish | Northwind | El presente de subjuntivo (3), Vocabulario: la ciudad (1, plain text) |
| NET110 Networking Fundamentals | Harbor Tech | Network layers (2, with a code block), Subnetting basics (1) |
| SEC120 Web Security Basics | Harbor Tech | HTTP security headers (1), Storing passwords (2) |

The files are in `database/seeders/demo-materials/<CODE>/<slug>.v<N>.<ext>`; add a `v<N+1>` file to seed another version. Re-running the seeder skips files already stored in the course.

## Tests

- `tests/Unit/Materials/TextNormalizerTest.php` — normalization rules and invalid UTF-8.
- `tests/Unit/Materials/SectionizerTest.php` — headings, fences, PDF pages, long-section splits, grapheme-safe cuts, offset drift.
- `tests/Unit/Materials/PdfTextExtractorTest.php` — malformed and encrypted PDFs, WinAnsi text, page limit.
- `tests/Feature/Materials/MaterialUploadTest.php` and `MaterialInputEdgeCasesTest.php` — upload checks, duplicates, Unicode end to end, failure reasons, viewer.
- `tests/Feature/DemoMaterialsSeederTest.php` — the demo courses.
