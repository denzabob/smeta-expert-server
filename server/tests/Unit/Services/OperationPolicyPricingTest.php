<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\OperationPriceObservation;
use App\Models\OperationPriceSource;
use App\Models\PriceList;
use App\Models\PriceListVersion;
use App\Models\Project;
use App\Models\ProjectPosition;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Smeta\SmetaCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OperationPolicyPricingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['smeta.cutting_pilot_enabled' => false]);
    }

    public function test_existing_project_with_disabled_policy_keeps_previous_pricing(): void
    {
        [$user, $operation] = $this->userWithCuttingOperation();
        $this->legacyPrice($operation, 180);
        $this->observation($user, $operation, 100);
        $this->observation($user, $operation, 200);

        $project = $this->project($user, ['enabled' => false]);
        $this->position($project, $this->plate($user));

        $row = $this->operationRow($project, $operation);

        $this->assertSame(180.0, $row->cost_per_unit);
        $this->assertNull($row->pricing);
    }

    public function test_new_project_uses_mean_of_documented_sources_and_flags_spread(): void
    {
        [$user, $operation] = $this->userWithCuttingOperation();
        $this->legacyPrice($operation, 180);
        $this->observation($user, $operation, 100);
        $this->observation($user, $operation, 200);
        // Not documented: excluded unless the policy allows unverified prices.
        $this->observation($user, $operation, 1000, ['is_documented' => false]);

        $project = $this->project($user, null);
        $this->assertTrue($project->operation_price_policy['enabled']);
        $this->position($project, $this->plate($user));

        $row = $this->operationRow($project, $operation);

        $this->assertSame(150.0, $row->cost_per_unit);
        $this->assertSame(150.0, $row->total_cost); // 1 m² position
        $this->assertSame('policy', $row->pricing['mode']);
        $this->assertContains('high_variation', $row->pricing['issues']); // CV 0.33 > 0.33? 100/200 -> 0.3333
        $part = $row->pricing['parts'][0];
        $this->assertCount(2, $part['used']);
        $this->assertSame(['unverified'], collect($part['rejected'])->firstWhere('source_price', 1000.0)['rejection_reasons']);

        $project->update(['operation_price_policy' => [...$project->operation_price_policy, 'allow_unverified' => true]]);
        $this->assertSame(433.3333, $this->operationRow($project->fresh(), $operation)->cost_per_unit);
    }

    public function test_per_sheet_price_is_converted_by_position_material_sheet_size(): void
    {
        [$user, $operation] = $this->userWithCuttingOperation();
        $this->observation($user, $operation, 600, [
            'source_unit' => 'лист',
            'conversion_method' => OperationPriceObservation::CONVERSION_SHEET_AREA,
            'conversion_factor' => null,
            'price_per_unit' => null,
        ]);

        $project = $this->project($user, ['min_sources' => 1]);
        $this->position($project, $this->plate($user)); // 2800 x 2070 = 5.796 m²

        $row = $this->operationRow($project, $operation);

        $this->assertSame(round(600 / 5.796, 4), $row->cost_per_unit);
        $this->assertSame([], $row->pricing['issues']);
        $this->assertStringContainsString('2800×2070', $row->pricing['parts'][0]['used'][0]['conversion_formula']);
    }

    public function test_falls_back_to_previous_pricing_when_no_eligible_price(): void
    {
        [$user, $operation] = $this->userWithCuttingOperation();
        $this->legacyPrice($operation, 180);
        $this->observation($user, $operation, 90, ['observed_at' => now()->subDays(400)]);

        $project = $this->project($user, null);
        $this->position($project, $this->plate($user));

        $row = $this->operationRow($project, $operation);

        $this->assertSame(180.0, $row->cost_per_unit);
        $this->assertTrue($row->is_valid);
        $this->assertSame('legacy_fallback', $row->pricing['mode']);
        $this->assertContains('not_backed_by_price_base', $row->pricing['issues']);
    }

    public function test_previous_pricing_median_uses_only_own_suppliers(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $system = Operation::create([
            'name' => 'Системный раскрой ' . uniqid(),
            'category' => 'cutting',
            'operation_kind' => Operation::KIND_CUTTING,
            'unit' => 'м²',
            'user_id' => null,
            'origin' => 'system',
        ]);

        $this->supplierPrice($stranger, $system, 999);

        $summary = app(\App\Services\OperationPricingSummaryService::class)
            ->getSummariesForOperations([$system->id], null, $owner->id)[$system->id];
        $this->assertNull($summary['effective_price']);

        $this->supplierPrice($owner, $system, 120);
        $summary = app(\App\Services\OperationPricingSummaryService::class)
            ->getSummariesForOperations([$system->id], null, $owner->id)[$system->id];
        $this->assertSame(120.0, (float) $summary['effective_price']);
    }

    // ---------------------------------------------------------------

    private function userWithCuttingOperation(): array
    {
        $user = User::factory()->create();
        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => 'Раскрой ' . uniqid(),
                'category' => 'cutting',
                'operation_kind' => Operation::KIND_CUTTING,
                'unit' => 'м²',
            ])
            ->assertCreated()
            ->json('id');

        return [$user, Operation::query()->findOrFail($id)];
    }

    private function project(User $user, ?array $policy): Project
    {
        $project = Project::create([
            'user_id' => $user->id,
            'number' => 'POLICY-' . uniqid(),
            'expert_name' => 'Policy Tester',
            'address' => 'Test',
        ]);

        // NULL = new project (default policy); an array = stored policy.
        $project->forceFill(['operation_price_policy' => $policy])->save();

        return $project->fresh();
    }

    private function plate(User $user): Material
    {
        return Material::create([
            'user_id' => $user->id,
            'origin' => 'user',
            'name' => 'ЛДСП ' . uniqid(),
            'article' => 'POL-' . uniqid(),
            'type' => Material::TYPE_PLATE,
            'unit' => 'м²',
            'price_per_unit' => 1000,
            'length_mm' => 2800,
            'width_mm' => 2070,
            'thickness' => 16,
            'waste_factor' => 1.0,
        ]);
    }

    private function position(Project $project, Material $material): void
    {
        ProjectPosition::create([
            'project_id' => $project->id,
            'kind' => ProjectPosition::KIND_PANEL,
            'material_id' => $material->id,
            'quantity' => 1,
            'width' => 1000,
            'length' => 1000,
        ]);
    }

    private function observation(User $user, Operation $operation, float $price, array $overrides = []): OperationPriceObservation
    {
        return OperationPriceObservation::create([
            'operation_id' => $operation->id,
            'observed_by_user_id' => $user->id,
            'visibility' => OperationPriceObservation::VISIBILITY_PRIVATE,
            'origin' => OperationPriceObservation::ORIGIN_MANUAL,
            'organization_name' => 'Организация ' . uniqid(),
            'source_price' => $price,
            'source_unit' => 'м²',
            'currency' => 'RUB',
            'conversion_method' => OperationPriceObservation::CONVERSION_IDENTITY,
            'conversion_factor' => 1,
            'price_per_unit' => $price,
            'observed_at' => now()->subDays(5),
            'source_url' => 'https://example.test/' . uniqid(),
            'is_documented' => true,
            ...$overrides,
        ]);
    }

    private function legacyPrice(Operation $operation, float $price): void
    {
        OperationPriceSource::create([
            'operation_id' => $operation->id,
            'type' => OperationPriceSource::TYPE_MANUAL,
            'value' => $price,
            'unit' => 'м²',
            'source_name' => 'Старая ручная цена',
            'is_active' => true,
            'created_at' => now(),
        ]);
    }

    private function supplierPrice(User $user, Operation $operation, float $price): void
    {
        $supplier = Supplier::create(['user_id' => $user->id, 'name' => 'Поставщик ' . uniqid()]);
        $list = PriceList::create(['supplier_id' => $supplier->id, 'name' => 'Прайс ' . uniqid(), 'type' => 'operations', 'is_active' => true]);
        $version = PriceListVersion::create([
            'price_list_id' => $list->id,
            'version_number' => 1,
            'source_type' => 'file',
            'storage_disk' => 'local',
            'currency' => 'RUB',
            'status' => PriceListVersion::STATUS_ACTIVE,
        ]);
        OperationPrice::create([
            'supplier_id' => $supplier->id,
            'price_list_version_id' => $version->id,
            'operation_id' => $operation->id,
            'price_type' => OperationPrice::PRICE_TYPE_RETAIL,
            'source_price' => $price,
            'price_per_internal_unit' => $price,
            'source_unit' => 'м²',
            'currency' => 'RUB',
            'source_name' => 'Раскрой',
        ]);
    }

    private function operationRow(Project $project, Operation $operation): \App\Dto\OperationAggregateDto
    {
        $row = collect(app(SmetaCalculator::class)->calculateOperationData($project))
            ->firstWhere('id', $operation->id);
        $this->assertNotNull($row, 'operation row missing');

        return $row;
    }
}
