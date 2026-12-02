<?php

declare(strict_types=1);

use App\Enums\MaterialStatus;
use App\Models\Course;
use App\Models\Material;
use App\Models\MaterialVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['studyloop.demo_password' => 'demo-password-123']);
    Storage::fake('local');
});

it('seeds four synthetic courses with parsed, multi-version material', function (): void {
    $this->seed();

    $versionsPerCourse = MaterialVersion::query()
        ->join('courses', 'courses.id', '=', 'material_versions.course_id')
        ->selectRaw('courses.code, count(*) as total')
        ->groupBy('courses.code')
        ->orderBy('courses.code')
        ->pluck('total', 'code')
        ->map(fn (mixed $total): int => (int) $total)
        ->all();

    expect($versionsPerCourse)->toBe(['BIO101' => 3, 'NET110' => 3, 'SEC120' => 3, 'SPA201' => 4])
        ->and(Material::query()->count())->toBe(8)
        ->and(MaterialVersion::query()->where('status', '!=', MaterialStatus::Ready->value)->count())->toBe(0);

    $subjuntivo = Material::query()->where('title', 'El presente de subjuntivo')->sole();
    expect($subjuntivo->versions()->orderBy('version')->pluck('original_name')->all())
        ->toBe(['subjuntivo.v1.md', 'subjuntivo.v2.md', 'subjuntivo.v3.md'])
        ->and($subjuntivo->currentVersion()->first()?->sections()->pluck('heading')->all())
        ->toBe(['El presente de subjuntivo', 'Formación', 'Usos', '¿Indicativo o subjuntivo?']);

    // Every stored section still selects exactly the text it was hashed from.
    MaterialVersion::query()->with('sections')->each(function (MaterialVersion $version): void {
        foreach ($version->sections as $section) {
            expect($section->matchesText((string) $version->normalized_text))->toBeTrue();
        }

        Storage::disk('local')->assertExists($version->storage_path);
    });

    // A heading-like line inside a code block stays body text.
    $layers = Material::query()->where('title', 'Network layers')->sole()->currentVersion()->sole();
    expect($layers->sections()->pluck('heading')->all())->toBe(['Network layers', 'TCP/IP model', 'Encapsulation', 'Ports']);
});

it('can be re-run without adding versions', function (): void {
    $this->seed();
    $before = MaterialVersion::query()->orderBy('id')->pluck('sha256')->all();

    $this->seed();

    expect(MaterialVersion::query()->orderBy('id')->pluck('sha256')->all())->toBe($before)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(13);
});

it('parses seeded material even when a real queue is configured', function (): void {
    Queue::fake();

    $this->seed();

    expect(MaterialVersion::query()->pluck('status')->unique()->values()->all())->toBe([MaterialStatus::Ready]);
});

it('gives each organization an admin who can open its courses material', function (): void {
    $this->seed();

    $harborAdmin = User::query()->where('email', 'harbor.admin@studyloop.test')->sole();
    $security = Course::query()->where('code', 'SEC120')->sole();
    $biology = Course::query()->where('code', 'BIO101')->sole();

    $this->actingAs($harborAdmin)->get(route('materials.index', $security))
        ->assertOk()
        ->assertSee('Storing passwords');
    $this->actingAs($harborAdmin)->get(route('materials.index', $biology))->assertForbidden();
});
