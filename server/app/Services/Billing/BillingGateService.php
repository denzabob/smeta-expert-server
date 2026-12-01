<?php

namespace App\Services\Billing;

use App\Models\BillingGateEvent;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\Project;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\Billing\DTO\BillingGateResult;
use Carbon\Carbon;
use Throwable;

class BillingGateService
{
    public function __construct(
        private readonly BillingUsageExclusionService $usageExclusion,
    ) {}

    public function check(User $user, string $capability, array $context = []): BillingGateResult
    {
        return $this->evaluate($user, $capability, $context, strictLimit: false, recordEvent: true);
    }

    /**
     * Evaluate a projected cumulative usage value. Equality remains allowed,
     * which is required for byte quotas where a file may fill the limit exactly.
     */
    public function checkProjectedUsage(
        User $user,
        string $capability,
        int $projectedUsage,
        array $context = [],
        bool $recordEvent = true,
    ): BillingGateResult {
        $context['usage'] = $projectedUsage;

        return $this->evaluate($user, $capability, $context, strictLimit: true, recordEvent: $recordEvent);
    }

    private function evaluate(
        User $user,
        string $capability,
        array $context,
        bool $strictLimit,
        bool $recordEvent,
    ): BillingGateResult {
        $logOnly = (bool) config('billing.log_only', true);
        $enforced = (bool) config('billing.enforce_limits', false);

        try {
            $plan = $this->resolvePlan($user);
            $planCode = $plan?->code ?? (string) config('billing.default_plan', 'legacy_unlimited');
            $limit = $this->resolveLimit($plan, $capability);
            $usage = $this->resolveUsage($user, $capability, $context);
            $wouldBlock = $limit !== null && ($strictLimit ? $usage > $limit : $usage >= $limit);

            $allowed = true;
            $reason = $wouldBlock ? 'limit_would_block' : 'allowed';

            if ((bool) config('billing.enabled', false) && ! $logOnly && $enforced && $wouldBlock) {
                $allowed = false;
                $reason = 'limit_enforced';
            }

            $result = new BillingGateResult(
                allowed: $allowed,
                logOnly: $logOnly,
                planCode: $planCode,
                capability: $capability,
                limit: $limit,
                usage: $usage,
                wouldBlock: $wouldBlock,
                enforced: ! $allowed && $enforced,
                reason: $reason,
            );

            if (
                $recordEvent
                && ! $this->usageExclusion->shouldIgnoreUser($user)
                && ($wouldBlock || (bool) ($context['force_log'] ?? false))
            ) {
                $this->recordEvent($user, $result, $context);
            }

            return $result;
        } catch (Throwable $e) {
            report($e);

            if ((bool) config('billing.fail_open', true)) {
                return new BillingGateResult(
                    allowed: true,
                    logOnly: $logOnly,
                    planCode: (string) config('billing.default_plan', 'legacy_unlimited'),
                    capability: $capability,
                    limit: null,
                    usage: 0,
                    wouldBlock: false,
                    enforced: false,
                    reason: 'fail_open',
                );
            }

            return new BillingGateResult(
                allowed: false,
                logOnly: $logOnly,
                planCode: (string) config('billing.default_plan', 'legacy_unlimited'),
                capability: $capability,
                limit: null,
                usage: 0,
                wouldBlock: true,
                enforced: $enforced,
                reason: 'exception',
            );
        }
    }

    protected function resolvePlan(User $user): ?BillingPlan
    {
        $subscription = BillingSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->whereIn('status', ['active', 'trialing'])
            ->where(function ($query) {
                $query->whereNull('current_period_end')
                    ->orWhere('current_period_end', '>=', now());
            })
            ->orderByDesc('current_period_end')
            ->orderByDesc('id')
            ->first();

        if ($subscription?->plan) {
            return $subscription->plan;
        }

        $planCode = $subscription?->plan_code ?: config('billing.default_plan', 'legacy_unlimited');

        return BillingPlan::query()
            ->where('code', $planCode)
            ->where('is_active', true)
            ->first();
    }

    /** Storage quotas are mandatory; billing observation/fail-open flags do not apply. */
    public function storageLimit(User $user): array
    {
        $plan = $this->resolvePlan($user);
        if ($plan === null) {
            throw new \RuntimeException('The effective storage plan is unavailable.');
        }

        return ['limit' => $this->resolveLimit($plan, BillingCodes::CAP_STORAGE_BYTES), 'plan_code' => $plan->code];
    }

    /**
     * Monthly AI token limit of the user's plan; null means unlimited (also when the plan
     * does not set the limit). Mandatory like storage: billing flags do not apply.
     *
     * @return array{limit: ?int, plan_code: string}
     */
    public function aiTokenLimit(User $user): array
    {
        $plan = $this->resolvePlan($user);
        if ($plan === null) {
            throw new \RuntimeException('The effective AI token plan is unavailable.');
        }

        return ['limit' => $this->resolveLimit($plan, BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT), 'plan_code' => $plan->code];
    }

    protected function resolveLimit(?BillingPlan $plan, string $capability): ?int
    {
        $limits = $plan?->metadata_json['limits'] ?? [];
        $limitKey = $capability;

        if (
            $capability === BillingCodes::CAP_PROJECTS_MAX_OWNED
            && ! array_key_exists(BillingCodes::CAP_PROJECTS_MAX_OWNED, $limits)
            && array_key_exists(BillingCodes::CAP_PROJECTS_MAX_ACTIVE, $limits)
        ) {
            $limitKey = BillingCodes::CAP_PROJECTS_MAX_ACTIVE;
        }

        if (! array_key_exists($limitKey, $limits) || $limits[$limitKey] === null) {
            return null;
        }

        return (int) $limits[$limitKey];
    }

    protected function resolveUsage(User $user, string $capability, array $context): int
    {
        if (array_key_exists('usage', $context)) {
            return (int) $context['usage'];
        }

        if (
            $capability === BillingCodes::CAP_PROJECTS_MAX_OWNED
            || $capability === BillingCodes::CAP_PROJECTS_MAX_ACTIVE
        ) {
            return Project::query()
                ->where('user_id', $user->id)
                ->count();
        }

        $metricCodes = $this->metricCodesForCapability($capability);

        if ($metricCodes === []) {
            return 0;
        }

        return (int) UsageEvent::query()
            ->where('user_id', $user->id)
            ->whereIn('metric_code', $metricCodes)
            ->whereBetween('occurred_at', [
                Carbon::now()->startOfMonth(),
                Carbon::now()->endOfMonth(),
            ])
            ->sum('quantity');
    }

    protected function metricCodesForCapability(string $capability): array
    {
        return match ($capability) {
            BillingCodes::CAP_PDF_EXPORTS_MONTHLY_LIMIT => [
                BillingCodes::METRIC_PDF_SMETA_GENERATED,
                BillingCodes::METRIC_PDF_REVISION_GENERATED,
                BillingCodes::METRIC_PDF_PRICE_JUSTIFICATION_GENERATED,
            ],
            BillingCodes::CAP_EVIDENCE_RUNS_MONTHLY_LIMIT => [
                BillingCodes::METRIC_EVIDENCE_RUNS_CREATED,
                BillingCodes::METRIC_PDF_EVIDENCE_RUN_GENERATED,
            ],
            BillingCodes::CAP_CHROME_CAPTURES_MONTHLY_LIMIT => [
                BillingCodes::METRIC_CHROME_EXTRACT_WITH_EVIDENCE,
                BillingCodes::METRIC_EVIDENCE_CHROME_CAPTURES,
                BillingCodes::METRIC_EVIDENCE_CHROME_ITEM_CAPTURES,
            ],
            default => [],
        };
    }

    protected function recordEvent(User $user, BillingGateResult $result, array $context): void
    {
        BillingGateEvent::query()->create([
            'user_id' => $user->id,
            'plan_code' => $result->planCode,
            'capability' => $result->capability,
            'limit_value' => $result->limit,
            'usage_value' => $result->usage,
            'would_block' => $result->wouldBlock,
            'enforced' => $result->enforced,
            'context_json' => $this->safeContext($context),
        ]);
    }

    private function safeContext(array $context): array
    {
        unset($context['user'], $context['project']);

        return $context;
    }
}
