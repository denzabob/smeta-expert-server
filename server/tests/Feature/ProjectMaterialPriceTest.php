<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\MaterialPrice;
use App\Models\MaterialPriceHistory;
use App\Models\PriceList;
use App\Models\PriceListVersion;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProjectReportReadinessService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProjectMaterialPriceTest extends TestCase
{
    use DatabaseTransactions;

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
