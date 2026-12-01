<?php

namespace App\Policies;

use App\Models\Material;
use App\Models\User;

class MaterialPolicy
{
    public function view(User $user, Material $material): bool
    {
        return $user->isAdmin()
            || Material::query()->visibleTo($user->id)->whereKey($material->id)->exists();
    }

    public function viewCatalog(User $user, Material $material): bool
    {
        return $material->user_id === $user->id
            || $user->isAdmin()
            || Material::query()->inPublicCatalog()->whereKey($material->id)->exists();
    }

    public function updatePrice(User $user, Material $material): bool
    {
        return $user->isAdmin()
            || $material->user_id === $user->id
            || $material->curator_user_id === $user->id;
    }

    public function recalculateTrust(User $user, Material $material): bool
    {
        return $this->updatePrice($user, $material);
    }

    public function manageLegacyRecord(User $user, Material $material): bool
    {
        return $material->user_id === $user->id
            || ($material->origin === 'parser' && $this->updatePrice($user, $material));
    }
}
