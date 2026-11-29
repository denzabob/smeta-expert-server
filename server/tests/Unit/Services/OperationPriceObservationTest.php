<?php

namespace Tests\Unit\Services;

use App\Models\GenericEvidenceAsset;
use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\OperationPriceObservation;
use App\Models\PriceList;
use App\Models\PriceListVersion;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Storage\ObjectStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OperationPriceObservationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_manual_price_requires_evidence_and_converts_units(): void
    {
        $user = User::factory()->create();
        $operation = $this->createOperation($user, 'Раскрой ' . uniqid(), 'м²');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'ООО Раскрой',
                'price' => 120,
                'source_unit' => 'м²',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_url');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'ООО Раскрой',
                'price' => 120,
                'source_unit' => 'м²',
                'source_url' => 'https://example.test/price',
            ])
            ->assertCreated()
            ->assertJsonPath('conversion_method', OperationPriceObservation::CONVERSION_IDENTITY)
            ->assertJsonPath('price_per_unit', 120)
            ->assertJsonPath('visibility', OperationPriceObservation::VISIBILITY_SHARED)
            ->assertJsonPath('is_documented', true);

        // Per sheet: converted later by the material's sheet size.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'ИП Листовой',
                'price' => 600,
                'source_unit' => 'лист',
                'source_url' => 'https://example.test/sheet',
            ])
            ->assertCreated()
            ->assertJsonPath('conversion_method', OperationPriceObservation::CONVERSION_SHEET_AREA)
            ->assertJsonPath('price_per_unit', null);

        // Other units need a declared factor.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'ООО Пог',
                'price' => 50,
                'source_unit' => 'м.п.',
                'source_url' => 'https://example.test/mp',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('conversion_factor');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'ООО Пог',
                'price' => 50,
                'source_unit' => 'м.п.',
                'conversion_factor' => 0.5,
                'source_url' => 'https://example.test/mp',
            ])
            ->assertCreated()
            ->assertJsonPath('conversion_method', OperationPriceObservation::CONVERSION_DECLARED)
            ->assertJsonPath('price_per_unit', 100);
    }

    public function test_screenshot_evidence_is_stored_and_shared_evidence_is_readable_by_others(): void
    {
        // Same storage fixture as AccountStorageLifecycleTest: uploads need a storage plan.
        config([
            'filesystems.disks.s1' => ['driver' => 's3', 'key' => 'fixture', 'secret' => 'fixture',
                'region' => 'us-east-1', 'bucket' => 'fixture', 'endpoint' => 'https://s1.invalid',
                'visibility' => 'private', 'stream_reads' => true, 'throw' => true],
            'billing.default_plan' => 'operation-observation-fixture',
        ]);
        Storage::fake(ObjectStorage::DISK);
        \App\Models\BillingPlan::create([
            'code' => 'operation-observation-fixture',
            'name' => 'Operation observation fixture',
            'is_active' => true,
            'metadata_json' => ['limits' => ['storage_bytes' => 10 * 1024 * 1024]],
        ]);

        $author = User::factory()->create();
        $reader = User::factory()->create();
        $operation = $this->createOperation($author, 'Кромка ' . uniqid(), 'м.п.', Operation::KIND_EDGING);
        $this->actingAs($author, 'sanctum')->postJson("/api/operations/{$operation->id}/publish")->assertOk();

        $created = $this->actingAs($author, 'sanctum')
            ->post("/api/operations/{$operation->id}/price-observations", [
                'organization_name' => 'Цех Кромки',
                'price' => 35,
                'source_unit' => 'м.п.',
                'files' => [UploadedFile::fake()->image('price.png')],
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json();

        $this->assertCount(1, $created['evidence_assets']);
        $assetId = $created['evidence_assets'][0]['id'];
        $this->assertTrue(GenericEvidenceAsset::query()->whereKey($assetId)->exists());

        // A reader whose operation is linked to the catalog entry sees the shared price.
        $copy = $this->actingAs($reader, 'sanctum')
            ->postJson("/api/operation-catalog/{$operation->id}/adopt")
            ->assertCreated()
            ->json('id');

        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/operations/{$copy}/price-observations")
            ->assertOk()
            ->assertJsonPath('observations.0.id', $created['id'])
            ->assertJsonPath('observations.0.is_own', false)
            ->assertJsonMissingPath('observations.0.observed_by_user_id');

        $this->actingAs($reader, 'sanctum')
            ->get("/api/generic-evidence-assets/{$assetId}/file")
            ->assertOk();

        // Private: hidden from the reader, evidence closed.
        $this->actingAs($author, 'sanctum')
            ->patchJson("/api/operation-price-observations/{$created['id']}", ['visibility' => 'private'])
            ->assertOk();

        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/operations/{$copy}/price-observations")
            ->assertOk()
            ->assertJsonCount(0, 'observations');

        $this->actingAs($reader, 'sanctum')
            ->get("/api/generic-evidence-assets/{$assetId}/file")
            ->assertForbidden();

        // Only the owner can delete.
        $this->actingAs($reader, 'sanctum')
            ->deleteJson("/api/operation-price-observations/{$created['id']}")
            ->assertForbidden();
        $this->actingAs($author, 'sanctum')
            ->deleteJson("/api/operation-price-observations/{$created['id']}")
            ->assertNoContent();
    }

    public function test_unlinked_private_operation_does_not_see_others_prices(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $authorOp = $this->createOperation($author, 'Пазование ' . uniqid(), 'м.п.');
        $readerOp = $this->createOperation($reader, 'Пазование ' . uniqid(), 'м.п.');

        $this->actingAs($author, 'sanctum')
            ->postJson("/api/operations/{$authorOp->id}/price-observations", [
                'organization_name' => 'Цех',
                'price' => 80,
                'source_unit' => 'м.п.',
                'source_url' => 'https://example.test/p',
            ])
            ->assertCreated();

        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/operations/{$readerOp->id}/price-observations")
            ->assertOk()
            ->assertJsonCount(0, 'observations');

        // And cannot read another user's private operation at all.
        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/operations/{$authorOp->id}/price-observations")
            ->assertNotFound();
    }

    public function test_market_hint_needs_three_other_accounts(): void
    {
        $catalogAuthor = User::factory()->create();
        $catalog = $this->createOperation($catalogAuthor, 'Раскрой каталог ' . uniqid(), 'м²');
        $this->actingAs($catalogAuthor, 'sanctum')->postJson("/api/operations/{$catalog->id}/publish")->assertOk();

        $viewer = User::factory()->create();
        $viewerOp = $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/operation-catalog/{$catalog->id}/adopt")
            ->json('id');

        foreach ([100, 200] as $price) {
            $this->addSharedPriceFromNewAccount($catalog, $price);
        }

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/operations/{$viewerOp}/price-observations")
            ->assertOk()
            ->assertJsonPath('market_hint', null);

        $this->addSharedPriceFromNewAccount($catalog, 150);

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/operations/{$viewerOp}/price-observations")
            ->assertOk()
            ->assertJsonPath('market_hint.accounts', 3)
            ->assertJsonPath('market_hint.mean', 150)
            ->assertJsonPath('market_hint.min', 100)
            ->assertJsonPath('market_hint.max', 200);
    }

    public function test_price_list_rows_mirror_into_observations_and_follow_unlinking(): void
    {
        $user = User::factory()->create();
        $operation = $this->createOperation($user, 'Сверление ' . uniqid(), 'шт.', Operation::KIND_DRILLING);
        $supplier = Supplier::create(['user_id' => $user->id, 'name' => 'ООО Присадка']);
        $priceList = PriceList::create([
            'supplier_id' => $supplier->id,
            'name' => 'Прайс ' . uniqid(),
            'type' => 'operations',
            'is_active' => true,
        ]);
        $version = PriceListVersion::create([
            'price_list_id' => $priceList->id,
            'version_number' => 1,
            'source_type' => 'file',
            'storage_disk' => 'local',
            'currency' => 'RUB',
            'status' => PriceListVersion::STATUS_ACTIVE,
            'source_url' => 'https://example.test/pricelist',
        ]);

        $row = OperationPrice::create([
            'supplier_id' => $supplier->id,
            'price_list_version_id' => $version->id,
            'operation_id' => $operation->id,
            'price_type' => OperationPrice::PRICE_TYPE_RETAIL,
            'source_price' => 12,
            'price_per_internal_unit' => 12,
            'source_unit' => 'шт.',
            'currency' => 'RUB',
            'source_name' => 'Присадка',
        ]);

        $observation = OperationPriceObservation::query()->where('operation_price_id', $row->id)->firstOrFail();
        $this->assertSame(OperationPriceObservation::ORIGIN_PRICE_LIST, $observation->origin);
        $this->assertSame('ООО Присадка', $observation->organization_name);
        $this->assertSame($user->id, (int) $observation->observed_by_user_id);
        $this->assertTrue($observation->is_documented);

        // Price-list observations are removed with the row, not by hand.
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/operation-price-observations/{$observation->id}")
            ->assertStatus(422);

        $row->update(['operation_id' => null]);
        $this->assertFalse(OperationPriceObservation::query()->whereKey($observation->id)->exists());
    }

    private function addSharedPriceFromNewAccount(Operation $catalog, float $price): void
    {
        $account = User::factory()->create();
        $copy = $this->actingAs($account, 'sanctum')
            ->postJson("/api/operation-catalog/{$catalog->id}/adopt")
            ->json('id');

        $this->actingAs($account, 'sanctum')
            ->postJson("/api/operations/{$copy}/price-observations", [
                'organization_name' => 'Организация ' . $account->id,
                'price' => $price,
                'source_unit' => 'м²',
                'source_url' => 'https://example.test/' . $account->id,
            ])
            ->assertCreated();
    }

    private function createOperation(User $user, string $name, string $unit, string $kind = Operation::KIND_CUTTING): Operation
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
