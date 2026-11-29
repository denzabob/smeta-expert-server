<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectPosition;
use App\Models\User;
use App\Services\EdgeProcessingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ProjectPositionEdgeSchemeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_position_update_saves_both_dimensions_and_exact_edge_schemes(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'number' => 'EDGE-SCHEME-' . uniqid(),
            'expert_name' => 'Тест',
            'address' => 'Тест',
        ]);
        $position = ProjectPosition::create([
            'project_id' => $project->id,
            'kind' => ProjectPosition::KIND_PANEL,
            'quantity' => 1,
            'width' => 542,
            'length' => 1000,
            'edge_scheme' => 'none',
        ]);
        $url = "/api/project-positions/{$position->id}";
        $this->actingAs($user, 'sanctum');

        foreach (array_keys(EdgeProcessingService::ADDITIONAL_SCHEMES) as $scheme) {
            $this->putJson($url, ['width' => 1000, 'length' => 542, 'edge_scheme' => $scheme])
                ->assertOk()
                ->assertJsonPath('edge_scheme', $scheme);

            $this->assertDatabaseHas('project_positions', [
                'id' => $position->id,
                'width' => 1000,
                'length' => 542,
                'edge_scheme' => $scheme,
            ]);
        }
    }
}
