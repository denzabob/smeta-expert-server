<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function serviceOwner(string $role = 'admin'): User
    {
        $owner = User::find(1) ?? User::factory()->create(['id' => 1, 'role' => $role]);
        $owner->role = $role;

        return $owner;
    }
}
