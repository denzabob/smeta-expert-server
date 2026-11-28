<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Models\Expert\ExpertProject;
use App\Services\Expert\ExpertSheetReferenceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SheetReferenceController extends Controller
{
    public function __invoke(Request $request, ExpertProject $project, ExpertSheetReferenceResolver $resolver): JsonResponse
    {
        $this->authorize('view', $project);
        $physical = $request->filled('material_id');
        $physicalOnly = Rule::prohibitedIf(! $physical);
        $input = $request->validate([
            'reference' => ['required_without:material_id', Rule::prohibitedIf($physical), 'string', 'max:100'],
            'material_id' => ['required_without:reference', 'uuid'],
            'page' => ['required_with:material_id', $physicalOnly, 'integer', 'min:1', 'max:4294967295'],
            'last_page' => ['sometimes', $physicalOnly, 'integer', 'min:1', 'max:4294967295'],
            'citation' => ['sometimes', $physicalOnly, 'string', 'max:100'],
        ]);

        if (isset($input['material_id'])) {
            return response()->json($resolver->resolvePhysical(
                $project, $input['material_id'], (int) $input['page'],
                (int) ($input['last_page'] ?? $input['page']), $input['citation'] ?? null,
            ));
        }

        return response()->json($resolver->resolveText($project, $input['reference']));
    }
}
