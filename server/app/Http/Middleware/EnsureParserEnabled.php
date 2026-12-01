<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The supplier parser is frozen: its HTTP API (public material intake, internal
 * callbacks and the console screens) answers 404 unless PARSER_ENABLED=true.
 *
 * Before enabling it again, protect the material intake routes: they accept data
 * without authentication.
 */
final class EnsureParserEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('parser.enabled', false)) {
            return response()->json(['message' => 'Парсер отключён.'], Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }
}
