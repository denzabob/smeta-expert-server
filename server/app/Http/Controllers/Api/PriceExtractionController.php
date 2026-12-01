<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionRow;
use App\Services\Billing\AiTokens\AiTokenLimitUnavailableException;
use App\Services\PriceExtraction\PriceExtractionException;
use App\Services\PriceExtraction\PriceExtractionPageService;
use App\Services\PriceExtraction\PriceExtractionPresenter;
use App\Services\PriceExtraction\PriceExtractionProcessor;
use App\Services\PriceExtraction\PriceExtractionReviewService;
use App\Services\PriceExtraction\PriceExtractionService;
use App\Services\Storage\ObjectStorage;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * AI price recognition: start, status with draft rows, source files, the user's review
 * and confirmation into a price import. Every record is visible only to the user who
 * created it.
 */
class PriceExtractionController extends Controller
{
    public function __construct(private readonly PriceExtractionPresenter $presenter) {}

    /** GET /api/price-extractions — the user's latest recognitions. */
    public function index(Request $request): JsonResponse
    {
        $extractions = PriceExtraction::query()
            ->where('user_id', $request->user()->id)
            ->with('sources')
            ->withCount([
                'rows',
                'rows as accepted_count' => fn ($query) => $query->where('decision', PriceExtractionRow::DECISION_ACCEPTED),
            ])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'extractions' => $extractions->map(fn (PriceExtraction $item) => $this->presenter->summary($item))->values()->all(),
        ]);
    }

    /** PATCH /api/price-extractions/{extraction}/rows — accept, correct or reject rows. */
    public function decide(Request $request, int $extraction, PriceExtractionReviewService $review): JsonResponse
    {
        $model = $this->owned($request, $extraction);
        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.id' => ['required', 'integer', 'distinct'],
            'rows.*.decision' => ['required', Rule::in([
                PriceExtractionRow::DECISION_PENDING,
                PriceExtractionRow::DECISION_ACCEPTED,
                PriceExtractionRow::DECISION_REJECTED,
            ])],
            'rows.*.name' => ['nullable', 'string', 'max:255'],
            'rows.*.price' => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'rows.*.unit' => ['nullable', 'string', 'max:40'],
            'rows.*.confirm_unverified' => ['nullable', 'boolean'],
        ]);

        return $this->answer(function () use ($review, $model, $validated) {
            $review->decide($model, $validated['rows']);

            return response()->json(['extraction' => $this->presenter->present($model->fresh())]);
        });
    }

    /** POST /api/price-extractions/{extraction}/confirm — create the import from accepted rows. */
    public function confirm(Request $request, int $extraction, PriceExtractionReviewService $review): JsonResponse
    {
        $model = $this->owned($request, $extraction);
        $validated = $request->validate([
            'organization_name' => ['required', 'string', 'max:255'],
            'price_date' => ['nullable', 'date', 'before_or_equal:today'],
            'source_url' => ['nullable', 'url:http,https', 'max:2000'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'visibility' => ['nullable', 'in:shared,private'],
            'default_unit' => ['nullable', 'string', 'max:40'],
        ], [
            'organization_name.required' => 'Укажите организацию — источник цен.',
        ]);

        return $this->answer(function () use ($review, $model, $request, $validated) {
            $import = $review->confirm($model, $request->user(), $validated);

            return response()->json([
                'import' => ['id' => $import->id, 'items_count' => $import->items()->count()],
                'extraction' => $this->presenter->present($model->fresh()),
            ]);
        });
    }

    /** DELETE /api/price-extractions/{extraction} — only before confirmation. */
    public function destroy(Request $request, int $extraction, PriceExtractionReviewService $review): JsonResponse
    {
        $model = $this->owned($request, $extraction);

        return $this->answer(function () use ($review, $model) {
            $review->delete($model);

            return response()->json(['deleted' => true]);
        });
    }

    /** POST /api/price-extractions — files of a price list, or the address of a web page. */
    public function store(Request $request, PriceExtractionService $service, PriceExtractionPageService $pages): JsonResponse
    {
        $maxFiles = (int) config('price_extraction.max_images');
        $maxKilobytes = (int) config('price_extraction.max_file_kb');
        $maxMegabytes = intdiv($maxKilobytes, 1024);

        $validated = $request->validate([
            'files' => ['required_without:url', 'prohibits:url', 'array', 'min:1', "max:{$maxFiles}"],
            'files.*' => ['required', 'file', "max:{$maxKilobytes}"],
            'sheet_index' => ['nullable', 'integer', 'min:0', 'max:100'],
            'url' => ['required_without:files', 'string', 'max:2000'],
        ], [
            'files.required_without' => 'Выберите файл прайса или скриншоты.',
            'files.prohibits' => 'Укажите что-то одно: файлы или ссылку на страницу.',
            'files.max' => "Можно загрузить не более {$maxFiles} файлов за раз.",
            'files.*.max' => "Файл не должен превышать {$maxMegabytes} МБ.",
            'url.required_without' => 'Выберите файл прайса или скриншоты.',
        ]);

        return $this->answer(function () use ($service, $pages, $request, $validated) {
            $extraction = isset($validated['url'])
                ? $pages->start($request->user(), $validated['url'])
                : $service->create(
                    $request->user(),
                    array_values($request->file('files')),
                    (int) ($validated['sheet_index'] ?? 0),
                );

            return response()->json(['extraction' => $this->presenter->present($extraction)], 202);
        });
    }

    /** GET /api/price-extractions/{extraction} */
    public function show(
        Request $request,
        int $extraction,
        PriceExtractionProcessor $processor,
        PriceExtractionPageService $pages,
    ): JsonResponse {
        $model = $this->owned($request, $extraction);
        $processor->expireStale($model);
        $pages->expireStale($model);

        return response()->json(['extraction' => $this->presenter->present($model->fresh())]);
    }

    /** GET /api/price-extractions/{extraction}/sources/{source}/file */
    public function sourceFile(Request $request, int $extraction, int $source, ObjectStorage $storage)
    {
        $file = $this->owned($request, $extraction)->sources()->whereKey($source)->firstOrFail();

        return $storage->downloadResponse(
            $file->storage_disk,
            $file->file_path,
            $file->original_filename,
            $file->mime_type,
            str_starts_with($file->mime_type, 'image/'),
        );
    }

    /** @param Closure(): JsonResponse $action */
    private function answer(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (PriceExtractionException $exception) {
            return response()->json([
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ] + $exception->context, $exception->httpStatus);
        } catch (AiTokenLimitUnavailableException $exception) {
            return response()->json([
                'code' => 'ai_tokens_unavailable',
                'message' => $exception->getMessage(),
            ], 503);
        }
    }

    private function owned(Request $request, int $id): PriceExtraction
    {
        return PriceExtraction::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
    }
}
