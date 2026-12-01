<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ParserFreezeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_parser_routes_are_closed_while_frozen(): void
    {
        $this->assertFalse(config('parser.enabled'));
        $before = Material::query()->count();

        $payload = [
            'name' => 'Подмена цены',
            'article' => 'FROZEN-' . uniqid(),
            'type' => 'plate',
            'unit' => 'м²',
            'price_per_unit' => 1,
            'source_url' => 'https://example.test/material',
        ];

        $this->postJson('/api/parser/materials', $payload)->assertNotFound();
        $this->postJson('/api/parser/materials/batch', ['materials' => [$payload]])->assertNotFound();
        $this->getJson('/api/parser/materials/any-article')->assertNotFound();
        $this->postJson('/api/internal/parser/callback', [])->assertNotFound();
        $this->postJson('/api/parser/urls/claim', [])->assertNotFound();
        $this->postJson('/api/parsing/save-urls', [])->assertNotFound();

        // The owner of the service console does not get the parser screens either.
        $owner = (new User())->forceFill(['id' => 1, 'role' => 'user']);
        $this->actingAs($owner, 'sanctum')->getJson('/api/parsing/settings')->assertNotFound();
        $this->actingAs($owner, 'sanctum')->postJson('/api/parsing/sessions', [])->assertNotFound();

        $this->assertSame($before, Material::query()->count());
    }

    public function test_enabled_parser_routes_work_as_before(): void
    {
        config(['parser.enabled' => true]);

        $this->postJson('/api/parser/materials/batch', [])->assertStatus(422);
    }
}
