<?php

namespace Tests\Feature;

use App\Models\EvidenceRecord;
use App\Models\Material;
use App\Models\MaterialPriceHistory;
use App\Models\Project;
use App\Models\RevisionPublication;
use App\Models\User;
use App\Services\GenericChromeCaptureService;
use App\Services\MaterialConfirmationService;
use App\Services\SnapshotService;
use App\Services\Storage\ObjectStorage;
use App\Services\TrustScoreService;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\BillingPlanSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateMaterialPriceObservationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_author_sees_and_pins_a_private_observation_without_changing_catalog_or_other_project(): void
    {
        $owner = User::factory()->create();
        $expert = User::factory()->create();
        $material = $this->plate($owner);
        $shared = $this->history($material);
        config()->set('smeta.pricing.project_pins_enabled', true);
        $ownerProject = $this->projectUsing($owner, $material);
        $expertProject = $this->projectUsing($expert, $material);
        $before = $material->fresh()->getRawOriginal();
        $url = "/api/materials/{$material->id}/price-observations";
        $payload = ['price_per_unit' => 1950, 'source_unit' => 'лист', 'source_url' => 'https://expert.test/price', 'source_type' => 'web'];

        $this->actingAs($expert, 'sanctum');
        $privateId = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('visibility', 'private')
            ->assertJsonPath('observed_by_user_id', $expert->id)
            ->assertJsonPath('is_verified', false)->json('id');
        $this->postJson($url, $payload + ['screenshot_path' => 'smeta/screenshots/other.png'])->assertUnprocessable();
        $this->assertSame($before, $material->fresh()->getRawOriginal());
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'observations');
        $this->getJson("/api/materials/{$material->id}/history")->assertOk()->assertJsonCount(2);
        $this->getJson("/api/materials/catalog/{$material->id}")->assertOk()
            ->assertJsonPath('material.latest_price.price_per_unit', '1000.00')
            ->assertJsonPath('material.observation_count', 2);

        $expertPriceUrl = "/api/projects/{$expertProject->id}/material-prices/plate/{$material->id}";
        $this->getJson($expertPriceUrl . '/sources')->assertOk()
            ->assertJsonFragment(['source_id' => $privateId, 'observation_visibility' => 'private']);
        $this->putJson($expertPriceUrl, ['source_kind' => 'observation', 'source_id' => $privateId])->assertOk()
            ->assertJsonPath('data.observation_visibility', 'private');
        $this->getJson("/api/smeta/report/{$expertProject->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 1950);

        $this->actingAs($owner, 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'observations')
            ->assertJsonPath('observations.0.id', $shared->id)->assertJsonPath('observations.0.visibility', 'shared');
        $this->getJson("/api/materials/{$material->id}/history")->assertOk()->assertJsonCount(1);
        $this->getJson("/api/materials/catalog/{$material->id}")->assertOk()->assertJsonPath('material.observation_count', 1);
        $ownerPriceUrl = "/api/projects/{$ownerProject->id}/material-prices/plate/{$material->id}";
        $this->getJson($ownerPriceUrl . '/sources')->assertOk()->assertJsonMissing(['source_id' => $privateId]);
        $this->putJson($ownerPriceUrl, ['source_kind' => 'observation', 'source_id' => $privateId])->assertNotFound();
        $this->getJson("/api/smeta/report/{$ownerProject->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 2000);
        $this->getJson("/api/material-price-histories/{$privateId}/screenshot")->assertNotFound();
    }

    public function test_chrome_captures_keep_foreign_public_material_unchanged_and_private_proof_separate(): void
    {
        $this->seed(BillingPlanSeeder::class);
        Storage::fake(ObjectStorage::DISK);
        $owner = User::factory()->create();
        $expert = User::factory()->create();
        $material = $this->plate($owner);
        $this->history($material);
        $trust = app(TrustScoreService::class)->recalculate($material->fresh())->trust_score;
        $before = $material->fresh()->getRawOriginal();
        $payload = ['url' => $material->source_url, 'extracted' => [
            'title' => 'ЛДСП 2800x2070x16', 'price' => '1950 рублей', 'article' => $material->article,
            'length' => '2800', 'width' => '2070', 'thickness' => '16',
        ]];
        config()->set('smeta.evidence.generic_chrome_enabled', true);
        $this->actingAs($expert, 'sanctum');

        $this->postJson('/api/chrome/extract', $payload)->assertOk()
            ->assertJsonPath('material.id', $material->id)->assertJsonPath('observation.visibility', 'private');
        $sharedEvidence = app(GenericChromeCaptureService::class)->captureObservation([
            'source_url' => $material->source_url, 'cost_component' => 'plate', 'observed_price' => 1950, 'currency' => 'RUB',
        ], $expert->id)['record'];
        $response = $this->post('/api/chrome/extract-with-evidence', $payload + [
            'screenshot_file' => UploadedFile::fake()->image('private-price-proof.png'),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('material.id', $material->id)->assertJsonPath('material_status', 'private_observation')
            ->assertJsonPath('observation.visibility', 'private')->assertJsonPath('observation.observed_by_user_id', $expert->id)
            ->assertJsonPath('screenshot_status', 'captured');
        $record = EvidenceRecord::findOrFail($response->json('evidence.record_id'));
        $this->assertNotSame($sharedEvidence->id, $record->id);
        $this->assertTrue($record->isPrivateMaterialObservation());
        $this->assertSame($record->id, MaterialPriceHistory::findOrFail($response->json('observation.id'))->evidence_record_id);
        $this->assertSame($before, $material->fresh()->getRawOriginal());
        $this->assertSame($trust, app(TrustScoreService::class)->recalculate($material->fresh())->trust_score);

        $asset = $record->assets()->where('asset_type', 'screenshot')->firstOrFail();
        $screenshotUrl = '/api/material-price-histories/' . $response->json('observation.id') . '/screenshot';
        $confirmation = app(MaterialConfirmationService::class);
        $this->assertNull($confirmation->getFreshRecord($material->source_url, 'plate', userId: $owner->id));
        $this->assertSame($record->id, $confirmation->getFreshRecord($material->source_url, 'plate', userId: $expert->id)?->id);
        $this->get("/api/generic-evidence-assets/{$asset->id}/file")->assertOk();
        $this->get($screenshotUrl)->assertOk();
        $this->actingAs($owner, 'sanctum')->get("/api/generic-evidence-assets/{$asset->id}/file")->assertNotFound();
        $this->get($screenshotUrl)->assertNotFound();
    }

    public function test_chrome_never_returns_or_updates_a_foreign_hidden_candidate(): void
    {
        $owner = User::factory()->create();
        $external = User::factory()->create();
        $material = $this->plate($owner, Material::VISIBILITY_PRIVATE);
        $result = $this->actingAs($external, 'sanctum')->postJson('/api/chrome/extract', [
            'url' => $material->source_url,
            'extracted' => ['title' => 'ЛДСП 2800x2070x16', 'price' => '1950 руб.', 'article' => $material->article],
        ])->assertOk()->assertJsonPath('is_new', true)->assertJsonPath('material.user_id', $external->id);

        $this->assertNotSame($material->id, $result->json('material.id'));
        $this->assertDatabaseHas('materials', ['id' => $material->id, 'price_per_unit' => 1000]);
        $this->assertDatabaseMissing('material_price_histories', ['material_id' => $material->id]);
    }

    public function test_public_pdf_receives_the_applied_price_without_the_private_basis(): void
    {
        config()->set('smeta.pricing.project_pins_enabled', true);
        $expert = User::factory()->create();
        $material = $this->plate(User::factory()->create());
        $project = $this->projectUsing($expert, $material);

        $this->actingAs($expert, 'sanctum');
        $id = $this->postJson("/api/materials/{$material->id}/price-observations", [
            'price_per_unit' => 1850, 'source_unit' => 'лист', 'source_url' => 'https://expert.test/private-basis',
        ])->assertCreated()->json('id');
        $this->putJson("/api/projects/{$project->id}/material-prices/plate/{$material->id}", [
            'source_kind' => 'observation', 'source_id' => $id,
        ])->assertOk();

        $revision = app(SnapshotService::class)->createSnapshot($project->fresh(), $expert->id);
        $publication = RevisionPublication::create([
            'project_revision_id' => $revision->id, 'public_id' => Str::lower(Str::random(12)),
            'is_active' => true, 'access_level' => 'public_readonly',
        ]);
        Pdf::shouldReceive('setPaper', 'setOption')->andReturnSelf();
        Pdf::shouldReceive('download')->once()->andReturn(response('PDF'));
        Pdf::shouldReceive('loadView')->once()->withArgs(function (string $view, array $payload): bool {
            $plate = $payload['report']['plates'][0];
            $this->assertSame(1850, $plate['price_per_sheet']);
            $this->assertArrayNotHasKey('price_pin', $plate);
            $this->assertArrayNotHasKey('source_url', $plate);

            return $view === 'reports.smeta';
        })->andReturnSelf();

        $this->get("/v/{$publication->public_id}/pdf")->assertOk();
        $this->assertStringContainsString('expert.test/private-basis', $revision->fresh()->getRawOriginal('snapshot_json'));
    }

    public function test_public_pdf_hides_the_entire_aggregate_sample_when_it_contains_a_private_observation(): void
    {
        config()->set('smeta.pricing.project_pins_enabled', true);
        $owner = User::factory()->create();
        $expert = User::factory()->create();
        $material = $this->plate($owner);
        $shared = $this->history($material);
        $shared->update([
            'observed_by_user_id' => $owner->id,
            'observed_at' => now(),
            'source_price' => 1100,
            'source_unit' => 'м²',
        ]);
        $project = $this->projectUsing($expert, $material);
        $this->actingAs($expert, 'sanctum');
        $this->deleteJson("/api/projects/{$project->id}/material-prices/plate/{$material->id}")->assertNoContent();
        $project->update(['price_policy' => [
            'sources' => ['own_observations', 'shared_observations'],
            'max_observation_age_days' => 90,
            'region_strict' => false,
            'aggregation' => 'mean',
            'min_sources' => 2,
        ]]);

        $this->actingAs($expert, 'sanctum');
        $privateId = $this->postJson("/api/materials/{$material->id}/price-observations", [
            'price_per_unit' => 1850,
            'source_unit' => 'м²',
            'source_url' => 'https://expert.test/private-aggregate-basis',
        ])->assertCreated()->json('id');
        $this->putJson("/api/projects/{$project->id}/material-prices/plate/{$material->id}", [
            'source_kind' => 'aggregation',
        ])->assertOk()->assertJsonPath('data.sample_json.source_count', 2);

        $revision = app(SnapshotService::class)->createSnapshot($project->fresh(), $expert->id);
        $publication = RevisionPublication::create([
            'project_revision_id' => $revision->id, 'public_id' => Str::lower(Str::random(12)),
            'is_active' => true, 'access_level' => 'public_readonly',
        ]);
        Pdf::shouldReceive('setPaper', 'setOption')->andReturnSelf();
        Pdf::shouldReceive('download')->once()->andReturn(response('PDF'));
        Pdf::shouldReceive('loadView')->once()->withArgs(function (string $view, array $payload): bool {
            $plate = $payload['report']['plates'][0];
            $pin = $plate['price_pin'];
            $this->assertSame('mean', $pin['method']);
            $this->assertNull($pin['sample_json']);
            $this->assertSame('Основание скрыто', $pin['source_label']);
            $this->assertStringNotContainsString('private-aggregate-basis', json_encode($pin, JSON_UNESCAPED_SLASHES));

            return $view === 'reports.smeta';
        })->andReturnSelf();

        $this->get("/v/{$publication->public_id}/pdf")->assertOk();
        $this->assertStringContainsString('private-aggregate-basis', $revision->fresh()->getRawOriginal('snapshot_json'));
        $this->assertDatabaseHas('material_price_histories', ['id' => $privateId, 'visibility' => 'private']);
    }

    private function plate(User $owner, string $visibility = Material::VISIBILITY_PUBLIC): Material
    {
        return Material::create([
            'user_id' => $owner->id, 'origin' => 'user', 'name' => 'ЛДСП тест', 'article' => fake()->uuid(),
            'type' => 'plate', 'unit' => 'м²', 'price_per_unit' => 1000, 'source_url' => 'https://supplier.test/' . fake()->uuid(),
            'width_mm' => 1000, 'length_mm' => 2000, 'version' => 1, 'visibility' => $visibility,
        ]);
    }

    private function history(Material $material): MaterialPriceHistory
    {
        return MaterialPriceHistory::create([
            'material_id' => $material->id, 'version' => 1, 'price_per_unit' => 1000,
            'valid_from' => now()->toDateString(), 'observed_at' => now()->subMinute(), 'source_url' => $material->source_url,
        ]);
    }

    private function projectUsing(User $owner, Material $material): Project
    {
        $project = Project::create([
            'user_id' => $owner->id, 'number' => 'B4-' . fake()->uuid(), 'expert_name' => 'Expert', 'address' => 'Test',
        ]);
        $project->positions()->create([
            'material_id' => $material->id, 'kind' => 'panel', 'quantity' => 1, 'width' => 500, 'length' => 1000,
        ]);

        return $project;
    }
}
