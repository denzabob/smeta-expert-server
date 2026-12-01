<?php

namespace Tests\Unit\Services;

use App\Models\BillingPlan;
use App\Models\Operation;
use App\Models\OperationPriceObservation;
use App\Models\OperationPriceSource;
use App\Models\PriceImportItem;
use App\Models\User;
use App\Services\PriceImport\PriceTableReader;
use App\Services\Storage\ObjectStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class PriceImportFileMappingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.s1' => ['driver' => 's3', 'key' => 'fixture', 'secret' => 'fixture',
                'region' => 'us-east-1', 'bucket' => 'fixture', 'endpoint' => 'https://s1.invalid',
                'visibility' => 'private', 'stream_reads' => true, 'throw' => true],
            'billing.default_plan' => 'price-import-mapping-fixture',
        ]);
        Storage::fake(ObjectStorage::DISK);
        BillingPlan::create([
            'code' => 'price-import-mapping-fixture',
            'name' => 'Price import mapping fixture',
            'is_active' => true,
            'metadata_json' => ['limits' => ['storage_bytes' => 50 * 1024 * 1024]],
        ]);
    }

    public function test_parse_price_handles_russian_formats(): void
    {
        $this->assertSame(1159.2, PriceTableReader::parsePrice('1 159,20 руб.'));
        $this->assertSame(150.0, PriceTableReader::parsePrice('150р'));
        $this->assertSame(1234.5, PriceTableReader::parsePrice('1,234.50'));
        $this->assertSame(99.0, PriceTableReader::parsePrice('₽ 99'));
        $this->assertSame(12.5, PriceTableReader::parsePrice('12,5'));
        $this->assertSame(1234.0, PriceTableReader::parsePrice('1,234'));
        // A leading zero cannot start a thousands group.
        $this->assertSame(0.125, PriceTableReader::parsePrice('0,125'));
        $this->assertSame(0.125, PriceTableReader::parsePrice('0.125 руб.'));
        $this->assertNull(PriceTableReader::parsePrice('договорная'));
        $this->assertNull(PriceTableReader::parsePrice('0'));
    }

    public function test_windows_1251_csv_is_read_and_columns_are_suggested(): void
    {
        $user = User::factory()->create();
        $csv = "Прайс ООО Раскрой на ноябрь\n"
            . "Код;Наименование услуги;Ед. изм.;Цена, руб.\n"
            . "R-1;Раскрой ЛДСП 16 мм;м2;140,00\n"
            . "R-2;Кромление ПВХ 0,4;м.п.;35,50\n";
        $file = UploadedFile::fake()->createWithContent('price.csv', mb_convert_encoding($csv, 'Windows-1251', 'UTF-8'));

        $this->actingAs($user, 'sanctum')
            ->post('/api/price-imports/preview', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('header_row_index', 1)
            ->assertJsonPath('source', 'headers')
            ->assertJsonPath('mapping.name', 1)
            ->assertJsonPath('mapping.unit', 2)
            ->assertJsonPath('mapping.price', 3)
            ->assertJsonPath('mapping.note', 0)
            ->assertJsonPath('rows.2.1', 'Раскрой ЛДСП 16 мм');
    }

    public function test_excel_import_by_mapping_remembers_profile_for_organization(): void
    {
        $user = User::factory()->create();

        $first = $this->xlsx([
            ['Услуга', 'Цена', 'Ед.'],
            ['Раскрой ЛДСП', '140', 'м²'],
            ['Присадка', '12,5', 'шт.'],
            ['Итого', '', ''],
        ]);

        $importId = $this->actingAs($user, 'sanctum')
            ->post('/api/price-imports', [
                'organization_name' => 'ООО «Раскрой-Урал»',
                'file' => $first,
                'mapping' => ['name' => 0, 'price' => 1, 'unit' => 2],
                'header_row_index' => 0,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('import.id');

        $items = PriceImportItem::query()->where('import_id', $importId)->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame('Присадка', $items[1]->name);
        $this->assertSame(12.5, (float) $items[1]->value);

        // Next file of the same organization (other legal form spelling, columns reordered).
        $second = $this->xlsx([
            ['Ед.', 'Услуга', 'Цена'],
            ['м²', 'Раскрой ЛДСП', '150'],
        ]);

        $this->actingAs($user, 'sanctum')
            ->post('/api/price-imports/preview', ['file' => $second, 'organization_name' => 'Раскрой-Урал'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('source', 'profile')
            ->assertJsonPath('mapping.name', 1)
            ->assertJsonPath('mapping.price', 2)
            ->assertJsonPath('mapping.unit', 0)
            ->assertJsonPath('profile.organization_name', 'ООО «Раскрой-Урал»');
    }

    public function test_bind_with_sheet_price_or_conversion_factor(): void
    {
        $user = User::factory()->create();
        $cutting = $this->operation($user, 'м²');

        $importId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/price-imports', [
                'organization_name' => 'ИП Листов',
                'source_url' => 'https://example.test/list',
                'items' => [
                    ['name' => 'Раскрой листа', 'value' => 1159.2, 'unit' => 'лист'],
                    ['name' => 'Раскрой погонный', 'value' => 50, 'unit' => 'м.п.'],
                ],
            ])
            ->assertCreated()
            ->json('import.id');

        [$sheetItem, $meterItem] = PriceImportItem::query()->where('import_id', $importId)->orderBy('id')->get()->all();

        // Per sheet → price base only (converted per material later), no previous-pricing source.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$sheetItem->id}/bind", ['operation_id' => $cutting->id])
            ->assertOk();
        $observation = OperationPriceObservation::query()->findOrFail($sheetItem->fresh()->observation_id);
        $this->assertSame(OperationPriceObservation::CONVERSION_SHEET_AREA, $observation->conversion_method);
        $this->assertNull($observation->price_per_unit);
        $this->assertFalse(OperationPriceSource::query()->where('operation_id', $cutting->id)->exists());

        // Different unit without a factor → 422 with units for the UI.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$meterItem->id}/bind", ['operation_id' => $cutting->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'unit_mismatch')
            ->assertJsonPath('item_unit', 'м.п.')
            ->assertJsonPath('operation_unit', 'м²');

        // With a factor (0.5 m² in one running metre) → 100 ₽/м² in both pricing paths.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$meterItem->id}/bind", ['operation_id' => $cutting->id, 'conversion_factor' => 0.5])
            ->assertOk();
        $observation = OperationPriceObservation::query()->findOrFail($meterItem->fresh()->observation_id);
        $this->assertSame(OperationPriceObservation::CONVERSION_DECLARED, $observation->conversion_method);
        $this->assertSame(100.0, (float) $observation->price_per_unit);
        $source = OperationPriceSource::query()->where('operation_id', $cutting->id)->where('is_active', true)->firstOrFail();
        $this->assertSame(100.0, (float) $source->value);
        $this->assertSame('м²', $source->unit);
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'price.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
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
