<?php

namespace Tests\Unit\Services;

use App\Jobs\ProcessPriceExtractionPart;
use App\Models\AiTokenOperation;
use App\Models\BillingPlan;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionRow;
use App\Models\PriceExtractionSource;
use App\Models\User;
use App\Services\Billing\AiTokens\AiTokenMeter;
use App\Services\Billing\BillingCodes;
use App\Services\LLM\CircuitBreaker;
use App\Services\LLM\Enums\CircuitState;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\PriceExtraction\PriceExtractionProcessor;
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

class PriceExtractionFlowTest extends TestCase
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

        app(LLMSettingsRepository::class)->saveFromAdmin([
            'mode' => 'manual',
            'primary_provider' => 'routerai',
            'providers' => ['routerai' => ['api_key' => 'test-router-key', 'model' => 'openai/gpt-4o', 'base_url' => 'https://routerai.ru/api/v1']],
        ]);
        $this->configureModel();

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

    public function test_a_table_becomes_checked_draft_rows(): void
    {
        $user = $this->user();
        $before = $this->priceRecords();
        $this->answers = [$this->answer([
            ['name' => 'Раскрой ЛДСП', 'price' => '140,00', 'unit' => 'м2', 'line' => 2],
            ['name' => 'Присадка', 'price' => '12,5', 'unit' => 'шт.', 'line' => 4],
            ['name' => 'Выдуманная услуга', 'price' => '999', 'line' => 2],
        ], prompt: 900, completion: 300)];

        $response = $this->start($user, [$this->csv([
            'Наименование;Ед.;Цена',
            'Раскрой ЛДСП;м2;140,00',
            'Присадка;шт.;12,5',
            'Кромление;м.п.;35',
        ])])->assertStatus(202)
            ->assertJsonPath('extraction.status', 'completed')
            ->assertJsonPath('extraction.progress', ['total' => 1, 'done' => 1, 'failed' => 0])
            ->assertJsonPath('extraction.tokens.charged', 1200);

        $rows = $response->json('extraction.rows');
        $this->assertSame(['confirmed', 'mismatch', 'not_found'], array_column($rows, 'verification'));
        $this->assertEquals(140.0, $rows[0]['price']);
        $this->assertSame('140,00', $rows[0]['price_text']);
        $this->assertSame(2, $rows[0]['source_line']);
        $this->assertSame('Раскрой ЛДСП | м2 | 140,00', $rows[0]['source_excerpt']);
        $this->assertSame(1200, $this->used($user));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/completions')
            && $request['model'] === 'vendor/vision'
            && $request['max_tokens'] === 8000
            && str_contains($request['messages'][1]['content'], "ДАННЫЕ:\n1 | Наименование | Ед. | Цена\n2 | Раскрой ЛДСП | м2 | 140,00"));

        // The source is stored, billed to the owner's storage and linked; no price was written.
        $source = PriceExtractionSource::query()->where('extraction_id', $response->json('extraction.id'))->sole();
        Storage::disk(ObjectStorage::DISK)->assertExists($source->file_path);
        $file = DB::table('storage_files')->where('path', $source->file_path)->sole();
        $this->assertSame([$user->id, 'active'], [(int) $file->user_id, $file->status]);
        $this->assertTrue(DB::table('storage_file_links')->where('storage_file_id', $file->id)
            ->where('source_type', 'price_extraction_sources')->where('source_id', $source->id)->exists());
        $this->assertSame(64, strlen($source->sha256));
        $this->assertSame($before, $this->priceRecords());
    }

    public function test_a_long_table_is_processed_in_parts_with_the_headings_repeated(): void
    {
        $lines = ['Наименование;Цена'];
        for ($i = 1; $i <= 200; $i++) {
            $lines[] = "Услуга номер {$i};{$i}";
        }
        $this->answers = [
            $this->answer([['name' => 'Услуга номер 1', 'price' => '1', 'line' => 2]]),
            $this->answer([['name' => 'Услуга номер 100', 'price' => '100', 'line' => 101]]),
            $this->answer([['name' => 'Услуга номер 200', 'price' => '200', 'line' => 201]]),
        ];

        $response = $this->start($this->user(), [$this->csv($lines)])
            ->assertStatus(202)
            ->assertJsonPath('extraction.progress.total', 3)
            ->assertJsonPath('extraction.parts.1.first_line', 81)
            ->assertJsonPath('extraction.parts.2.last_line', 201);

        $this->assertSame(['confirmed', 'confirmed', 'confirmed'], array_column($response->json('extraction.rows'), 'verification'));
        $texts = $this->modelCalls()->map(fn ($request) => $request['messages'][1]['content'])->values();
        $this->assertStringNotContainsString('КОНТЕКСТ', $texts[0]);
        $this->assertStringContainsString("КОНТЕКСТ (только чтобы понять колонки, из этих строк ничего не извлекай):\n1 | Наименование | Цена", $texts[1]);
        $this->assertStringContainsString('81 | Услуга номер 80 | 80', $texts[1]);
    }

    public function test_screenshots_are_read_one_by_one_and_large_ones_are_shrunk(): void
    {
        $this->answers = [
            $this->answer([['name' => 'Раскрой', 'price' => '150 ₽', 'unit' => 'м2', 'line' => 3]]),
            $this->answer([['name' => 'Фрезеровка', 'price' => 90]]),
        ];

        $response = $this->start($this->user(), [
            UploadedFile::fake()->image('page-1.png', 3000, 2000),
            UploadedFile::fake()->image('page-2.jpg', 800, 600),
        ])->assertStatus(202)->assertJsonPath('extraction.status', 'completed')->assertJsonPath('extraction.source_kind', 'images');

        $rows = $response->json('extraction.rows');
        $this->assertSame(['unverifiable', 'unverifiable'], array_column($rows, 'verification'));
        $this->assertNull($rows[0]['source_line']);
        $this->assertNotSame($rows[0]['source_id'], $rows[1]['source_id']);
        $this->assertCount(2, $response->json('extraction.sources'));

        $url = $this->modelCalls()->first()['messages'][1]['content'][1]['image_url']['url'];
        $size = getimagesizefromstring(base64_decode(substr($url, strpos($url, ',') + 1)));
        $this->assertSame([2048, 1365], [$size[0], $size[1]]);
    }

    public function test_only_the_owner_sees_the_request_and_its_files(): void
    {
        $owner = $this->user();
        $this->answers = [$this->answer([['name' => 'Раскрой', 'price' => '10', 'line' => 1]])];
        $extraction = $this->start($owner, [$this->csv(['Раскрой;10'])])->json('extraction');
        $url = $extraction['sources'][0]['url'];

        $this->actingAs($owner, 'sanctum')->getJson("/api/price-extractions/{$extraction['id']}")->assertOk();
        $this->assertSame("Раскрой;10\n", $this->actingAs($owner, 'sanctum')->get($url)->assertOk()->streamedContent());

        $stranger = $this->user();
        $this->actingAs($stranger, 'sanctum')->getJson("/api/price-extractions/{$extraction['id']}")->assertNotFound();
        $this->actingAs($stranger, 'sanctum')->getJson($url)->assertNotFound();

        // A file of one request is not reachable through another request of the stranger.
        $this->answers = [$this->answer([['name' => 'Другое', 'price' => '5', 'line' => 1]])];
        $own = $this->start($stranger, [$this->csv(['Другое;5'])])->json('extraction.id');
        $sourceId = $extraction['sources'][0]['id'];
        $this->actingAs($stranger, 'sanctum')->getJson("/api/price-extractions/{$own}/sources/{$sourceId}/file")->assertNotFound();
    }

    public function test_nothing_starts_without_an_enabled_model(): void
    {
        $this->configureModel(enabled: false);

        $this->start($this->user(), [$this->csv(['Раскрой;10'])])
            ->assertStatus(503)->assertJsonPath('code', 'not_configured');

        $this->assertNothingStarted();
    }

    public function test_nothing_starts_when_the_whole_request_does_not_fit_the_limit(): void
    {
        $this->start($this->user(tokenLimit: 8000), [$this->csv(['Раскрой;10'])])
            ->assertStatus(402)
            ->assertJsonPath('code', 'ai_tokens_exceeded')
            ->assertJsonPath('balance.available', 8000);

        $this->assertNothingStarted();
    }

    public function test_unsuitable_files_are_refused_before_anything_is_stored(): void
    {
        $user = $this->user();
        $long = array_map(fn (int $i) => "Услуга {$i};{$i}", range(1, 301));

        $this->start($user, [$this->csv($long)])->assertStatus(422)->assertJsonPath('code', 'table_too_large');
        $this->start($user, [UploadedFile::fake()->image('tall.png', 300, 1000)])
            ->assertStatus(422)->assertJsonPath('code', 'image_too_tall');
        $this->start($user, [UploadedFile::fake()->createWithContent('price.pdf', '%PDF-1.4')])
            ->assertStatus(422)->assertJsonPath('code', 'unsupported_files');
        $this->start($user, [$this->csv(['Раскрой;10']), UploadedFile::fake()->image('page.png', 200, 200)])
            ->assertStatus(422)->assertJsonPath('code', 'unsupported_files');
        $this->start($user, [UploadedFile::fake()->createWithContent('fake.png', 'not an image')])
            ->assertStatus(422)->assertJsonPath('code', 'unsupported_image');
        $this->start($user, array_map(fn (int $i) => UploadedFile::fake()->image("{$i}.png", 100, 100), range(1, 6)))
            ->assertStatus(422)->assertJsonValidationErrors('files');

        $this->assertNothingStarted();
    }

    public function test_unusable_answers_fail_with_a_reason_and_are_not_charged(): void
    {
        $cases = [
            'truncated' => $this->answer([['name' => 'Раскрой', 'price' => '10']], finish: 'length'),
            'invalid_response' => $this->raw('Вот цены: раскрой стоит 10 рублей.'),
            'provider_unavailable' => Http::response([], 500),
        ];

        foreach ($cases as $code => $answer) {
            Cache::flush();
            $this->configureModel();
            $user = $this->user();
            // A failing provider is tried twice.
            $this->answers = [$answer, $answer];

            $response = $this->start($user, [$this->csv(['Раскрой;10'])])
                ->assertStatus(202)
                ->assertJsonPath('extraction.status', 'failed')
                ->assertJsonPath('extraction.parts.0.error_code', $code)
                ->assertJsonPath('extraction.rows', []);

            $this->assertNotEmpty($response->json('extraction.parts.0.error_message'), $code);
            $this->assertSame(0, $this->used($user), $code);
            $this->assertSame(0, app(AiTokenMeter::class)->balance($user->id)->reserved, $code);
            $operation = AiTokenOperation::query()->where('user_id', $user->id)->sole();
            $this->assertSame(['released', $code], [$operation->status, $operation->release_reason]);
            if ($code === 'truncated') {
                $this->assertSame(1000, $operation->prompt_tokens);
            }
        }
    }

    public function test_an_answer_without_prices_is_free(): void
    {
        $user = $this->user();
        $this->answers = [$this->answer([])];

        $this->start($user, [UploadedFile::fake()->image('page.png', 400, 300)])
            ->assertStatus(202)
            ->assertJsonPath('extraction.status', 'completed')
            ->assertJsonPath('extraction.parts.0.status', 'empty')
            ->assertJsonPath('extraction.rows', []);

        $this->assertSame(0, $this->used($user));
    }

    public function test_only_successful_parts_are_charged(): void
    {
        $user = $this->user();
        $this->answers = [
            $this->answer([['name' => 'Раскрой', 'price' => '10']], prompt: 700, completion: 100),
            $this->raw('{"rows":[{"name":"Без цены","price":"договорная"}]}'),
        ];

        $this->start($user, $this->twoPages())
            ->assertStatus(202)
            ->assertJsonPath('extraction.status', 'partial')
            ->assertJsonPath('extraction.parts.1.error_code', 'invalid_response')
            ->assertJsonPath('extraction.tokens.charged', 800);

        $this->assertSame(800, $this->used($user));
    }

    public function test_a_part_does_not_run_when_the_tokens_are_gone(): void
    {
        $user = $this->user(tokenLimit: 30000);
        $this->answers = [$this->answer([['name' => 'Раскрой', 'price' => '10']], prompt: 25000, completion: 0)];

        $this->start($user, $this->twoPages())
            ->assertStatus(202)
            ->assertJsonPath('extraction.status', 'partial')
            ->assertJsonPath('extraction.parts.1.error_code', 'ai_tokens_exceeded');

        $this->assertCount(1, $this->modelCalls());
        $this->assertSame(25000, $this->used($user));
    }

    public function test_a_provider_without_usage_is_charged_by_estimate(): void
    {
        $user = $this->user();
        $this->answers = [Http::response(['choices' => [['message' => ['content' => '{"rows":[{"name":"Раскрой","price":"10"}]}']]]])];

        $this->start($user, [UploadedFile::fake()->image('page.png', 400, 300)])->assertStatus(202);

        $part = PriceExtractionPart::query()->whereHas('extraction', fn ($q) => $q->where('user_id', $user->id))->sole();
        $this->assertGreaterThan($part->estimated_input_tokens, $this->used($user));
    }

    public function test_a_repeated_job_does_not_call_the_model_again(): void
    {
        $user = $this->user();
        $this->answers = [$this->answer([['name' => 'Раскрой', 'price' => '10', 'line' => 1]])];
        $id = $this->start($user, [$this->csv(['Раскрой;10'])])->json('extraction.id');
        $part = PriceExtractionPart::query()->where('extraction_id', $id)->sole();

        app(PriceExtractionProcessor::class)->process($part->id);
        (new ProcessPriceExtractionPart($part->id))->failed(null);

        $this->assertCount(1, $this->modelCalls());
        $this->assertSame('done', $part->fresh()->status);
        $this->assertSame(1, PriceExtractionRow::query()->where('extraction_id', $id)->count());
        $this->assertSame(1200, $this->used($user));
    }

    public function test_parts_wait_in_their_own_queue(): void
    {
        config(['price_extraction.queue_connection' => 'price-extraction']);
        Queue::fake();
        $user = $this->user();

        $this->start($user, $this->twoPages())->assertStatus(202)->assertJsonPath('extraction.status', 'queued');

        Queue::assertPushed(ProcessPriceExtractionPart::class, 2);
        Queue::assertPushed(fn (ProcessPriceExtractionPart $job) => $job->connection === 'price-extraction'
            && $job->tries === 1 && $job->timeout === 420);
        $this->assertSame('price-extraction', config('queue.connections.price-extraction.queue'));
        $this->assertGreaterThan(420, config('queue.connections.price-extraction.retry_after'));
        $this->assertSame(0, app(AiTokenMeter::class)->balance($user->id)->reserved);
    }

    public function test_a_part_whose_worker_disappeared_is_closed_and_frees_its_tokens(): void
    {
        Queue::fake();
        $user = $this->user();
        $id = $this->start($user, [$this->csv(['Раскрой;10'])])->json('extraction.id');
        $part = PriceExtractionPart::query()->where('extraction_id', $id)->sole();
        $operation = app(AiTokenMeter::class)->reserve($user->id, 'price_extraction', 5000, 'stuck');
        $part->update(['status' => 'processing', 'started_at' => now(), 'ai_token_operation_id' => $operation->id]);

        $this->actingAs($user, 'sanctum')->getJson("/api/price-extractions/{$id}")
            ->assertJsonPath('extraction.parts.0.status', 'processing');

        $this->travel(16)->minutes();

        $this->actingAs($user, 'sanctum')->getJson("/api/price-extractions/{$id}")
            ->assertOk()
            ->assertJsonPath('extraction.status', 'failed')
            ->assertJsonPath('extraction.parts.0.error_code', 'interrupted');
        $this->assertSame('released', $operation->fresh()->status);
        $this->assertNotNull(PriceExtraction::query()->find($id)->finished_at);
    }

    public function test_recognition_failures_do_not_block_the_provider_for_other_features(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 2; $i++) {
            $this->start($user, [$this->csv(['Раскрой;10'])])->assertJsonPath('extraction.status', 'failed');
        }

        $breaker = app(CircuitBreaker::class);
        $this->assertSame(CircuitState::OPEN, $breaker->getCircuitState('routerai:price_extraction'));
        $this->assertSame(CircuitState::CLOSED, $breaker->getCircuitState('routerai'));
    }

    private function user(?int $tokenLimit = 1_000_000): User
    {
        $user = User::factory()->create();
        $code = 'pe_' . Str::lower(Str::random(10));
        $plan = BillingPlan::query()->create(['code' => $code, 'name' => $code, 'is_active' => true, 'metadata_json' => ['limits' => [
            BillingCodes::CAP_STORAGE_BYTES => 50 * 1024 * 1024,
            BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => $tokenLimit,
        ]]]);
        DB::table('billing_subscriptions')->insert([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'plan_code' => $code, 'status' => 'active',
            'source' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function configureModel(bool $enabled = true): void
    {
        app(LLMSettingsRepository::class)->saveTaskProfile('price_extraction', [
            'provider' => 'routerai', 'model' => 'vendor/vision', 'enabled' => $enabled, 'fallback_policy' => 'none',
        ]);
    }

    /** @param list<UploadedFile> $files */
    private function start(User $user, array $files): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->post('/api/price-extractions', ['files' => $files], ['Accept' => 'application/json']);
    }

    private function csv(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('price.csv', implode("\n", $lines) . "\n");
    }

    private function twoPages(): array
    {
        return [UploadedFile::fake()->image('1.png', 400, 300), UploadedFile::fake()->image('2.png', 400, 300)];
    }

    private function answer(array $rows, int $prompt = 1000, int $completion = 200, string $finish = 'stop')
    {
        return $this->raw(json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE), $prompt, $completion, $finish);
    }

    private function raw(string $content, int $prompt = 1000, int $completion = 200, string $finish = 'stop')
    {
        return Http::response([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
        ]);
    }

    private function modelCalls()
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/chat/completions'))
            ->map(fn (array $pair) => $pair[0]);
    }

    private function used(User $user): int
    {
        return app(AiTokenMeter::class)->balance($user->id)->used;
    }

    private function priceRecords(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->count(),
            ['price_imports', 'price_import_items', 'operation_price_observations', 'evidence_records'],
        );
    }

    private function assertNothingStarted(): void
    {
        $this->assertCount(0, $this->modelCalls());
        $this->assertSame(0, PriceExtraction::query()->count());
        $this->assertSame(0, DB::table('storage_files')->where('path', 'like', '%price-extractions%')->count());
        $this->assertSame([], Storage::disk(ObjectStorage::DISK)->allFiles());
    }
}
