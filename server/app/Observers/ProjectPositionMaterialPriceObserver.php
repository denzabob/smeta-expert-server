<?php

namespace App\Observers;

use App\Models\ProjectMaterialPrice;
use App\Models\ProjectPosition;
use App\Services\ProjectMaterialPriceService;

class ProjectPositionMaterialPriceObserver
{
    public function __construct(private readonly ProjectMaterialPriceService $prices) {}

    public function created(ProjectPosition $position): void
    {
        $this->pinNewMaterials($position);
    }

    public function updated(ProjectPosition $position): void
    {
        if ($position->wasChanged(['kind', 'material_id', 'edge_material_id', 'edge_scheme'])) {
            $this->pinNewMaterials($position, $position->getRawOriginal());
        }
    }

    private function pinNewMaterials(ProjectPosition $position, array $original = []): void
    {
        if (!config('smeta.pricing.project_pins_enabled') || $position->kind === ProjectPosition::KIND_FACADE) {
            return;
        }

        $oldIsPanel = ($original['kind'] ?? null) !== ProjectPosition::KIND_FACADE;
        $plateId = (int) $position->material_id;
        $previousPlateId = $oldIsPanel ? (int) ($original['material_id'] ?? 0) : 0;
        if ($plateId > 0 && $plateId !== $previousPlateId) {
            $this->prices->pinFirstAssignment($position, ProjectMaterialPrice::ROLE_PLATE, $plateId);
        }

        $edgeId = $this->usesEdge($position->edge_scheme) ? (int) $position->edge_material_id : 0;
        $previousEdgeId = $oldIsPanel && $this->usesEdge($original['edge_scheme'] ?? null)
            ? (int) ($original['edge_material_id'] ?? 0)
            : 0;
        if ($edgeId > 0 && $edgeId !== $previousEdgeId) {
            $this->prices->pinFirstAssignment($position, ProjectMaterialPrice::ROLE_EDGE, $edgeId);
        }
    }

    private function usesEdge(?string $scheme): bool
    {
        return $scheme !== null && $scheme !== '' && $scheme !== 'none';
    }
}
