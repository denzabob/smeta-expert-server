<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Models\Expert\ExpertProjectMaterial;
use App\Services\Expert\ExpertMaterialSheetService;
use App\Services\Expert\ExpertMaterialSheetRecognition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MaterialSheetController extends Controller
{
    public function __construct(
        private readonly ExpertMaterialSheetService $sheets,
        private readonly ExpertMaterialSheetRecognition $recognition,
    ) {}

    public function show(ExpertProjectMaterial $material): JsonResponse
    {
        $this->authorize('view', $material->project);
        abort_unless(strtolower((string) $material->extension) === 'pdf', 404);

        return response()->json($this->sheets->read($material));
    }

    public function update(Request $request, ExpertProjectMaterial $material): JsonResponse
    {
        $this->authorize('update', $material->project);
        abort_unless(strtolower((string) $material->extension) === 'pdf', 404);

        $range = $request->input('action') === 'fill_range';
        $set = $request->input('action') === 'set';
        $numbered = $set && in_array($request->input('side'), ['front', 'back'], true);
        $max = ExpertMaterialSheetService::MAX_SHEET_NUMBER;
        $input = $request->validate([
            'action' => ['required', Rule::in(['set', 'clear', 'fill_range', 'accept_recognized'])],
            'volume_id' => ['required', 'uuid'],
            'revision' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
            'page_number' => [Rule::excludeIf($range), 'required', 'integer', 'min:1', 'max:'.$max],
            'side' => [Rule::excludeIf(! $set), 'required', Rule::in(['front', 'back', 'unnumbered'])],
            'sheet_number' => [Rule::excludeIf(! $numbered), 'required', 'integer', 'min:1', 'max:'.$max],
            'from_page' => [Rule::excludeIf(! $range), 'required', 'integer', 'min:1', 'max:'.$max],
            'to_page' => [Rule::excludeIf(! $range), 'required', 'integer', 'min:1', 'max:'.$max],
            'start_sheet' => [Rule::excludeIf(! $range), 'required', 'integer', 'min:1', 'max:'.$max],
            'overwrite' => [Rule::excludeIf(! $range), 'sometimes', 'boolean'],
            'recognition_id' => [Rule::excludeIf($request->input('action') !== 'accept_recognized'), 'required', 'uuid'],
        ]);

        return response()->json($this->sheets->write($material, $input));
    }

    public function recognitionStatus(ExpertProjectMaterial $material): JsonResponse
    {
        $this->authorize('update', $material->project);
        abort_unless(strtolower((string) $material->extension) === 'pdf', 404);

        return response()->json(['result' => $this->publicRecognition($this->recognition->status($material))]);
    }

    public function startRecognition(Request $request, ExpertProjectMaterial $material): JsonResponse
    {
        $this->authorize('update', $material->project);
        abort_unless(strtolower((string) $material->extension) === 'pdf', 404);
        $input = $request->validate(['volume_id' => ['required', 'uuid']]);
        $result = $this->recognition->enqueue($material, $input['volume_id']);

        return response()->json(
            ['result' => $this->publicRecognition($result)],
            in_array($result['status'], ['queued', 'running'], true) ? 202 : 200,
        );
    }

    private function publicRecognition(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }
        $result['proposals'] = array_values(array_map(static fn (array $proposal) => [
            'page_number' => $proposal['page_number'],
            'sheet_number' => $proposal['sheet_number'],
            'side' => $proposal['side'],
        ], $result['proposals']));

        return $result;
    }
}
