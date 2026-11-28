<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use App\Services\Expert\ExpertPdfPageLegacyOcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MaterialPageReviewController extends Controller
{
    public function __construct(private readonly ExpertPdfPageLegacyOcrService $legacyOcr) {}

    public function show(ExpertProjectMaterial $material, int $pageNumber): JsonResponse
    {
        $this->authorize('update', $material->project);

        return response()->json($this->payload($this->page($material, $pageNumber)));
    }

    public function alternativeOcr(ExpertProjectMaterial $material, int $pageNumber): JsonResponse
    {
        $this->authorize('update', $material->project);

        return response()->json(['result' => $this->legacyOcr->status($material, $this->page($material, $pageNumber))]);
    }

    public function startAlternativeOcr(ExpertProjectMaterial $material, int $pageNumber): JsonResponse
    {
        $this->authorize('update', $material->project);
        $result = $this->legacyOcr->enqueue($material, $this->page($material, $pageNumber));
        if ($result === null) {
            return response()->json(['message' => 'Повторное распознавание этой страницы недоступно.'], 409);
        }

        $status = in_array($result['status'], ['queued', 'running'], true) ? 202 : 200;

        return response()->json(['result' => $result], $status);
    }

    public function update(Request $request, ExpertProjectMaterial $material, int $pageNumber): JsonResponse
    {
        $this->authorize('update', $material->project);
        $page = $this->page($material, $pageNumber);
        $data = $request->validate([
            'action' => ['required', Rule::in(['correct', 'mark_uninformative', 'reopen'])],
            'revision' => ['required', 'integer', 'min:0'],
            'text' => ['required_if:action,correct', 'nullable', 'string', 'max:'.max(1, (int) config('expert.material_page_processing.max_page_text_chars', 200000))],
        ]);

        $changes = ['review_status' => match ($data['action']) {
            'correct' => 'corrected',
            'mark_uninformative' => 'uninformative',
            'reopen' => null,
        }];
        if ($data['action'] === 'correct') {
            $changes['review_text'] = $data['text'];
        }

        $updated = ExpertMaterialPage::query()->whereKey($page->id)
            ->where('review_revision', $data['revision'])
            ->increment('review_revision', 1, $changes);
        if ($updated === 0) {
            return response()->json([
                'code' => 'EXPERT_PAGE_REVIEW_CONFLICT',
                'message' => 'Страница уже изменена. Откройте её снова, чтобы загрузить последние правки.',
            ], 409);
        }

        return response()->json($this->payload($page->refresh()));
    }

    private function page(ExpertProjectMaterial $material, int $pageNumber): ExpertMaterialPage
    {
        return $material->pages()->where('page_number', $pageNumber)->firstOrFail();
    }

    private function payload(ExpertMaterialPage $page): array
    {
        return [
            'status' => $page->review_status,
            'revision' => (int) $page->review_revision,
            'text' => $page->review_text ?? $page->text_content ?? '',
        ];
    }
}
