<?php

declare(strict_types=1);

use App\Support\Demo\DemoReset;

/**
 * Codes in the first column of the Markdown table that follows `$heading`.
 *
 * @return list<string>
 */
function publicDemoTableCodes(string $heading): array
{
    $doc = (string) file_get_contents(base_path('docs/operations/public-demo.md'));
    $section = explode($heading, $doc, 2)[1] ?? '';
    $section = preg_split('/^#{2,3} /m', $section)[0] ?? '';

    preg_match_all('/^\| `([a-z_]+)` \|/m', $section, $matches);

    return $matches[1];
}

it('lists every demo:reset refusal in the order the command reports them', function (): void {
    expect(publicDemoTableCodes('## The nightly reset'))->toBe(DemoReset::REFUSALS);
});

it('lists the public demo deploy checks the code refuses', function (): void {
    expect(publicDemoTableCodes('### Extra deploy checks'))
        ->toBe(['missing_demo_password', 'demo_model_not_mock', 'invalid_demo_reset_time']);

    $staging = (string) file_get_contents(base_path('docs/operations/staging.md'));

    foreach (publicDemoTableCodes('### Extra deploy checks') as $code) {
        expect($staging)->toContain("| `{$code}` |");
    }
});

it('keeps one version in VERSION, package.json and the config', function (): void {
    $version = trim((string) file_get_contents(base_path('VERSION')));
    $package = json_decode((string) file_get_contents(base_path('package.json')), true);

    expect($version)->toMatch('/\A\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?\z/')
        ->and($package['version'] ?? null)->toBe($version)
        ->and(config('studyloop.version'))->toBe($version);
});
