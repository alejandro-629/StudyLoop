<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Materials\DuplicateMaterialUpload;
use App\Actions\Materials\UploadMaterialVersion;
use App\Enums\MaterialFormat;
use App\Jobs\ParseMaterialVersion;
use App\Models\Course;
use App\Models\Material;
use App\Models\MaterialVersion;
use App\Models\Organization;
use App\Models\User;
use finfo;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Synthetic course material for four demo courses, several with more than
 * one version, uploaded through the same action as the upload page and
 * parsed right away. Files live in `database/seeders/demo-materials/<CODE>`
 * named `<slug>.v<N>.<ext>`. Re-running skips files whose bytes are
 * already stored in the course, so versions are never duplicated.
 */
final class DemoMaterialsSeeder extends Seeder
{
    /**
     * organization slug => course code => [course title, uploader email, material title per slug]
     *
     * @var array<string, array<string, array{0: string, 1: string, 2: array<string, string>}>>
     */
    private const COURSES = [
        'northwind-college' => [
            'BIO101' => ['Introductory Cell Biology', 'admin@studyloop.test', [
                'cell-membrane' => 'The cell membrane',
                'organelles' => 'Organelles at a glance',
            ]],
            'SPA201' => ['Intermediate Spanish', 'admin@studyloop.test', [
                'subjuntivo' => 'El presente de subjuntivo',
                'vocabulario' => 'Vocabulario: la ciudad',
            ]],
        ],
        'harbor-tech' => [
            'NET110' => ['Networking Fundamentals', 'harbor.admin@studyloop.test', [
                'layers' => 'Network layers',
                'subnetting' => 'Subnetting basics',
            ]],
            'SEC120' => ['Web Security Basics', 'harbor.admin@studyloop.test', [
                'security-headers' => 'HTTP security headers',
                'password-storage' => 'Storing passwords',
            ]],
        ],
    ];

    public function run(UploadMaterialVersion $upload): void
    {
        $added = 0;

        foreach (self::COURSES as $slug => $courses) {
            $organization = Organization::query()->where('slug', $slug)->first();

            if ($organization === null) {
                $this->command->warn("Organization {$slug} not found; run DemoOrganizationsSeeder first.");

                continue;
            }

            foreach ($courses as $code => [$courseTitle, $uploaderEmail, $materials]) {
                $course = Course::query()->firstOrCreate(
                    ['organization_id' => $organization->id, 'code' => $code],
                    ['title' => $courseTitle],
                );
                $uploader = User::query()->where('email', $uploaderEmail)->firstOrFail();

                foreach ($materials as $materialSlug => $materialTitle) {
                    foreach ($this->versionFiles($code, $materialSlug) as $path) {
                        $added += $this->uploadOnce($upload, $uploader, $course, $materialTitle, $path) ? 1 : 0;
                    }
                }
            }
        }

        if ($added > 0) {
            $this->command->info("Demo material versions added: {$added}");
        }
    }

    /**
     * @return list<string> paths ordered by version number
     */
    private function versionFiles(string $code, string $slug): array
    {
        $paths = glob(__DIR__."/demo-materials/{$code}/{$slug}.v*.*") ?: [];

        usort($paths, fn (string $a, string $b): int => $this->versionNumber($a) <=> $this->versionNumber($b));

        if ($paths === []) {
            throw new RuntimeException("No demo material files for {$code}/{$slug}.");
        }

        return $paths;
    }

    private function versionNumber(string $path): int
    {
        return preg_match('/\.v(\d+)\.[a-z]+$/', $path, $match) === 1 ? (int) $match[1] : 0;
    }

    private function uploadOnce(UploadMaterialVersion $upload, User $uploader, Course $course, string $title, string $path): bool
    {
        $bytes = (string) file_get_contents($path);

        if (MaterialVersion::query()->where('course_id', $course->id)->where('sha256', hash('sha256', $bytes))->exists()) {
            return false;
        }

        $format = MaterialFormat::fromExtension(pathinfo($path, PATHINFO_EXTENSION))
            ?? throw new RuntimeException("Unsupported demo material {$path}.");
        $mimeType = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $material = Material::query()->where('course_id', $course->id)->where('title', $title)->first();

        // Copy to a temporary file: the action reads an UploadedFile.
        $temporary = tempnam(sys_get_temp_dir(), 'studyloop-demo-');

        if ($temporary === false) {
            throw new RuntimeException('Could not create a temporary file.');
        }

        try {
            file_put_contents($temporary, $bytes);
            $file = new UploadedFile($temporary, basename($path), $mimeType, null, true);

            try {
                $version = $upload->handle($uploader, $course, $file, $format, $mimeType, $material, $title);
            } catch (DuplicateMaterialUpload) {
                return false;
            }
        } finally {
            @unlink($temporary);
        }

        // Parse now, bypassing the queue, so the demo works without a
        // worker; the queued copy of the job then finds the version parsed
        // and does nothing.
        app()->call([new ParseMaterialVersion($version->id), 'handle']);

        return true;
    }
}
