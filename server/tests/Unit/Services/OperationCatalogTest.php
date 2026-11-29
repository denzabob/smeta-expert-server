<?php

namespace Tests\Unit\Services;

use App\Models\Operation;
use App\Models\OperationApplicationRule;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OperationCatalogTest extends TestCase
{
    use DatabaseTransactions;

    public function test_new_user_operation_is_private_and_system_operation_is_curated(): void
    {
        $user = User::factory()->create();

        $own = $this->createOperationViaApi($user, 'Распил личный');
        // Operation::creating() fills user_id from the authenticated user.
        $this->app['auth']->forgetGuards();
        $system = Operation::create([
            'name' => 'Системный распил ' . uniqid(),
            'category' => 'cutting',
            'operation_kind' => Operation::KIND_CUTTING,
            'unit' => 'м²',
            'user_id' => null,
            'origin' => 'system',
        ]);

        $this->assertSame(Operation::VISIBILITY_PRIVATE, $own->visibility);
        $this->assertSame(Operation::VISIBILITY_CURATED, $system->fresh()->visibility);
    }

    public function test_published_operation_is_listed_and_other_user_can_adopt_linked_copy(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $operation = $this->createOperationViaApi($author, 'Раскрой ЛДСП каталог ' . uniqid());

        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/operation-catalog?search=' . urlencode($operation->name))
            ->assertOk()
            ->assertJsonCount(0);

        $this->actingAs($author, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/publish")
            ->assertOk()
            ->assertJsonPath('visibility', Operation::VISIBILITY_PUBLIC);

        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/operation-catalog?search=' . urlencode($operation->name))
            ->assertOk()
            ->assertJsonPath('0.id', $operation->id)
            ->assertJsonPath('0.is_own', false)
            ->assertJsonPath('0.my_operation_id', null)
            ->assertJsonMissingPath('0.user_id');

        $adopted = $this->actingAs($reader, 'sanctum')
            ->postJson("/api/operation-catalog/{$operation->id}/adopt")
            ->assertCreated()
            ->assertJsonPath('catalog_operation_id', $operation->id)
            ->assertJsonPath('user_id', $reader->id)
            ->assertJsonPath('visibility', Operation::VISIBILITY_PRIVATE)
            ->json();

        // Adopted copy gets its own default automatic rule (cutting kind).
        $this->assertTrue(OperationApplicationRule::query()
            ->where('operation_id', $adopted['id'])
            ->where('user_id', $reader->id)
            ->exists());

        // Idempotent.
        $this->actingAs($reader, 'sanctum')
            ->postJson("/api/operation-catalog/{$operation->id}/adopt")
            ->assertOk()
            ->assertJsonPath('id', $adopted['id']);

        // The author cannot unpublish, delete, or change kind/unit while others use it.
        $this->actingAs($author, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/unpublish")
            ->assertStatus(422);
        $this->actingAs($author, 'sanctum')
            ->deleteJson("/api/operations/{$operation->id}")
            ->assertStatus(422);
        $this->actingAs($author, 'sanctum')
            ->putJson("/api/operations/{$operation->id}", [
                'name' => $operation->name,
                'category' => 'cutting',
                'operation_kind' => Operation::KIND_CUTTING,
                'unit' => 'лист',
            ])
            ->assertStatus(422);

        // Other users still cannot read or edit the catalog row directly.
        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/operations/{$operation->id}")
            ->assertNotFound();
    }

    public function test_link_requires_catalog_entry_of_same_kind_and_own_operation(): void
    {
        $author = User::factory()->create();
        $user = User::factory()->create();
        $catalog = $this->createOperationViaApi($author, 'Кромка каталог ' . uniqid(), Operation::KIND_EDGING, 'м.п.');
        $privateForeign = $this->createOperationViaApi($author, 'Приватная ' . uniqid());
        $this->actingAs($author, 'sanctum')->postJson("/api/operations/{$catalog->id}/publish")->assertOk();

        $mine = $this->createOperationViaApi($user, 'Моя кромка ' . uniqid(), Operation::KIND_EDGING, 'м.п.');
        $mineCutting = $this->createOperationViaApi($user, 'Мой распил ' . uniqid());

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/operations/{$mine->id}/catalog-link", ['catalog_operation_id' => $catalog->id])
            ->assertOk()
            ->assertJsonPath('catalog_operation_id', $catalog->id)
            ->assertJsonPath('catalog_operation.name', $catalog->name);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/operations/{$mineCutting->id}/catalog-link", ['catalog_operation_id' => $catalog->id])
            ->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/operations/{$mineCutting->id}/catalog-link", ['catalog_operation_id' => $privateForeign->id])
            ->assertStatus(422);

        $this->actingAs($author, 'sanctum')
            ->putJson("/api/operations/{$mine->id}/catalog-link", ['catalog_operation_id' => null])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/operations/{$mine->id}/catalog-link", ['catalog_operation_id' => null])
            ->assertOk()
            ->assertJsonPath('catalog_operation_id', null);
    }

    public function test_admin_curates_and_merges_duplicates_moving_links(): void
    {
        $admin = User::query()->find(1) ?? User::factory()->create(['id' => 1]);
        $authorA = User::factory()->create();
        $authorB = User::factory()->create();
        $user = User::factory()->create();

        $target = $this->createOperationViaApi($authorA, 'Раскрой ЛДСП ' . uniqid());
        $duplicate = $this->createOperationViaApi($authorB, 'Раскрой ДСП ' . uniqid());
        $this->actingAs($authorA, 'sanctum')->postJson("/api/operations/{$target->id}/publish")->assertOk();
        $this->actingAs($authorB, 'sanctum')->postJson("/api/operations/{$duplicate->id}/publish")->assertOk();

        $linked = $this->actingAs($user, 'sanctum')
            ->postJson("/api/operation-catalog/{$duplicate->id}/adopt")
            ->assertCreated()
            ->json('id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/admin/operation-catalog/{$target->id}/curate", ['curated' => true])
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/operation-catalog/{$target->id}/curate", ['curated' => true])
            ->assertOk()
            ->assertJsonPath('visibility', Operation::VISIBILITY_CURATED);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/operation-catalog/{$duplicate->id}/merge", ['target_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('moved_links', 1);

        $this->assertSame($target->id, (int) Operation::find($linked)->catalog_operation_id);
        $duplicate->refresh();
        $this->assertSame(Operation::VISIBILITY_PRIVATE, $duplicate->visibility);
        $this->assertSame($target->id, (int) $duplicate->catalog_operation_id);
        $this->assertSame($authorB->id, (int) $duplicate->user_id);

        $ids = collect($this->actingAs($user, 'sanctum')->getJson('/api/operation-catalog?kind=cutting&limit=200')->json())->pluck('id');
        $this->assertContains($target->id, $ids);
        $this->assertNotContains($duplicate->id, $ids);
    }

    private function createOperationViaApi(
        User $user,
        string $name,
        string $kind = Operation::KIND_CUTTING,
        string $unit = 'м²',
    ): Operation {
        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => $name,
                'category' => $kind,
                'operation_kind' => $kind,
                'unit' => $unit,
            ])
            ->assertCreated();

        return Operation::query()->findOrFail($response->json('id'));
    }
}
