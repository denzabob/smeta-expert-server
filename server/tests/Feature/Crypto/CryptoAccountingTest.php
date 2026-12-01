<?php

namespace Tests\Feature\Crypto;

use App\Domain\Crypto\CryptoAccounting;
use App\Domain\Crypto\CryptoException;
use App\Domain\Crypto\CryptoPolicy;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\FeatureEntitlement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CryptoAccountingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'crypto.enabled' => true,
            'crypto.signing_enabled' => true,
            'crypto.verification_enabled' => true,
            'crypto.free_signing_limit' => 20,
            'crypto.free_batch_limit' => 50,
            'crypto.policy_version' => 'v1',
            'crypto.period' => 'calendar_month',
            'crypto.timezone' => 'Europe/Moscow',
            'crypto.reservation_minutes' => 15,
            'crypto.unknown_hold_minutes' => 1440,
        ]);
        $this->travelTo('2026-03-15 12:00:00');
    }

    public function test_free_limit_and_partial_settlement_are_idempotent(): void
    {
        $this->browser();
        $this->getJson('/api/crypto/entitlements')->assertOk()
            ->assertJsonPath('limit', 20)
            ->assertJsonPath('can_verify', true)
            ->assertJsonPath('period_start', '2026-02-28T21:00:00+00:00')
            ->assertJsonPath('period_end', '2026-03-31T21:00:00+00:00');

        $key = (string) Str::uuid();
        $batch = $this->reserve(3, $key)->assertOk()->json();
        $this->reserve(3, $key)->assertOk()->assertJsonPath('id', $batch['id']);
        $this->reserve(2, $key)->assertConflict()->assertJsonPath('code', 'CONFLICT');

        $slot = $batch['slots'][0]['id'];
        $this->action($batch, 'start', ['slot_id' => $slot])->assertOk()->assertJsonPath('start_granted', true);
        $this->action($batch, 'start', ['slot_id' => $slot])->assertOk()->assertJsonPath('start_granted', false);
        $this->settle($batch, $slot, 'success')->assertOk()->assertJsonPath('charged', true);
        $this->settle($batch, $slot, 'success')->assertOk()->assertJsonPath('charged', true);
        $this->settle($batch, $slot, 'failed')->assertConflict();

        $this->complete($batch, 1, 'success');
        $this->complete($batch, 2, 'failed');
        $this->getJson('/api/crypto/entitlements')->assertOk()
            ->assertJson(['used' => 2, 'reserved' => 0, 'remaining' => 18]);

        $next = $this->reserve(18)->assertOk()->json();
        $this->reserve(1)->assertConflict()->assertJsonPath('code', 'QUOTA_EXCEEDED');
        foreach (array_keys($next['slots']) as $index) {
            $this->complete($next, $index, 'success');
        }
        $this->getJson('/api/crypto/entitlements')->assertOk()
            ->assertJson(['used' => 20, 'reserved' => 0, 'remaining' => 0]);
        $this->reserve(1)->assertConflict()->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->assertSame(20, DB::table('usage_events')->where('metric_code', CryptoPolicy::METRIC)->count());
    }

    public function test_session_and_ownership_are_required(): void
    {
        $this->getJson('/api/crypto/entitlements')->assertUnauthorized();
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $this->getJson('/api/crypto/entitlements', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

        $this->browser($user);
        $batch = $this->reserve(1)->assertOk()->json();
        $slot = $batch['slots'][0]['id'];
        $this->browser();
        $this->action($batch, 'start', ['slot_id' => $slot])->assertNotFound();

        $otherBatch = $this->reserve(1)->assertOk()->json();
        $this->action($otherBatch, 'start', ['slot_id' => $slot])->assertNotFound();

        $this->browser(User::factory()->create(['auth_status' => 'blocked']));
        $this->getJson('/api/crypto/entitlements')->assertForbidden();
    }

    public function test_stateless_web_user_and_stale_session_are_rejected(): void
    {
        $user = User::factory()->create(['current_session_id' => 'older-session']);
        $this->actingAs($user, 'web')->getJson('/api/crypto/entitlements')->assertUnauthorized();

        Auth::forgetGuards();
        $this->browser($user);
        $this->getJson('/api/crypto/entitlements')->assertUnauthorized();
    }

    public function test_a_replaced_session_cannot_start_after_passing_the_http_guard(): void
    {
        $user = $this->browser();
        $batch = $this->reserve(1)->assertOk()->json();
        $slot = $batch['slots'][0]['id'];
        DB::table('users')->where('id', $user->id)->update(['current_session_id' => 'new-session']);

        $accounting = app(CryptoAccounting::class);
        try {
            $accounting->start($user->id, $batch['id'], $slot, 'old-session');
            $this->fail('A replaced session was granted a start.');
        } catch (CryptoException $exception) {
            $this->assertSame('UNAUTHENTICATED', $exception->reason);
        }

        $this->assertDatabaseHas('crypto_operation_slots', ['id' => $slot, 'status' => 'reserved']);
        $this->assertTrue($accounting->start($user->id, $batch['id'], $slot, 'new-session')['start_granted']);
    }

    public function test_operations_reject_input_outside_accounting_contract(): void
    {
        $this->browser();
        $key = (string) Str::uuid();
        $this->reserve(1, $key, ['filename' => 'document.pdf'])->assertUnprocessable()
            ->assertJsonPath('code', 'INVALID_REQUEST')->assertDontSee('document.pdf');
        $this->reserve(1, $key, ['quantity' => ['filename' => 'document.pdf']])->assertUnprocessable();
        $this->reserve(1, $key, ['quantity' => '1'])->assertUnprocessable();

        $batch = $this->reserve(1, $key)->assertOk()->json();
        $slot = $batch['slots'][0]['id'];
        $this->settle($batch, $slot, 'success')->assertConflict();
        $this->action($batch, 'start', ['slot_id' => $slot, 'hash' => 'sensitive'])->assertUnprocessable()
            ->assertDontSee('sensitive');
        $this->action($batch, 'cancel', ['user_id' => 1])->assertUnprocessable();
        $this->action($batch, 'cancel')->assertOk()->assertJsonPath('slots.0.status', 'cancelled');
    }

    public function test_period_is_preserved_and_late_report_does_not_spend_quota(): void
    {
        $this->browser();
        $this->travelTo('2026-03-31 20:59:00');
        $batch = $this->reserve(3)->assertOk()->assertJsonPath('expires_at', '2026-03-31T21:00:00+00:00')->json();
        $first = $batch['slots'][0]['id'];
        $second = $batch['slots'][1]['id'];
        $third = $batch['slots'][2]['id'];
        $this->action($batch, 'start', ['slot_id' => $first])->assertOk();
        $this->action($batch, 'start', ['slot_id' => $second])->assertOk();

        $this->travelTo('2026-03-31 21:00:00');
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['used' => 0, 'reserved' => 0, 'remaining' => 20]);
        $this->action($batch, 'start', ['slot_id' => $third])->assertConflict()->assertJsonPath('code', 'RESERVATION_EXPIRED');
        $this->artisan('crypto:expire-operations')->assertSuccessful();
        $this->assertDatabaseHas('crypto_operation_slots', ['id' => $first, 'status' => 'unknown']);
        $this->assertDatabaseHas('crypto_operation_slots', ['id' => $third, 'status' => 'expired']);
        $this->settle($batch, $first, 'success')->assertOk()->assertJsonPath('charged', true);
        $this->assertDatabaseHas('usage_counters', ['metric_code' => CryptoPolicy::METRIC, 'period_start' => '2026-02-28 21:00:00', 'quantity' => 1]);

        $this->travelTo('2026-04-01 21:00:00');
        $this->artisan('crypto:expire-operations')->assertSuccessful();
        $this->settle($batch, $second, 'success')->assertOk()->assertJson([
            'status' => 'unknown_released', 'outcome' => 'success', 'charged' => false,
        ]);
        $this->settle($batch, $second, 'success')->assertOk()->assertJsonPath('charged', false);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['used' => 0, 'reserved' => 0, 'remaining' => 20]);
    }

    public function test_disabled_feature_prevents_new_starts_but_existing_work_can_be_reported(): void
    {
        $this->browser();
        $batch = $this->reserve(2)->assertOk()->json();
        $slot = $batch['slots'][0]['id'];
        $this->action($batch, 'start', ['slot_id' => $slot])->assertOk();

        config(['crypto.signing_enabled' => false]);
        $this->reserve(1)->assertForbidden()->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->action($batch, 'start', ['slot_id' => $batch['slots'][1]['id']])->assertForbidden();
        $this->settle($batch, $slot, 'success')->assertOk()->assertJsonPath('charged', true);
        $this->action($batch, 'cancel')->assertOk()->assertJsonPath('slots.1.status', 'cancelled');
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['can_sign' => false, 'can_verify' => true, 'used' => 1]);

        config(['crypto.enabled' => false]);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['enabled' => false, 'can_verify' => false]);
    }

    public function test_explicit_overrides_support_zero_unlimited_and_batch_cap(): void
    {
        $user = $this->browser();
        $entitlement = FeatureEntitlement::query()->create([
            'owner_type' => 'user', 'owner_id' => $user->id, 'feature_code' => CryptoPolicy::SIGN,
            'enabled' => true, 'source' => 'admin', 'metadata_json' => ['signing_limit' => 0],
        ]);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['limit' => 0, 'can_sign' => false]);
        $this->reserve(1)->assertForbidden();

        $entitlement->update(['metadata_json' => ['signing_limit' => null, 'batch_limit' => 30]]);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['limit' => null, 'batch_limit' => 30, 'remaining' => null]);
        $this->reserve(31)->assertConflict()->assertJsonPath('code', 'BATCH_LIMIT_EXCEEDED');
        $this->reserve(21)->assertOk();
    }

    public function test_paid_plan_and_period_changes_use_explicit_safe_policy(): void
    {
        $user = $this->browser();
        $plan = BillingPlan::query()->create([
            'code' => 'crypto_test_paid', 'name' => 'Test',
            'features_json' => [CryptoPolicy::SIGN => true],
            'limits_json' => [CryptoPolicy::METRIC => 40, CryptoPolicy::BATCH_LIMIT => 3],
        ]);
        BillingSubscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson([
            'limit' => 40, 'batch_limit' => 3, 'plan_code' => 'crypto_test_paid',
        ]);
        $this->reserve(4)->assertConflict();
        $this->reserve(2)->assertOk();

        config(['crypto.period' => 'calendar_week']);
        $this->reserve(1)->assertServiceUnavailable()->assertJsonPath('code', 'ACCOUNTING_UNAVAILABLE');
        $this->travelTo('2026-04-07 12:00:00');
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson([
            'period' => 'calendar_week', 'period_start' => '2026-04-05T21:00:00+00:00',
        ]);
        $this->reserve(1)->assertOk();

        config(['crypto.free_signing_limit' => '']);
        $this->getJson('/api/crypto/entitlements')->assertServiceUnavailable();
    }

    public function test_personal_overrides_only_replace_their_explicit_fields(): void
    {
        $user = $this->browser();
        $plan = BillingPlan::query()->create([
            'code' => 'crypto_test_unlimited', 'name' => 'Test',
            'features_json' => [CryptoPolicy::SIGN => true],
            'limits_json' => [CryptoPolicy::METRIC => null, CryptoPolicy::BATCH_LIMIT => 14],
        ]);
        BillingSubscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);
        $personal = FeatureEntitlement::query()->create([
            'owner_type' => 'user', 'owner_id' => $user->id, 'feature_code' => CryptoPolicy::SIGN,
            'enabled' => true, 'source' => 'admin', 'metadata_json' => ['batch_limit' => 4],
        ]);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson([
            'plan_code' => 'crypto_test_unlimited', 'policy_source' => 'personal', 'limit' => null, 'batch_limit' => 4,
        ]);

        $personal->update(['metadata_json' => ['signing_limit' => 2]]);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson(['limit' => 2, 'batch_limit' => 14]);
    }

    public function test_default_unlimited_still_enforces_the_configured_batch_cap(): void
    {
        $this->browser();
        config(['crypto.free_signing_limit' => 'unlimited', 'crypto.free_batch_limit' => '2']);

        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson([
            'limit' => null, 'batch_limit' => 2, 'remaining' => null,
        ]);
        $this->reserve(3)->assertConflict()->assertJsonPath('code', 'BATCH_LIMIT_EXCEEDED');
        $this->reserve(2)->assertOk();
    }

    public function test_fixed_ninety_day_period_resets_on_the_local_boundary(): void
    {
        $this->browser();
        config([
            'crypto.period' => 'fixed_days',
            'crypto.period_days' => '90',
            'crypto.period_anchor' => '2026-01-01',
            'crypto.free_signing_limit' => 1,
        ]);

        $this->travelTo('2026-03-31 20:59:59');
        $batch = $this->reserve(1)->assertOk()->assertJson([
            'period_start' => '2025-12-31T21:00:00+00:00',
            'period_end' => '2026-03-31T21:00:00+00:00',
        ])->json();
        $slot = $batch['slots'][0]['id'];
        $this->action($batch, 'start', ['slot_id' => $slot])->assertOk();

        $this->travelTo('2026-03-31 21:00:00');
        $this->settle($batch, $slot, 'success')->assertOk()->assertJsonPath('charged', true);
        $this->getJson('/api/crypto/entitlements')->assertOk()->assertJson([
            'period' => 'fixed_days',
            'period_start' => '2026-03-31T21:00:00+00:00',
            'used' => 0,
            'remaining' => 1,
        ]);
        $this->reserve(1)->assertOk();

        config(['crypto.period_anchor' => '2026-02-31']);
        $this->getJson('/api/crypto/entitlements')->assertServiceUnavailable()
            ->assertJsonPath('code', 'ACCOUNTING_UNAVAILABLE');
    }

    public function test_expected_browser_account_must_match_the_actual_session(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = $this->browser();
        $requestId = (string) Str::uuid();
        $this->withHeader('X-Crypto-Account', (string) $ownerA->id);
        $this->getJson('/api/crypto/entitlements')->assertConflict()->assertJsonPath('code', 'ACCOUNT_CHANGED');
        $this->reserve(1, $requestId)->assertConflict()->assertJsonPath('code', 'ACCOUNT_CHANGED');
        $this->assertDatabaseMissing('crypto_operations', ['request_id' => $requestId]);

        $this->withHeader('X-Crypto-Account', (string) $ownerB->id);
        $this->reserve(1, $requestId)->assertOk();
    }

    private function browser(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $this->actingAs($user, 'web')->withHeader('Origin', 'http://localhost');

        return $user;
    }

    private function reserve(int $quantity, ?string $key = null, array $override = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/crypto/operations/reserve', array_replace([
            'request_id' => $key ?? (string) Str::uuid(),
            'kind' => 'document_signing',
            'quantity' => $quantity,
        ], $override));
    }

    private function action(array $batch, string $action, array $payload = []): \Illuminate\Testing\TestResponse
    {
        if ($action === 'cancel' && $payload === []) {
            return $this->call('POST', '/api/crypto/operations/'.$batch['id'].'/cancel', [], [], [], [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost',
            ]);
        }

        return $this->postJson('/api/crypto/operations/'.$batch['id'].'/'.$action, $payload);
    }

    private function settle(array $batch, string $slot, string $outcome): \Illuminate\Testing\TestResponse
    {
        return $this->action($batch, 'settle', ['slot_id' => $slot, 'outcome' => $outcome]);
    }

    private function complete(array $batch, int $index, string $outcome): void
    {
        $slot = $batch['slots'][$index]['id'];
        $this->action($batch, 'start', ['slot_id' => $slot])->assertOk();
        $this->settle($batch, $slot, $outcome)->assertOk();
    }
}
