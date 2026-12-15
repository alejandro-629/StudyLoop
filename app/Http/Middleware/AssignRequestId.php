<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an ID: the caller's `X-Request-Id` when it looks
 * like one (a proxy or load balancer usually sets it), otherwise a new
 * ULID. The ID goes into the log context, so every log line of the
 * request carries it, and Laravel copies the context into jobs the
 * request dispatches. It is returned in the `X-Request-Id` header so a
 * support request can quote it.
 */
final class AssignRequestId
{
    public const HEADER = 'X-Request-Id';

    public const CONTEXT_KEY = 'request_id';

    private const ACCEPTED = '/\A[A-Za-z0-9._:=\-]{8,64}\z/';

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get(self::HEADER);
        $id = is_string($incoming) && preg_match(self::ACCEPTED, $incoming) === 1
            ? $incoming
            : Str::lower((string) Str::ulid());

        Context::add(self::CONTEXT_KEY, $id);

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
