<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureServiceConsoleAccess;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceConsoleAccessTest extends TestCase
{
    public function test_administrative_api_routes_have_the_owner_gate(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/') || str_starts_with($route->uri(), 'api/indices/admin/')) {
                $this->assertContains(EnsureServiceConsoleAccess::class, $route->gatherMiddleware(), $route->uri());
            }
        }
    }

    public function test_only_owner_can_open_administration_and_parser_settings(): void
    {
        // The parser is frozen by default; its owner gate still applies when enabled.
        config(['price_indices.enabled' => true, 'parser.enabled' => true]);
        $this->getJson('/api/admin/chat/profile')->assertUnauthorized();
        $this->getJson('/api/parsing/settings')->assertUnauthorized();
        $this->getJson('/api/indices/admin/datasets')->assertUnauthorized();

        foreach (['user', 'admin', 'superadmin'] as $role) {
            Sanctum::actingAs((new User())->forceFill(['id' => 2, 'role' => $role]));

            $this->getJson('/api/admin/chat/profile')->assertForbidden();
            $this->getJson('/api/admin/system/logs')->assertForbidden();
            $this->getJson('/api/parsing/settings')->assertForbidden();
            $this->getJson('/api/parsing/sessions/0')->assertForbidden();
            $this->getJson('/api/parser/urls/stats')->assertForbidden();
            $this->putJson('/api/parsing/settings', [])->assertForbidden();
            $this->getJson('/api/indices/admin/datasets')->assertForbidden();
        }

        Sanctum::actingAs((new User())->forceFill(['id' => 1, 'role' => 'user']));
        $this->getJson('/api/admin/chat/profile')->assertOk();
        $this->getJson('/api/parsing/settings')->assertOk();
    }
}
