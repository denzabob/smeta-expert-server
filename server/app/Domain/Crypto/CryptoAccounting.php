<?php

declare(strict_types=1);

namespace App\Domain\Crypto;

use App\Models\UsageCounter;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class CryptoAccounting
{
    public const KIND = 'document_signing';

    public function __construct(private readonly CryptoPolicy $policy) {}

    public function entitlements(int $userId, ?string $sessionId = null): array
    {
        return $this->withUser($userId, function (CarbonImmutable $now) use ($userId) {
            $policy = $this->policy->forUser($userId, $now);
            [$from, $to] = $this->period($userId, $now);

            return $policy + $this->balance($userId, $from, $to, $policy['limit'], $now) + [
                'period' => config('crypto.period'),
                'timezone' => config('crypto.timezone'),
                'period_start' => $from->toIso8601String(),
                'period_end' => $to->toIso8601String(),
            ];
        }, sessionId: $sessionId);
    }

    public function reserve(int $userId, string $requestId, string $kind, int $quantity, ?string $sessionId = null): array
    {
        return $this->withUser($userId, function (CarbonImmutable $now) use ($userId, $requestId, $kind, $quantity) {
            $existing = DB::table('crypto_operations')->where('user_id', $userId)->where('request_id', $requestId)->first();
            if ($existing !== null) {
                if ($existing->kind !== $kind || (int) $existing->quantity !== $quantity) {
                    throw $this->conflict('Идентификатор запроса уже связан с другой операцией.');
                }
                $this->expireOperation($existing, $now);

                return $this->operationResponse($existing);
            }

            $policy = $this->policy->forUser($userId, $now);
            $this->assertSigning($policy, $quantity);
            [$from, $to] = $this->period($userId, $now);
            $balance = $this->balance($userId, $from, $to, $policy['limit'], $now);
            if ($balance['remaining'] !== null && $quantity > $balance['remaining']) {
                throw new CryptoException('QUOTA_EXCEEDED', 409, 'Недостаточно доступных подписаний.');
            }

            $expires = min($now->addMinutes((int) config('crypto.reservation_minutes')), $to);
            $operation = [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'request_id' => $requestId,
                'kind' => $kind,
                'quantity' => $quantity,
                'period_start' => $from->toDateTimeString(),
                'period_end' => $to->toDateTimeString(),
                'expires_at' => $expires->toDateTimeString(),
                'plan_code' => $policy['plan_code'],
                'policy_version' => $policy['policy_version'],
                'limit_snapshot' => $policy['limit'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
            DB::table('crypto_operations')->insert($operation);

            $slots = [];
            for ($position = 1; $position <= $quantity; $position++) {
                $slots[] = [
                    'id' => (string) Str::uuid(),
                    'operation_id' => $operation['id'],
                    'position' => $position,
                    'status' => 'reserved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('crypto_operation_slots')->insert($slots);

            return $this->operationResponse((object) $operation);
        }, sessionId: $sessionId);
    }

    public function start(int $userId, string $operationId, string $slotId, ?string $sessionId = null): array
    {
        return $this->withUser($userId, function (CarbonImmutable $now) use ($userId, $operationId, $slotId) {
            $operation = $this->operation($userId, $operationId);
            $this->expireOperation($operation, $now);
            $slot = $this->slot($operationId, $slotId);

            if ($slot->status === 'expired') {
                throw new CryptoException('RESERVATION_EXPIRED', 409, 'Срок резерва истёк.');
            }
            if ($slot->status !== 'reserved') {
                return $this->slotResponse($slot) + ['start_granted' => false];
            }

            $policy = $this->policy->forUser($userId, $now);
            $this->assertSigning($policy, (int) $operation->quantity);
            [$from, $to] = $this->period($userId, $now);
            if ($operation->period_start !== $from->toDateTimeString()
                || $operation->period_end !== $to->toDateTimeString()
                || $operation->policy_version !== $policy['policy_version']) {
                throw $this->conflict('Изменилась политика подписи. Создайте новый резерв.');
            }
            $balance = $this->balance($userId, $from, $to, $policy['limit'], $now);
            if ($policy['limit'] !== null && $balance['used'] + $balance['reserved'] > $policy['limit']) {
                throw new CryptoException('QUOTA_EXCEEDED', 409, 'Текущий лимит подписаний уменьшился.');
            }

            $this->slots($operationId)->where('id', $slotId)->update([
                'status' => 'started',
                'started_at' => $now,
                'hold_until' => $this->utc($operation->expires_at)->addMinutes((int) config('crypto.unknown_hold_minutes')),
                'updated_at' => $now,
            ]);
            $slot->status = 'started';

            return $this->slotResponse($slot) + ['start_granted' => true];
        }, sessionId: $sessionId);
    }

    public function settle(int $userId, string $operationId, string $slotId, string $outcome, ?string $sessionId = null): array
    {
        return $this->withUser($userId, function (CarbonImmutable $now) use ($userId, $operationId, $slotId, $outcome) {
            $operation = $this->operation($userId, $operationId);
            $this->expireOperation($operation, $now);
            $slot = $this->slot($operationId, $slotId);

            if ($slot->reported_outcome === $outcome) {
                return $this->slotResponse($slot);
            }
            if ($slot->reported_outcome !== null || ! in_array($slot->status, ['started', 'unknown', 'unknown_released'], true)) {
                throw $this->conflict('Результат слота нельзя изменить.');
            }

            $status = $slot->status === 'unknown_released' ? 'unknown_released' : $outcome;
            $eventId = $status === 'success' ? $this->charge($operation, $slotId, $now) : null;
            $this->slots($operationId)->where('id', $slotId)->update([
                'status' => $status,
                'reported_outcome' => $outcome,
                'reported_at' => $now,
                'usage_event_id' => $eventId,
                'updated_at' => $now,
            ]);
            $slot->status = $status;
            $slot->reported_outcome = $outcome;

            return $this->slotResponse($slot);
        }, sessionId: $sessionId);
    }

    public function cancel(int $userId, string $operationId, ?string $sessionId = null): array
    {
        return $this->withUser($userId, function (CarbonImmutable $now) use ($userId, $operationId) {
            $operation = $this->operation($userId, $operationId);
            $this->expireOperation($operation, $now);
            $this->slots($operationId)->where('status', 'reserved')->update([
                'status' => 'cancelled',
                'updated_at' => $now,
            ]);

            return $this->operationResponse($operation);
        }, sessionId: $sessionId);
    }

    public function expireDue(): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::table('crypto_operations')
            ->where('expires_at', '<=', $now)
            ->whereExists(function (Builder $slots) {
                $slots->selectRaw('1')->from('crypto_operation_slots')
                    ->whereColumn('operation_id', 'crypto_operations.id')
                    ->whereIn('status', ['reserved', 'started', 'unknown']);
            })
            ->chunkById(100, function ($operations) {
                foreach ($operations as $operation) {
                    $this->withUser(
                        (int) $operation->user_id,
                        function (CarbonImmutable $clock) use ($operation) {
                            $this->expireOperation($operation, $clock);
                        },
                        cleanup: true,
                    );
                }
            });
    }

    private function withUser(int $userId, callable $action, bool $cleanup = false, ?string $sessionId = null): mixed
    {
        return DB::transaction(function () use ($userId, $action, $cleanup, $sessionId) {
            // Reserve, mutation and scheduler always lock the same owner first, including on first use.
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id', 'auth_status', 'deleted_at', 'current_session_id']);
            if ($user === null) {
                if ($cleanup) {
                    return null;
                }
                throw new CryptoException('UNAUTHENTICATED', 401, 'Требуется вход.');
            }
            if (! $cleanup && ($user->auth_status === 'blocked' || $user->deleted_at !== null)) {
                throw new CryptoException('FORBIDDEN', 403, 'Учетная запись недоступна.');
            }

            if ($sessionId !== null && $user->current_session_id !== null && $sessionId !== $user->current_session_id) {
                throw new CryptoException('UNAUTHENTICATED', 401, 'Требуется активная сессия.');
            }

            return $action(CarbonImmutable::now('UTC'));
        }, 3);
    }

    private function operation(int $userId, string $operationId): stdClass
    {
        return DB::table('crypto_operations')->where('user_id', $userId)->where('id', $operationId)->first()
            ?? throw $this->notFound();
    }

    private function slots(string $operationId): Builder
    {
        return DB::table('crypto_operation_slots')->where('operation_id', $operationId);
    }

    private function slot(string $operationId, string $slotId): stdClass
    {
        return $this->slots($operationId)->where('id', $slotId)->first() ?? throw $this->notFound();
    }

    private function expireOperation(stdClass $operation, CarbonImmutable $now): void
    {
        if ($now->lt($this->utc($operation->expires_at))) {
            return;
        }

        $slots = $this->slots($operation->id);
        (clone $slots)->where('status', 'reserved')->update(['status' => 'expired', 'updated_at' => $now]);
        (clone $slots)->where('status', 'started')->where('hold_until', '>', $now)
            ->update(['status' => 'unknown', 'updated_at' => $now]);
        $slots->whereIn('status', ['started', 'unknown'])->where('hold_until', '<=', $now)
            ->update(['status' => 'unknown_released', 'updated_at' => $now]);
    }

    /** @return array{CarbonImmutable,CarbonImmutable} */
    private function period(int $userId, CarbonImmutable $now): array
    {
        $timezone = config('crypto.timezone');
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Часовой пояс расчёта недоступен.');
        }
        $local = $now->setTimezone($timezone);
        [$from, $to] = match (config('crypto.period')) {
            'calendar_month' => [$local->startOfMonth(), $local->startOfMonth()->addMonth()],
            'calendar_week' => [$local->startOfWeek(CarbonImmutable::MONDAY), $local->startOfWeek(CarbonImmutable::MONDAY)->addWeek()],
            'fixed_days' => $this->fixedPeriod($local),
            default => throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Расчётный период недоступен.'),
        };
        $from = $from->utc();
        $to = $to->utc();

        $overlap = DB::table('crypto_operations')->where('user_id', $userId)
            ->where('period_start', '<', $to)->where('period_end', '>', $from)
            ->where(fn (Builder $query) => $query->where('period_start', '!=', $from)->orWhere('period_end', '!=', $to))
            ->exists();
        if ($overlap) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Границы расчётного периода изменились. Обратитесь в поддержку.');
        }

        return [$from, $to];
    }

    /** @return array{CarbonImmutable,CarbonImmutable} */
    private function fixedPeriod(CarbonImmutable $local): array
    {
        $days = filter_var(config('crypto.period_days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 3652059],
        ]);
        $date = config('crypto.period_anchor');
        if ($days === false || ! is_string($date) || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Настройки фиксированного периода недоступны.');
        }

        // Count local calendar dates in UTC so that a DST change does not add or remove a day.
        $anchor = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
        $today = CarbonImmutable::createFromFormat('!Y-m-d', $local->toDateString(), 'UTC');
        if ($today->lt($anchor)) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Фиксированный расчётный период ещё не начался.');
        }

        $elapsed = (int) $anchor->diffAsDateInterval($today)->days;
        $from = $anchor->addDays(intdiv($elapsed, $days) * $days);
        $to = $from->addDays($days);
        if ($from->year < 1000 || $to->year > 9999) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Фиксированный период вне диапазона дат.');
        }

        return [$from->shiftTimezone($local->getTimezone()), $to->shiftTimezone($local->getTimezone())];
    }

    private function balance(int $userId, CarbonImmutable $from, CarbonImmutable $to, ?int $limit, CarbonImmutable $now): array
    {
        $used = (int) UsageCounter::query()->where($this->counterKey($userId, $from, $to))->value('quantity');

        $reserved = DB::table('crypto_operation_slots as slots')
            ->join('crypto_operations as operations', 'operations.id', '=', 'slots.operation_id')
            ->where('operations.user_id', $userId)->where('operations.period_start', $from)
            ->where('operations.period_end', $to)
            ->where(function (Builder $query) use ($now) {
                $query->where(fn (Builder $q) => $q->where('slots.status', 'reserved')->where('operations.expires_at', '>', $now))
                    ->orWhere(fn (Builder $q) => $q->whereIn('slots.status', ['started', 'unknown'])->where('slots.hold_until', '>', $now));
            })
            ->count();

        return [
            'used' => $used,
            'reserved' => $reserved,
            'remaining' => $limit === null ? null : max(0, $limit - $used - $reserved),
        ];
    }

    private function charge(stdClass $operation, string $slotId, CarbonImmutable $now): int
    {
        $userId = (int) $operation->user_id;
        $event = UsageEvent::query()->create([
            'owner_type' => 'user',
            'owner_id' => $userId,
            'user_id' => $userId,
            'metric_code' => CryptoPolicy::METRIC,
            'feature_code' => CryptoPolicy::SIGN,
            'quantity' => 1,
            'unit' => 'document',
            'request_id' => $operation->request_id,
            'idempotency_key' => $slotId,
            'source' => 'crypto_client',
            'occurred_at' => $now,
        ]);
        $counter = UsageCounter::query()->firstOrCreate(
            $this->counterKey($userId, $this->utc($operation->period_start), $this->utc($operation->period_end)),
            ['quantity' => 0, 'limit_snapshot' => ['limit' => $operation->limit_snapshot, 'policy_version' => $operation->policy_version]],
        );
        $counter->increment('quantity');

        return (int) $event->id;
    }

    private function counterKey(int $userId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            'owner_type' => 'user',
            'owner_id' => $userId,
            'metric_code' => CryptoPolicy::METRIC,
            'period_start' => $from->toDateTimeString(),
            'period_end' => $to->toDateTimeString(),
        ];
    }

    private function assertSigning(array $policy, int $quantity): void
    {
        if (! $policy['can_sign']) {
            throw new CryptoException('FEATURE_DISABLED', 403, 'Подписание сейчас недоступно.');
        }
        if ($quantity > $policy['batch_limit']) {
            throw new CryptoException('BATCH_LIMIT_EXCEEDED', 409, 'Количество документов превышает допустимый размер пакета.');
        }
    }

    private function operationResponse(stdClass $operation): array
    {
        return [
            'id' => $operation->id,
            'request_id' => $operation->request_id,
            'kind' => $operation->kind,
            'quantity' => (int) $operation->quantity,
            'policy_version' => $operation->policy_version,
            'period_start' => $this->utc($operation->period_start)->toIso8601String(),
            'period_end' => $this->utc($operation->period_end)->toIso8601String(),
            'expires_at' => $this->utc($operation->expires_at)->toIso8601String(),
            'slots' => $this->slots($operation->id)->orderBy('position')->get()->map($this->slotResponse(...))->all(),
        ];
    }

    private function slotResponse(stdClass $slot): array
    {
        return [
            'id' => $slot->id,
            'status' => $slot->status,
            'outcome' => $slot->reported_outcome,
            'charged' => $slot->status === 'success',
        ];
    }

    private function conflict(string $message): CryptoException
    {
        return new CryptoException('CONFLICT', 409, $message);
    }

    private function notFound(): CryptoException
    {
        return new CryptoException('NOT_FOUND', 404, 'Операция или слот не найдены.');
    }

    private function utc(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }
}
