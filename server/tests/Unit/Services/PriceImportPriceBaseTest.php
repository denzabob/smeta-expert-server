<?php

namespace Tests\Unit\Services;

use App\Models\GenericEvidenceAsset;
use App\Models\Operation;
use App\Models\OperationPriceObservation;
use App\Models\OperationPriceSource;
use App\Models\PriceImportItem;
use App\Models\User;
use App\Services\Storage\ObjectStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PriceImportPriceBaseTest extends TestCase
{
    use DatabaseTransactions;

    public function test_linked_import_row_enters_the_price_base_with_source_details(): void
    {
        $user = User::factory()->create();
        $operation = $this->operation($user, 'м²');

        $importId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/price-imports', [
                'organization_name' => 'ООО «Раскрой-Урал»',
                'price_date' => '2026-11-20',
                'source_url' => 'https://example.test/price.pdf',
                'visibility' => 'shared',
                'items' => [['name' => 'Раскрой ЛДСП', 'value' => 140, 'unit' => 'м²']],
            ])
            ->assertCreated()
            ->assertJsonPath('import.organization_name', 'ООО «Раскрой-Урал»')
            ->assertJsonPath('import.visibility', 'shared')
            ->json('import.id');

        $item = PriceImportItem::query()->where('import_id', $importId)->firstOrFail();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
            ->assertOk();

        $item->refresh();
        $observation = OperationPriceObservation::query()->findOrFail($item->observation_id);
        $this->assertSame(OperationPriceObservation::ORIGIN_IMPORT, $observation->origin);
        $this->assertSame('ООО «Раскрой-Урал»', $observation->organization_name);
        $this->assertSame('2026-11-20', $observation->observed_at->toDateString());
        $this->assertSame(140.0, (float) $observation->price_per_unit);
        $this->assertSame(OperationPriceObservation::VISIBILITY_SHARED, $observation->visibility);
        $this->assertTrue($observation->is_documented);
        $this->assertNotNull($observation->evidence_record_id);

        // The previous pricing keeps working: the legacy import source is still created.
        $this->assertTrue(OperationPriceSource::query()
            ->where('operation_id', $operation->id)
            ->where('type', OperationPriceSource::TYPE_IMPORT)
            ->where('is_active', true)
            ->exists());

        // Re-linking to another operation moves the same observation.
        $other = $this->operation($user, 'м²');
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $other->id])
            ->assertOk();
        $this->assertSame($observation->id, (int) $item->fresh()->observation_id);
        $this->assertSame($other->id, (int) $observation->fresh()->operation_id);

        // Ignoring the row removes it from the price base.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/ignore")
            ->assertOk();
        $this->assertNull($item->fresh()->observation_id);
        $this->assertFalse(OperationPriceObservation::query()->whereKey($observation->id)->exists());
    }

    public function test_import_without_link_or_file_is_unverified(): void
    {
        $user = User::factory()->create();
        $operation = $this->operation($user, 'шт.');

        $importId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/price-imports', [
                'organization_name' => 'ИП Присадкин',
                'items' => [['name' => 'Присадка', 'value' => 12, 'unit' => 'шт.']],
            ])
            ->assertCreated()
            ->json('import.id');

        $item = PriceImportItem::query()->where('import_id', $importId)->firstOrFail();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
            ->assertOk();

        $observation = OperationPriceObservation::query()->findOrFail($item->fresh()->observation_id);
        $this->assertFalse($observation->is_documented);
        $this->assertNull($observation->evidence_record_id);
    }

    public function test_imported_price_list_file_stays_private_even_for_shared_prices(): void
    {
        config([
            'filesystems.disks.s1' => ['driver' => 's3', 'key' => 'fixture', 'secret' => 'fixture',
                'region' => 'us-east-1', 'bucket' => 'fixture', 'endpoint' => 'https://s1.invalid',
                'visibility' => 'private', 'stream_reads' => true, 'throw' => true],
            'billing.default_plan' => 'price-import-base-fixture',
        ]);
        Storage::fake(ObjectStorage::DISK);
        \App\Models\BillingPlan::create([
            'code' => 'price-import-base-fixture',
            'name' => 'Price import base fixture',
            'is_active' => true,
            'metadata_json' => ['limits' => ['storage_bytes' => 10 * 1024 * 1024]],
        ]);

        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $operation = $this->operation($owner, 'м²');

        $importId = $this->actingAs($owner, 'sanctum')
            ->post('/api/price-imports', [
                'organization_name' => 'ООО Прайс',
                'visibility' => 'shared',
                'file' => UploadedFile::fake()->createWithContent('price.csv', "Раскрой;150;м²\n"),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('import.id');

        $item = PriceImportItem::query()->where('import_id', $importId)->firstOrFail();
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
            ->assertOk();

        $observation = OperationPriceObservation::query()->findOrFail($item->fresh()->observation_id);
        $this->assertTrue($observation->is_documented);
        $asset = GenericEvidenceAsset::query()->where('evidence_record_id', $observation->evidence_record_id)->firstOrFail();
        $this->assertTrue($asset->metadata_json['price_import_file']);

        $this->actingAs($owner, 'sanctum')
            ->get("/api/generic-evidence-assets/{$asset->id}/file")
            ->assertOk();

        $this->actingAs($stranger, 'sanctum')
            ->get("/api/generic-evidence-assets/{$asset->id}/file")
            ->assertForbidden();
    }

    private function operation(User $user, string $unit): Operation
    {
        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => 'Операция ' . uniqid(),
                'category' => 'other',
                'operation_kind' => Operation::KIND_OTHER,
                'unit' => $unit,
            ])
            ->assertCreated()
            ->json('id');

        return Operation::query()->findOrFail($id);
    }
}
