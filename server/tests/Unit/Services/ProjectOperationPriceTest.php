<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\OperationPriceObservation;
use App\Models\Project;
use App\Models\ProjectOperationPrice;
use App\Models\ProjectPosition;
use App\Models\User;
use App\Services\Smeta\SmetaCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ProjectOperationPriceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['smeta.cutting_pilot_enabled' => false]);
    }

    public function test_pin_current_fixes_price_and_reports_drift(): void
    {
        [$user, $operation, $project] = $this->projectWithCutting();
        $this->observation($user, $operation, 100);
        $this->observation($user, $operation, 120);

        $this->assertSame(110.0, $this->row($project, $operation)->cost_per_unit);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/projects/{$project->id}/operation-prices/pin-current")
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('pins.0.price', 110)
            ->assertJsonPath('pins.0.source_mode', ProjectOperationPrice::SOURCE_POLICY)
            ->assertJsonCount(2, 'pins.0.sample.used');

        // A new, much higher price in the base no longer moves the estimate.
        $this->observation($user, $operation, 400);
        $row = $this->row($project, $operation);

        $this->assertSame(110.0, $row->cost_per_unit);
        $this->assertSame('pinned', $row->pricing['mode']);
        $this->assertContains('pinned_differs', $row->pricing['issues']);
        $this->assertSame(round(620 / 3, 4), $row->pricing['parts'][0]['current_price']);

        // Pinning again does not duplicate.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/projects/{$project->id}/operation-prices/pin-current")
            ->assertOk()
            ->assertJsonPath('created', 0);

        // Unpin: back to the current price.
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/projects/{$project->id}/operation-prices/{$operation->id}")
            ->assertNoContent();
        $this->assertSame(round(620 / 3, 4), $this->row($project, $operation)->cost_per_unit);
    }

    public function test_manual_project_price_requires_note(): void
    {
        [$user, $operation, $project] = $this->projectWithCutting();

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-prices/{$operation->id}", ['price' => 95])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-prices/{$operation->id}", [
                'price' => 95,
                'note' => 'Договорная цена цеха по письму от 12.11',
            ])
            ->assertOk()
            ->assertJsonPath('data.0.source_mode', ProjectOperationPrice::SOURCE_MANUAL);

        $row = $this->row($project, $operation);
        $this->assertSame(95.0, $row->cost_per_unit);
        $this->assertSame('pinned', $row->pricing['mode']);
    }

    public function test_pinned_price_applies_even_when_policy_is_disabled(): void
    {
        [$user, $operation, $project] = $this->projectWithCutting(['enabled' => false]);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-prices/{$operation->id}", [
                'price' => 77,
                'note' => 'Цена эксперта',
            ])
            ->assertOk();

        $this->assertSame(77.0, $this->row($project, $operation)->cost_per_unit);
    }

    public function test_exclusion_removes_automatic_rows_and_can_be_reverted(): void
    {
        [$user, $operation, $project] = $this->projectWithCutting();
        $this->observation($user, $operation, 100);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-exclusions/{$operation->id}", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-exclusions/{$operation->id}", ['note' => 'Раскрой выполнял заказчик'])
            ->assertOk()
            ->assertJsonPath('data.status', ProjectOperationPrice::STATUS_EXCLUDED);

        $this->assertNull(collect(app(SmetaCalculator::class)->calculateOperationData($project->fresh()))
            ->firstWhere('id', $operation->id));

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/projects/{$project->id}/operation-prices")
            ->assertOk()
            ->assertJsonPath('exclusions.0.note', 'Раскрой выполнял заказчик');

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/projects/{$project->id}/operation-exclusions/{$operation->id}")
            ->assertNoContent();

        $this->assertNotNull($this->row($project, $operation));
    }

    public function test_other_user_cannot_change_project_prices(): void
    {
        [, $operation, $project] = $this->projectWithCutting();
        $stranger = User::factory()->create();

        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/projects/{$project->id}/operation-prices/pin-current")
            ->assertForbidden();

        $this->actingAs($stranger, 'sanctum')
            ->putJson("/api/projects/{$project->id}/operation-exclusions/{$operation->id}", ['note' => 'x'])
            ->assertForbidden();
    }

    // ---------------------------------------------------------------

    /**
     * @return array{0: User, 1: Operation, 2: Project}
     */
    private function projectWithCutting(?array $policy = ['min_sources' => 1]): array
    {
        $user = User::factory()->create();
        $operationId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/operations', [
                'name' => 'Раскрой ' . uniqid(),
                'category' => 'cutting',
                'operation_kind' => Operation::KIND_CUTTING,
                'unit' => 'м²',
            ])
            ->assertCreated()
            ->json('id');

        $project = Project::create([
            'user_id' => $user->id,
            'number' => 'PIN-' . uniqid(),
            'expert_name' => 'Pin Tester',
            'address' => 'Test',
        ]);
        $project->forceFill(['operation_price_policy' => $policy])->save();

        $material = Material::create([
            'user_id' => $user->id,
            'origin' => 'user',
            'name' => 'ЛДСП ' . uniqid(),
            'article' => 'PIN-' . uniqid(),
            'type' => Material::TYPE_PLATE,
            'unit' => 'м²',
            'price_per_unit' => 1000,
            'length_mm' => 2800,
            'width_mm' => 2070,
            'thickness' => 16,
            'waste_factor' => 1.0,
        ]);

        ProjectPosition::create([
            'project_id' => $project->id,
            'kind' => ProjectPosition::KIND_PANEL,
            'material_id' => $material->id,
            'quantity' => 1,
            'width' => 1000,
            'length' => 1000,
        ]);

        return [$user, Operation::query()->findOrFail($operationId), $project->fresh()];
    }

    private function observation(User $user, Operation $operation, float $price): void
    {
        OperationPriceObservation::create([
            'operation_id' => $operation->id,
            'observed_by_user_id' => $user->id,
            'visibility' => OperationPriceObservation::VISIBILITY_PRIVATE,
            'origin' => OperationPriceObservation::ORIGIN_MANUAL,
            'organization_name' => 'Организация ' . uniqid(),
            'source_price' => $price,
            'source_unit' => 'м²',
            'currency' => 'RUB',
            'conversion_method' => OperationPriceObservation::CONVERSION_IDENTITY,
            'conversion_factor' => 1,
            'price_per_unit' => $price,
            'observed_at' => now()->subDays(3),
            'source_url' => 'https://example.test/' . uniqid(),
            'is_documented' => true,
        ]);
    }

    private function row(Project $project, Operation $operation): ?\App\Dto\OperationAggregateDto
    {
        return collect(app(SmetaCalculator::class)->calculateOperationData($project->fresh()))
            ->firstWhere('id', $operation->id);
    }
}
