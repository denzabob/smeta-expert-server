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
use App\Services\PriceExtraction\PriceExtractionException;
use App\Services\PriceExtraction\PriceExtractionPageService;
use App\Services\PriceExtraction\PriceExtractionVerifier;
use App\Services\PriceExtraction\PricePageCapture;
use App\Services\Storage\ObjectStorage;
use App\Support\Url\PublicUrlGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A web page as the source of recognized prices. The browser is replaced by a fake. */
class PriceExtractionPageTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<mixed> answers the fake model gives, one per call */
    private array $answers = [];

    /** @var list<array{prompt:string, stored:int}> what the model was sent, and the sources stored by then */
    private array $calls = [];

    private object $browser;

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
            '*/chat/completions' => function ($request) {
                $this->calls[] = [
                    'prompt' => json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'stored' => DB::table('price_extraction_sources')->count(),
                ];

                return array_shift($this->answers) ?? Http::response([], 500);
            },
            '*' => Http::response(['data' => []]),
        ]);

        $this->app->bind(PublicUrlGuard::class, fn () => new PublicUrlGuard(fn (string $host) => match (true) {
            str_ends_with($host, '.invalid') => [],
            $host === 'internal.example.com' => ['10.0.0.1'],
            default => ['93.184.216.34'],
        }));

        $this->browser = new class extends PricePageCapture
        {
            public array $opened = [];

            public ?string $error = null;

            public array $lines = [
                ['screen' => 1, 'cells' => ['Услуга', 'Ед.', 'Цена']],
                ['screen' => 1, 'cells' => ['Раскрой ЛДСП 16 мм', 'м²', '140']],
                ['screen' => 2, 'cells' => ['Фрезеровка паза']],
                ['screen' => 2, 'cells' => ['90 ₽ / м.п.']],
            ];

            public function capture(string $url, string $directory): array
            {
                $this->opened[] = $url;
                if ($this->error !== null) {
                    throw new PriceExtractionException($this->error, 'x');
                }

                $screens = [];
                foreach ([1, 2] as $number) {
                    $image = imagecreatetruecolor(40, 20 * $number);
                    imagejpeg($image, $screens[] = $directory . "/screen-{$number}.jpg");
                }

                return [
                    'final_url' => 'https://shop.example.com/price/final',
                    'title' => 'Прайс цеха',
                    'captured_at' => '2026-03-05T09:30:00+00:00',
                    'truncated' => true,
                    'screens' => $screens,
                    'lines' => $this->lines,
                ];
            }
        };
        $this->app->instance(PricePageCapture::class, $this->browser);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_the_page_is_stored_first_and_its_prices_are_checked_against_its_text(): void
    {
        $user = $this->user();
        $this->answers = [$this->answer([
            ['name' => 'Раскрой ЛДСП', 'price' => '140', 'unit' => 'м²', 'line' => 2],
            ['name' => 'Фрезеровка паза', 'price' => '90', 'unit' => 'м.п.', 'line' => 4],
            ['name' => 'Раскрой ЛДСП', 'price' => '16', 'unit' => 'м²', 'line' => 2],
            ['name' => 'Выдуманная услуга', 'price' => '999', 'unit' => 'шт.', 'line' => 4],
        ])];

        $extraction = $this->open($user, 'shop.example.com/price')->assertStatus(202)->json('extraction');

        $this->assertSame(['https://shop.example.com/price'], $this->browser->opened);
        $this->assertSame(['url', 'completed', null], [$extraction['source_kind'], $extraction['status'], $extraction['error_code']]);
        $this->assertSame('https://shop.example.com/price/final', $extraction['page']['final_url']);
        $this->assertTrue($extraction['page']['truncated']);
        $this->assertSame(
            ['Снимок страницы, экран 1.jpg', 'Снимок страницы, экран 2.jpg', 'Текст страницы.txt'],
            array_column($extraction['sources'], 'name'),
        );
        // All three sources existed when the model was called, and it got the numbered text.
        $this->assertCount(1, $this->calls);
        $this->assertSame(3, $this->calls[0]['stored']);
        $this->assertStringContainsString('Видимый текст веб-страницы', $this->calls[0]['prompt']);
        $this->assertStringContainsString('4 | 90 ₽ / м.п.', $this->calls[0]['prompt']);

        // The thickness "16" is in the line, but its price is the cell "140".
        $this->assertSame(['confirmed', 'confirmed', 'mismatch', 'not_found'], array_column($extraction['rows'], 'verification'));
        $this->assertSame('Фрезеровка паза / 90 ₽ / м.п.', $extraction['rows'][1]['source_excerpt']);
        // Every row points to the screenshot that shows its line.
        $screens = array_column($extraction['sources'], 'id');
        $this->assertSame([$screens[0], $screens[1], $screens[0], $screens[1]], array_column($extraction['rows'], 'source_id'));

        $text = Storage::disk(ObjectStorage::DISK)->get(
            DB::table('price_extraction_sources')->where('id', $screens[2])->value('file_path'),
        );
        $this->assertStringContainsString("--- Экран 2 ---\n3 | Фрезеровка паза", $text);
        $this->actingAs($user, 'sanctum')->getJson('/api/price-extractions')
            ->assertJsonPath('extractions.0.files', ['https://shop.example.com/price/final']);
        $this->actingAs($this->user(), 'sanctum')->get($extraction['sources'][0]['url'])->assertNotFound();
    }

    public function test_the_snapshot_proves_the_price_for_everyone_who_sees_it(): void
    {
        $user = $this->user();
        $this->answers = [$this->answer([['name' => 'Фрезеровка паза', 'price' => '90', 'unit' => 'м²', 'line' => 4]])];
        $extraction = $this->open($user, 'https://shop.example.com/price')->json('extraction');
        $this->actingAs($user, 'sanctum')->patchJson("/api/price-extractions/{$extraction['id']}/rows", [
            'rows' => [['id' => $extraction['rows'][0]['id'], 'decision' => 'accepted']],
        ])->assertOk();

        $importId = $this->actingAs($user, 'sanctum')->postJson("/api/price-extractions/{$extraction['id']}/confirm", [
            'organization_name' => 'ООО Цех', 'visibility' => 'shared', 'source_url' => 'https://other.example.com/',
        ])->assertOk()->json('import.id');

        $import = PriceImport::query()->findOrFail($importId);
        // The address and the date are those of the captured page.
        $this->assertSame('https://shop.example.com/price/final', $import->source_url);
        $this->assertSame('2026-03-05', $import->price_date->toDateString());

        $operation = Operation::query()->findOrFail($this->actingAs($user, 'sanctum')->postJson('/api/operations', [
            'name' => 'Операция ' . Str::random(8), 'category' => 'other', 'operation_kind' => Operation::KIND_OTHER, 'unit' => 'м²',
        ])->assertCreated()->json('id'));
        $item = PriceImportItem::query()->where('import_id', $importId)->sole();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/price-import-items/{$item->id}/bind", ['operation_id' => $operation->id])
            ->assertOk();

        $observation = OperationPriceObservation::query()->where('operation_id', $operation->id)->sole();
        $this->assertTrue($observation->is_documented);
        $record = DB::table('evidence_records')->where('id', $observation->evidence_record_id)->sole();
        $this->assertSame(['supplier_website', 'auto_scrape'], [$record->source_type, $record->capture_method]);
        $this->assertSame('https://shop.example.com/price', json_decode($record->metadata_json, true)['page_requested_url']);

        // The screen with the imported price and the page text; the other screen proves nothing.
        $assets = GenericEvidenceAsset::query()->where('evidence_record_id', $record->id)->orderBy('id')->get();
        $this->assertSame(['Прайс ООО Цех, экран 2.jpg', 'Прайс ООО Цех, текст страницы.txt'], $assets->pluck('original_filename')->all());
        $this->assertFalse((bool) ($assets[0]->metadata_json['price_import_file'] ?? false));

        $stranger = $this->user();
        $this->actingAs($stranger, 'sanctum')->get("/api/generic-evidence-assets/{$assets[0]->id}/file")->assertOk();
        $snapshot = ['operations' => [[
            'name' => 'Фрезеровка', 'quantity' => 1, 'unit' => 'м²', 'cost_per_unit' => 90, 'total_cost' => 90,
            'pricing' => ['mode' => 'policy', 'parts' => [['method' => 'single', 'price' => 90, 'unit' => 'м²', 'used' => [[
                'evidence_record_id' => $record->id, 'organization_name' => 'ООО Цех', 'source_price' => 90,
                'source_unit' => 'м²', 'price' => 90, 'is_documented' => true,
            ]]]]],
        ]]];
        $foreign = app(OperationPriceJustificationPresenter::class)->present($snapshot, $stranger->id)['operations'];
        $this->assertSame($assets[0]->file_path, $foreign[0]['parts'][0]['sources'][0]['evidence_assets'][0]['file_path']);
    }

    public function test_forbidden_and_unknown_addresses_are_refused_without_opening_anything(): void
    {
        $user = $this->user();

        foreach ([
            'http://127.0.0.1/admin', 'http://[::1]/', 'http://db/', 'file:///etc/passwd', 'ftp://example.com/x',
            'https://shop.example.com:8443/', 'https://user:secret@shop.example.com/', 'https://internal.example.com/',
        ] as $url) {
            $this->open($user, $url)->assertStatus(422)->assertJsonPath('code', 'url_not_allowed');
        }
        $this->open($user, 'https://nowhere.invalid/')->assertStatus(422)->assertJsonPath('code', 'page_unreachable');
        $this->actingAs($user, 'sanctum')->postJson('/api/price-extractions', [])
            ->assertStatus(422)->assertJsonValidationErrors(['files', 'url']);

        $this->assertSame([], $this->browser->opened);
        $this->assertSame(0, PriceExtraction::query()->where('user_id', $user->id)->count());
    }

    public function test_a_failed_capture_costs_nothing_and_says_why(): void
    {
        $user = $this->user();
        $this->browser->error = 'blocked_by_site';

        $extraction = $this->open($user, 'https://shop.example.com/price')->assertStatus(202)->json('extraction');

        $this->assertSame(['failed', 'blocked_by_site'], [$extraction['status'], $extraction['error_code']]);
        $this->assertStringContainsString('скриншот', $extraction['error_message']);
        $this->assertSame([[], [], []], [$extraction['sources'], $extraction['parts'], $this->calls]);
        $this->assertSame(0, DB::table('ai_token_operations')->where('user_id', $user->id)->count());
        $this->actingAs($user, 'sanctum')->deleteJson("/api/price-extractions/{$extraction['id']}")->assertOk();
    }

    public function test_the_snapshot_is_kept_when_the_text_does_not_fit_into_the_token_limit(): void
    {
        // Enough to start (a small answer), not enough for the text of this page.
        $user = $this->user(8150);

        $extraction = $this->open($user, 'https://shop.example.com/price')->assertStatus(202)->json('extraction');

        $this->assertSame(['failed', 'ai_tokens_exceeded'], [$extraction['status'], $extraction['error_code']]);
        $this->assertCount(3, $extraction['sources']);
        $this->assertSame([[], []], [$extraction['parts'], $this->calls]);

        $this->open($this->user(100), 'https://shop.example.com/price')
            ->assertStatus(402)->assertJsonPath('code', 'ai_tokens_exceeded');
        $this->assertCount(1, $this->browser->opened);
    }

    public function test_waiting_pages_are_limited_and_a_lost_capture_is_closed(): void
    {
        Queue::fake();
        config(['price_extraction.queue_connection' => 'price-extraction']);
        $user = $this->user();

        $first = $this->open($user, 'https://shop.example.com/1')->assertStatus(202)->json('extraction');
        $second = $this->open($user, 'https://shop.example.com/2')->assertStatus(202)->json('extraction.id');
        $this->open($user, 'https://shop.example.com/3')->assertStatus(429)->assertJsonPath('code', 'too_many_pages');
        $this->assertSame(['queued', 0], [$first['status'], $first['progress']['total']]);
        $this->actingAs($user, 'sanctum')->postJson("/api/price-extractions/{$first['id']}/confirm", ['organization_name' => 'X'])
            ->assertStatus(409)->assertJsonPath('code', 'still_processing');

        // While the browser works the draft cannot be removed; a waiting one can.
        DB::table('price_extractions')->where('id', $first['id'])->update(['status' => 'processing', 'updated_at' => now()]);
        $this->actingAs($user, 'sanctum')->deleteJson("/api/price-extractions/{$first['id']}")->assertStatus(409);
        $this->actingAs($user, 'sanctum')->deleteJson("/api/price-extractions/{$second}")->assertOk();
        app(PriceExtractionPageService::class)->capture($second);
        $this->assertSame([], $this->browser->opened);

        $this->actingAs($user, 'sanctum')->getJson("/api/price-extractions/{$first['id']}")
            ->assertJsonPath('extraction.status', 'processing');
        DB::table('price_extractions')->where('id', $first['id'])->update(['updated_at' => now()->subHour()]);
        $this->actingAs($user, 'sanctum')->getJson("/api/price-extractions/{$first['id']}")
            ->assertJsonPath('extraction.status', 'failed')
            ->assertJsonPath('extraction.error_code', 'interrupted');
    }

    public function test_a_price_on_a_page_is_confirmed_only_next_to_its_own_name(): void
    {
        $input = ['kind' => 'page', 'context' => [], 'lines' => [
            ['line' => 1, 'cells' => ['Раскрой ЛДСП 16 мм — 140 ₽ за м²']],
            ['line' => 2, 'cells' => ['Фрезеровка паза']],
            ['line' => 3, 'cells' => ['от 1 200 руб.']],
            ['line' => 4, 'cells' => ['Присадка', '12,50', '₽']],
        ]];
        $row = fn (string $name, float $price, int $line) => ['name' => $name, 'price' => $price, 'line' => $line];

        $verified = (new PriceExtractionVerifier())->verify([
            $row('Раскрой ЛДСП', 140, 1),
            $row('Раскрой ЛДСП', 16, 1),          // the thickness is not a price beside "140 ₽"
            $row('Фрезеровка паза', 1200, 3),     // the name stands above its price
            $row('Присадка', 12.5, 4),
            $row('Раскрой ЛДСП', 1200, 3),        // the name belongs to another price
            $row('Фрезеровка паза', 555, 3),
        ], $input);

        $this->assertSame(
            ['confirmed', 'mismatch', 'confirmed', 'confirmed', 'mismatch', 'not_found'],
            array_column($verified, 'verification'),
        );

        // Of a long paragraph only the part around the price is kept as the excerpt.
        $long = str_repeat('текст ', 300) . 'Раскрой ЛДСП 140 ₽ ' . str_repeat('ещё ', 300);
        $excerpt = (new PriceExtractionVerifier())->verify(
            [$row('Раскрой ЛДСП', 140, 1) + ['price_text' => '140']],
            ['kind' => 'page', 'context' => [], 'lines' => [['line' => 1, 'cells' => [$long]]]],
        )[0]['source_excerpt'];
        $this->assertSame(602, mb_strlen($excerpt));
        $this->assertStringContainsString('Раскрой ЛДСП 140 ₽', $excerpt);
    }

    public function test_the_answer_of_the_capture_script_is_checked(): void
    {
        $directory = sys_get_temp_dir() . '/page-read-' . Str::random(8);
        File::makeDirectory($directory);
        file_put_contents($directory . '/screen-1.jpg', 'jpg');
        $ok = ['status' => 'ok', 'final_url' => 'https://shop.example.com/', 'screens' => ['screen-1.jpg'],
            'lines' => [['screen' => 7, 'cells' => ["Раскрой |\n140", '']]], 'captured_at' => '', 'title' => 't'];
        $capture = new PricePageCapture();
        $code = function (array|string $output) use ($capture, $directory): string {
            try {
                $capture->read(is_string($output) ? $output : json_encode($output), $directory);
            } catch (PriceExtractionException $exception) {
                return $exception->errorCode;
            }

            return 'ok';
        };

        try {
            $this->assertSame([['screen' => 1, 'cells' => ['Раскрой / 140']]], $capture->read(json_encode($ok), $directory)['lines']);
            $this->assertSame('capture_failed', $code('not json'));
            $this->assertSame('capture_failed', $code(['status' => 'error', 'error' => 'browser_missing']));
            $this->assertSame('page_timeout', $code(['status' => 'error', 'error' => 'timeout']));
            $this->assertSame('url_not_allowed', $code(['status' => 'error', 'error' => 'url_not_allowed']));
            $this->assertSame('capture_failed', $code(['screens' => ['../screen-1.jpg']] + $ok));
            $this->assertSame('capture_failed', $code(['screens' => ['screen-2.jpg']] + $ok));
            $this->assertSame('capture_failed', $code(['final_url' => 'file:///etc/passwd'] + $ok));
            $this->assertSame('capture_failed', $code(['lines' => []] + $ok));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function user(int $tokens = 1_000_000): User
    {
        $user = User::factory()->create();
        $code = 'pr_' . Str::lower(Str::random(10));
        $plan = BillingPlan::query()->create(['code' => $code, 'name' => $code, 'is_active' => true, 'metadata_json' => ['limits' => [
            BillingCodes::CAP_STORAGE_BYTES => 50 * 1024 * 1024,
            BillingCodes::CAP_AI_TOKENS_MONTHLY_LIMIT => $tokens,
        ]]]);
        DB::table('billing_subscriptions')->insert([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'plan_code' => $code, 'status' => 'active',
            'source' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function open(User $user, string $url): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/price-extractions', ['url' => $url]);
    }

    private function answer(array $rows)
    {
        return Http::response([
            'choices' => [['message' => ['content' => json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
        ]);
    }
}
