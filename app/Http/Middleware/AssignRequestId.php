<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a validated correlation ID to every API request, attaches it to
 * Laravel's log context, and echoes it on the X-Request-Id response header.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->header('X-Request-Id');

        $requestId = is_string($incoming) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $incoming) === 1
            ? $incoming
            : (string) Str::uuid();

        $request->headers->set('X-Request-Id', $requestId);
        Context::add('requestId', $requestId);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
