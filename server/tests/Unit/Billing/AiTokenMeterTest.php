<?php

namespace Tests\Unit\Billing;

use App\Models\AiTokenOperation;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\User;
use App\Services\Billing\AiTokens\AiTokenLimitExceededException;
use App\Services\Billing\AiTokens\AiTokenLimitUnavailableException;
use App\Services\Billing\AiTokens\AiTokenMeter;
use App\Services\Billing\AiTokens\AiTokenOperationConflictException;
use App\Services\Billing\BillingCodes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiTokenMeterTest extends TestCase
{
    use DatabaseTransactions;

    private const FEATURE = 'price_extraction';

    protected function setUp(): void
    {
        parent::setUp();

        // The limit must hold with billing switched off, which is the default.
        config([
            'billing.enabled' => false,
            'billing.enforce_limits' => false,
            'billing.log_only' => true,
            'billing.fail_open' => true,
        ]);
        $this->travelTo('2026-03-15 12:00:00');
    }

    public function test_a_new_user_has_the_whole_limit(): void
    {
        $user = $this->userWithLimit(1000);

        $balance = $this->meter()->balance($user->id)->toArray();

        $this->assertFalse($balance['unlimited']);
        $this->assertSame(1000, $balance['limit']);
        $this->assertSame(0, $balance['used']);
        $this->assertSame(0, $balance['reserved']);
        $this->assertSame(1000, $balance['available']);
        $this->assertSame('2026-03-01', $balance['period_start']);
        $this->assertSame('2026-03-31', $balance['period_end']);
    }

    public function test_reservation_holds_tokens_and_charge_takes_the_actual_usage(): void
    {
        $user = $this->userWithLimit(1000);

        $operation = $this->meter()->reserve($user->id, self::FEATURE, 600, 'a');

        $balance = $this->meter()->balance($user->id);
        $this->assertSame(600, $balance->reserved);
        $this->assertSame(400, $balance->available());

        $charged = $this->meter()->charge($operation->id, 250, 50, 'routerai', 'vendor/model');

        $this->assertSame(AiTokenOperation::STATUS_CHARGED, $charged->status);
        $this->assertSame(300, $charged->charged_tokens);
        $this->assertSame('routerai', $charged->provider);
        $this->assertSame('vendor/model', $charged->model);
        $balance = $this->meter()->balance($user->id);
        $this->assertSame(300, $balance->used);
        $this->assertSame(0, $balance->reserved);
        $this->assertSame(700, $balance->available());
    }

    public function test_active_reservations_count_against_the_limit(): void
    {
        $user = $this->userWithLimit(1000);
        $this->meter()->reserve($user->id, self::FEATURE, 700, 'a');

        try {
            $this->meter()->reserve($user->id, self::FEATURE, 301, 'b');
            $this->fail('A reservation above the remainder must be refused.');
        } catch (AiTokenLimitExceededException $e) {
            $this->assertSame(301, $e->requestedTokens);
            $this->assertSame(300, $e->balance->available());
        }

        $this->meter()->reserve($user->id, self::FEATURE, 300, 'b');
        $this->assertSame(0, $this->meter()->balance($user->id)->available());
        $this->assertSame(2, AiTokenOperation::query()->where('user_id', $user->id)->count());
    }

    public function test_zero_limit_allows_nothing(): void
    {
        $user = $this->userWithLimit(0);

        $this->expectException(AiTokenLimitExceededException::class);
        $this->meter()->reserve($user->id, self::FEATURE, 1, 'a');
    }

    public function test_unlimited_plan_records_usage(): void
    {
        $user = $this->userWithLimit(null);

        $operation = $this->meter()->reserve($user->id, self::FEATURE, 5_000_000, 'a');
        $this->meter()->charge($operation->id, 4_000_000, 100);

        $balance = $this->meter()->balance($user->id);
        $this->assertTrue($balance->isUnlimited());
        $this->assertNull($balance->available());
        $this->assertSame(4_000_100, $balance->used);
    }

    public function test_plan_without_the_limit_is_unlimited(): void
    {
        $user = User::factory()->create();
        $this->subscribe($user, []);

        $this->assertTrue($this->meter()->balance($user->id)->isUnlimited());
    }

    public function test_user_without_subscription_gets_the_default_plan(): void
    {
        $code = $this->makePlan([BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => 50])->code;
        config(['billing.default_plan' => $code]);
        $user = User::factory()->create();

        $balance = $this->meter()->balance($user->id);

        $this->assertSame($code, $balance->planCode);
        $this->assertSame(50, $balance->limit);
    }

    public function test_nothing_starts_when_the_plan_cannot_be_determined(): void
    {
        config(['billing.default_plan' => 'missing_' . Str::random(8)]);
        $user = User::factory()->create();

        try {
            $this->meter()->reserve($user->id, self::FEATURE, 1, 'a');
            $this->fail('Without a plan the meter must fail closed.');
        } catch (AiTokenLimitUnavailableException) {
            $this->assertSame(0, AiTokenOperation::query()->where('user_id', $user->id)->count());
        }
    }

    public function test_repeating_a_reservation_does_not_hold_tokens_twice(): void
    {
        $user = $this->userWithLimit(1000);

        $first = $this->meter()->reserve($user->id, self::FEATURE, 600, 'a');
        $second = $this->meter()->reserve($user->id, self::FEATURE, 600, 'a');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(600, $this->meter()->balance($user->id)->reserved);
    }

    public function test_operation_key_cannot_be_reused_with_other_arguments(): void
    {
        $user = $this->userWithLimit(1000);
        $this->meter()->reserve($user->id, self::FEATURE, 100, 'a');

        $this->assertConflict(fn () => $this->meter()->reserve($user->id, self::FEATURE, 200, 'a'));
        $this->assertConflict(fn () => $this->meter()->reserve($user->id, 'expert_chat', 100, 'a'));
    }

    public function test_finished_operation_key_cannot_be_reserved_again(): void
    {
        $user = $this->userWithLimit(1000);
        $charged = $this->meter()->reserve($user->id, self::FEATURE, 100, 'a');
        $this->meter()->charge($charged->id, 10, 10);
        $released = $this->meter()->reserve($user->id, self::FEATURE, 100, 'b');
        $this->meter()->release($released->id, 'failed');

        $this->assertConflict(fn () => $this->meter()->reserve($user->id, self::FEATURE, 100, 'a'));
        $this->assertConflict(fn () => $this->meter()->reserve($user->id, self::FEATURE, 100, 'b'));
    }

    public function test_same_operation_key_of_another_user_is_independent(): void
    {
        $first = $this->userWithLimit(100);
        $second = $this->userWithLimit(100);

        $a = $this->meter()->reserve($first->id, self::FEATURE, 100, 'same');
        $b = $this->meter()->reserve($second->id, self::FEATURE, 100, 'same');

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame(100, $this->meter()->balance($second->id)->reserved);
    }

    public function test_repeated_charge_counts_once(): void
    {
        $user = $this->userWithLimit(1000);
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 500, 'a');

        $this->meter()->charge($operation->id, 100, 20);
        $this->meter()->charge($operation->id, 100, 20);

        $this->assertSame(120, $this->meter()->balance($user->id)->used);
        $this->assertConflict(fn () => $this->meter()->charge($operation->id, 200, 20));
    }

    public function test_release_frees_the_reservation_and_keeps_the_reported_usage(): void
    {
        $user = $this->userWithLimit(1000);
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 500, 'a');

        $released = $this->meter()->release($operation->id, 'invalid_response', 90, 10, 'routerai', 'vendor/model');
        $this->meter()->release($operation->id, 'again');

        $released->refresh();
        $this->assertSame(AiTokenOperation::STATUS_RELEASED, $released->status);
        $this->assertSame('invalid_response', $released->release_reason);
        $this->assertSame(90, $released->prompt_tokens);
        $this->assertSame(0, $released->charged_tokens);
        $balance = $this->meter()->balance($user->id);
        $this->assertSame(1000, $balance->available());
        $this->assertSame(0, $balance->used);
        $this->assertConflict(fn () => $this->meter()->charge($operation->id, 1, 1));
    }

    public function test_release_after_charge_keeps_the_charge(): void
    {
        $user = $this->userWithLimit(1000);
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 500, 'a');
        $this->meter()->charge($operation->id, 100, 0);

        $result = $this->meter()->release($operation->id, 'cleanup');

        $this->assertSame(AiTokenOperation::STATUS_CHARGED, $result->status);
        $this->assertSame(100, $this->meter()->balance($user->id)->used);
    }

    public function test_usage_above_the_estimate_is_charged_while_it_fits(): void
    {
        $user = $this->userWithLimit(1000);
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 100, 'a');

        $this->assertSame(400, $this->meter()->charge($operation->id, 300, 100)->charged_tokens);
    }

    public function test_balance_never_goes_negative(): void
    {
        $user = $this->userWithLimit(1000);
        $this->meter()->reserve($user->id, self::FEATURE, 300, 'other');
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 700, 'a');

        $charged = $this->meter()->charge($operation->id, 900, 100);

        // The other reservation keeps its 300 tokens; the reported usage stays intact.
        $this->assertSame(700, $charged->charged_tokens);
        $this->assertSame(900, $charged->prompt_tokens);
        $this->assertSame(100, $charged->completion_tokens);
        $this->assertSame(0, $this->meter()->balance($user->id)->available());
    }

    public function test_expired_reservation_stops_holding_tokens(): void
    {
        $user = $this->userWithLimit(1000);
        $stale = $this->meter()->reserve($user->id, self::FEATURE, 800, 'stale', ttlMinutes: 10);

        $this->travel(11)->minutes();

        $this->assertSame(1000, $this->meter()->balance($user->id)->available());
        $this->assertConflict(fn () => $this->meter()->reserve($user->id, self::FEATURE, 800, 'stale', ttlMinutes: 10));
        $fresh = $this->meter()->reserve($user->id, self::FEATURE, 900, 'fresh');

        // A late success of the expired operation takes only what is still free.
        $this->assertSame(100, $this->meter()->charge($stale->id, 500, 0)->charged_tokens);
        $this->assertSame(900, $this->meter()->charge($fresh->id, 900, 0)->charged_tokens);
        $this->assertSame(1000, $this->meter()->balance($user->id)->used);
    }

    public function test_limit_resets_every_calendar_month(): void
    {
        $user = $this->userWithLimit(1000);
        $this->travelTo('2026-03-31 23:50:00');
        $operation = $this->meter()->reserve($user->id, self::FEATURE, 1000, 'march');

        $this->travelTo('2026-04-01 00:05:00');

        $this->assertSame(1000, $this->meter()->balance($user->id)->available());
        $this->meter()->charge($operation->id, 1000, 0);
        // The charge stays in the month the operation was started in.
        $april = $this->meter()->balance($user->id);
        $this->assertSame('2026-04-01', $april->periodStart->toDateString());
        $this->assertSame(0, $april->used);
        $this->travelTo('2026-03-31 23:59:00');
        $this->assertSame(1000, $this->meter()->balance($user->id)->used);
    }

    public function test_balance_endpoint_returns_only_the_signed_in_users_tokens(): void
    {
        $user = $this->userWithLimit(1000);
        $other = $this->userWithLimit(1000);
        $this->meter()->reserve($other->id, self::FEATURE, 900, 'a');
        $this->meter()->reserve($user->id, self::FEATURE, 100, 'a');

        $this->actingAs($user)->getJson('/api/ai-tokens/balance')
            ->assertOk()
            ->assertJson([
                'unlimited' => false,
                'limit' => 1000,
                'used' => 0,
                'reserved' => 100,
                'available' => 900,
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-31',
            ]);
    }

    public function test_balance_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/ai-tokens/balance')->assertUnauthorized();
    }

    public function test_balance_endpoint_reports_an_undeterminable_limit(): void
    {
        config(['billing.default_plan' => 'missing_' . Str::random(8)]);

        $this->actingAs(User::factory()->create())->getJson('/api/ai-tokens/balance')
            ->assertStatus(503)
            ->assertJson(['code' => 'ai_token_limit_unavailable']);
    }

    public function test_admin_can_set_the_monthly_limit_of_a_plan(): void
    {
        $plan = $this->makePlan([]);
        // A hidden plan needs no public price and period to be saved.
        $plan->update(['metadata_json' => ['hidden' => true, 'limits' => []]]);

        $this->actingAs($this->serviceOwner())
            ->patchJson("/api/admin/billing/plans/{$plan->id}", [
                'limits' => [BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => 250000],
            ])
            ->assertOk();

        $this->assertSame(250000, $plan->fresh()->metadata_json['limits'][BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT]);
    }

    private function meter(): AiTokenMeter
    {
        return app(AiTokenMeter::class);
    }

    private function userWithLimit(?int $limit): User
    {
        $user = User::factory()->create();
        $this->subscribe($user, [BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => $limit]);

        return $user;
    }

    private function makePlan(array $limits): BillingPlan
    {
        $code = 'ai_' . Str::lower(Str::random(10));

        return BillingPlan::query()->create([
            'code' => $code,
            'name' => $code,
            'is_active' => true,
            'metadata_json' => ['limits' => $limits],
        ]);
    }

    private function subscribe(User $user, array $limits): void
    {
        $plan = $this->makePlan($limits);

        BillingSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'status' => 'active',
            'source' => 'test',
        ]);
    }

    private function assertConflict(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected an AI token operation conflict.');
        } catch (AiTokenOperationConflictException) {
            $this->addToAssertionCount(1);
        }
    }
}
