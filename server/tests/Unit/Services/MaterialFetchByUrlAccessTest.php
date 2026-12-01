<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\User;
use App\Support\Url\PublicUrlGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MaterialFetchByUrlAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // example.test does not resolve: treat host names as public in these tests.
        $this->app->instance(PublicUrlGuard::class, new PublicUrlGuard(fn () => ['93.184.216.34']));
    }

    public function test_anonymous_request_is_rejected_without_loading_the_page(): void
    {
        Http::fake();

        $this->postJson('/api/materials/fetch', ['source_url' => 'https://example.test/page'])
            ->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_another_users_private_material_is_not_returned(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $url = 'https://example.test/material-' . uniqid();
        $this->material($owner, $url, Material::VISIBILITY_PRIVATE);
        Http::fake(['*' => Http::response(
            '<html><body><h1>Страница поставщика</h1><p>' . str_repeat('описание ', 60) . '</p></body></html>',
        )]);

        $this->actingAs($stranger, 'sanctum')
            ->postJson('/api/materials/fetch', ['source_url' => $url])
            ->assertOk()
            ->assertJsonMissingPath('material')
            ->assertJsonPath('suggested.name', 'Страница поставщика');
    }

    public function test_own_and_public_materials_are_returned_with_form_fields_only(): void
    {
        $owner = User::factory()->create();
        $reader = User::factory()->create();
        $url = 'https://example.test/material-' . uniqid();
        $public = $this->material($owner, $url, Material::VISIBILITY_PUBLIC);
        $own = $this->material($reader, $url . '?utm=1', Material::VISIBILITY_PRIVATE);
        Http::fake();

        $response = $this->actingAs($reader, 'sanctum')
            ->postJson('/api/materials/fetch', ['source_url' => $url])
            ->assertOk()
            ->assertJsonPath('source', 'database')
            ->assertJsonPath('material.id', $own->id);

        $this->assertSame(
            ['article', 'id', 'is_active', 'last_price_screenshot_path', 'name', 'price_per_unit', 'source_url', 'type', 'unit', 'version'],
            collect($response->json('material'))->keys()->sort()->values()->all(),
        );

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/materials/fetch', ['source_url' => $url])
            ->assertJsonPath('material.id', $public->id);

        Http::assertNothingSent();
    }

    public function test_failed_download_does_not_expose_technical_details(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $message = $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/materials/fetch', ['source_url' => 'https://example.test/broken-' . uniqid()])
            ->assertOk()
            ->assertJsonPath('source', 'fetch_failed')
            ->json('message');

        $this->assertSame('Не удалось загрузить страницу. Проверьте ссылку или заполните данные вручную.', $message);
    }

    public function test_internal_addresses_are_not_loaded(): void
    {
        Http::fake();
        $user = User::factory()->create();

        foreach (['http://127.0.0.1/admin', 'http://web/up', 'http://169.254.169.254/latest'] as $url) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/materials/fetch', ['source_url' => $url])
                ->assertOk()
                ->assertJsonPath('source', 'fetch_failed')
                ->assertJsonPath('suggested.name', null);
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/materials/parse-by-url', ['url' => 'http://127.0.0.1/admin', 'type' => 'plate'])
            ->assertOk()
            ->assertJsonPath('data.name', null);

        Http::assertNothingSent();
    }

    private function material(User $user, string $url, string $visibility): Material
    {
        $material = Material::query()->create([
            'name' => 'ЛДСП ' . uniqid(),
            'article' => 'F-' . uniqid(),
            'type' => Material::TYPE_PLATE,
            'unit' => 'м²',
            'price_per_unit' => 100,
            'user_id' => $user->id,
            'origin' => 'user',
            'source_url' => $url,
        ]);
        $material->forceFill(['visibility' => $visibility])->save();

        return $material;
    }
}
