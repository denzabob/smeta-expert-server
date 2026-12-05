<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\Project;
use App\Models\ProjectPosition;
use App\Models\User;
use App\Services\Smeta\SmetaCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RepairOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_repair_operations_are_available_to_experts_with_application_guidance(): void
    {
        $unitsByName = [
            'Демонтаж мебели' => 'шт.',
            'Монтаж мебели' => 'шт.',
            'Доставка материалов и деталей' => 'рейс',
            'Выезд специалиста' => 'выезд',
            'Утилизация демонтированных деталей' => 'партия',
        ];

        foreach (User::factory()->count(2)->create() as $user) {
            $operations = $this->actingAs($user, 'sanctum')->getJson('/api/operations')->assertOk();
            $listed = collect($operations->json())->where('category', 'Устранение недостатков');

            foreach ($unitsByName as $name => $unit) {
                $operation = $listed->where('name', $name)->where('origin', 'system')->sole();
                $this->assertSame($unit, $operation['unit']);
                $this->assertSame(Operation::KIND_OTHER, $operation['operation_kind']);
                $this->assertSame(Operation::VISIBILITY_CURATED, $operation['visibility']);
                $this->assertNull($operation['user_id']);
                $this->assertNotEmpty($operation['description']);
            }
        }

        $this->getJson('/api/operation-catalog?search=' . urlencode('Доставка материалов'))
            ->assertOk()->assertJsonFragment(['name' => 'Доставка материалов и деталей', 'unit' => 'рейс']);
    }

    public function test_delivery_only_enters_estimate_when_added_manually_and_uses_project_rate(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'number' => 'REPAIR-' . uniqid(),
            'expert_name' => 'Эксперт',
            'address' => 'Тестовый объект',
        ]);
        $material = Material::create([
            'name' => 'Плита для проверки ремонтных операций',
            'article' => 'QA-REPAIR',
            'user_id' => $user->id,
            'type' => Material::TYPE_PLATE,
            'price_per_unit' => 100,
            'unit' => 'м²',
        ]);
        ProjectPosition::create([
            'project_id' => $project->id,
            'kind' => ProjectPosition::KIND_PANEL,
            'material_id' => $material->id,
            'length' => 1000,
            'width' => 1000,
            'quantity' => 5,
        ]);
        $delivery = Operation::query()->whereNull('user_id')->where('origin', 'system')
            ->where('name', 'Доставка материалов и деталей')->sole();
        $repairIds = Operation::query()->whereNull('user_id')->where('origin', 'system')
            ->where('category', 'Устранение недостатков')->pluck('id');
        $operationsUrl = "/api/projects/{$project->id}/operations";
        $calculator = app(SmetaCalculator::class);

        $this->actingAs($user, 'sanctum');
        $before = $this->getJson($operationsUrl)->assertOk()->json();
        $this->assertEmpty(collect($before)->whereIn('operation_id', $repairIds));
        $this->assertEmpty(collect($calculator->calculateOperationData($project))->whereIn('id', $repairIds));

        $this->postJson($operationsUrl, [
            'operation_id' => $delivery->id,
            'quantity' => 2,
            'note' => 'Два рейса по условиям поставки',
        ])->assertCreated();
        $unpriced = collect($this->getJson($operationsUrl)->assertOk()->json())->firstWhere('operation_id', $delivery->id);
        $this->assertFalse($unpriced['is_valid']);
        $this->assertNull($unpriced['total_cost']);

        $this->putJson("/api/projects/{$project->id}/operation-prices/{$delivery->id}", [
            'price' => 450,
            'note' => 'Цена за рейс по предложению перевозчика',
        ])->assertOk()->assertJsonPath('data.0.unit', 'рейс');

        $priced = collect($this->getJson($operationsUrl)->assertOk()->json())->whereIn('operation_id', $repairIds)->sole();
        $this->assertSame('manual', $priced['mode']);
        $this->assertEquals(2, $priced['quantity']);
        $this->assertEquals(900, $priced['total_cost']);

        $estimated = collect($calculator->calculateOperationData($project->fresh()))->whereIn('id', $repairIds)->sole();
        $this->assertTrue($estimated->is_manual);
        $this->assertSame('рейс', $estimated->unit);
        $this->assertSame(2.0, $estimated->quantity);
        $this->assertSame(900.0, $estimated->total_cost);
    }
}
