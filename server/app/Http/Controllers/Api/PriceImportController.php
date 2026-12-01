<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PriceImport;
use App\Models\PriceImportItem;
use App\Services\PriceImportService;
use App\Services\Storage\ObjectStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PriceImportController extends Controller
{
    public function __construct(
        private readonly PriceImportService $foundationService,
    ) {}

    /**
     * GET /api/price-imports
     */
    public function index(Request $request): JsonResponse
    {
        $imports = PriceImport::query()
            ->where('user_id', $request->user()->id)
            ->withCount([
                'items',
                'items as linked_count' => fn ($query) => $query->where('status', PriceImportItem::STATUS_LINKED),
                'items as pending_count' => fn ($query) => $query->where('status', PriceImportItem::STATUS_PENDING),
            ])
            ->latest()
            ->limit(20)
            ->get();

        return response()->json([
            'imports' => $imports->map(fn (PriceImport $priceImport) => [
                'id' => $priceImport->id,
                'type' => $priceImport->type,
                'status' => $priceImport->status,
                'created_at' => $priceImport->created_at?->toDateTimeString(),
                'items_count' => (int) $priceImport->items_count,
                'linked_count' => (int) $priceImport->linked_count,
                'pending_count' => (int) $priceImport->pending_count,
            ])->values()->all(),
        ]);
    }

    /**
     * POST /api/price-imports
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['nullable', 'file', 'mimes:xlsx,xls,ods,csv,txt'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.name' => ['required_with:items', 'string', 'max:255'],
            'items.*.value' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit' => ['required_with:items', 'string', 'max:40'],
            'items.*.parsed_operation_hint' => ['nullable', 'string', 'max:255'],
            'organization_name' => ['nullable', 'string', 'max:255'],
            'price_date' => ['nullable', 'date', 'before_or_equal:today'],
            'source_url' => ['nullable', 'url', 'max:2000'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'visibility' => ['nullable', 'in:shared,private'],
            // Column mapping of an uploaded table (from the preview step).
            'mapping' => ['nullable', 'array'],
            'mapping.name' => ['nullable', 'integer', 'min:0', 'max:39'],
            'mapping.price' => ['nullable', 'integer', 'min:0', 'max:39'],
            'mapping.unit' => ['nullable', 'integer', 'min:0', 'max:39'],
            'mapping.note' => ['nullable', 'integer', 'min:0', 'max:39'],
            'header_row_index' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'sheet_index' => ['nullable', 'integer', 'min:0', 'max:100'],
            'default_unit' => ['nullable', 'string', 'max:40'],
        ]);

        if (!$request->hasFile('file') && empty($validated['items'])) {
            return response()->json([
                'message' => 'Нужно передать файл или список items.',
            ], 422);
        }

        try {
            $priceImport = $this->foundationService->create(
                $request->user(),
                $validated,
                $request->file('file'),
            );

            return response()->json([
                'import' => $this->formatFoundationImport($priceImport),
            ], 201);
        } catch (\App\Services\Storage\StorageQuotaException|\App\Services\Storage\ObjectStorageException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /api/price-imports/{id}/items
     */
    /**
     * POST /api/price-imports/preview — first rows of a price list file and a suggested
     * column mapping. Nothing is stored.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,ods,csv,txt'],
            'sheet_index' => ['nullable', 'integer', 'min:0', 'max:100'],
            'organization_name' => ['nullable', 'string', 'max:255'],
        ], [
            'file.mimes' => 'Поддерживаются файлы Excel (xlsx, xls), ODS, CSV и TXT.',
            'file.max' => 'Файл не должен превышать 10 МБ.',
        ]);

        try {
            return response()->json($this->foundationService->preview(
                $request->user(),
                $request->file('file'),
                (int) ($validated['sheet_index'] ?? 0),
                $validated['organization_name'] ?? null,
            ));
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function items(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:' . implode(',', [
                PriceImportItem::STATUS_PENDING,
                PriceImportItem::STATUS_LINKED,
                PriceImportItem::STATUS_IGNORED,
            ])],
        ]);

        $priceImport = PriceImport::query()
            ->whereKey($id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $itemsQuery = $priceImport->items()
            ->orderByDesc('id');

        if (!empty($validated['status'])) {
            $itemsQuery->where('status', $validated['status']);
        }

        $items = $itemsQuery->with('operation:id,name,unit')->get();
        $suggestions = app(\App\Services\PriceImport\ImportMatchSuggester::class)
            ->suggest($priceImport, $items, (int) $request->user()->id);

        return response()->json([
            'import' => [
                'id' => $priceImport->id,
                'type' => $priceImport->type,
                'status' => $priceImport->status,
                'organization_name' => $priceImport->organization_name,
            ],
            'items' => $items
                ->map(fn ($item) => [
                    ...$this->formatFoundationItem($item),
                    'operation_name' => $item->operation?->name,
                    'suggestions' => $suggestions[$item->id] ?? [],
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * POST /api/price-imports/{id}/bind-suggested — bind every pending row whose best
     * suggestion is confident (a previous binding) and needs no conversion factor.
     */
    public function bindSuggested(Request $request, int $id): JsonResponse
    {
        $priceImport = PriceImport::query()
            ->whereKey($id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return response()->json($this->foundationService->bindSuggested($request->user(), $priceImport));
    }

    /**
     * POST /api/price-import-items/{id}/bind
     */
    public function bindItem(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'operation_id' => ['required', 'integer', 'exists:operations,id'],
            // How many operation units are in one import unit (when the units differ).
            'conversion_factor' => ['nullable', 'numeric', 'gt:0'],
        ]);

        try {
            $item = $this->foundationService->bindItem(
                $request->user(),
                $id,
                (int) $validated['operation_id'],
                isset($validated['conversion_factor']) ? (float) $validated['conversion_factor'] : null,
            );

            return response()->json([
                'item' => $this->formatFoundationItem($item),
            ]);
        } catch (ModelNotFoundException $exception) {
            abort(404);
        } catch (AuthorizationException $exception) {
            abort(403, $exception->getMessage());
        } catch (\App\Exceptions\ImportUnitMismatchException $exception) {
            // Units differ: the UI asks how many operation units are in one import unit.
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'unit_mismatch',
                'item_unit' => $exception->itemUnit,
                'operation_unit' => $exception->operationUnit,
            ], 422);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/price-import-items/{id}/ignore
     */
    public function ignoreItem(Request $request, int $id): JsonResponse
    {
        try {
            $item = $this->foundationService->ignoreItem(
                $request->user(),
                $id,
            );
        } catch (ModelNotFoundException $exception) {
            abort(404);
        }

        return response()->json([
            'item' => $this->formatFoundationItem($item),
        ]);
    }

    public function downloadFoundationFile(Request $request, int $id, ObjectStorage $storage)
    {
        $priceImport = PriceImport::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        abort_unless($priceImport->file_path, 404);

        return $storage->downloadResponse(
            $priceImport->storage_disk ?: 'local',
            $priceImport->file_path,
            'price-import-' . $priceImport->id . '.' . (pathinfo($priceImport->file_path, PATHINFO_EXTENSION) ?: 'xlsx'),
        );
    }

    private function formatFoundationImport(PriceImport $priceImport): array
    {
        return [
            'id' => $priceImport->id,
            'user_id' => $priceImport->user_id,
            'type' => $priceImport->type,
            'status' => $priceImport->status,
            'download_url' => $priceImport->file_path ? url("/api/price-imports/{$priceImport->id}/file") : null,
            'organization_name' => $priceImport->organization_name,
            'price_date' => $priceImport->price_date?->toDateString(),
            'source_url' => $priceImport->source_url,
            'region_id' => $priceImport->region_id,
            'visibility' => $priceImport->visibility,
            'created_at' => $priceImport->created_at?->toDateTimeString(),
            'items' => $priceImport->items
                ->map(fn ($item) => $this->formatFoundationItem($item))
                ->values()
                ->all(),
        ];
    }

    private function formatFoundationItem(PriceImportItem $item): array
    {
        return [
            'id' => $item->id,
            'import_id' => $item->import_id,
            'operation_id' => $item->operation_id,
            'name' => $item->name,
            'value' => $item->value !== null ? (float) $item->value : null,
            'unit' => $item->unit,
            'parsed_operation_hint' => $item->parsed_operation_hint,
            'status' => $item->status,
        ];
    }
}
