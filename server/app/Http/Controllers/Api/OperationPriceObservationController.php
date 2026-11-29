<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Operation;
use App\Models\OperationPriceObservation;
use App\Services\OperationAccessService;
use App\Services\OperationPriceObservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OperationPriceObservationController extends Controller
{
    public function __construct(
        private readonly OperationPriceObservationService $observations,
        private readonly OperationAccessService $access,
    ) {}

    public function index(Request $request, Operation $operation): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $this->access->ensureReadable($operation, $userId);

        return response()->json([
            'operation_id' => $operation->id,
            'unit' => $operation->unit,
            'observations' => $this->observations->visibleFor($operation, $userId)
                ->map(fn (OperationPriceObservation $o) => $this->observations->format($o, $userId))
                ->values(),
            'market_hint' => $this->observations->marketHint($operation, $userId),
        ]);
    }

    public function store(Request $request, Operation $operation): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $this->access->ensureReadable($operation, $userId);

        $validated = $request->validate([
            'organization_name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'gt:0'],
            'source_unit' => ['required', 'string', 'max:50'],
            'conversion_factor' => ['nullable', 'numeric', 'gt:0'],
            'observed_at' => ['nullable', 'date', 'before_or_equal:today'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'visibility' => ['nullable', 'in:' . OperationPriceObservation::VISIBILITY_SHARED . ',' . OperationPriceObservation::VISIBILITY_PRIVATE],
            'source_url' => ['nullable', 'url', 'max:2000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'note' => ['nullable', 'string', 'max:2000'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,gif,pdf,xls,xlsx,csv,doc,docx,html,htm,txt'],
        ], [
            'organization_name.required' => 'Укажите организацию — источник цены.',
            'price.required' => 'Укажите цену.',
            'price.gt' => 'Цена должна быть больше нуля.',
            'source_unit.required' => 'Укажите единицу цены в источнике.',
            'source_url.url' => 'Введите корректную ссылку (https://…).',
            'files.*.max' => 'Файл не должен превышать 10 МБ.',
            'files.*.mimes' => 'Поддерживаются изображения, PDF, Excel, Word, HTML и текст.',
            'observed_at.before_or_equal' => 'Дата цены не может быть в будущем.',
        ]);

        $observation = $this->observations->createManual(
            $operation,
            $userId,
            $validated,
            array_values($request->file('files', [])),
        );

        return response()->json(
            $this->observations->format($observation->load(['region:id,name', 'evidenceRecord.assets']), $userId),
            201,
        );
    }

    public function update(Request $request, OperationPriceObservation $observation): JsonResponse
    {
        $validated = $request->validate([
            'visibility' => ['required', 'in:' . OperationPriceObservation::VISIBILITY_SHARED . ',' . OperationPriceObservation::VISIBILITY_PRIVATE],
        ]);

        $userId = (int) $request->user()->id;
        $observation = $this->observations->setVisibility($observation, $userId, $validated['visibility']);

        return response()->json(
            $this->observations->format($observation->load(['region:id,name', 'evidenceRecord.assets']), $userId),
        );
    }

    public function destroy(Request $request, OperationPriceObservation $observation): Response
    {
        $this->observations->delete($observation, (int) $request->user()->id);

        return response()->noContent();
    }
}
