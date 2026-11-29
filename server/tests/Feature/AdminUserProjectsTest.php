<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminUserProjectsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_can_read_selected_users_projects_and_contents(): void
    {
        $admin = $this->serviceOwner();
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = $this->makeProject($user, 'Тестовая смета');
        $regionId = DB::table('regions')->insertGetId([
            'region_name' => 'Регион для проверки просмотра',
            'capital_city' => 'Тестовый город',
        ]);
        $project->update(['region_id' => $regionId]);
        $archived = $this->makeProject($user, 'Архивная смета');
        $archived->forceFill(['archived_at' => now()])->save();
        $otherProject = $this->makeProject($otherUser, 'Чужая смета');
        $prefix = "/api/admin/system/users/{$user->id}/projects";

        $project->positions()->create([
            'kind' => 'panel', 'custom_name' => 'Полка', 'width' => 400, 'length' => 800, 'quantity' => 2,
        ]);
        $operation = Operation::create(['user_id' => $user->id, 'name' => 'Сверление', 'category' => 'drilling', 'unit' => 'шт']);
        $project->manualOperations()->create(['operation_id' => $operation->id, 'quantity' => 4]);
        $project->fittings()->create(['name' => 'Петля', 'unit' => 'шт', 'quantity' => 2, 'unit_price' => 80]);
        $project->laborWorks()->create(['title' => 'Сборка', 'hours' => 2, 'rate_per_hour' => 500]);
        $project->expenses()->create(['name' => 'Доставка', 'amount' => 200]);
        $project->revisions()->create([
            'number' => 1, 'status' => 'locked', 'snapshot_json' => '{}', 'snapshot_hash' => hash('sha256', '{}'),
            'created_by_user_id' => $user->id,
        ]);

        $this->actingAs($admin, 'sanctum');
        $this->getJson($prefix)
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonFragment(['public_id' => $project->public_id, 'positions_count' => 1])
            ->assertJsonFragment(['public_id' => $archived->public_id])
            ->assertJsonMissing(['public_id' => $otherProject->public_id]);

        $response = $this->getJson("$prefix/{$project->public_id}")
            ->assertOk()
            ->assertJsonPath('project.number', 'Тестовая смета')
            ->assertJsonPath('project.region', 'Регион для проверки просмотра')
            ->assertJsonPath('positions.0.name', 'Полка')
            ->assertJsonPath('operations.0.name', 'Сверление')
            ->assertJsonPath('fittings.0.name', 'Петля')
            ->assertJsonPath('labor_works.0.title', 'Сборка')
            ->assertJsonPath('expenses.0.name', 'Доставка')
            ->assertJsonPath('revisions.0.number', 1)
            ->assertJsonMissingPath('revisions.0.snapshot_json');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->getJson("$prefix/{$archived->public_id}")
            ->assertOk()
            ->assertJsonPath('project.region', null);
        $this->getJson("$prefix/{$otherProject->public_id}")->assertNotFound();
        $this->patchJson("$prefix/{$project->public_id}", ['number' => 'Изменено'])->assertMethodNotAllowed();
        $this->assertSame('Тестовая смета', $project->fresh()->number);

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id, 'target_user_id' => $user->id, 'action' => 'view_user_project',
        ]);
    }

    public function test_guest_and_other_admin_role_cannot_read_projects_in_admin_console(): void
    {
        $this->serviceOwner();
        $user = User::factory()->create(['role' => 'admin']);
        $project = $this->makeProject($user, 'Мой проект');
        $prefix = "/api/admin/system/users/{$user->id}/projects";

        $this->getJson($prefix)->assertUnauthorized();
        $this->actingAs($user, 'sanctum');
        $this->getJson($prefix)->assertForbidden();
        $this->getJson("$prefix/{$project->public_id}")->assertForbidden();
        $this->getJson("/api/projects/{$project->public_id}")->assertOk();
    }

    private function makeProject(User $user, string $number): Project
    {
        return Project::create([
            'user_id' => $user->id, 'number' => $number, 'expert_name' => 'Тест', 'address' => 'Тест',
        ]);
    }
}
