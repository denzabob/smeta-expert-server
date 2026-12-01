<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\UnitConversionMissingException;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Services\ProjectMaterialPriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class ProjectMaterialPriceController extends Controller
{
    public function __construct(private readonly ProjectMaterialPriceService $prices) {}

    public function index(Project $project): JsonResponse
    {
        $this->authorize('view', $project);

        return response()->json([
            'enabled' => (bool) config('smeta.pricing.project_pins_enabled'),
            'data' => $this->prices->listForProject($project)->map->toPricingArray(),
        ]);
    }

    public function pinCurrent(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);
        $this->requireEnabled();

        return response()->json([
            'enabled' => true,
            'data' => $this->prices->pinCurrent($project, $request->user())->map->toPricingArray(),
        ]);
    }

    public function sources(Request $request, Project $project, string $role, int $materialId): JsonResponse
    {
        $this->authorize('view', $project);
        $this->requireEnabled();

        return response()->json(['data' => $this->prices->candidates($project, $request->user(), $role, $materialId)]);
    }

    public function candidates(Request $request, Project $project, string $role, int $materialId): JsonResponse
    {
        $this->authorize('view', $project);
        $this->requireEnabled();

        return response()->json($this->prices->resolution($project, $request->user(), $role, $materialId));
    }

    public function update(Request $request, Project $project, string $role, int $materialId): JsonResponse
    {
        $this->authorize('update', $project);
        $this->requireEnabled();
        $input = $request->validate([
            'source_kind' => ['required', Rule::in([
                ProjectMaterialPrice::SOURCE_CATALOG, ProjectMaterialPrice::SOURCE_OBSERVATION,
                ProjectMaterialPrice::SOURCE_PRICE_LIST, ProjectMaterialPrice::SOURCE_MANUAL,
                ProjectMaterialPrice::SOURCE_AGGREGATION,
            ])],
            'source_id' => ['required_if:source_kind,observation,price_list_row', 'nullable', 'integer', 'min:1'],
            'price' => ['required_if:source_kind,manual', 'nullable', 'numeric', 'decimal:0,4', 'between:0.0001,9999999999.9999'],
            'source_unit' => ['nullable', 'string', 'max:50'],
            'conversion_factor' => ['nullable', 'numeric', 'decimal:0,6', 'between:0.000001,999999999999.999999'],
            'note' => ['nullable', 'required_with:conversion_factor', 'string', 'max:1000'],
            'excluded_candidates' => ['sometimes', 'array', 'max:100'],
            'excluded_candidates.*' => ['required', 'array:source_kind,source_id,note'],
            'excluded_candidates.*.source_kind' => ['required', Rule::in([
                ProjectMaterialPrice::SOURCE_CATALOG, ProjectMaterialPrice::SOURCE_OBSERVATION,
                ProjectMaterialPrice::SOURCE_PRICE_LIST,
            ])],
            'excluded_candidates.*.source_id' => ['nullable', 'integer', 'min:1'],
            'excluded_candidates.*.note' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $pin = $this->prices->pin($project, $request->user(), $role, $materialId, $input);
        } catch (UnitConversionMissingException $exception) {
            return response()->json([
                'code' => 'unit_conversion_missing',
                'message' => $exception->getMessage(),
            ], 409);
        }

        return response()->json(['data' => $pin->toPricingArray()]);
    }

    public function destroy(Project $project, string $role, int $materialId): Response
    {
        $this->authorize('update', $project);
        $this->requireEnabled();
        $this->prices->unpin($project, $role, $materialId);

        return response()->noContent();
    }

    private function requireEnabled(): void
    {
        abort_unless(config('smeta.pricing.project_pins_enabled'), 404);
    }
}
