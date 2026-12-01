<?php

namespace Tests\Unit\Services;

use App\Models\BillingPlan;
use App\Models\GenericEvidenceAsset;
use App\Models\Operation;
use App\Models\OperationPriceObservation;
use App\Models\PriceExtraction;
use App\Models\PriceImport;
use App\Models\PriceImportItem;
use App\Models\User;
use App\Services\Billing\BillingCodes;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\OperationPriceJustificationPresenter;
use App\Services\Storage\ObjectStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PriceExtractionReviewTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<mixed> answers the fake model gives, one per call */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'filesystems.disks.s1' => ['driver' => 's3', 'key' => 'fixture', 'secret' => 'fixture',
                'region' => 'us-east-1', 'bucket' => 'fixture', 'endpoint' => 'https://s1.invalid',
                'visibility' => 'private', 'stream_reads' => true, 'throw' => true],
            'price_extraction.queue_connection' => 'sync',
        ]);
        Storage::fake(ObjectStorage::DISK);

        $settings = app(LLMSettingsRepository::class);
        $settings->saveFromAdmin([
            'mode' => 'manual',
            'primary_provider' => 'routerai',
            'providers' => ['routerai' => ['api_key' => 'test-router-key', 'model' => 'vendor/vision', 'base_url' => 'https://routerai.ru/api/v1']],
        ]);
        $settings->saveTaskProfile('price_extraction', [
            'provider' => 'routerai', 'model' => 'vendor/vision', 'enabled' => true, 'fallback_policy' => 'none',
        ]);

        Http::fake([
            '*/chat/completions' => fn () => array_shift($this->answers) ?? Http::response([], 500),
            '*' => Http::response(['data' => []]),
        ]);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_nothing_is_written_until_the_user_confirms(): void
    {
        $user = $this->user();
        $before = $this->priceRecords();
        $extraction = $this->table($user);

        $this->decide($user, $extraction['id'], [
            ['id' => $extraction['rows'][0]['id'], 'decision' => 'accepted'],
            ['id' => $extraction['rows'][1]['id'], 'decision' => 'rejected'],
        ])->assertOk()
            ->assertJsonPath('extraction.rows.0.decision', 'accepted')
            ->assertJsonPath('extraction.rows.1.decision', 'rejected')
            ->assertJsonPath('extraction.price_import_id', null);

        $this->assertSame($before, $this->priceRecords());
    }

    public function test_accepted_rows_become_an_ordinary_import_once(): void
    {
        $user = $this->user();
        $extraction = $this->table($user);
        [$cutting, $drilling] = $extraction['rows'];
        $this->decide($user, $extraction['id'], [
            ['id' => $cutting['id'], 'decision' => 'accepted'],
            ['id' => $drilling['id'], 'decision' => 'accepted', 'price' => 13, 'name' => 'Присадка отверстий'],
            ['id' => $extraction['rows'][2]['id'], 'decision' => 'rejected'],
        ])->assertOk()
            ->assertJsonPath('extraction.rows.1.price', 12.5)
            ->assertJsonPath('extraction.rows.1.final.price', 13)
            ->assertJsonPath('extraction.rows.1.correction_note', 'Цена исправлена вручную: распознано «12,5».');

        $payload = ['organization_name' => ' ООО «Раскрой» ', 'price_date' => '2026-03-01', 'visibility' => 'shared'];
        $response = $this->confirm($user, $extraction['id'], $payload)->assertOk()->assertJsonPath('import.items_count', 2);
        $importId = $response->json('import.id');
        $this->confirm($user, $extraction['id'], $payload)->assertOk()->assertJsonPath('import.id', $importId);

        $this->assertSame(1, PriceImport::query()->where('user_id', $user->id)->count());
        $import = PriceImport::query()->findOrFail($importId);
        $this->assertSame(['ai', 'processed', 'ООО «Раскрой»', 'shared'], [$import->type, $import->status, $import->organization_name, $import->visibility]);
        $this->assertSame('2026-03-01', $import->price_date->toDateString());
        $items = $import->items()->orderBy('id')->get();
        $this->assertSame(['Раскрой ЛДСП', 'Присадка отверстий'], $items->pluck('name')->all());
        $this->assertSame([140.0, 13.0], $items->map(fn ($item) => (float) $item->value)->all());
        $this->assertSame(['м2', 'шт.'], $items->pluck('unit')->all());
        $this->assertSame(['pending', 'pending'], $items->pluck('status')->all());
        $this->assertSame($items->pluck('id')->all(), $this->actingAs($user, 'sanctum')
            ->getJson("/api/price-extractions/{$extraction['id']}")
            ->collect('extraction.rows')->pluck('price_import_item_id')->filter()->values()->all());
        // Nothing enters the price base before a row is linked to an operation.
        $this->assertSame(0, OperationPriceObservation::query()->where('observed_by_user_id', $user->id)->count());

        $this->decide($user, $extraction['id'], [['id' => $cutting['id'], 'decision' => 'rejected']])
            ->assertStatus(409)->assertJsonPath('code', 'already_confirmed');
        $this->actingAs($user, 'sanctum')->deleteJson("/api/price-extractions/{$extraction['id']}")
            ->assertStatus(409)->assertJsonPath('code', 'already_confirmed');
    }

    public function test_an_unconfirmed_table_price_needs_the_users_word(): void
    {
        $user = $this->user();
        $extraction = $this->table($user);
        [$confirmed, , $invented] = $extraction['rows'];
        $this->assertTrue($invented['needs_confirmation']);

        $this->decide($user, $extraction['id'], [
            ['id' => $confirmed['id'], 'decision' => 'accepted'],
            ['id' => $invented['id'], 'decision' => 'accepted'],
        ])->assertStatus(422)->assertJsonPath('code', 'unverified_row')->assertJsonPath('row_ids', [$invented['id']]);

        // The whole request is refused.
        $this->assertSame(0, DB::table('price_extraction_rows')->where('extraction_id', $extraction['id'])->where('decision', 'accepted')->count());

        $this->decide($user, $extraction['id'], [['id' => $invented['id'], 'decision' => 'accepted', 'confirm_unverified' => true]])
            ->assertOk()
            ->assertJsonPath('extraction.rows.2.confirmed_unverified', true)
            ->assertJsonPath('extraction.rows.2.correction_note', 'Цена не найдена в тексте файла автоматической проверкой и подтверждена пользователем.');

        // Taking the acceptance back takes the confirmation back with it.
        $this->decide($user, $extraction['id'], [['id' => $invented['id'], 'decision' => 'pending']])
            ->assertJsonPath('extraction.rows.2.confirmed_unverified', false);
        $this->decide($user, $extraction['id'], [['id' => $invented['id'], 'decision' => 'accepted']])
            ->assertStatus(422);

        // A corrected price needs no second confirmation: it is marked as corrected.
        $this->decide($user, $extraction['id'], [['id' => $invented['id'], 'decision' => 'accepted', 'price' => '35']])
            ->assertOk()
            ->assertJsonPath('extraction.rows.2.needs_confirmation', false)
            ->assertJsonPath('extraction.rows.2.correction_note', 'Цена исправлена вручную: распознано «999».');
        // Returning to the recognized value removes the correction.
        $this->decide($user, $extraction['id'], [['id' => $invented['id'], 'decision' => 'rejected', 'price' => 999]])
            ->assertJsonPath('extraction.rows.2.correction_note', null);
    }

    public function test_confirmation_requires_rows_units_and_kopeck_precision(): void
    {
        $user = $this->user();
        $this->answers = [$this->answer([
            ['name' => 'Раскрой', 'price' => '140'],
            ['name' => 'Кромка', 'price' => '0,125', 'unit' => 'м.п.'],
        ])];
        $extraction = $this->start($user, [UploadedFile::fake()->image('page.png', 400, 300)])->json('extraction');
        [$noUnit, $precise] = $extraction['rows'];
        $payload = ['organization_name' => 'ИП Цех'];

        $this->confirm($user, $extraction['id'], $payload)->assertStatus(422)->assertJsonPath('code', 'nothing_accepted');
        $this->confirm($user, $extraction['id'], [])->assertStatus(422)->assertJsonValidationErrors('organization_name');

        // Screenshot rows can be accepted together.
        $this->decide($user, $extraction['id'], [
            ['id' => $noUnit['id'], 'decision' => 'accepted'],
            ['id' => $precise['id'], 'decision' => 'accepted'],
        ])->assertOk();
        $this->confirm($user, $extraction['id'], $payload)
            ->assertStatus(422)->assertJsonPath('code', 'unit_required')->assertJsonPath('row_ids', [$noUnit['id']]);
        $this->confirm($user, $extraction['id'], $payload + ['default_unit' => 'м2'])
            ->assertStatus(422)->assertJsonPath('code', 'price_precision')->assertJsonPath('row_ids', [$precise['id']]);
        $this->assertSame(0, PriceImport::query()->where('user_id', $user->id)->count());

        $this->decide($user, $extraction['id'], [['id' => $precise['id'], 'decision' => 'accepted', 'price' => 0.13]])->assertOk();
        $this->confirm($user, $extraction['id'], $payload + ['default_unit' => 'м2'])
            ->assertOk()
            ->assertJsonPath('extraction.rows.0.correction_note', 'Единица «м2» указана вручную.');

        $this->assertSame(['м2', 'м.п.'], PriceImportItem::query()
            ->whereHas('import', fn ($query) => $query->where('user_id', $user->id))->orderBy('id')->pluck('unit')->all());
    }

    public function test_a_linked_row_is_proven_by_the_recognized_files_and_shows_corrections(): void
    {
        $user = $this->user();
        $this->answers = [
            $this->answer([['name' => 'Раскрой', 'price' => '140', 'unit' => 'м²']]),
            $this->answer([['name' => 'Лишнее', 'price' => '5', 'unit' => 'м²']]),
            $this->answer([['name' => 'Фрезеровка', 'price' => '90', 'unit' => 'м²']]),
        ];
        $extraction = $this->start($user, [
            UploadedFile::fake()->image('my private name 1.png', 400, 300),
            UploadedFile::fake()->image('2.png', 400, 300),
            UploadedFile::fake()->image('3.jpg', 400, 300),
        ])->json('extraction');
        [$cutting, $skipped, $milling] = $extraction['rows'];
        $this->decide($user, $extraction['id'], [
            ['id' => $cutting['id'], 'decision' => 'accepted', 'price' => 150],
            ['id' => $skipped['id'], 'decision' => 'rejected'],
            ['id' => $milling['id'], 'decision' => 'accepted'],
        ])->assertOk();
        $importId = $this->confirm($user, $extraction['id'], ['organization_name' => 'ООО Цех', 'visibility' => 'shared'])->json('import.id');

        $items = PriceImportItem::query()->where('import_id', $importId)->orderBy('id')->get();
        $operation = $this->operation($user, 'м²');
        foreach ($items as $item) {
            $this->actingAs($user, 'sanctum')
                ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
                ->assertOk();
        }

        $observations = OperationPriceObservation::query()->where('operation_id', $operation->id)->orderBy('id')->get();
        $this->assertSame('Цена исправлена вручную: распознано «140».', $observations[0]->correction_note);
        $this->assertNull($observations[1]->correction_note);
        $this->assertTrue($observations[0]->is_documented);
        $this->assertSame($observations[0]->evidence_record_id, $observations[1]->evidence_record_id);

        // Only the files that gave an imported price are evidence, named without the upload name.
        $assets = GenericEvidenceAsset::query()->where('evidence_record_id', $observations[0]->evidence_record_id)->orderBy('id')->get();
        $this->assertSame(['Прайс ООО Цех, файл 1.png', 'Прайс ООО Цех, файл 3.jpg'], $assets->pluck('original_filename')->all());
        $this->assertSame(['image/png', 'image/jpeg'], $assets->pluck('mime_type')->all());
        $this->assertSame(['screenshot', 'screenshot'], $assets->pluck('asset_type')->all());
        $sources = DB::table('price_extraction_sources')->where('extraction_id', $extraction['id'])->orderBy('position')->get();
        $this->assertSame([$sources[0]->sha256, $sources[2]->sha256], $assets->pluck('sha256')->all());
        Storage::disk(ObjectStorage::DISK)->assertExists($assets[0]->file_path);

        // The owner opens the screenshot; others see the shared price but not the file.
        $fileUrl = "/api/generic-evidence-assets/{$assets[0]->id}/file";
        $this->actingAs($user, 'sanctum')->get($fileUrl)->assertOk();
        $stranger = $this->user();
        $this->actingAs($stranger, 'sanctum')->get($fileUrl)->assertForbidden();

        $source = [
            'evidence_record_id' => $observations[0]->evidence_record_id,
            'organization_name' => 'ООО Цех', 'source_price' => 150, 'source_unit' => 'м²', 'price' => 150,
            'is_documented' => true, 'correction_note' => $observations[0]->correction_note,
        ];
        $snapshot = ['operations' => [[
            'name' => 'Раскрой', 'quantity' => 1, 'unit' => 'м²', 'cost_per_unit' => 150, 'total_cost' => 150,
            'pricing' => ['mode' => 'policy', 'parts' => [['method' => 'single', 'price' => 150, 'unit' => 'м²', 'used' => [$source]]]],
        ]]];
        $presenter = app(OperationPriceJustificationPresenter::class);
        $own = $presenter->present($snapshot, $user->id)['operations'];
        $foreign = $presenter->present($snapshot, $stranger->id)['operations'];
        $this->assertSame($assets[0]->file_path, $own[0]['parts'][0]['sources'][0]['evidence_assets'][0]['file_path']);
        $this->assertNull($foreign[0]['parts'][0]['sources'][0]['evidence_assets'][0]['file_path']);
        $this->assertNull($presenter->present($snapshot)['operations'][0]['parts'][0]['sources'][0]['evidence_assets'][0]['file_path']);

        $html = view('reports.partials.operation_price_justification', ['operationRows' => $foreign, 'operationExclusions' => []])->render();
        $this->assertStringContainsString('Цена исправлена вручную: распознано «140».', $html);
        $this->assertStringContainsString('Скриншот: Прайс ООО Цех, файл 1.png', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_a_draft_can_be_deleted_with_its_files(): void
    {
        $user = $this->user();
        $extraction = $this->table($user);
        $path = DB::table('price_extraction_sources')->where('extraction_id', $extraction['id'])->value('file_path');

        $this->actingAs($this->user(), 'sanctum')->deleteJson("/api/price-extractions/{$extraction['id']}")->assertNotFound();
        $this->actingAs($user, 'sanctum')->deleteJson("/api/price-extractions/{$extraction['id']}")->assertOk();

        $this->assertNull(PriceExtraction::query()->find($extraction['id']));
        $this->assertSame(0, DB::table('price_extraction_rows')->where('extraction_id', $extraction['id'])->count());
        $file = DB::table('storage_files')->where('path', $path)->sole();
        $this->assertContains($file->status, ['deleting', 'deleted']);
        $this->assertFalse(DB::table('storage_file_links')->where('storage_file_id', $file->id)->exists());
        // What was spent stays in the token ledger.
        $this->assertSame(1, DB::table('ai_token_operations')->where('user_id', $user->id)->where('status', 'charged')->count());
    }

    public function test_review_is_private_and_waits_for_recognition(): void
    {
        $owner = $this->user();
        $extraction = $this->table($owner);
        $rowId = $extraction['rows'][0]['id'];
        $stranger = $this->user();

        $this->decide($stranger, $extraction['id'], [['id' => $rowId, 'decision' => 'accepted']])->assertNotFound();
        $this->confirm($stranger, $extraction['id'], ['organization_name' => 'X'])->assertNotFound();
        $this->actingAs($stranger, 'sanctum')->getJson('/api/price-extractions')->assertOk()->assertJsonPath('extractions', []);

        $other = $this->table($owner);
        $this->decide($owner, $extraction['id'], [['id' => $other['rows'][0]['id'], 'decision' => 'accepted']])
            ->assertStatus(422)->assertJsonPath('code', 'unknown_row');

        $this->decide($owner, $extraction['id'], [['id' => $rowId, 'decision' => 'accepted']])->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson('/api/price-extractions')
            ->assertOk()
            ->assertJsonCount(2, 'extractions')
            ->assertJsonPath('extractions.1.id', $extraction['id'])
            ->assertJsonPath('extractions.1.rows_count', 3)
            ->assertJsonPath('extractions.1.accepted_count', 1)
            ->assertJsonPath('extractions.1.files', ['price.csv']);

        Queue::fake();
        config(['price_extraction.queue_connection' => 'price-extraction']);
        $queued = $this->start($owner, [$this->csv(['Раскрой;10'])])->json('extraction.id');
        $this->confirm($owner, $queued, ['organization_name' => 'X'])->assertStatus(409)->assertJsonPath('code', 'still_processing');
        DB::table('price_extraction_parts')->where('extraction_id', $queued)->update(['status' => 'processing', 'started_at' => now()]);
        $this->actingAs($owner, 'sanctum')->deleteJson("/api/price-extractions/{$queued}")->assertStatus(409);
    }

    public function test_an_ods_price_list_is_accepted_by_the_ordinary_import(): void
    {
        $this->actingAs($this->user(), 'sanctum')->post('/api/price-imports', [
            'organization_name' => 'ООО Цех',
            'file' => new UploadedFile($this->officeOds([['Услуга', 'Цена', 'Ед.'], ['Раскрой', 140, 'м²']]), 'price.ods', null, null, true),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('import.items.0.name', 'Раскрой');
    }

    /** An ODS laid out as office suites write it: an uncompressed "mimetype" entry first. */
    private function officeOds(array $rows): string
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $generated = tempnam(sys_get_temp_dir(), 'ods');
        (new \PhpOffice\PhpSpreadsheet\Writer\Ods($spreadsheet))->save($generated);

        $path = $generated . '.ods';
        $target = new \ZipArchive();
        $target->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $target->addFromString('mimetype', 'application/vnd.oasis.opendocument.spreadsheet');
        $target->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $source = new \ZipArchive();
        $source->open($generated);
        for ($i = 0; $i < $source->numFiles; $i++) {
            $name = $source->getNameIndex($i);
            if ($name !== 'mimetype') {
                $target->addFromString($name, $source->getFromIndex($i));
            }
        }
        $source->close();
        $target->close();

        return $path;
    }

    /** One table with a confirmed, a second confirmed and an invented price. */
    private function table(User $user): array
    {
        $this->answers = [$this->answer([
            ['name' => 'Раскрой ЛДСП', 'price' => '140,00', 'unit' => 'м2', 'line' => 2],
            ['name' => 'Присадка', 'price' => '12,5', 'unit' => 'шт.', 'line' => 3],
            ['name' => 'Выдуманная услуга', 'price' => '999', 'unit' => 'шт.', 'line' => 3],
        ])];

        return $this->start($user, [$this->csv([
            'Наименование;Ед.;Цена',
            'Раскрой ЛДСП;м2;140,00',
            'Присадка;шт.;12,5',
        ])])->assertStatus(202)->json('extraction');
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $code = 'pr_' . Str::lower(Str::random(10));
        $plan = BillingPlan::query()->create(['code' => $code, 'name' => $code, 'is_active' => true, 'metadata_json' => ['limits' => [
            BillingCodes::CAP_STORAGE_BYTES => 50 * 1024 * 1024,
            BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => 1_000_000,
        ]]]);
        DB::table('billing_subscriptions')->insert([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'plan_code' => $code, 'status' => 'active',
            'source' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function operation(User $user, string $unit): Operation
    {
        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => 'Операция ' . Str::random(8),
                'category' => 'other',
                'operation_kind' => Operation::KIND_OTHER,
                'unit' => $unit,
            ])
            ->assertCreated()
            ->json('id');

        return Operation::query()->findOrFail($id);
    }

    /** @param list<UploadedFile> $files */
    private function start(User $user, array $files): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->post('/api/price-extractions', ['files' => $files], ['Accept' => 'application/json']);
    }

    private function decide(User $user, int $id, array $rows): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->patchJson("/api/price-extractions/{$id}/rows", ['rows' => $rows]);
    }

    private function confirm(User $user, int $id, array $data): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson("/api/price-extractions/{$id}/confirm", $data);
    }

    private function csv(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('price.csv', implode("\n", $lines) . "\n");
    }

    private function answer(array $rows)
    {
        return Http::response([
            'choices' => [['message' => ['content' => json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
        ]);
    }

    private function priceRecords(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->count(),
            ['price_imports', 'price_import_items', 'operation_price_observations', 'evidence_records', 'generic_evidence_assets'],
        );
    }
}
