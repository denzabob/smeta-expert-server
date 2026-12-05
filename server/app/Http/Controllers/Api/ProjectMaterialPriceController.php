<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\UnitConversionMissingException;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\ProjectMaterialPriceChange;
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
        $enabled = (bool) config('smeta.pricing.project_pins_enabled');

        return response()->json([
            'enabled' => $enabled,
            'data' => $this->prices->listForProject($project)->map->toPricingArray(),
            ...($enabled ? ['changed_since_revision' => $this->prices->hasChangesSinceRevision($project)] : []),
        ]);
    }

    public function previewRefresh(Request $request, Project $project): JsonResponse
    {
        $this->authorize('view', $project);
        $this->requireEnabled();

        return response()->json(['data' => $this->prices->previewRefresh($project, $request->user())]);
    }

    public function applyRefresh(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);
        $this->requireEnabled();
        $input = $request->validate([
            'action' => ['required', Rule::in(['apply', 'save_check'])],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*' => ['required', 'array:pin_id,token'],
            'rows.*.pin_id' => ['required', 'integer', 'min:1', 'distinct'],
            'rows.*.token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $result = $this->prices->refreshChanges($project, $request->user(), $input['rows'], $input['action'] === 'apply');

        return response()->json([
            ...$result,
            'changed_since_revision' => $this->prices->hasChangesSinceRevision($project),
        ]);
    }

    public function changes(Project $project): JsonResponse
    {
        $this->authorize('view', $project);
        $this->requireEnabled();

        return response()->json(ProjectMaterialPriceChange::query()->with('actor:id,name')->where('project_id', $project->id)
            ->latest('id')->paginate(25));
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

    public function updatePlatePurchaseRule(Request $request, Project $project, int $materialId): JsonResponse
    {
        $this->authorize('update', $project);
        $this->requireEnabled();
        $input = $request->validate([
            'mode' => ['present', 'nullable', Rule::in([
                ProjectMaterialPrice::PURCHASE_BY_SHEET,
                ProjectMaterialPrice::PURCHASE_BY_AREA,
                ProjectMaterialPrice::PURCHASE_MIN_LOT,
            ])],
            'reason' => ['nullable', 'required_if:mode,by_sheet,by_area,min_lot', 'string', 'max:1000'],
            'min_sheets' => ['required_if:mode,min_lot', 'prohibited_unless:mode,min_lot', 'nullable', 'integer', 'min:1', 'max:1000000'],
        ], [
            'reason.required_if' => 'Укажите обоснование режима закупки.',
            'min_sheets.required_if' => 'Укажите минимальное число листов.',
        ]);

        return response()->json(['data' => $this->prices
            ->setPlatePurchaseRule($project, $request->user(), $materialId, $input)->toPricingArray()]);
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
            'index_series_url' => ['nullable', 'url:http,https', 'max:500', 'prohibited_if:source_kind,manual,aggregation'],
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
