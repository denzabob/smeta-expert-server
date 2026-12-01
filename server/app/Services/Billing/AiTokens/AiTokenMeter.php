<?php

declare(strict_types=1);

namespace App\Services\Billing\AiTokens;

use App\Models\AiTokenOperation;
use App\Models\User;
use App\Services\Billing\BillingGateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * AI token metering shared by every paid AI feature. One token is one model token
 * (input plus output) as reported by the provider.
 *
 * Usage: reserve() an upper estimate before calling the model, then charge() the actual
 * usage on success or release() on failure. Nothing starts when the estimate does not
 * fit into the monthly limit of the user's plan, and the balance never goes negative.
 *
 * The limit is mandatory: like storage quotas it ignores the billing observation and
 * fail-open flags. Limits reset every calendar month without carry-over.
 */
class AiTokenMeter
{
    public const DEFAULT_RESERVATION_MINUTES = 60;

    public function __construct(private readonly BillingGateService $billing) {}

    public function balance(int $userId): AiTokenBalance
    {
        $plan = $this->planLimit($userId);

        return $this->snapshot($userId, $plan, $this->currentPeriod());
    }

    /**
     * Hold tokens for one AI action. Repeating the call with the same key and arguments
     * returns the existing reservation.
     *
     * @throws AiTokenLimitExceededException
     * @throws AiTokenLimitUnavailableException
     * @throws AiTokenOperationConflictException
     */
    public function reserve(
        int $userId,
        string $feature,
        int $estimatedTokens,
        string $operationKey,
        int $ttlMinutes = self::DEFAULT_RESERVATION_MINUTES,
    ): AiTokenOperation {
        if ($estimatedTokens < 1 || $ttlMinutes < 1) {
            throw new InvalidArgumentException('Token estimate and reservation lifetime must be positive.');
        }
        if ($feature === '' || mb_strlen($feature) > 64 || $operationKey === '' || mb_strlen($operationKey) > 150) {
            throw new InvalidArgumentException('Feature and operation key must be non-empty and short enough.');
        }

        // Read before the transaction: it must not hold the account lock.
        $plan = $this->planLimit($userId);

        return DB::transaction(function () use ($userId, $feature, $estimatedTokens, $operationKey, $ttlMinutes, $plan) {
            $this->lockAccount($userId);

            $existing = AiTokenOperation::query()
                ->where('user_id', $userId)
                ->where('operation_key', $operationKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->status === AiTokenOperation::STATUS_RESERVED
                    && $existing->expires_at->isFuture()
                    && $existing->feature === $feature
                    && $existing->reserved_tokens === $estimatedTokens) {
                    return $existing;
                }

                throw new AiTokenOperationConflictException("AI token operation key {$operationKey} is already used.");
            }

            $period = $this->currentPeriod();
            $balance = $this->snapshot($userId, $plan, $period, lock: true);

            if (! $balance->isUnlimited() && $estimatedTokens > $balance->available()) {
                throw new AiTokenLimitExceededException($estimatedTokens, $balance);
            }

            return AiTokenOperation::query()->create([
                'user_id' => $userId,
                'operation_key' => $operationKey,
                'feature' => $feature,
                'status' => AiTokenOperation::STATUS_RESERVED,
                'period_start' => $period->toDateString(),
                'reserved_tokens' => $estimatedTokens,
                'charged_tokens' => 0,
                'plan_code' => $plan['plan_code'],
                'limit_snapshot' => $plan['limit'],
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);
        }, 3);
    }

    /**
     * Charge a successful action with the usage reported by the provider. If the usage
     * exceeds what is left of the limit, only the remainder is charged; the reported
     * token counts are stored unchanged.
     *
     * @throws AiTokenOperationConflictException
     */
    public function charge(
        int $operationId,
        int $promptTokens,
        int $completionTokens,
        ?string $provider = null,
        ?string $model = null,
    ): AiTokenOperation {
        $this->assertUsage($promptTokens, $completionTokens);

        return $this->withLockedOperation($operationId, function (AiTokenOperation $operation) use ($promptTokens, $completionTokens, $provider, $model) {
            if ($operation->status === AiTokenOperation::STATUS_CHARGED
                && $operation->prompt_tokens === $promptTokens
                && $operation->completion_tokens === $completionTokens) {
                return $operation;
            }
            if ($operation->status !== AiTokenOperation::STATUS_RESERVED) {
                throw new AiTokenOperationConflictException("AI token operation {$operation->id} is already finished.");
            }

            $charged = $promptTokens + $completionTokens;

            if ($operation->limit_snapshot !== null) {
                $others = $this->snapshot(
                    $operation->user_id,
                    ['limit' => $operation->limit_snapshot, 'plan_code' => (string) $operation->plan_code],
                    CarbonImmutable::parse($operation->period_start),
                    lock: true,
                    exceptOperationId: $operation->id,
                );
                $charged = min($charged, $others->available());
            }

            $operation->update([
                'status' => AiTokenOperation::STATUS_CHARGED,
                'charged_tokens' => $charged,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'provider' => $provider,
                'model' => $model,
                'finished_at' => now(),
            ]);

            return $operation;
        });
    }

    /**
     * Drop a reservation without charging. Safe to repeat and safe after charge() (no
     * effect), so it can be called from cleanup paths. Usage of a failed call may be
     * passed to keep its real cost visible.
     */
    public function release(
        int $operationId,
        string $reason,
        ?int $promptTokens = null,
        ?int $completionTokens = null,
        ?string $provider = null,
        ?string $model = null,
    ): AiTokenOperation {
        $this->assertUsage($promptTokens ?? 0, $completionTokens ?? 0);

        return $this->withLockedOperation($operationId, function (AiTokenOperation $operation) use ($reason, $promptTokens, $completionTokens, $provider, $model) {
            if ($operation->status !== AiTokenOperation::STATUS_RESERVED) {
                return $operation;
            }

            $operation->update([
                'status' => AiTokenOperation::STATUS_RELEASED,
                'release_reason' => mb_substr($reason, 0, 100),
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'provider' => $provider,
                'model' => $model,
                'finished_at' => now(),
            ]);

            return $operation;
        });
    }

    private function withLockedOperation(int $operationId, callable $callback): AiTokenOperation
    {
        $userId = (int) AiTokenOperation::query()->whereKey($operationId)->firstOrFail()->user_id;

        return DB::transaction(function () use ($operationId, $userId, $callback) {
            // Same lock order as reserve(): account first, then the operation.
            $this->lockAccount($userId);

            return $callback(AiTokenOperation::query()->whereKey($operationId)->lockForUpdate()->firstOrFail());
        }, 3);
    }

    private function lockAccount(int $userId): void
    {
        $account = DB::table('ai_token_accounts')->where('user_id', $userId);

        if ($account->clone()->lockForUpdate()->first() !== null) {
            return;
        }

        // The unique user key and the transaction retry cover concurrent first use.
        DB::table('ai_token_accounts')->insertOrIgnore(['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $account->lockForUpdate()->first();
    }

    /**
     * @param array{limit: ?int, plan_code: string} $plan
     * @param bool $lock read the latest committed rows (required while deciding on a write)
     */
    private function snapshot(
        int $userId,
        array $plan,
        CarbonImmutable $period,
        bool $lock = false,
        ?int $exceptOperationId = null,
    ): AiTokenBalance {
        $totals = DB::table('ai_token_operations')
            ->where('user_id', $userId)
            ->where('period_start', $period->toDateString())
            ->when($exceptOperationId !== null, fn ($query) => $query->where('id', '!=', $exceptOperationId))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->selectRaw(
                'COALESCE(SUM(charged_tokens), 0) AS used, '
                . 'COALESCE(SUM(CASE WHEN status = ? AND expires_at > ? THEN reserved_tokens ELSE 0 END), 0) AS reserved',
                [AiTokenOperation::STATUS_RESERVED, now()->toDateTimeString()],
            )
            ->first();

        return new AiTokenBalance(
            planCode: $plan['plan_code'],
            limit: $plan['limit'],
            used: (int) $totals->used,
            reserved: (int) $totals->reserved,
            periodStart: $period,
        );
    }

    /** @return array{limit: ?int, plan_code: string} */
    private function planLimit(int $userId): array
    {
        try {
            return $this->billing->aiTokenLimit(User::query()->findOrFail($userId));
        } catch (Throwable $e) {
            Log::error('AI token limit check failed', ['user_id' => $userId, 'exception' => $e]);

            throw new AiTokenLimitUnavailableException($e);
        }
    }

    private function currentPeriod(): CarbonImmutable
    {
        return CarbonImmutable::now()->startOfMonth();
    }

    private function assertUsage(int $promptTokens, int $completionTokens): void
    {
        if ($promptTokens < 0 || $completionTokens < 0) {
            throw new InvalidArgumentException('Token counts must be non-negative.');
        }
    }
}
