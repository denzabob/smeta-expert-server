<?php

declare(strict_types=1);

namespace App\Domain\Crypto;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\FeatureEntitlement;
use Carbon\CarbonImmutable;

final class CryptoPolicy
{
    public const SIGN = 'crypto.sign';

    public const METRIC = 'crypto.sign.documents';

    public const BATCH_LIMIT = 'crypto.sign.batch';

    public const MAX_BATCH = 50;

    /** @return array{enabled:bool,can_sign:bool,can_verify:bool,limit:?int,batch_limit:int,plan_code:string,policy_source:string,policy_version:string} */
    public function forUser(int $userId, CarbonImmutable $now): array
    {
        $enabled = config('crypto.enabled') === true;
        $canSign = $enabled && config('crypto.signing_enabled') === true;
        $canVerify = $enabled && config('crypto.verification_enabled') === true;
        $planCode = 'crypto_free';
        $policySource = 'free';
        $limit = $this->limit(config('crypto.free_signing_limit'));
        $batchLimit = $this->batchLimit(config('crypto.free_batch_limit'));

        if ($canSign) {
            $plan = $this->activePlan($userId, $now);
            if (($plan?->features_json[self::SIGN] ?? null) === true) {
                $planCode = $plan->code;
                $policySource = 'subscription';
                $limits = $plan->limits_json ?? [];
                $limit = array_key_exists(self::METRIC, $limits) ? $this->limit($limits[self::METRIC]) : $limit;
                $batchLimit = array_key_exists(self::BATCH_LIMIT, $limits) ? $this->batchLimit($limits[self::BATCH_LIMIT]) : $batchLimit;
            }

            $override = FeatureEntitlement::query()
                ->where('owner_type', 'user')
                ->where('owner_id', $userId)
                ->where('feature_code', self::SIGN)
                ->activeForDate($now)
                ->latest('id')
                ->first();

            if ($override !== null) {
                $policySource = 'personal';
                $canSign = $override->enabled;
                $limits = $override->metadata_json ?? [];
                $limit = array_key_exists('signing_limit', $limits) ? $this->limit($limits['signing_limit']) : $limit;
                $batchLimit = array_key_exists('batch_limit', $limits) ? $this->batchLimit($limits['batch_limit']) : $batchLimit;
            }
        }

        return [
            'enabled' => $enabled,
            'can_sign' => $canSign && $limit !== 0 && $batchLimit > 0,
            'can_verify' => $canVerify,
            'limit' => $canSign ? $limit : 0,
            'batch_limit' => $canSign ? $batchLimit : 0,
            'plan_code' => $planCode,
            'policy_source' => $policySource,
            'policy_version' => (string) config('crypto.policy_version'),
        ];
    }

    private function activePlan(int $userId, CarbonImmutable $now): ?BillingPlan
    {
        $subscription = BillingSubscription::query()
            ->with('plan')
            ->where('user_id', $userId)
            ->whereIn('status', ['active', 'trialing'])
            ->where(fn ($query) => $query->whereNull('current_period_start')->orWhere('current_period_start', '<=', $now))
            ->where(fn ($query) => $query->whereNull('current_period_end')->orWhere('current_period_end', '>', $now))
            ->where(fn ($query) => $query->where('status', 'active')->orWhereNull('trial_ends_at')->orWhere('trial_ends_at', '>', $now))
            ->orderByDesc('current_period_end')
            ->latest('id')
            ->first();

        $plan = $subscription?->plan;
        if ($plan === null && $subscription?->plan_code !== null) {
            $plan = BillingPlan::query()->where('code', $subscription->plan_code)->first();
        }

        return $plan?->is_active ? $plan : null;
    }

    private function batchLimit(mixed $value): int
    {
        $limit = $this->limit($value);

        return min(self::MAX_BATCH, $limit ?? self::MAX_BATCH);
    }

    private function limit(mixed $value): ?int
    {
        if ($value === 'unlimited') {
            return null;
        }
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if ($value !== null && (! is_int($value) || $value < 0)) {
            throw new CryptoException('ACCOUNTING_UNAVAILABLE', 503, 'Настройки лимита подписи недоступны.');
        }

        return $value;
    }
}
