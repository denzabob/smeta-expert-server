<?php

namespace Tests\Feature;

use App\Jobs\RunRevisionUpdateJob;
use App\Models\Material;
use App\Models\MaterialPrice;
use App\Models\MaterialPriceHistory;
use App\Models\PriceList;
use App\Models\PriceListVersion;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\RevisionRunItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProjectReportReadinessService;
use App\Services\Smeta\MaterialOrderQuantity;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Tests\Feature\PriceIndices\Support\BuildsPublicSeoFixture;
use Tests\TestCase;

class ProjectMaterialPriceTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsPublicSeoFixture;

    public function test_indexed_pin_uses_the_published_monthly_chain_and_freezes_the_result_in_reports(): void
    {
        [, $project, $plate, $edge] = $this->fixture();
        config([
            'smeta.pricing.project_pins_enabled' => true,
            'price_indices.public_url' => 'https://indices.prismcore.ru',
        ]);
        $series = $this->publicSeoFixture();
        $url = 'https://indices.prismcore.ru/' . $series['page']->slug;
        $plate->update(['price_checked_at' => '2025-01-15']);
        $edge->update(['price_checked_at' => '2025-01-15']);
        $project->update(['valuation_date' => '2025-02-20']);
        $this->addPosition($project, $plate, $edge);
        $pinUrl = $this->pricesUrl($project) . "/plate/{$plate->id}";
        $payload = ['source_kind' => 'catalog_reference', 'index_series_url' => $url];

        $this->putJson($pinUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('index_series_url');
        $this->putJson("/api/projects/{$project->id}", [
            'price_policy' => [...Project::defaultMaterialPricePolicy(), 'indexation_enabled' => true],
        ])->assertOk();
        $this->putJson($pinUrl, [...$payload, 'index_series_url' => 'https://example.test/31-02-10-140'])
            ->assertUnprocessable()->assertJsonValidationErrors('index_series_url');

        $this->putJson($pinUrl, $payload)->assertOk()
            ->assertJsonPath('data.method', 'indexed')
            ->assertJsonPath('data.source_price', '1000.0000')
            ->assertJsonPath('data.price_per_calc_unit', '1634.1468')
            ->assertJsonPath('data.indexation.period.start', '2025-01')
            ->assertJsonPath('data.indexation.period.end', '2025-02')
            ->assertJsonPath('data.indexation.coefficient', '1.634146829442')
            ->assertJsonPath('data.indexation.provenance.publication.reference', $series['import']->public_id);
        $this->getJson("$pinUrl/candidates")->assertOk()
            ->assertJsonPath('selected.method', 'indexed');
        $revisionUrl = "/api/projects/{$project->id}/revisions";
        $revision = $this->postJson($revisionUrl)->assertCreated();
        $project->update(['valuation_date' => '2026-02-20']);
        $this->putJson($pinUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('index_series_url');
        $this->getJson($this->pricesUrl($project))->assertOk()->assertJsonFragment([
            'price_per_calc_unit' => '1634.1468', 'method' => 'indexed',
        ]);

        $saved = app(ProjectReportReadinessService::class)->decodeRevisionSnapshot($project->revisions()->firstOrFail());
        $this->assertSame('2025-02-20', $saved['plates'][0]['price_pin']['indexation']['valuation_date']);
        $html = View::make('reports.partials.material_price_pin', ['pin' => $saved['plates'][0]['price_pin']])->render();
        foreach (['2025-01-15', '2025-01; 2025-02', '1.634146829442', '1 634,1468', $url] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        foreach (['pdf', 'price-justification.pdf'] as $file) {
            $this->get("$revisionUrl/{$revision->json('number')}/$file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
    }

    public function test_first_position_pins_plate_and_edge_and_the_revision_preserves_the_applied_prices(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $position = $this->addPosition($project, $plate, $edge);

        $this->getJson($this->pricesUrl($project))->assertOk()->assertJsonCount(2, 'data');
        $plate->update(['price_per_unit' => 2400, 'source_url' => 'https://example.com/changed']);
        $edge->update(['price_per_unit' => 160]);

        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_per_sheet', 2000)
            ->assertJsonPath('plates.0.price_per_m2', 1000)
            ->assertJsonPath('plates.0.source_url', 'https://example.test/material-price')
            ->assertJsonPath('plates.0.price_pin.source_kind', 'catalog_reference')
            ->assertJsonPath('plates.0.price_pin.price_date', '2026-01-02')
            ->assertJsonPath('edges.0.price_per_unit', 30)
            ->assertJsonPath('totals.grand_total', 2090);

        $project->update(['use_area_calc_mode' => true]);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_per_m2', 1000)
            ->assertJsonPath('totals.grand_total', 590);
        $project->update(['use_area_calc_mode' => false]);

        $this->postJson("/api/projects/{$project->id}/revisions")->assertCreated();
        $revision = $project->revisions()->firstOrFail();
        $snapshot = app(ProjectReportReadinessService::class)->decodeRevisionSnapshot($revision);
        $this->assertSame('1.1.0', $revision->calculation_engine_version);
        $this->assertSame(2090, $snapshot['totals']['grand_total']);
        $this->assertSame('catalog_reference', $snapshot['plates'][0]['price_pin']['source_kind']);
        $this->assertTrue($revision->verifySnapshot());

        $this->putJson($this->pricesUrl($project) . "/plate/{$plate->id}", [
            'source_kind' => 'manual', 'price' => 1200, 'note' => 'Экспертная корректировка',
        ])->assertOk();
        $this->putJson("/api/project-positions/{$position}", ['width' => 450])->assertOk();
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 2400);
        $this->assertSame($snapshot, app(ProjectReportReadinessService::class)->decodeRevisionSnapshot($revision->fresh()));
        $pdf = $this->get("/api/projects/{$project->id}/revisions/{$revision->number}/pdf")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_legacy_positions_use_the_catalog_until_pin_current_and_flag_off_restores_legacy_read(): void
    {
        [, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', false);
        $this->addPosition($project, $plate, $edge);
        $this->getJson($this->pricesUrl($project))->assertOk()->assertExactJson(['enabled' => false, 'data' => []]);
        $this->assertDatabaseMissing('project_material_prices', ['project_id' => $project->id]);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonMissingPath('plates.0.price_pin')->assertJsonPath('totals.grand_total', 1090);

        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        $this->getJson($this->pricesUrl($project))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.pricing_issues', ['price_not_pinned']);
        $this->postJson($this->pricesUrl($project) . '/pin-current')->assertOk()->assertJsonCount(2, 'data');

        $url = $this->pricesUrl($project) . "/plate/{$plate->id}";
        $this->putJson($url, ['source_kind' => 'manual', 'price' => 1210])->assertOk();
        $this->postJson($this->pricesUrl($project) . '/pin-current')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 2420);
        $this->deleteJson($url)->assertNoContent();
        $this->addPosition($project, $plate, $edge);
        $this->assertDatabaseMissing('project_material_prices', ['project_id' => $project->id, 'role' => 'plate']);

        $edge->update(['price_per_unit' => 45]);
        config()->set('smeta.pricing.project_pins_enabled', false);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonMissingPath('edges.0.price_pin')->assertJsonPath('edges.0.price_per_unit', 45);
    }

    public function test_observations_and_price_lists_are_limited_to_eligible_sources(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        $observation = $this->observation($plate, 1700);
        $foreignObservation = $this->observation($edge, 1800);
        $eligible = $this->priceListRow($project, $owner, $plate, 'лист');
        $wrongUnit = $this->priceListRow($project, $owner, $plate, 'упак.');
        $foreignList = $this->priceListRow($project, User::factory()->create(), $plate, 'лист');

        $url = $this->pricesUrl($project) . "/plate/{$plate->id}";
        $policy = $project->price_policy;
        $policy['max_observation_age_days'] = 3650;
        $project->update(['price_policy' => $policy]);
        $this->getJson($url . '/sources')->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonFragment(['source_kind' => 'observation', 'source_id' => $observation->id])
            ->assertJsonFragment(['source_kind' => 'price_list_row', 'source_id' => $eligible->id]);
        foreach ([$foreignList, $wrongUnit] as $invalid) {
            if ($invalid === $wrongUnit) {
                $this->putJson($url, ['source_kind' => 'price_list_row', 'source_id' => $invalid->id])
                    ->assertStatus(409)->assertJsonPath('code', 'unit_conversion_missing');
            } else {
                $this->putJson($url, ['source_kind' => 'price_list_row', 'source_id' => $invalid->id])->assertNotFound();
            }
        }
        $this->putJson($url, ['source_kind' => 'observation', 'source_id' => $foreignObservation->id])->assertNotFound();
        $this->putJson($url, ['source_kind' => 'observation', 'source_id' => $observation->id])->assertOk()
            ->assertJsonPath('data.material_price_history_id', $observation->id)
            ->assertJsonPath('data.source_url', 'https://example.test/observation');

        $observation->update(['price_per_unit' => 3300]);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 3400);
        $this->putJson($url, ['source_kind' => 'price_list_row', 'source_id' => $eligible->id])->assertOk()
            ->assertJsonPath('data.material_price_id', $eligible->id);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()->assertJsonPath('plates.0.price_per_sheet', 1900);

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->getJson($this->pricesUrl($project))->assertForbidden();
        $this->putJson($url, ['source_kind' => 'manual', 'price' => 1])->assertForbidden();
    }

    public function test_project_policy_selects_a_linked_price_list_for_initial_pin_and_report(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $priceList = $this->priceListRow($project, $owner, $plate, 'лист');
        $project->update(['price_policy' => [
            'sources' => ['project_price_lists', 'pinned', 'catalog_reference'],
            'max_observation_age_days' => 90,
            'region_strict' => false,
            'aggregation' => 'single',
            'min_sources' => 1,
        ]]);
        $this->addPosition($project, $plate, $edge);

        $pin = ProjectMaterialPrice::where('project_id', $project->id)->where('role', 'plate')->firstOrFail();
        $this->assertSame('price_list_row', $pin->source_kind);
        $this->assertSame($priceList->id, $pin->material_price_id);
        $this->assertStringContainsString('B3 Supplier', $pin->source_details['source_label']);

        $this->getJson($this->pricesUrl($project) . "/plate/{$plate->id}/candidates")
            ->assertOk()->assertJsonPath('selected.source_kind', 'price_list_row')
            ->assertJsonPath('selected.source_id', $priceList->id)
            ->assertJsonPath('selected.selected_by_policy', true);
        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_pin.source_kind', 'price_list_row')
            ->assertJsonPath('plates.0.price_pin.material_price_id', $priceList->id)
            ->assertJsonPath('plates.0.price_pin.target_unit', 'м²')
            ->assertJsonPath('plates.0.price_pin.price_per_calc_unit', '950.0000')
            ->assertJsonPath('plates.0.price_pin.source_label', $pin->source_details['source_label']);
    }

    public function test_unit_conversion_is_persisted_in_the_pin_and_reported_with_its_formula(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        $observation = $this->observation($plate, 2400);
        $observation->update([
            'source_price' => 2400,
            'source_unit' => 'лист',
            'observed_at' => now(),
            'valid_from' => now()->toDateString(),
        ]);

        $this->putJson($this->pricesUrl($project) . "/plate/{$plate->id}", [
            'source_kind' => 'observation', 'source_id' => $observation->id,
        ])->assertOk()
            ->assertJsonPath('data.source_price', '2400.0000')
            ->assertJsonPath('data.source_unit', 'лист')
            ->assertJsonPath('data.conversion_factor', '2.000000')
            ->assertJsonPath('data.price_per_calc_unit', '1200.0000')
            ->assertJsonPath('data.target_unit', 'м²');

        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_per_sheet', 2400)
            ->assertJsonPath('plates.0.price_per_m2', 1200)
            ->assertJsonPath('plates.0.price_pin.normalization_version', 'material_unit_v1')
            ->assertJsonPath('plates.0.price_pin.conversion_formula', '1 лист = 2 м² (лист 2 × 1 м)');

        $this->postJson("/api/materials/{$plate->id}/price-observations", [
            'price_per_unit' => 2400,
            'source_unit' => 'лист',
            'source_url' => 'https://example.test/observation-sheet',
        ])->assertCreated()->assertJsonPath('source_price', '2400.0000')->assertJsonPath('source_unit', 'лист');
    }

    public function test_missing_unit_conversion_returns_conflict_and_manual_factor_requires_a_comment(): void
    {
        [, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        $plate->update(['length_mm' => null, 'width_mm' => null]);
        $observation = $this->observation($plate, 2400);
        $observation->update(['source_price' => 2400, 'source_unit' => 'лист', 'observed_at' => now()]);
        $url = $this->pricesUrl($project) . "/plate/{$plate->id}";

        $this->getJson($url . '/candidates')->assertOk()
            ->assertJsonFragment(['pricing_issues' => ['unit_conversion_missing']]);
        $this->putJson($url, ['source_kind' => 'observation', 'source_id' => $observation->id])
            ->assertStatus(409)->assertJsonPath('code', 'unit_conversion_missing');
        $this->putJson($url, [
            'source_kind' => 'manual', 'price' => 2400, 'source_unit' => 'лист', 'conversion_factor' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('note');

        $this->putJson($url, [
            'source_kind' => 'manual', 'price' => 2400, 'source_unit' => 'лист',
            'conversion_factor' => 2, 'note' => 'Площадь листа указана изготовителем',
        ])->assertOk()->assertJsonPath('data.price_per_calc_unit', '1200.0000')
            ->assertJsonPath('data.normalization_version', 'material_unit_v1');
    }

    public function test_legacy_project_pins_keep_their_sheet_price_interpretation(): void
    {
        [, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        $pin = ProjectMaterialPrice::where('project_id', $project->id)->where('role', 'plate')->firstOrFail();
        $details = $pin->source_details;
        unset($details['normalization_version'], $details['target_unit'], $details['conversion_formula']);
        $pin->update(['source_details' => $details, 'price_per_calc_unit' => 1000]);

        $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_per_sheet', 1000)
            ->assertJsonPath('plates.0.price_per_m2', 500);
    }

    public function test_candidate_resolution_reports_age_and_region_rejections_and_validates_project_policy(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $projectRegionId = DB::table('regions')->insertGetId([
            'region_name' => 'Регион проекта', 'capital_city' => 'Город А',
        ]);
        $otherRegionId = DB::table('regions')->insertGetId([
            'region_name' => 'Другой регион', 'capital_city' => 'Город Б',
        ]);
        $old = $this->observation($plate, 1500);
        $old->update([
            'observed_by_user_id' => $owner->id,
            'observed_at' => '2026-01-01 12:00:00',
            'region_id' => $projectRegionId,
        ]);
        $wrongRegion = $this->observation($plate, 1600);
        $wrongRegion->update([
            'observed_by_user_id' => $owner->id,
            'observed_at' => '2026-03-20 12:00:00',
            'region_id' => $otherRegionId,
        ]);
        $recent = $this->observation($plate, 1700);
        $recent->update([
            'observed_by_user_id' => $owner->id,
            'observed_at' => '2026-03-25 12:00:00',
            'region_id' => $projectRegionId,
        ]);
        $policy = [
            'sources' => ['own_observations', 'catalog_reference'],
            'max_observation_age_days' => 30,
            'region_strict' => true,
            'aggregation' => 'single',
            'min_sources' => 1,
        ];
        $this->putJson("/api/projects/{$project->id}", [
            'region_id' => $projectRegionId,
            'valuation_date' => '2026-04-01',
            'price_policy' => $policy,
        ])->assertOk()->assertJsonPath('price_policy.sources.0', 'own_observations')
            ->assertJsonPath('valuation_date', '2026-04-01T00:00:00.000000Z');
        $this->putJson("/api/projects/{$project->id}", [
            'price_policy' => [...$policy, 'min_sources' => 2],
        ])->assertOk()->assertJsonPath('price_policy.min_sources', 2);
        $this->addPosition($project, $plate, $edge);

        $response = $this->getJson($this->pricesUrl($project) . "/plate/{$plate->id}/candidates")
            ->assertOk()->assertJsonPath('selected.source_id', $recent->id);
        $candidates = collect($response->json('data'))->keyBy('source_id');
        $this->assertContains('observation_too_old', $candidates[$old->id]['rejection_reasons']);
        $this->assertContains('region_mismatch', $candidates[$wrongRegion->id]['rejection_reasons']);
        $this->assertSame([], $candidates[$recent->id]['rejection_reasons']);

        $this->putJson($this->pricesUrl($project) . "/plate/{$plate->id}", [
            'source_kind' => 'observation', 'source_id' => $old->id,
        ])->assertUnprocessable();
        $this->putJson("/api/projects/{$project->id}", [
            'price_policy' => [...$policy, 'aggregation' => 'median', 'min_sources' => 2],
        ])->assertOk()->assertJsonPath('price_policy.aggregation', 'median')
            ->assertJsonPath('price_policy.min_sources', 2);
    }

    public function test_aggregation_persists_the_sample_and_marks_a_short_sample(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $project->update(['price_policy' => [
            'sources' => ['own_observations'],
            'max_observation_age_days' => 90,
            'region_strict' => false,
            'aggregation' => 'median',
            'min_sources' => 3,
        ]]);

        $observations = collect([1100, 1300, 1700])->map(function (int $price) use ($owner, $plate) {
            $observation = $this->observation($plate, $price);
            $observation->update([
                'observed_by_user_id' => $owner->id,
                'observed_at' => now(),
                'source_price' => $price,
                'source_unit' => 'м²',
                'conversion_factor' => 1,
            ]);

            return $observation;
        })->values();
        $this->addPosition($project, $plate, $edge);

        $initialPin = ProjectMaterialPrice::where('project_id', $project->id)
            ->where('material_id', $plate->id)->firstOrFail();
        $this->assertSame('median', $initialPin->method);
        $this->assertSame(3, $initialPin->sample_json['source_count']);

        $url = $this->pricesUrl($project) . "/plate/{$plate->id}";
        $this->putJson($url, [
            'source_kind' => 'aggregation',
            'excluded_candidates' => [[
                'source_kind' => 'observation', 'source_id' => $observations[2]->id,
            ]],
        ])->assertUnprocessable();

        $response = $this->putJson($url, [
            'source_kind' => 'aggregation',
            'excluded_candidates' => [[
                'source_kind' => 'observation',
                'source_id' => $observations[2]->id,
                'note' => 'Цена включает несопоставимую доставку',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.source_kind', 'aggregation')
            ->assertJsonPath('data.method', 'median')
            ->assertJsonPath('data.price_per_calc_unit', '1200.0000')
            ->assertJsonPath('data.sample_json.source_count', 2)
            ->assertJsonPath('data.pricing_issues', ['insufficient_sources']);

        $excluded = collect($response->json('data.sample_json.sources'))
            ->firstWhere('source_id', $observations[2]->id);
        $this->assertFalse($excluded['included']);
        $this->assertSame('manual', $excluded['exclusion_type']);
        $this->assertSame('Цена включает несопоставимую доставку', $excluded['exclusion_reason']);

        $report = $this->getJson("/api/smeta/report/{$project->id}")->assertOk()
            ->assertJsonPath('plates.0.price_per_sheet', 2400)
            ->assertJsonPath('plates.0.pricing_issues', ['insufficient_sources'])
            ->assertJsonPath('plates.0.price_pin.sample_json.source_count', 2)
            ->assertJsonPath('edges.0.pricing_issues', ['price_not_pinned', 'insufficient_sources']);
        $html = view('reports.partials.material_price_pin', [
            'pin' => $report->json('plates.0.price_pin'),
        ])->render();
        $this->assertStringContainsString('Метод: Медиана · вошло 2 источников', $html);
        $this->assertStringContainsString('Исключён: Цена включает несопоставимую доставку', $html);

        $revision = $this->postJson("/api/projects/{$project->id}/revisions")->assertCreated();
        $samples = [];
        View::composer('reports.price_justification', function ($view) use (&$samples) {
            $samples = $view->getData()['standalonePriceSamples'];
        });

        $this->get("/api/projects/{$project->id}/revisions/{$revision->json('number')}/price-justification.pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $sample = $samples["plate:{$plate->id}"]['pin']['sample_json'];
        $this->assertSame(2, $sample['source_count']);
        $this->assertEquals($excluded, collect($sample['sources'])->firstWhere('source_id', $observations[2]->id));
    }

    public function test_refresh_requires_explicit_acceptance_and_keeps_revision_and_history(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $this->addPosition($project, $plate, $edge);
        ProjectMaterialPrice::query()->where('project_id', $project->id)->update(['pinned_at' => now()->subDay()]);
        $revisionUrl = "/api/projects/{$project->id}/revisions";
        $beforeNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $beforeHash = $project->revisions()->where('number', $beforeNumber)->firstOrFail()->snapshot_hash;
        $url = $this->pricesUrl($project);
        $plate->update(['price_per_unit' => 1300, 'price_checked_at' => now()]);
        $edge->update(['price_per_unit' => 36, 'price_checked_at' => now()]);

        $preview = collect($this->getJson("$url/refresh")->assertOk()->json('data'))->keyBy('role');
        $this->assertSame('1000.0000', $preview['plate']['current']['price_per_calc_unit']);
        $this->assertSame('1300.0000', $preview['plate']['proposed']['price_per_calc_unit']);
        $this->assertEquals(30, $preview['plate']['delta_percent']);
        $this->getJson("$url/changes")->assertJsonCount(0, 'data');
        $this->getJson($url)->assertJsonPath('changed_since_revision', false);
        $this->postJson($revisionUrl)->assertOk()->assertJsonPath('status', 'unchanged');

        $selection = fn (array $row) => ['pin_id' => $row['pin_id'], 'token' => $row['token']];
        $this->postJson("$url/refresh", ['action' => 'save_check', 'rows' => [$selection($preview['plate'])]])->assertOk();
        $checked = collect($this->getJson("$url/refresh")->assertOk()->json('data'))->keyBy('role');
        $this->assertSame($preview['plate']['current']['pinned_at'], $checked['plate']['current']['pinned_at']);
        $this->assertSame($preview['plate']['token'], $checked['plate']['token']);
        $notesNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $notesSnapshot = json_decode($project->revisions()->where('number', $notesNumber)->firstOrFail()->snapshot_json, true);
        $this->assertSame('1000.0000', $notesSnapshot['plates'][0]['price_pin']['price_per_calc_unit']);
        $this->assertSame('1300.0000', $notesSnapshot['plates'][0]['price_pin']['last_price_check']['price']);
        $checks = [];
        View::composer('reports.price_justification', function ($view) use (&$checks) {
            $checks = $view->getData()['materialPriceChecks'];
        });
        $this->get("$revisionUrl/$notesNumber/price-justification.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($plate->name, $checks[0]['name']);

        // A changed candidate rejects the entire selection, including the other valid row.
        $plate->update(['price_per_unit' => 1400]);
        $this->postJson("$url/refresh", ['action' => 'apply', 'rows' => $preview->map($selection)->values()->all()])
            ->assertConflict();
        $this->getJson("$url/changes")->assertJsonCount(0, 'data');
        $preview = collect($this->getJson("$url/refresh")->assertOk()->json('data'))->keyBy('role');
        $this->postJson("$url/refresh", ['action' => 'apply', 'rows' => [$selection($preview['plate'])]])
            ->assertOk()->assertJsonPath('processed', 1)->assertJsonPath('changed_since_revision', true);
        $this->getJson($url)->assertOk()->assertJsonPath('changed_since_revision', true);
        $this->getJson("/api/smeta/pdf/{$project->id}")->assertConflict()
            ->assertJsonPath('error', 'material_prices_changed_since_revision');
        $this->get("$revisionUrl/$beforeNumber/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson("$url/changes")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.changed_by', $owner->id)
            ->assertJsonPath('data.0.before.price_per_calc_unit', '1000.0000')
            ->assertJsonPath('data.0.after.price_per_calc_unit', '1400.0000')
            ->assertJsonPath('data.0.after.source_kind', 'catalog_reference');

        $this->postJson("$url/refresh", ['action' => 'apply', 'rows' => [$selection($preview['edge'])]])
            ->assertOk()->assertJsonPath('processed', 1);
        $this->getJson("$url/changes")->assertJsonCount(2, 'data');
        $this->assertSame($beforeHash, $project->revisions()->where('number', $beforeNumber)->firstOrFail()->snapshot_hash);
        $this->postJson($revisionUrl)->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('changed_since_revision', false);
        $this->get("/api/smeta/pdf/{$project->id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson("$url/refresh")->assertForbidden();
    }

    public function test_revision_run_reuses_the_fresh_observation_of_the_applied_price(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        Queue::fake();
        $project->update(['price_confirmation_freshness_days' => 10]);
        $this->addPosition($project, $plate, $edge);
        $observation = $this->observation($plate, 1400);
        $observation->update(['observed_at' => now()->subDay()]);
        $this->putJson($this->pricesUrl($project) . "/plate/{$plate->id}", [
            'source_kind' => 'observation', 'source_id' => $observation->id,
        ])->assertOk();
        $different = $this->observation($plate, 1600);
        $different->update(['observed_at' => now()]);

        $url = "/api/projects/{$project->id}/revisions/run";
        $run = $this->postJson($url)->assertSuccessful()->json('run_id');
        $item = RevisionRunItem::query()->where('revision_run_id', $run)->where('material_id', $plate->id)->firstOrFail();
        $this->assertSame(RevisionRunItem::STATUS_OK, $item->status);
        $this->assertSame($observation->id, $item->price_history_id);
        $this->assertSame(RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION, $item->reason_code);
        $this->assertSame(0, $item->attempt_count);
        RevisionRunItem::query()->where('revision_run_id', $run)->whereKeyNot($item->id)
            ->update(['status' => RevisionRunItem::STATUS_NEEDS_MANUAL]);
        (new RunRevisionUpdateJob($run))->handle();
        $this->assertSame(RevisionRunItem::STATUS_OK, $item->refresh()->status);
        $this->assertSame($observation->id, $item->price_history_id);

        $project->update(['price_confirmation_freshness_days' => 1]);
        $observation->update(['observed_at' => now()->subDays(2)]);
        $next = $this->postJson($url)->assertSuccessful()->json('run_id');
        $item = RevisionRunItem::query()->where('revision_run_id', $next)->where('material_id', $plate->id)->firstOrFail();
        $this->assertSame(RevisionRunItem::STATUS_PENDING, $item->status);
        $this->assertNull($item->price_history_id);
    }

    public function test_plate_purchase_rule_changes_only_its_row_and_is_saved_in_a_new_revision(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $project->update(['use_area_calc_mode' => true]);
        $secondPlate = $plate->replicate();
        $secondPlate->forceFill(['article' => fake()->uuid(), 'name' => 'Другая плита'])->save();
        $this->addPosition($project, $plate, $edge);
        $this->addPosition($project, $secondPlate, $edge);
        $url = $this->pricesUrl($project) . "/plate/{$plate->id}/purchase-rule";
        $reportUrl = "/api/smeta/report/{$project->id}";
        $revisionUrl = "/api/projects/{$project->id}/revisions";
        $rows = fn () => collect($this->getJson($reportUrl)->assertOk()->json('plates'))->keyBy('id');
        $pin = ProjectMaterialPrice::where('project_id', $project->id)->where('material_id', $plate->id)->firstOrFail();
        $pin->update(['pinned_at' => now()->subDay()]);
        $pinnedAt = $pin->refresh()->pinned_at->toIso8601String();

        $this->assertEquals(500, $rows()[$plate->id]['total_cost']);
        $initialNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $initialRevision = $project->revisions()->where('number', $initialNumber)->firstOrFail();
        $initialHash = $initialRevision->snapshot_hash;
        $initialJson = $initialRevision->snapshot_json;

        $this->putJson($url, ['mode' => 'by_sheet', 'reason' => '   '])->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->putJson($url, ['mode' => 'min_lot', 'reason' => 'Партия', 'min_sheets' => 1.5])->assertUnprocessable()
            ->assertJsonValidationErrors('min_sheets');
        $reason = 'Для замены детали требуется купить целый лист';
        $sheetLength = $plate->length_mm;
        $plate->update(['length_mm' => null]);
        $this->putJson($url, ['mode' => 'by_sheet', 'reason' => $reason])->assertUnprocessable()
            ->assertJsonValidationErrors('mode');
        $plate->update(['length_mm' => $sheetLength]);
        $this->putJson($url, ['mode' => 'by_sheet', 'reason' => $reason])->assertOk()
            ->assertJsonPath('data.pinned_at', $pinnedAt)
            ->assertJsonPath('data.purchase_rule.reason', $reason);
        $bySheet = $rows();
        $this->assertSame(1, $bySheet[$plate->id]['sheets_count']);
        $this->assertEquals(2000, $bySheet[$plate->id]['total_cost']);
        $this->assertEquals(500, $bySheet[$secondPlate->id]['total_cost']);
        $this->assertArrayNotHasKey('purchase_rule', $bySheet[$secondPlate->id]);
        $html = view('reports.partials.plate_purchase_rule', ['plate' => $bySheet[$plate->id]])->render();
        $this->assertStringContainsString($reason, $html);
        $this->assertStringContainsString('2 000,00 ₽', $html);

        $newNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $newSnapshot = json_decode($project->revisions()->where('number', $newNumber)->firstOrFail()->snapshot_json, true);
        $this->assertSame($reason, collect($newSnapshot['plates'])->keyBy('id')[$plate->id]['purchase_rule']['reason']);
        $this->assertSame($initialHash, $initialRevision->refresh()->snapshot_hash);
        $this->assertSame($initialJson, $initialRevision->snapshot_json);
        $pdfRows = [];
        View::composer('reports.price_justification', function ($view) use (&$pdfRows) {
            $pdfRows = $view->getData()['platePurchaseRows'];
        });
        $this->get("$revisionUrl/$newNumber/price-justification.pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($reason, collect($pdfRows)->first()['purchase_rule']['reason']);

        $this->putJson($url, ['mode' => 'min_lot', 'reason' => 'Минимум поставщика', 'min_sheets' => 3])->assertOk();
        $minLot = $rows()[$plate->id];
        $this->assertSame(3, $minLot['sheets_count']);
        $this->assertEquals(6000, $minLot['total_cost']);
        $this->putJson($this->pricesUrl($project) . "/plate/{$plate->id}", [
            'source_kind' => 'manual', 'price' => 1200, 'source_unit' => 'м²',
        ])->assertOk()->assertJsonPath('data.purchase_rule.min_sheets', 3);
        $this->assertEquals(7200, $rows()[$plate->id]['total_cost']);

        $plate->update(['price_per_unit' => 1500, 'price_checked_at' => now()]);
        $refreshUrl = $this->pricesUrl($project) . '/refresh';
        $proposal = collect($this->getJson($refreshUrl)->assertOk()->json('data'))->firstWhere('material_id', $plate->id);
        $this->postJson($refreshUrl, ['action' => 'apply', 'rows' => [[
            'pin_id' => $proposal['pin_id'], 'token' => $proposal['token'],
        ]]])->assertOk();
        $this->assertEquals(9000, $rows()[$plate->id]['total_cost']);

        $project->update(['use_area_calc_mode' => false]);
        $this->putJson($url, ['mode' => 'by_area', 'reason' => 'Поставщик продаёт остаток по площади'])->assertOk();
        $this->assertEquals(750, $rows()[$plate->id]['total_cost']);
        $this->putJson($url, ['mode' => null])->assertOk()->assertJsonMissingPath('data.purchase_rule');
        $this->assertEquals(3000, $rows()[$plate->id]['total_cost']);
        $this->actingAs(User::factory()->create(), 'sanctum')->putJson($url, ['mode' => null])->assertForbidden();
    }

    public function test_edge_and_hardware_order_terms_apply_to_the_purchase_quantity_and_revision(): void
    {
        [$owner, $project, $plate, $edge] = $this->fixture();
        config()->set('smeta.pricing.project_pins_enabled', true);
        $project->update(['apply_waste_to_edge' => true, 'waste_edge_coefficient' => 1.2]);
        $this->addPosition($project, $plate, $edge);
        $hardware = $this->postJson('/api/materials/catalog', [
            'name' => 'Петля ' . fake()->uuid(), 'type' => 'hardware', 'unit' => 'шт',
            'price_per_unit' => 10, 'source_url' => 'https://example.test/hinge',
            'min_order_qty' => 6, 'order_step' => 4,
        ])->assertCreated()->assertJsonPath('min_order_qty', '6.0000')->json('id');
        $fitUrl = "/api/projects/{$project->id}/fittings";
        $firstId = $this->postJson($fitUrl, ['material_id' => $hardware, 'quantity' => 2])->assertCreated()->json('id');
        $secondId = $this->postJson($fitUrl, ['material_id' => $hardware, 'quantity' => 3])->assertCreated()->json('id');
        $zeroId = $this->postJson($fitUrl, ['material_id' => $hardware, 'quantity' => 0])->assertCreated()->json('id');
        $edgeUrl = "/api/materials/catalog/{$edge->id}";
        $reportUrl = "/api/smeta/report/{$project->id}";
        $revisionUrl = "/api/projects/{$project->id}/revisions";
        $initialNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $old = $project->revisions()->where('number', $initialNumber)->firstOrFail()->snapshot_json;

        $this->putJson($edgeUrl, ['min_order_qty' => 0])->assertUnprocessable();
        $this->putJson("/api/materials/catalog/{$plate->id}", ['order_step' => 2])->assertUnprocessable();
        $this->putJson($edgeUrl, ['min_order_qty' => 3.7, 'order_step' => 2])->assertOk();
        $this->getJson($edgeUrl)->assertOk()
            ->assertJsonPath('material.min_order_qty', '3.7000')
            ->assertJsonPath('material.order_step', '2.0000');
        $catalog = collect($this->getJson('/api/materials/catalog?type=edge&mode=my')->assertOk()->json('data'));
        $this->assertSame('2.0000', $catalog->firstWhere('id', $edge->id)['order_step']);

        $report = $this->getJson($reportUrl)->assertOk();
        $edgeRow = $report->json('edges.0');
        $this->assertEqualsWithDelta(3.6, $edgeRow['length_with_waste'], 0.00001);
        $this->assertEquals(4, $edgeRow['purchase']['quantity']);
        $this->assertEquals(120, $edgeRow['total_cost']);
        $this->assertEquals(80, $report->json('totals.fittings_cost'));
        $fittings = collect($report->json('fittings'))->keyBy('id');
        $this->assertEquals(2, $fittings[$firstId]['quantity']);
        $this->assertEquals(5, $fittings[$firstId]['purchase']['quantity']);
        $this->assertEquals(8, $fittings[$firstId]['purchase']['group_ordered']);
        $this->assertEquals(3, $fittings[$secondId]['purchase']['quantity']);
        $this->assertEquals(0, $fittings[$zeroId]['total_cost']);
        $this->assertArrayNotHasKey('purchase', $fittings[$zeroId]);
        $apiFittings = collect($this->getJson($fitUrl)->assertOk()->json())->keyBy('id');
        $this->assertEquals(5, $apiFittings[$firstId]['purchase']['quantity']);
        $this->assertEquals(50, $apiFittings[$firstId]['total_cost']);

        $newNumber = $this->postJson($revisionUrl)->assertCreated()->json('number');
        $orders = [];
        View::composer('reports.price_justification', function ($view) use (&$orders) {
            $orders = $view->getData()['materialOrders'];
        });
        $this->get("$revisionUrl/$newNumber/price-justification.pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertCount(3, $orders);
        $this->assertEquals(4, $orders[0]['purchase']['quantity']);

        $this->putJson($edgeUrl, ['min_order_qty' => null, 'order_step' => null])->assertOk();
        $this->putJson("/api/materials/catalog/$hardware", ['min_order_qty' => null, 'order_step' => null])->assertOk();
        $this->getJson($reportUrl)->assertOk()->assertJsonMissingPath('edges.0.purchase')
            ->assertJsonMissingPath('fittings.0.purchase')->assertJsonPath('totals.fittings_cost', 50);
        $this->assertSame($old, $project->revisions()->where('number', $initialNumber)->firstOrFail()->snapshot_json);
        $this->assertEquals(4, json_decode($project->revisions()->where('number', $newNumber)->firstOrFail()->snapshot_json, true)['edges'][0]['purchase']['quantity']);
        $this->actingAs(User::factory()->create(), 'sanctum')->putJson($edgeUrl, ['order_step' => 2])->assertForbidden();
    }

    public function test_order_step_rounds_up_without_overordering_at_a_float_boundary(): void
    {
        $this->assertNull(MaterialOrderQuantity::calculate(3.5, null, null));
        $this->assertSame(0.0, MaterialOrderQuantity::calculate(0, 5, 2)['quantity']);
        $this->assertSame(0.3, MaterialOrderQuantity::calculate(0.1 + 0.2, null, 0.1)['quantity']);
        $this->assertSame(0.4, MaterialOrderQuantity::calculate(0.3001, null, 0.1)['quantity']);
        $this->assertSame(6.0, MaterialOrderQuantity::calculate(2, 5, 2)['quantity']);
    }

    private function fixture(): array
    {
        $owner = User::factory()->create();
        $project = Project::create([
            'user_id' => $owner->id, 'number' => 'B3-' . fake()->uuid(), 'expert_name' => 'QA', 'address' => 'QA',
            'apply_waste_to_plate' => false, 'apply_waste_to_edge' => false, 'use_area_calc_mode' => false,
        ]);
        $material = [
            'user_id' => $owner->id, 'origin' => 'user', 'is_active' => true, 'visibility' => 'private',
            'source_url' => 'https://example.test/material-price', 'price_checked_at' => '2026-01-02 12:00:00',
        ];
        $plate = Material::create($material + [
            'name' => 'B3 plate', 'article' => fake()->uuid(), 'type' => 'plate', 'unit' => 'м²',
            'price_per_unit' => 1000, 'width_mm' => 1000, 'length_mm' => 2000,
        ]);
        $edge = Material::create($material + [
            'name' => 'B3 edge', 'article' => fake()->uuid(), 'type' => 'edge', 'unit' => 'м.п.', 'price_per_unit' => 30,
        ]);
        $this->actingAs($owner, 'sanctum');

        return [$owner, $project, $plate, $edge];
    }

    private function addPosition(Project $project, Material $plate, Material $edge): int
    {
        return $this->postJson("/api/projects/{$project->id}/positions", [
            'kind' => 'panel', 'material_id' => $plate->id, 'edge_material_id' => $edge->id, 'edge_scheme' => 'O',
            'width' => 500, 'length' => 1000, 'quantity' => 1,
        ])->assertCreated()->json('id');
    }

    private function pricesUrl(Project $project): string
    {
        return "/api/projects/{$project->id}/material-prices";
    }

    private function observation(Material $material, float $price): MaterialPriceHistory
    {
        return MaterialPriceHistory::create([
            'material_id' => $material->id, 'version' => 1, 'price_per_unit' => $price,
            'valid_from' => '2026-02-02', 'observed_at' => '2026-02-02 13:00:00',
            'source_url' => 'https://example.test/observation', 'source_type' => 'manual',
        ]);
    }

    private function priceListRow(Project $project, User $owner, Material $material, string $unit): MaterialPrice
    {
        $supplier = Supplier::create(['user_id' => $owner->id, 'name' => 'B3 Supplier ' . fake()->uuid()]);
        $list = PriceList::create(['supplier_id' => $supplier->id, 'name' => 'B3 Price List', 'type' => 'materials']);
        $version = PriceListVersion::create([
            'price_list_id' => $list->id, 'version_number' => 1, 'source_type' => 'manual', 'status' => 'active',
            'currency' => 'RUB', 'effective_date' => '2026-03-03',
        ]);
        $project->priceListVersions()->attach($version, ['role' => 'material_price']);

        return MaterialPrice::create([
            'price_list_version_id' => $version->id, 'material_id' => $material->id, 'supplier_id' => $supplier->id,
            'source_price' => 1900, 'price_per_internal_unit' => 1900, 'source_unit' => $unit, 'conversion_factor' => 1,
        ]);
    }
}
