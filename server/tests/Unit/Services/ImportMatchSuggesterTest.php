<?php

namespace Tests\Unit\Services;

use App\Models\Operation;
use App\Models\PriceImportItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ImportMatchSuggesterTest extends TestCase
{
    use DatabaseTransactions;

    public function test_previous_binding_is_suggested_and_bound_in_bulk(): void
    {
        $user = User::factory()->create();
        $cutting = $this->operation($user, 'Раскрой ЛДСП', 'м²');
        $drilling = $this->operation($user, 'Сверление под конфирмат', 'шт.');

        // First import of the organization: bound by hand.
        $first = $this->import($user, 'ООО «Раскрой-Урал»', [
            ['name' => 'Распил плиты 16 мм', 'value' => 140, 'unit' => 'м²'],
        ]);
        $this->bind($user, $first[0], $cutting);

        // Next price list of the same organization (spelled without the legal form).
        $second = $this->import($user, 'Раскрой-Урал', [
            ['name' => 'Распил плиты 16 мм', 'value' => 150, 'unit' => 'м²'],
            ['name' => 'Присадка', 'value' => 10, 'unit' => 'м.п.'],
        ]);

        $items = collect($this->actingAs($user, 'sanctum')
            ->getJson("/api/price-imports/{$second[0]->import_id}/items")
            ->assertOk()
            ->json('items'))->keyBy('id');

        $suggestion = $items[$second[0]->id]['suggestions'][0];
        $this->assertSame($cutting->id, $suggestion['operation_id']);
        $this->assertSame('previous_same_organization', $suggestion['reason']);
        $this->assertSame(100, $suggestion['score']);
        $this->assertSame('same', $suggestion['unit_status']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-imports/{$second[0]->import_id}/bind-suggested")
            ->assertOk()
            ->assertJsonPath('bound', 1)
            ->assertJsonPath('skipped', 1);

        $this->assertSame(PriceImportItem::STATUS_LINKED, $second[0]->fresh()->status);
        $this->assertSame($cutting->id, (int) $second[0]->fresh()->operation_id);
        $this->assertSame(PriceImportItem::STATUS_PENDING, $second[1]->fresh()->status);
        $this->assertNotNull($drilling);
    }

    public function test_similar_name_and_unit_status_are_suggested(): void
    {
        $user = User::factory()->create();
        $cutting = $this->operation($user, 'Раскрой ЛДСП', 'м²');
        $this->operation($user, 'Упаковка мебели', 'шт.');

        $rows = $this->import($user, 'ИП Листов', [
            ['name' => 'Раскрой листа ЛДСП 16 мм', 'value' => 1159.2, 'unit' => 'лист'],
            ['name' => 'Раскроя ЛДСП', 'value' => 50, 'unit' => 'м.п.'],
        ]);

        $items = collect($this->actingAs($user, 'sanctum')
            ->getJson("/api/price-imports/{$rows[0]->import_id}/items")
            ->assertOk()
            ->json('items'))->keyBy('id');

        $sheet = $items[$rows[0]->id]['suggestions'][0];
        $this->assertSame($cutting->id, $sheet['operation_id']);
        $this->assertSame('name', $sheet['reason']);
        $this->assertSame('sheet', $sheet['unit_status']);

        $meter = $items[$rows[1]->id]['suggestions'][0];
        $this->assertSame($cutting->id, $meter['operation_id']);
        $this->assertSame(100, $meter['score']); // stem match "раскроя" ~ "раскрой"
        $this->assertSame('factor', $meter['unit_status']);

        // Name matches alone are not bound in bulk.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-imports/{$rows[0]->import_id}/bind-suggested")
            ->assertOk()
            ->assertJsonPath('bound', 0);
    }

    public function test_catalog_operation_is_suggested_when_no_own_operation_fits(): void
    {
        $author = User::factory()->create();
        $user = User::factory()->create();
        $catalog = $this->operation($author, 'Кромление ПВХ 0,4 мм', 'м.п.');
        $this->actingAs($author, 'sanctum')->postJson("/api/operations/{$catalog->id}/publish")->assertOk();

        $rows = $this->import($user, 'Цех', [
            ['name' => 'Кромление ПВХ 0,4', 'value' => 35, 'unit' => 'м.п.'],
        ]);

        $suggestion = $this->actingAs($user, 'sanctum')
            ->getJson("/api/price-imports/{$rows[0]->import_id}/items")
            ->assertOk()
            ->json('items.0.suggestions.0');

        $this->assertNull($suggestion['operation_id']);
        $this->assertSame($catalog->id, $suggestion['catalog_operation_id']);
        $this->assertSame('catalog', $suggestion['reason']);

        // After adopting, the own linked copy is suggested instead of the catalog entry.
        $copyId = $this->actingAs($user, 'sanctum')
            ->postJson("/api/operation-catalog/{$catalog->id}/adopt")
            ->assertCreated()
            ->json('id');

        $suggestions = $this->actingAs($user, 'sanctum')
            ->getJson("/api/price-imports/{$rows[0]->import_id}/items")
            ->json('items.0.suggestions');

        $this->assertSame($copyId, $suggestions[0]['operation_id']);
        $this->assertNotContains($catalog->id, array_column($suggestions, 'catalog_operation_id'));
    }

    /**
     * @return array<int, PriceImportItem>
     */
    private function import(User $user, string $organization, array $items): array
    {
        $importId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/price-imports', [
                'organization_name' => $organization,
                'source_url' => 'https://example.test/' . uniqid(),
                'items' => $items,
            ])
            ->assertCreated()
            ->json('import.id');

        return PriceImportItem::query()->where('import_id', $importId)->orderBy('id')->get()->all();
    }

    private function bind(User $user, PriceImportItem $item, Operation $operation): void
    {
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
            ->assertOk();
    }

    private function operation(User $user, string $name, string $unit): Operation
    {
        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => $name,
                'category' => 'other',
                'operation_kind' => Operation::KIND_OTHER,
                'unit' => $unit,
            ])
            ->assertCreated()
            ->json('id');

        return Operation::query()->findOrFail($id);
    }
}
