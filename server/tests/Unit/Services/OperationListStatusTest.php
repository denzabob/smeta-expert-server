<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\OperationApplicationRule;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OperationListStatusTest extends TestCase
{
    use DatabaseTransactions;

    public function test_new_operation_has_no_price_and_describes_its_default_rule(): void
    {
        $user = User::factory()->create();
        $cutting = $this->operation($user, 'Раскрой ЛДСП', Operation::KIND_CUTTING, 'м²');
        $manual = $this->operation($user, 'Упаковка', Operation::KIND_OTHER, 'шт.');

        $statuses = $this->statuses($user);

        $status = $statuses[$cutting->id];
        $this->assertNull($status['price']);
        $this->assertNull($status['price_origin']);
        $this->assertSame(0, $status['sources_count']);
        $this->assertSame(0, $status['base_prices_count']);
        $this->assertSame('automatic', $status['rule_state']);
        $this->assertSame('material_type', $status['rules'][0]['applies_to']);
        $this->assertSame(Material::TYPE_PLATE, $status['rules'][0]['material_type']);
        $this->assertSame([], $status['issues']);

        $this->assertSame('manual', $statuses[$manual->id]['rule_state']);
        $this->assertSame([], $statuses[$manual->id]['rules']);
    }

    public function test_active_price_source_in_another_unit_is_reported_as_an_error(): void
    {
        $user = User::factory()->create();
        $cutting = $this->operation($user, 'Раскрой ЛДСП', Operation::KIND_CUTTING, 'м²');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$cutting->id}/price-sources", [
                'type' => 'manual',
                'value' => 90,
                'unit' => 'м.п.',
            ])
            ->assertCreated();

        $status = $this->statuses($user)[$cutting->id];

        $this->assertEquals(90, $status['price']);
        $this->assertSame('selected', $status['price_origin']);
        $this->assertSame(1, $status['sources_count']);
        $this->assertSame([['code' => 'unit_mismatch', 'expected' => 'м²', 'actual' => 'м.п.']], $status['issues']);
    }

    public function test_base_prices_of_the_catalog_pool_are_counted_when_visible(): void
    {
        $author = User::factory()->create();
        $user = User::factory()->create();
        $catalog = $this->operation($author, 'Кромление ПВХ', Operation::KIND_EDGING, 'м.п.');
        $this->actingAs($author, 'sanctum')->postJson("/api/operations/{$catalog->id}/publish")->assertOk();

        foreach (['shared', 'private'] as $visibility) {
            $this->actingAs($author, 'sanctum')
                ->postJson("/api/operations/{$catalog->id}/price-observations", [
                    'organization_name' => 'ООО Кромка',
                    'price' => 40,
                    'source_unit' => 'м.п.',
                    'source_url' => 'https://example.test/' . $visibility,
                    'visibility' => $visibility,
                ])
                ->assertCreated();
        }

        $copyId = $this->actingAs($user, 'sanctum')
            ->postJson("/api/operation-catalog/{$catalog->id}/adopt")
            ->assertCreated()
            ->json('id');

        // The other user's private price is not visible to the adopter.
        $this->assertSame(1, $this->statuses($user)[$copyId]['base_prices_count']);
        $this->assertSame(2, $this->statuses($author)[$catalog->id]['base_prices_count']);
        $this->assertArrayNotHasKey($catalog->id, $this->statuses($user));
    }

    public function test_disabled_rule_and_deleted_rule_materials_are_reported(): void
    {
        $user = User::factory()->create();
        $disabled = $this->operation($user, 'Раскрой отключён', Operation::KIND_CUTTING, 'м²');
        $targeted = $this->operation($user, 'Раскрой материала', Operation::KIND_CUTTING, 'м²');
        $material = Material::query()->create([
            'name' => 'ЛДСП тестовая ' . uniqid(),
            'article' => 'T-' . uniqid(),
            'type' => Material::TYPE_PLATE,
            'unit' => 'м²',
            'price_per_unit' => 100,
            'user_id' => $user->id,
            'origin' => 'user',
        ]);
        $rule = [
            'quantity_source' => 'position_area_m2',
            'pricing_unit' => 'м²',
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$disabled->id}/application-rule", $rule + [
                'applies_to' => 'material_type',
                'material_type' => 'plate',
                'is_enabled' => false,
            ])
            ->assertCreated();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$targeted->id}/application-rule", $rule + [
                'applies_to' => 'material_id',
                'material_id' => $material->id,
            ])
            ->assertCreated();

        $statuses = $this->statuses($user);
        $this->assertSame('disabled', $statuses[$disabled->id]['rule_state']);
        $this->assertSame([$material->name], $statuses[$targeted->id]['rules'][0]['material_names']);
        $this->assertSame([], $statuses[$targeted->id]['issues']);

        // What deleting the material does (material_id is nullOnDelete). The row cannot be
        // deleted here: a cascade table of the local test database is damaged.
        OperationApplicationRule::query()
            ->where('operation_id', $targeted->id)
            ->update(['material_id' => null]);

        $status = $this->statuses($user)[$targeted->id];
        $this->assertSame(['rule_materials_missing'], array_column($status['issues'], 'code'));
    }

    /**
     * @return array<int, array<string, mixed>> keyed by operation id
     */
    private function statuses(User $user): array
    {
        $rows = $this->actingAs($user, 'sanctum')
            ->getJson('/api/operations/list-status')
            ->assertOk()
            ->json('operations');

        return array_column($rows, null, 'operation_id');
    }

    private function operation(User $user, string $name, string $kind, string $unit): Operation
    {
        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => $name,
                'category' => $kind,
                'operation_kind' => $kind,
                'unit' => $unit,
            ])
            ->assertCreated()
            ->json('id');

        return Operation::query()->findOrFail($id);
    }
}
