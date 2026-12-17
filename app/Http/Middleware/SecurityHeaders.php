<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Security\ContentSecurityPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every web response, and a Content-Security-Policy
 * (with a fresh nonce for Vite and Livewire tags) on HTML pages.
 * `STUDYLOOP_CSP` chooses `enforce`, `report-only` or `off`.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('studyloop.security.csp.mode', 'enforce');
        $csp = in_array($mode, ['enforce', 'report-only'], true);

        // The nonce must exist before any view renders its script tags.
        $nonce = $csp ? Vite::useCspNonce() : null;

        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        if ($nonce !== null && $this->isHtml($response)) {
            $policy = ContentSecurityPolicy::build(
                $nonce,
                ContentSecurityPolicy::sources((string) config('studyloop.security.csp.connect_src', '')),
                $this->devServer(),
                $this->reportUri(),
                $request->isSecure(),
            );
            $headers->set($mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only', $policy);
        }

        return $response;
    }

    private function isHtml(Response $response): bool
    {
        $type = (string) $response->headers->get('Content-Type', 'text/html');

        return str_starts_with(strtolower($type), 'text/html');
    }

    /**
     * While `npm run dev` runs, pages load scripts and styles from the Vite
     * server (public/hot holds its URL). Never the case in a built image.
     */
    private function devServer(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        $url = trim((string) file_get_contents(Vite::hotFile()));

        return $url === '' ? null : $url;
    }

    private function reportUri(): ?string
    {
        $uri = config('studyloop.security.csp.report_uri');

        return is_string($uri) && trim($uri) !== '' ? trim($uri) : null;
    }
}
