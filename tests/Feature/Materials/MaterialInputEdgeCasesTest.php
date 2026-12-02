<?php

declare(strict_types=1);

use App\Enums\MaterialFailureReason;
use App\Enums\MaterialStatus;
use App\Models\Material;
use App\Models\MaterialVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MinimalPdf;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

const UNICODE_NOTES = "# Biología celular 🧫\nLa membrana plasmática regula el paso de sustancias.\n\n## 细胞膜\n膜控制物质进出。\n\n## الخلية\nنص عربي قصير.\n\n## Emoji & joiners\nA coder 👩\u{200D}💻 reads mito\u{200B}chondria notes.\n";

function uploadAs(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

describe('duplicates', function (): void {
    it('detects duplicates by bytes, so a CRLF copy is a new version with identical text', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);

        $this->post(route('materials.store', $course), ['title' => 'Notes', 'file' => uploadAs('notes.md', UNICODE_NOTES)])->assertSessionHasNoErrors();
        $material = Material::query()->sole();
        $this->post(route('materials.store', $course), [
            'material_id' => $material->id,
            'file' => uploadAs('notes-windows.md', str_replace("\n", "\r\n", UNICODE_NOTES)),
        ])->assertSessionHasNoErrors();

        [$lf, $crlf] = MaterialVersion::query()->orderBy('version')->get()->all();

        expect($crlf->sha256)->not->toBe($lf->sha256)
            ->and($crlf->text_sha256)->toBe($lf->text_sha256)
            ->and($crlf->sections()->pluck('text_hash')->all())->toBe($lf->sections()->pluck('text_hash')->all());
    });

    it('rejects the same bytes under another extension, file name or material', function (string $name): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);

        $this->post(route('materials.store', $course), ['title' => 'Notes', 'file' => uploadAs('notes.md', UNICODE_NOTES)])->assertSessionHasNoErrors();

        $this->post(route('materials.store', $course), ['title' => 'Another material', 'file' => uploadAs($name, UNICODE_NOTES)])
            ->assertSessionHasErrors(['file' => 'This file is identical to “Notes” version 1, which is already stored.']);

        expect(MaterialVersion::query()->count())->toBe(1)
            ->and(Material::query()->count())->toBe(1)
            ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
    })->with(['notes.txt', 'NOTES.MARKDOWN', 'apuntes de biología.md']);

    it('rejects re-uploading an older version instead of creating a copy of it', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);

        $this->post(route('materials.store', $course), ['title' => 'Notes', 'file' => uploadAs('v1.md', "# V1\nfirst")])->assertSessionHasNoErrors();
        $material = Material::query()->sole();
        $this->post(route('materials.store', $course), ['material_id' => $material->id, 'file' => uploadAs('v2.md', "# V2\nsecond")])->assertSessionHasNoErrors();

        $this->post(route('materials.store', $course), ['material_id' => $material->id, 'file' => uploadAs('v1-again.md', "# V1\nfirst")])
            ->assertSessionHasErrors(['file' => 'This file is identical to “Notes” version 1, which is already stored.']);

        expect($material->versions()->pluck('version')->all())->toBe([1, 2]);
    });

    it('rejects a duplicate of a version that failed to parse', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);
        $latin1 = "Caf\xE9 cr\xE8me br\xFBl\xE9e is a dessert and this text is long enough.";

        $this->post(route('materials.store', $course), ['title' => 'Latin-1', 'file' => uploadAs('latin1.txt', $latin1)]);
        $this->post(route('materials.store', $course), ['title' => 'Retry', 'file' => uploadAs('retry.txt', $latin1)])
            ->assertSessionHasErrors('file');

        expect(MaterialVersion::query()->sole()->failure_reason)->toBe(MaterialFailureReason::InvalidEncoding);
    });
});

describe('Unicode', function (): void {
    it('stores Unicode material in NFC with code-point offsets the JSON endpoint agrees with', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $decomposed = (string) Normalizer::normalize(UNICODE_NOTES, Normalizer::FORM_D);
        $this->actingAs($instructor)->post(route('materials.store', $course), [
            'title' => 'Células',
            'file' => uploadAs('células.md', $decomposed),
        ])->assertSessionHasNoErrors();

        $version = MaterialVersion::query()->sole();
        $text = (string) $version->normalized_text;

        expect($version->status)->toBe(MaterialStatus::Ready)
            ->and($version->original_name)->toBe('células.md')
            ->and(Normalizer::isNormalized($text, Normalizer::FORM_C))->toBeTrue()
            ->and($text)->toContain('mitochondria')
            ->and($text)->toContain("👩\u{200D}💻")
            ->and($version->character_count)->toBe(mb_strlen($text, 'UTF-8'));

        $sections = $this->getJson(route('materials.versions.sections', [$course, $version->material, $version]))
            ->assertOk()
            ->json('sections');

        expect(array_column($sections, 'heading'))->toBe(['Biología celular 🧫', '细胞膜', 'الخلية', 'Emoji & joiners'])
            ->and(array_column($sections, 'verified'))->toBe([true, true, true, true])
            ->and($sections[2]['start'])->toBe(mb_strpos($text, '## الخلية', 0, 'UTF-8'));
    });

    it('highlights a range inside non-Latin text by code points', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor)->post(route('materials.store', $course), ['title' => 'Notes', 'file' => uploadAs('notes.md', UNICODE_NOTES)]);
        $version = MaterialVersion::query()->sole();
        $start = mb_strpos((string) $version->normalized_text, '物质', 0, 'UTF-8');

        $this->get(route('materials.versions.show', [$course, $version->material, $version, 'section' => 2, 'start' => $start, 'end' => $start + 2]))
            ->assertOk()
            ->assertSee('<mark class="bg-amber-200">物质</mark>', false);
    });

    it('keeps the hashes of unchanged sections when a new version edits an earlier one', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);
        $this->post(route('materials.store', $course), ['title' => 'Notes', 'file' => uploadAs('notes.md', UNICODE_NOTES)]);
        $material = Material::query()->sole();
        $edited = str_replace('regula el paso de sustancias.', 'regula, de forma selectiva, el paso de sustancias. ✅', UNICODE_NOTES);
        $this->post(route('materials.store', $course), ['material_id' => $material->id, 'file' => uploadAs('notes.md', $edited)])->assertSessionHasNoErrors();

        [$v1, $v2] = MaterialVersion::query()->orderBy('version')->get()->all();
        $old = $v1->sections()->get();
        $new = $v2->sections()->get();

        expect($new[0]->text_hash)->not->toBe($old[0]->text_hash)
            ->and($new->slice(1)->pluck('text_hash')->all())->toBe($old->slice(1)->pluck('text_hash')->all())
            ->and($new[1]->start)->toBeGreaterThan($old[1]->start);

        // The old version still reads exactly the text it was cut from.
        foreach ($old as $section) {
            expect($section->matchesText((string) $v1->fresh()?->normalized_text))->toBeTrue();
        }
    });

    it('extracts accented PDF text and fails UTF-16 text files clearly', function (): void {
        ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
        $this->actingAs($instructor);

        $this->post(route('materials.store', $course), [
            'title' => 'Diapositivas',
            'file' => uploadAs('diapositivas.pdf', MinimalPdf::withPages([["Mitocondria: la central energ\xE9tica"], ["Ribosomas \x96 s\xEDntesis de prote\xEDnas"]])),
        ])->assertSessionHasNoErrors();
        $this->post(route('materials.store', $course), [
            'title' => 'UTF-16',
            'file' => uploadAs('utf16.txt', "\xFF\xFE".mb_convert_encoding('Células y tejidos: notas de clase.', 'UTF-16LE', 'UTF-8')),
        ]);

        [$pdf, $utf16] = MaterialVersion::query()->orderBy('id')->get()->all();

        expect($pdf->status)->toBe(MaterialStatus::Ready)
            ->and($pdf->normalized_text)->toContain('Mitocondria: la central energética')
            ->and($pdf->normalized_text)->toContain('Ribosomas – síntesis de proteínas')
            ->and($utf16->failure_reason)->toBe(MaterialFailureReason::InvalidEncoding);
    });
});

it('fails malformed PDFs that pass the upload checks with a readable reason', function (Closure $bytes): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    $this->actingAs($instructor)->post(route('materials.store', $course), [
        'title' => 'Broken slides',
        'file' => uploadAs('slides.pdf', $bytes()),
    ])->assertSessionHasNoErrors();

    $version = MaterialVersion::query()->sole();
    expect($version->status)->toBe(MaterialStatus::Failed)
        ->and($version->failure_reason)->toBe(MaterialFailureReason::UnreadablePdf)
        ->and($version->sections()->count())->toBe(0);

    $this->get(route('materials.versions.show', [$course, $version->material, $version]))
        ->assertOk()
        ->assertSee(MaterialFailureReason::UnreadablePdf->label());
})->with([
    'encrypted' => [fn (): string => str_replace('/Root 1 0 R >>', '/Root 1 0 R /Encrypt 3 0 R >>', MinimalPdf::withPages([['Hello']]))],
    'broken cross-reference offset' => [fn (): string => (string) preg_replace('/startxref\n\d+/', "startxref\n9", MinimalPdf::withPages([['Hello']]))],
    'mislabelled compression' => [fn (): string => str_replace('<< /Length', '<< /Filter /FlateDecode /Length', MinimalPdf::withPages([['Hello']]))],
]);
