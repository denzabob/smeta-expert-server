<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Operation;
use App\Services\OperationCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationCatalogController extends Controller
{
    public function __construct(private readonly OperationCatalogService $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', 'string', 'in:' . implode(',', Operation::allowedKinds())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return response()->json($this->catalog->list(
            (int) $request->user()->id,
            $validated['search'] ?? null,
            $validated['kind'] ?? null,
            (int) ($validated['limit'] ?? 50),
        ));
    }

    public function publish(Request $request, Operation $operation): JsonResponse
    {
        return response()->json($this->catalog->publish($operation, (int) $request->user()->id));
    }

    public function unpublish(Request $request, Operation $operation): JsonResponse
    {
        return response()->json($this->catalog->unpublish($operation, (int) $request->user()->id));
    }

    public function link(Request $request, Operation $operation): JsonResponse
    {
        $validated = $request->validate([
            'catalog_operation_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        $userId = (int) $request->user()->id;
        $result = $validated['catalog_operation_id'] === null
            ? $this->catalog->unlink($operation, $userId)
            : $this->catalog->link($operation, (int) $validated['catalog_operation_id'], $userId);

        return response()->json($result->load('catalogOperation:id,name,unit,operation_kind,visibility'));
    }

    // ---- Administrator ----

    public function curate(Request $request, Operation $operation): JsonResponse
    {
        $validated = $request->validate(['curated' => ['required', 'boolean']]);

        return response()->json($this->catalog->setCurated($operation, (bool) $validated['curated']));
    }

    public function merge(Request $request, Operation $operation): JsonResponse
    {
        $validated = $request->validate(['target_id' => ['required', 'integer', 'min:1']]);
        $target = Operation::query()->findOrFail($validated['target_id']);

        $result = $this->catalog->merge($operation, $target);

        return response()->json([
            'moved_links' => $result['moved_links'],
            'source_id' => $result['source']->id,
            'target_id' => $result['target']->id,
        ]);
    }
}
