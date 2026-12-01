<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Project;
use App\Services\MaterialPriceResolver;
use Tests\TestCase;

class MaterialPriceResolverTest extends TestCase
{
    public function test_source_priority_selects_a_price_list_ahead_of_the_catalog(): void
    {
        $project = $this->project(['project_price_lists', 'catalog_reference']);
        $material = new Material();
        $resolved = app(MaterialPriceResolver::class)->resolve($project, $material, 12, [
            $this->candidate('catalog_reference', 1000, '2026-05-14'),
            $this->candidate('price_list_row', 1800, '2026-05-01'),
        ]);

        $this->assertNotNull($resolved);
        $this->assertSame('price_list_row', $resolved->sourceKind);
        $this->assertSame(1800.0, $resolved->price);
        $this->assertSame('м²', $resolved->unit);
        $this->assertSame([], $resolved->rejectedCandidates);
    }

    public function test_observation_age_region_and_visibility_determine_candidate_eligibility(): void
    {
        $project = $this->project(['own_observations', 'shared_observations', 'catalog_reference'], [
            'max_observation_age_days' => 30,
            'region_strict' => true,
        ]);
        $project->region_id = 5;
        $material = new Material();
        $resolver = app(MaterialPriceResolver::class);

        $own = $resolver->evaluate($project, $material, 12, $this->candidate('observation', 1700, '2026-05-10', [
            'source_id' => 1, 'observed_by_user_id' => 12, 'region_id' => 5,
        ]));
        $shared = $resolver->evaluate($project, $material, 12, $this->candidate('observation', 1600, '2026-05-10', [
            'source_id' => 2, 'observed_by_user_id' => 17, 'region_id' => 5,
        ]));
        $old = $resolver->evaluate($project, $material, 12, $this->candidate('observation', 1500, '2026-03-01', [
            'source_id' => 3, 'observed_by_user_id' => 12, 'region_id' => 5,
        ]));
        $wrongRegion = $resolver->evaluate($project, $material, 12, $this->candidate('observation', 1400, '2026-05-10', [
            'source_id' => 4, 'observed_by_user_id' => 12, 'region_id' => 9,
        ]));

        $this->assertSame('own_observations', $own['selection_source']);
        $this->assertTrue($own['automatic_eligible']);
        $this->assertSame('shared_observations', $shared['selection_source']);
        $this->assertTrue($shared['automatic_eligible']);
        $this->assertContains('observation_too_old', $old['rejection_reasons']);
        $this->assertContains('region_mismatch', $wrongRegion['rejection_reasons']);
    }

    public function test_future_price_is_rejected_for_a_past_valuation_date(): void
    {
        $project = $this->project(['catalog_reference']);
        $project->valuation_date = '2026-05-01';
        $candidate = app(MaterialPriceResolver::class)->evaluate(
            $project,
            new Material(),
            12,
            $this->candidate('catalog_reference', 2000, '2026-05-02'),
        );

        $this->assertFalse($candidate['eligible']);
        $this->assertContains('after_valuation_date', $candidate['rejection_reasons']);
    }

    public function test_aggregation_methods_use_four_decimal_normalized_prices(): void
    {
        $candidates = [
            $this->candidate('observation', 1000.1234, '2026-05-10', ['source_id' => 1, 'observed_by_user_id' => 12]),
            $this->candidate('observation', 1500.2222, '2026-05-10', ['source_id' => 2, 'observed_by_user_id' => 12]),
            $this->candidate('observation', 2000.3333, '2026-05-10', ['source_id' => 3, 'observed_by_user_id' => 12]),
        ];

        foreach (['median' => 1500.2222, 'min' => 1000.1234, 'mean' => 1500.2263] as $method => $expected) {
            $project = $this->project(['own_observations'], [
                'aggregation' => $method,
                'min_sources' => 3,
            ]);
            $resolved = app(MaterialPriceResolver::class)->resolve($project, new Material(), 12, $candidates);

            $this->assertNotNull($resolved);
            $this->assertSame($expected, $resolved->price, $method);
            $this->assertSame($method, $resolved->candidate['method']);
            $this->assertSame(3, $resolved->candidate['sample_json']['source_count']);
            $this->assertSame([], $resolved->candidate['pricing_issues']);
        }
    }

    public function test_manual_exclusion_requires_a_note_and_short_sample_is_flagged(): void
    {
        $project = $this->project(['own_observations'], ['aggregation' => 'mean', 'min_sources' => 3]);
        $candidates = [
            $this->candidate('observation', 100, '2026-05-10', ['source_id' => 1, 'observed_by_user_id' => 12]),
            $this->candidate('observation', 200, '2026-05-10', ['source_id' => 2, 'observed_by_user_id' => 12]),
            $this->candidate('observation', 300, '2026-05-10', ['source_id' => 3, 'observed_by_user_id' => 12]),
        ];
        $resolved = app(MaterialPriceResolver::class)->resolve($project, new Material(), 12, $candidates, [[
            'source_kind' => 'observation', 'source_id' => 3, 'note' => 'Несопоставимые условия поставки',
        ]]);

        $this->assertNotNull($resolved);
        $this->assertSame(150.0, $resolved->price);
        $this->assertSame(['insufficient_sources'], $resolved->candidate['pricing_issues']);
        $this->assertSame(2, $resolved->candidate['sample_json']['source_count']);
        $excluded = collect($resolved->candidate['sample_json']['sources'])->firstWhere('source_id', 3);
        $this->assertFalse($excluded['included']);
        $this->assertSame('Несопоставимые условия поставки', $excluded['exclusion_reason']);
    }

    private function project(array $sources, array $overrides = []): Project
    {
        $project = new Project();
        $project->price_policy = array_replace(Project::defaultMaterialPricePolicy(), [
            'sources' => $sources,
        ], $overrides);
        $project->valuation_date = '2026-05-15';

        return $project;
    }

    private function candidate(string $kind, float $price, string $date, array $overrides = []): array
    {
        return array_replace([
            'source_kind' => $kind,
            'source_id' => null,
            'price_per_calc_unit' => $price,
            'source_unit' => 'м²',
            'conversion_factor' => 1,
            'price_date' => $date,
            'region_id' => null,
        ], $overrides);
    }
}
