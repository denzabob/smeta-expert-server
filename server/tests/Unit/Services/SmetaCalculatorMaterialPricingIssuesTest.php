<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Project;
use App\Models\User;
use App\Service\ReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SmetaCalculatorMaterialPricingIssuesTest extends TestCase
{
    use DatabaseTransactions;

    public static function calculationModes(): array
    {
        return [
            'by sheet' => [false, 1, 1000.0],
            'by area' => [true, 0, 250.0],
        ];
    }

    #[DataProvider('calculationModes')]
    public function test_material_warnings_keep_calculation_and_report_amounts(bool $areaMode, int $expectedSheets, float $expectedTotal): void
    {
        $owner = User::factory()->create();
        $project = Project::create([
            'user_id' => $owner->id,
            'number' => 'B2-' . fake()->uuid(),
            'expert_name' => 'Pricing Tester',
            'address' => 'Test Address',
            'use_area_calc_mode' => $areaMode,
            'apply_waste_to_plate' => false,
            'apply_waste_to_edge' => false,
            'waste_coefficient' => 1,
            'repair_coefficient' => 1,
        ]);
        $valid = $this->material($owner, ['name' => 'Плита с ценой']);
        $noDimensions = $this->material($owner, ['name' => 'Плита без размеров и цены', 'width_mm' => null, 'price_per_unit' => 0]);
        $zeroArea = $this->material($owner, ['name' => 'Плита с нулевой шириной', 'width_mm' => 0]);
        $noPrice = $this->material($owner, ['name' => 'Плита без цены', 'price_per_unit' => 0]);
        $edge = $this->material($owner, ['name' => 'Кромка без цены', 'type' => 'edge', 'unit' => 'м.п.', 'price_per_unit' => 0]);

        foreach ([$valid, $noDimensions, $zeroArea, $noPrice, $noDimensions] as $plate) {
            $project->positions()->create([
                'kind' => 'panel',
                'material_id' => $plate->id,
                'edge_material_id' => $edge->id,
                'edge_scheme' => 'O',
                'quantity' => 1,
                'width' => 500,
                'length' => 1000,
            ]);
        }

        $report = app(ReportService::class)->buildReport($project)->toArray();
        $plates = array_column($report['plates'], null, 'id');
        $this->assertSame([], $plates[$valid->id]['pricing_issues']);
        $this->assertSame($expectedSheets, $plates[$valid->id]['sheets_count']);
        $this->assertSame($expectedTotal, $plates[$valid->id]['total_cost']);
        $this->assertSame(['missing_price', 'missing_sheet_dimensions'], $plates[$noDimensions->id]['pricing_issues']);
        $this->assertSame(['zero_sheet_area'], $plates[$zeroArea->id]['pricing_issues']);
        $this->assertSame(['missing_price'], $plates[$noPrice->id]['pricing_issues']);
        $this->assertSame(['missing_price'], $report['edges'][0]['pricing_issues']);
        foreach ([$noDimensions, $zeroArea, $noPrice] as $plate) {
            $this->assertSame(0.0, $plates[$plate->id]['total_cost']);
        }
        $this->assertSame(0.0, $report['edges'][0]['total_cost']);
        $this->assertSame($expectedTotal, $report['totals']['materials_cost']);
        $this->assertSame($expectedTotal, $report['totals']['grand_total']);
        $this->assertTrue($report['totals']['total_is_valid']);
        $this->assertSame(4, $report['totals']['pricing_issues_count']);
        $this->assertSame([$noDimensions->id, $zeroArea->id, $noPrice->id, $edge->id], array_column($report['totals']['pricing_issues'], 'material_id'));

        $this->actingAs($owner, 'sanctum')->getJson("/api/smeta/report/{$project->id}")
            ->assertOk()->assertJsonPath('totals.pricing_issues_count', 4)
            ->assertJsonPath('totals.pricing_issues.3.role', 'edge');
    }

    private function material(User $owner, array $overrides): Material
    {
        return Material::create(array_replace([
            'user_id' => $owner->id,
            'origin' => 'user',
            'article' => 'B2-' . fake()->uuid(),
            'type' => 'plate',
            'unit' => 'м²',
            'price_per_unit' => 1000,
            'width_mm' => 1000,
            'length_mm' => 2000,
        ], $overrides));
    }
}
