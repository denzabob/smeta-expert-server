<?php

namespace App\Services\Expert;

use App\Models\Expert\ExpertDeadlineHistory;
use App\Models\Expert\ExpertProject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpertDeadlineExtensionService
{
    public function extend(ExpertProject $project, string $newDeadline, ?string $basisMaterialPublicId): ExpertDeadlineHistory
    {
        return DB::transaction(function () use ($project, $newDeadline, $basisMaterialPublicId) {
            $lockedProject = ExpertProject::query()->lockForUpdate()->findOrFail($project->id);
            $oldDeadline = $lockedProject->deadline_at?->toDateString();

            if ($oldDeadline !== null && $newDeadline <= $oldDeadline) {
                throw ValidationException::withMessages([
                    'new_deadline' => 'Новый срок должен быть позже установленного срока.',
                ]);
            }

            $basisMaterial = $basisMaterialPublicId
                ? $lockedProject->materials()->where('public_id', $basisMaterialPublicId)->firstOrFail()
                : null;

            $history = $lockedProject->deadlineHistory()->create([
                'old_deadline' => $oldDeadline,
                'new_deadline' => $newDeadline,
                'basis_material_id' => $basisMaterial?->id,
            ]);

            $lockedProject->deadline_at = $newDeadline;
            $lockedProject->save();

            return $history->load('basisMaterial');
        }, 3);
    }
}
