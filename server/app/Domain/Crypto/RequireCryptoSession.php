<?php

declare(strict_types=1);

namespace App\Domain\Crypto;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RequireCryptoSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $this->unauthenticated();
        }

        $user = Auth::guard('web')->user();
        if ($user === null) {
            return $this->unauthenticated();
        }

        if ($user->isBlocked() || $user->trashed()) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'Учетная запись недоступна.'], 403);
        }
        if ($user->current_session_id && $request->session()->getId() !== $user->current_session_id) {
            return $this->unauthenticated();
        }

        Auth::shouldUse('web');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function unauthenticated(): Response
    {
        return response()->json(['code' => 'UNAUTHENTICATED', 'message' => 'Требуется активная сессия.'], 401);
    }
}
