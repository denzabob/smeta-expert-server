<?php

declare(strict_types=1);

namespace App\Domain\Crypto;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use stdClass;

final class CryptoController
{
    public function __construct(private readonly CryptoAccounting $accounting) {}

    public function entitlements(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->accounting->entitlements((int) $request->user('web')->getAuthIdentifier(), $request->session()->getId()));
    }

    public function reserve(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request) {
            $input = $this->payload($request, ['request_id', 'kind', 'quantity']);
            $quantity = $input['quantity'] ?? null;
            if (($input['kind'] ?? null) !== CryptoAccounting::KIND
                || ! is_int($quantity) || $quantity < 1 || $quantity > CryptoPolicy::MAX_BATCH) {
                throw $this->invalid();
            }

            return $this->accounting->reserve(
                (int) $request->user('web')->getAuthIdentifier(),
                $this->uuid($input['request_id'] ?? null),
                CryptoAccounting::KIND,
                $quantity,
                $request->session()->getId(),
            );
        });
    }

    public function start(Request $request, string $operation): JsonResponse
    {
        return $this->respond(function () use ($request, $operation) {
            $input = $this->payload($request, ['slot_id']);

            return $this->accounting->start(
                (int) $request->user('web')->getAuthIdentifier(),
                strtolower($operation),
                $this->uuid($input['slot_id'] ?? null),
                $request->session()->getId(),
            );
        });
    }

    public function settle(Request $request, string $operation): JsonResponse
    {
        return $this->respond(function () use ($request, $operation) {
            $input = $this->payload($request, ['slot_id', 'outcome']);
            $outcome = $input['outcome'] ?? null;
            if (! in_array($outcome, ['success', 'failed', 'cancelled'], true)) {
                throw $this->invalid();
            }

            return $this->accounting->settle(
                (int) $request->user('web')->getAuthIdentifier(),
                strtolower($operation),
                $this->uuid($input['slot_id'] ?? null),
                $outcome,
                $request->session()->getId(),
            );
        });
    }

    public function cancel(Request $request, string $operation): JsonResponse
    {
        return $this->respond(function () use ($request, $operation) {
            $this->payload($request, []);

            return $this->accounting->cancel((int) $request->user('web')->getAuthIdentifier(), strtolower($operation), $request->session()->getId());
        });
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            return response()->json($action());
        } catch (CryptoException $exception) {
            return response()->json(['code' => $exception->reason, 'message' => $exception->getMessage()], $exception->status);
        } catch (QueryException $exception) {
            Log::warning('Crypto accounting database operation failed.', ['sql_state' => $exception->getCode()]);

            return response()->json(['code' => 'ACCOUNTING_UNAVAILABLE', 'message' => 'Учёт подписаний временно недоступен.'], 503);
        }
    }

    private function payload(Request $request, array $fields): array
    {
        if ($request->query() !== [] || $request->files->count() !== 0) {
            throw $this->invalid();
        }

        $body = $request->getContent();
        if ($fields === [] && $body === '') {
            return [];
        }
        if (! $request->isJson() || strlen($body) > 1024) {
            throw $this->invalid();
        }

        try {
            $json = json_decode($body, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalid();
        }
        if (! $json instanceof stdClass || array_diff(array_keys((array) $json), $fields) !== []) {
            throw $this->invalid();
        }

        return (array) $json;
    }

    private function uuid(mixed $value): string
    {
        if (! is_string($value) || ! Str::isUuid($value, 4)) {
            throw $this->invalid();
        }

        return strtolower($value);
    }

    private function invalid(): CryptoException
    {
        return new CryptoException('INVALID_REQUEST', 422, 'Допустимы только параметры учёта подписи.');
    }
}
