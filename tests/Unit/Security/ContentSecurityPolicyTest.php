<?php

declare(strict_types=1);

use App\Support\Security\ContentSecurityPolicy;

const TEST_NONCE = 'r4nd0mN0nceValue1234';

/**
 * @return array<string, string>
 */
function directives(string $policy): array
{
    $parsed = [];
    foreach (explode('; ', $policy) as $part) {
        [$name, $sources] = array_pad(explode(' ', $part, 2), 2, '');
        $parsed[$name] = $sources;
    }

    return $parsed;
}

it('allows scripts and style elements only from this origin or with the nonce', function (): void {
    $policy = directives(ContentSecurityPolicy::build(TEST_NONCE));

    expect($policy['default-src'])->toBe("'self'")
        ->and($policy['script-src'])->toBe("'self' 'nonce-".TEST_NONCE."' 'unsafe-eval'")
        ->and($policy['style-src'])->toBe("'self' 'nonce-".TEST_NONCE."'")
        ->and($policy['style-src-attr'])->toBe("'unsafe-inline'")
        ->and($policy['object-src'])->toBe("'none'")
        ->and($policy['frame-ancestors'])->toBe("'none'")
        ->and($policy['base-uri'])->toBe("'self'")
        ->and($policy['form-action'])->toBe("'self'")
        ->and($policy['connect-src'])->toBe("'self'")
        ->and($policy)->not->toHaveKey('upgrade-insecure-requests')
        ->and($policy['script-src'])->not->toContain('unsafe-inline');
});

it('adds the live-update origin, the Vite dev server and a report URI', function (): void {
    $policy = directives(ContentSecurityPolicy::build(
        TEST_NONCE,
        ['ws://localhost:8080', 'ws://localhost:8080/'],
        'http://[::1]:5173',
        'https://reports.example.org/csp',
        upgradeInsecure: true,
    ));

    expect($policy['connect-src'])->toBe("'self' ws://localhost:8080 http://[::1]:5173 ws://[::1]:5173")
        ->and($policy['report-uri'])->toBe('https://reports.example.org/csp')
        ->and($policy)->toHaveKey('upgrade-insecure-requests');

    $hot = directives(ContentSecurityPolicy::build(TEST_NONCE, [], 'http://localhost:5173'));
    expect($hot['script-src'])->toEndWith(' http://localhost:5173')
        ->and($hot['style-src'])->toEndWith(' http://localhost:5173')
        ->and($hot['connect-src'])->toBe("'self' http://localhost:5173 ws://localhost:5173");
});

it('accepts only plain origins as extra sources', function (string $value): void {
    expect(fn () => ContentSecurityPolicy::sources($value))->toThrow(InvalidArgumentException::class);
})->with([
    'wildcard' => ['*'],
    'keyword' => ["'unsafe-inline'"],
    'scheme only' => ['https:'],
    'javascript' => ['javascript:alert(1)'],
    'path' => ['https://cdn.example.org/lib.js'],
    'smuggled directive' => ["wss://a.example; script-src 'unsafe-inline'"],
    'wildcard host' => ['https://*.example.org'],
]);

it('splits configured origins on spaces and commas', function (): void {
    expect(ContentSecurityPolicy::sources(' wss://live.example.org , ws://localhost:8080  wss://live.example.org '))
        ->toBe(['wss://live.example.org', 'ws://localhost:8080'])
        ->and(ContentSecurityPolicy::sources(''))->toBe([]);
});

it('refuses a malformed nonce or a non-https report URI', function (): void {
    expect(fn () => ContentSecurityPolicy::build("abc'; script-src *"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ContentSecurityPolicy::build('short'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ContentSecurityPolicy::build(TEST_NONCE, [], null, 'http://reports.example.org'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ContentSecurityPolicy::build(TEST_NONCE, [], null, 'https://a.example; script-src *'))->toThrow(InvalidArgumentException::class);
});
