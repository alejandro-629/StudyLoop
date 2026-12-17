<?php

declare(strict_types=1);

use App\Models\Material;
use App\Models\Organization;
use App\Models\User;
use App\Support\Demo\DemoReset;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

// migrate:fresh runs inside these tests, so no wrapping transaction.
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['studyloop.demo_password' => 'a-demo-password-of-24ch']);
});

function seededDemo(): void
{
    Artisan::call('db:seed', ['--force' => true]);
}

it('seeds only the organizations the reset treats as demo data', function (): void {
    seededDemo();

    expect(Organization::query()->orderBy('slug')->pluck('slug')->all())
        ->toBe(collect(DemoReset::DEMO_ORGANIZATIONS)->sort()->values()->all());
});

it('puts a changed demo back to its seeded state', function (): void {
    seededDemo();
    $usersBefore = User::query()->orderBy('id')->pluck('email', 'id')->all();
    $materialsBefore = Material::query()->count();

    $northwind = Organization::query()->where('slug', 'northwind-college')->sole();
    $visitor = User::factory()->create(['email' => 'visitor@example.org']);
    $northwind->members()->attach($visitor, ['role' => 'member']);
    User::query()->where('email', 'learner@studyloop.test')->update(['name' => 'Renamed by a visitor']);

    $this->artisan('demo:reset', ['--yes' => true])
        ->expectsOutputToContain('Demo data seeded.')
        ->expectsOutputToContain('Demo reset to its seeded state (1.0.0-rc.1)')
        ->assertExitCode(0);

    expect(User::query()->orderBy('id')->pluck('email', 'id')->all())->toBe($usersBefore)
        ->and(User::query()->where('email', 'learner@studyloop.test')->value('name'))->toBe('Lena Learner')
        ->and(Material::query()->count())->toBe($materialsBefore);
});

it('refuses without --yes and deletes nothing', function (): void {
    seededDemo();
    User::factory()->create(['email' => 'visitor@example.org']);

    expect(Artisan::call('demo:reset'))->toBe(2)
        ->and(Artisan::output())->toContain('refused: not_confirmed')
        ->and(User::query()->where('email', 'visitor@example.org')->exists())->toBeTrue();
});

it('refuses in production even on the public demo', function (): void {
    seededDemo();
    config(['app.env' => 'production', 'studyloop.demo.public' => true]);

    expect(app(DemoReset::class)->refusals(true))->toBe(['production'])
        ->and(Artisan::call('demo:reset', ['--yes' => true]))->toBe(2)
        ->and(User::query()->count())->toBe(6);
});

it('refuses on a shared server that is not the public demo', function (): void {
    config(['app.env' => 'staging', 'studyloop.demo.public' => false]);

    expect(app(DemoReset::class)->refusals(true))->toBe(['not_a_demo']);
});

it('runs on the public demo in staging with a strong demo password', function (): void {
    seededDemo();
    config(['app.env' => 'staging', 'studyloop.demo.public' => true]);

    expect(app(DemoReset::class)->refusals(true))->toBe([]);
});

it('refuses the public demo without a strong demo password', function (?string $password): void {
    config(['app.env' => 'staging', 'studyloop.demo.public' => true, 'studyloop.demo_password' => $password]);

    expect(app(DemoReset::class)->refusals(true))->toBe(['weak_demo_password']);
})->with([
    'unset' => [null],
    'empty' => [''],
    'fifteen characters' => [str_repeat('p', 15)],
    'padded to sixteen' => ['   short-pass   '],
]);

it('refuses while an organization other than the demo ones exists', function (): void {
    seededDemo();
    Organization::query()->create(['name' => 'Real School', 'slug' => 'real-school']);

    expect(Artisan::call('demo:reset', ['--yes' => true]))->toBe(2)
        ->and(Artisan::output())->toContain('refused: non_demo_data')
        ->and(Organization::query()->where('slug', 'real-school')->exists())->toBeTrue()
        ->and(User::query()->count())->toBe(6);
});

it('lists every refusal at once', function (): void {
    seededDemo();
    Organization::query()->create(['name' => 'Real School', 'slug' => 'real-school']);
    config(['app.env' => 'production']);

    expect(app(DemoReset::class)->refusals(false))->toBe(['not_confirmed', 'production', 'non_demo_data']);
});

it('treats an empty database as resettable', function (): void {
    Artisan::call('migrate:reset', ['--force' => true]);

    expect(app(DemoReset::class)->refusals(true))->toBe([])
        ->and(Artisan::call('demo:reset', ['--yes' => true]))->toBe(0)
        ->and(User::query()->count())->toBe(6);
});
