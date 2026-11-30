<?php

namespace Tests\Unit\Services;

use App\Dto\OperationAggregateDto;
use App\Dto\ProjectMetaDto;
use App\Dto\ReportDto;
use App\Models\EvidenceRecord;
use App\Models\GenericEvidenceAsset;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\User;
use App\Services\OperationPriceJustificationPresenter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationPriceReportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_snapshot_shape_is_unchanged_without_policy_pricing_or_exclusions(): void
    {
        $operation = new OperationAggregateDto(id: 1, name: 'Распил', unit: 'м²', cost_per_unit: 100, quantity: 2, total_cost: 200);
        $this->assertArrayNotHasKey('pricing', $operation->toArray());

        $withPricing = new OperationAggregateDto(id: 1, name: 'Распил', pricing: ['mode' => 'policy', 'issues' => [], 'parts' => []]);
        $this->assertArrayHasKey('pricing', $withPricing->toArray());

        $report = new ReportDto(project: new ProjectMetaDto(id: 1, number: 'N', expert_name: '', address: '', waste_coefficient: 1.0, repair_coefficient: 1.0));
        $this->assertArrayNotHasKey('operation_exclusions', $report->toArray());

        $reportWithExclusion = new ReportDto(
            project: new ProjectMetaDto(id: 1, number: 'N', expert_name: '', address: '', waste_coefficient: 1.0, repair_coefficient: 1.0),
            operation_exclusions: [['operation_id' => 1, 'operation_name' => 'Распил', 'note' => 'Сам', 'excluded_at' => '2026-11-30']],
        );
        $this->assertArrayHasKey('operation_exclusions', $reportWithExclusion->toArray());
    }

    public function test_smeta_basis_partial_lists_sources_conversion_and_issues(): void
    {
        $html = preg_replace('/\s+/u', ' ', view('reports.partials.operation_price_basis', ['pricing' => $this->pricing()])->render());

        $this->assertStringContainsString('среднее по 2 источникам', $html);
        $this->assertStringContainsString('ООО «Раскрой-Урал»', $html);
        $this->assertStringContainsString('ИП Листов', $html);
        $this->assertStringContainsString('2800×2070', $html);
        $this->assertStringContainsString('разброс цен выше допустимого', $html);
    }

    public function test_presenter_attaches_evidence_files_and_section_renders(): void
    {
        $user = User::factory()->create();
        $record = EvidenceRecord::create([
            'uuid' => (string) Str::uuid(),
            'cost_component' => 'operation',
            'source_type' => 'document',
            'capture_method' => 'file_upload',
            'verification_status' => 'pending',
            'observed_price' => 600,
            'currency' => 'RUB',
            'created_by' => $user->id,
        ]);
        $asset = GenericEvidenceAsset::create([
            'uuid' => (string) Str::uuid(),
            'evidence_record_id' => $record->id,
            'asset_type' => 'screenshot',
            'file_path' => 'smeta/evidence/price.png',
            'storage_disk' => 's1',
            'original_filename' => 'прайс-ноябрь.png',
            'mime_type' => 'image/png',
            'file_size' => 10,
            'sha256' => str_repeat('a', 64),
            'uploaded_by' => $user->id,
        ]);

        $pricing = $this->pricing();
        $pricing['parts'][0]['used'][1]['evidence_record_id'] = $record->id;

        $presented = app(OperationPriceJustificationPresenter::class)->present([
            'operations' => [
                ['name' => 'Раскрой ЛДСП', 'quantity' => 4, 'unit' => 'м²', 'cost_per_unit' => 150, 'total_cost' => 600, 'pricing' => $pricing],
                ['name' => 'Без политики', 'quantity' => 1, 'unit' => 'шт.', 'cost_per_unit' => 10, 'total_cost' => 10],
            ],
            'operation_exclusions' => [
                ['operation_id' => 9, 'operation_name' => 'Сверление', 'note' => 'Присадку выполнял заказчик', 'excluded_at' => '2026-11-30'],
            ],
        ]);

        $this->assertCount(1, $presented['operations']);
        $sources = $presented['operations'][0]['parts'][0]['sources'];
        $this->assertSame([], $sources[0]['evidence_assets']);
        $this->assertSame($asset->id, $sources[1]['evidence_assets'][0]['id']);

        $html = preg_replace('/\s+/u', ' ', view('reports.partials.operation_price_justification', [
            'operationRows' => $presented['operations'],
            'operationExclusions' => $presented['exclusions'],
        ])->render());

        $this->assertStringContainsString('Обоснование цен операций', $html);
        $this->assertStringContainsString('Цена по базе цен', $html);
        $this->assertStringContainsString('прайс-ноябрь.png', $html);
        $this->assertStringContainsString('коэффициент вариации 33%', $html);
        $this->assertStringContainsString('Присадку выполнял заказчик', $html);
    }

    public function test_price_justification_pdf_renders_with_operation_section_and_old_snapshot(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'number' => 'REP-' . uniqid(),
            'expert_name' => 'Report Tester',
            'address' => 'Test',
        ]);

        foreach ([1 => ['operations' => [['name' => 'Раскрой', 'quantity' => 4, 'unit' => 'м²', 'cost_per_unit' => 150, 'total_cost' => 600, 'pricing' => $this->pricing()]]],
                  2 => ['operations' => [['name' => 'Раскрой', 'quantity' => 4, 'unit' => 'м²', 'cost_per_unit' => 150, 'total_cost' => 600]]]] as $number => $snapshot) {
            ProjectRevision::create([
                'project_id' => $project->id,
                'created_by_user_id' => $user->id,
                'number' => $number,
                'status' => 'locked',
                'snapshot_json' => json_encode(['price_justifications' => [], ...$snapshot]),
                'snapshot_hash' => hash('sha256', 'operation-report-' . $number),
                'locked_at' => now(),
            ]);

            $this->actingAs($user)
                ->get("/api/projects/{$project->id}/revisions/{$number}/price-justification.pdf")
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
        }
    }

    private function pricing(): array
    {
        return [
            'mode' => 'policy',
            'method' => 'mean',
            'issues' => ['high_variation'],
            'parts' => [[
                'material_id' => 5,
                'material_name' => 'ЛДСП 16 мм',
                'quantity' => 4,
                'price' => 150,
                'unit' => 'м²',
                'method' => 'mean',
                'issues' => ['high_variation'],
                'min' => 100,
                'max' => 200,
                'variation' => 0.3333,
                'legacy' => false,
                'rejected' => [],
                'used' => [
                    [
                        'id' => 1,
                        'organization_name' => 'ООО «Раскрой-Урал»',
                        'source_price' => 100,
                        'source_unit' => 'м²',
                        'price' => 100,
                        'observed_at' => '2026-11-02',
                        'region' => 'Свердловская область',
                        'is_documented' => true,
                        'source_url' => 'https://example.test/price',
                        'evidence_record_id' => null,
                    ],
                    [
                        'id' => 2,
                        'organization_name' => 'ИП Листов',
                        'source_price' => 1159.2,
                        'source_unit' => 'лист',
                        'price' => 200,
                        'conversion_formula' => '1 159,2 ₽/лист ÷ 5,796 м² (лист 2800×2070 мм) = 200 ₽/м²',
                        'observed_at' => '2026-11-20',
                        'region' => null,
                        'is_documented' => true,
                        'source_url' => null,
                        'evidence_record_id' => null,
                    ],
                ],
            ]],
        ];
    }
}
