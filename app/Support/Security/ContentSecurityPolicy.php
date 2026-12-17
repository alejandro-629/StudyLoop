<?php

declare(strict_types=1);

namespace App\Support\Security;

use InvalidArgumentException;

/**
 * Builds the Content-Security-Policy header for HTML pages.
 *
 * Scripts and `<style>` elements run only from this origin or with the
 * per-request nonce (Vite and Livewire add it to their tags). Two
 * allowances are deliberate and documented in docs/security/hardening.md:
 * `'unsafe-eval'`, because Alpine (shipped with Livewire 3) evaluates
 * `x-data`/`wire:` expressions with `new Function`, and
 * `style-src-attr 'unsafe-inline'`, because Livewire/Alpine set `style`
 * attributes while morphing the page and two views size bars that way.
 * Neither lets an injected `<script>` or stylesheet run.
 */
final class ContentSecurityPolicy
{
    public const MODES = ['enforce', 'report-only', 'off'];

    private const NONCE = '/\A[A-Za-z0-9+\/_\-]{16,128}={0,2}\z/';

    private const SOURCE = '/\A(?:https?|wss?):\/\/(?:[A-Za-z0-9.\-]+|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?\z/';

    /**
     * @param  list<string>  $connectSources  extra `connect-src` origins (live updates)
     * @param  string|null  $devServer  the Vite dev server origin while it runs
     */
    public static function build(string $nonce, array $connectSources = [], ?string $devServer = null, ?string $reportUri = null, bool $upgradeInsecure = false): string
    {
        if (preg_match(self::NONCE, $nonce) !== 1) {
            throw new InvalidArgumentException('The CSP nonce must be a base64 token of 16–128 characters.');
        }

        $dev = $devServer === null ? [] : self::origins($devServer);
        $connect = array_values(array_unique([...self::sources($connectSources), ...$dev, ...self::websockets($dev)]));

        $directives = [
            'default-src' => ["'self'"],
            'base-uri' => ["'self'"],
            'object-src' => ["'none'"],
            'frame-ancestors' => ["'none'"],
            'form-action' => ["'self'"],
            'img-src' => ["'self'", 'data:'],
            'font-src' => ["'self'"],
            'script-src' => ["'self'", "'nonce-{$nonce}'", "'unsafe-eval'", ...$dev],
            'style-src' => ["'self'", "'nonce-{$nonce}'", ...$dev],
            'style-src-attr' => ["'unsafe-inline'"],
            'connect-src' => ["'self'", ...$connect],
            'worker-src' => ["'none'"],
            'manifest-src' => ["'self'"],
        ];

        $parts = array_map(fn (string $name, array $sources): string => $name.' '.implode(' ', $sources), array_keys($directives), $directives);

        if ($upgradeInsecure) {
            $parts[] = 'upgrade-insecure-requests';
        }

        if ($reportUri !== null && $reportUri !== '') {
            if (preg_match('/\Ahttps:\/\/[^\s;,]+\z/', $reportUri) !== 1) {
                throw new InvalidArgumentException('The CSP report URI must be an https URL.');
            }
            $parts[] = 'report-uri '.$reportUri;
        }

        return implode('; ', $parts);
    }

    /**
     * Space- or comma-separated origins from configuration. Anything that is
     * not a plain http(s)/ws(s) origin is refused, so a typo can never widen
     * the policy to `*` or smuggle in another directive.
     *
     * @param  list<string>|string  $value
     * @return list<string>
     */
    public static function sources(array|string $value): array
    {
        $items = is_string($value) ? preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : $value;
        $sources = [];

        foreach ($items === false ? [] : $items as $item) {
            $item = rtrim(trim($item), '/');
            if ($item === '') {
                continue;
            }
            if (preg_match(self::SOURCE, $item) !== 1) {
                throw new InvalidArgumentException("Not a CSP origin: [{$item}].");
            }
            $sources[] = $item;
        }

        return array_values(array_unique($sources));
    }

    /**
     * @return list<string>
     */
    private static function origins(string $url): array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        return self::sources($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    /**
     * @param  list<string>  $origins
     * @return list<string>
     */
    private static function websockets(array $origins): array
    {
        return array_map(fn (string $origin): string => (string) preg_replace('/\Ahttp/', 'ws', $origin), $origins);
    }
}
