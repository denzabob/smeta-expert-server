<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a route as deprecated and records who still calls it.
 *
 * Used for legacy APIs that the web client no longer calls, so they can be
 * removed once the logs show no remaining callers (e.g. the browser extension).
 */
class LogDeprecatedApiUsage
{
    public function handle(Request $request, Closure $next): Response
    {
        Log::info('deprecated_api.called', [
            'route' => $request->route()?->uri(),
            'method' => $request->method(),
            'user_id' => $request->user()?->id,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 200),
        ]);

        $response = $next($request);
        $response->headers->set('Deprecation', 'true');

        return $response;
    }
}
