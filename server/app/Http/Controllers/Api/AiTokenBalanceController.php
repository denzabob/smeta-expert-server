<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Billing\AiTokens\AiTokenLimitUnavailableException;
use App\Services\Billing\AiTokens\AiTokenMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/ai-tokens/balance — the current month's AI tokens of the signed-in user.
 * Available regardless of the billing UI flags: the limit applies even when they are off.
 */
class AiTokenBalanceController extends Controller
{
    public function __invoke(Request $request, AiTokenMeter $meter): JsonResponse
    {
        try {
            return response()->json($meter->balance((int) $request->user()->id)->toArray());
        } catch (AiTokenLimitUnavailableException $exception) {
            return response()->json([
                'code' => 'ai_token_limit_unavailable',
                'message' => $exception->getMessage(),
            ], 503);
        }
    }
}
