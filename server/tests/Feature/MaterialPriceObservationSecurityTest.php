<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\MaterialPriceHistory;
use App\Models\User;
use App\Models\UserMaterialLibrary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaterialPriceObservationSecurityTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('priceWriters')]
    public function test_authorized_user_can_record_a_price_and_recalculate_trust(string $role): void
    {
        $owner = User::factory()->create();
        $writer = match ($role) {
            'owner' => $owner,
            'curator' => User::factory()->create(),
            'admin' => User::factory()->create(['role' => 'admin']),
        };
        $material = $this->material($owner, ['curator_user_id' => $role === 'curator' ? $writer->id : null]);

        $this->actingAs($writer, 'sanctum')->postJson("/api/materials/{$material->id}/price-observations", [
            'price_per_unit' => 2200,
            'source_url' => 'https://example.com/new-price',
        ])->assertCreated()->assertJsonPath('material_id', $material->id)
            ->assertJsonPath('visibility', 'shared')->assertJsonPath('observed_by_user_id', $writer->id);

        $this->assertDatabaseHas('materials', ['id' => $material->id, 'price_per_unit' => 2200]);
        $this->assertNotNull($material->fresh()->price_checked_at);
        $this->assertDatabaseHas('material_price_histories', [
            'material_id' => $material->id,
            'price_per_unit' => 2200,
        ]);
        $this->postJson("/api/materials/{$material->id}/recalculate-trust")->assertOk();
    }

    public static function priceWriters(): array
    {
        return [['owner'], ['curator'], ['admin']];
    }

    public function test_outsider_cannot_change_price_or_trust_of_public_or_private_material(): void
    {
        $owner = User::factory()->create();
        $this->actingAs(User::factory()->create(), 'sanctum');

        foreach ([Material::VISIBILITY_PUBLIC, Material::VISIBILITY_PRIVATE] as $visibility) {
            $material = $this->material($owner, ['visibility' => $visibility]);
            $before = $material->fresh()->getRawOriginal();
            $url = "/api/materials/{$material->id}/price-observations";

            $response = $this->postJson($url, [
                'price_per_unit' => 2200,
                'source_url' => 'https://example.com/new-price',
            ]);
            if ($visibility === Material::VISIBILITY_PUBLIC) {
                $response->assertCreated()->assertJsonPath('visibility', 'private');
                $this->postJson($url, [])->assertUnprocessable();
            } else {
                $response->assertForbidden();
                $this->postJson($url, [])->assertForbidden();
                $this->assertDatabaseMissing('material_price_histories', ['material_id' => $material->id]);
            }
            $this->postJson("/api/materials/{$material->id}/recalculate-trust")->assertForbidden();

            $this->assertSame($before, $material->fresh()->getRawOriginal());
        }
    }

    public function test_private_history_details_and_attachment_are_hidden_from_outsider(): void
    {
        $material = $this->material(User::factory()->create());
        $viewer = User::factory()->create();
        $history = $this->history($material);
        UserMaterialLibrary::create(['user_id' => $viewer->id, 'material_id' => $material->id]);

        $this->actingAs($viewer, 'sanctum');
        $this->getJson("/api/materials/{$material->id}/price-observations")->assertNotFound();
        $this->getJson("/api/materials/{$material->id}/history")->assertNotFound();
        $this->getJson("/api/materials/{$material->id}")->assertNotFound();
        $this->getJson("/api/materials/catalog/{$material->id}")->assertNotFound();
        $this->getJson("/api/material-price-histories/{$history->id}/screenshot")->assertNotFound();
        $this->postJson("/api/materials/{$material->id}/library")->assertForbidden();

        $this->actingAs($material->user, 'sanctum');
        $this->getJson("/api/materials/{$material->id}/history")->assertOk()->assertJsonPath('0.id', $history->id);

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $this->getJson("/api/materials/{$material->id}/history")->assertOk()->assertJsonPath('0.id', $history->id);
        $this->getJson("/api/materials/{$material->id}/price-observations")
            ->assertOk()->assertJsonPath('observations.0.id', $history->id);
        $this->postJson("/api/materials/{$material->id}/refresh")->assertForbidden()
            ->assertJsonPath('error', 'Нет прав на обновление');
    }

    public function test_public_and_curated_history_remains_readable(): void
    {
        $owner = User::factory()->create();
        $this->actingAs(User::factory()->create(), 'sanctum');

        foreach ([Material::VISIBILITY_PUBLIC, Material::VISIBILITY_CURATED] as $visibility) {
            $material = $this->material($owner, ['visibility' => $visibility]);
            $history = $this->history($material);

            $this->getJson("/api/materials/{$material->id}/history")->assertOk()->assertJsonPath('0.id', $history->id);
            $this->getJson("/api/materials/{$material->id}/price-observations")
                ->assertOk()->assertJsonPath('observations.0.id', $history->id);
        }
    }

    public function test_general_material_routes_protect_private_parser_materials_and_keep_shared_ones(): void
    {
        $private = $this->material(User::factory()->create(), ['origin' => 'parser']);
        $shared = $this->material(null, ['origin' => 'parser']);
        $url = "/api/materials/{$private->id}";
        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/materials')->assertOk()
            ->assertJsonFragment(['id' => $shared->id])
            ->assertJsonMissing(['id' => $private->id]);
        $this->getJson("/api/materials/{$shared->id}")->assertOk();
        $this->getJson("/api/materials/catalog/{$shared->id}")->assertOk();
        $this->putJson($url, [])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->assertModelExists($private);
    }

    public function test_facade_list_and_detail_preserve_shared_rows_but_exclude_foreign_private_rows(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer, 'sanctum');
        $facade = ['type' => Material::TYPE_FACADE, 'name' => 'B1 facade ' . fake()->uuid()];
        $private = $this->material(User::factory()->create(), $facade);
        $visible = [
            $this->material($viewer, [...$facade, 'is_active' => false]),
            $this->material(null, $facade),
            $this->material($private->user, [...$facade, 'visibility' => Material::VISIBILITY_PUBLIC]),
        ];

        $this->getJson("/api/facade-materials/{$private->id}")->assertNotFound();
        $list = $this->getJson('/api/facade-materials?' . http_build_query(['search' => $facade['name']]))
            ->assertOk()->assertJsonMissing(['id' => $private->id]);

        foreach ($visible as $material) {
            $list->assertJsonFragment(['id' => $material->id]);
            $this->getJson("/api/facade-materials/{$material->id}")->assertOk()->assertJsonPath('id', $material->id);
        }
    }

    public function test_merge_cannot_transfer_the_price_history_of_a_foreign_material(): void
    {
        $viewer = User::factory()->create();
        $primary = $this->material($viewer);
        $duplicate = $this->material(User::factory()->create());
        $history = $this->history($duplicate);

        $this->actingAs($viewer, 'sanctum')->postJson('/api/materials/merge', [
            'primary_id' => $primary->id,
            'duplicate_id' => $duplicate->id,
        ])->assertForbidden();

        $this->assertSame($duplicate->id, $history->fresh()->material_id);
        $this->assertTrue($duplicate->fresh()->is_active);
    }

    private function material(?User $owner, array $overrides = []): Material
    {
        return Material::query()->create(array_replace([
            'user_id' => $owner?->id,
            'origin' => 'user',
            'name' => 'B1 material',
            'article' => 'B1-' . fake()->uuid(),
            'type' => Material::TYPE_PLATE,
            'unit' => 'м²',
            'price_per_unit' => 1000,
            'source_url' => 'https://example.com/material/' . fake()->uuid(),
            'is_active' => true,
            'visibility' => Material::VISIBILITY_PRIVATE,
            'data_origin' => Material::ORIGIN_MANUAL,
            'version' => 1,
        ], $overrides));
    }

    private function history(Material $material): MaterialPriceHistory
    {
        return MaterialPriceHistory::query()->create([
            'material_id' => $material->id,
            'version' => 1,
            'price_per_unit' => $material->price_per_unit,
            'source_url' => $material->source_url,
            'valid_from' => now()->toDateString(),
            'observed_at' => now(),
            'source_type' => MaterialPriceHistory::SOURCE_MANUAL,
        ]);
    }
}
