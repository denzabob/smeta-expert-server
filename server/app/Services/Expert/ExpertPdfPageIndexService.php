<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser;
use Throwable;

final class ExpertPdfPageIndexService
{
    public function __construct(
        private readonly ExpertStorageService $storage,
        private readonly ExpertPdfPageRenderService $renderer,
        private readonly ExpertPdfPageOcrService $ocr,
        private readonly ?Parser $parser = null,
    ) {}

    public function index(ExpertProjectMaterial $material): void
    {
        if (strtolower((string) $material->extension) !== 'pdf') {
            return;
        }

        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $metadata['page_count'] = 0;
        $metadata['page_processing'] = [
            'status' => 'processing',
            'page_count' => 0,
            'text_extracted_pages' => 0,
            'ocr_extracted_pages' => 0,
            'needs_ocr_pages' => 0,
            'failed_pages' => 0,
            'rendered_pages' => 0,
            'render_failed_pages' => 0,
            'updated_at' => now()->toIso8601String(),
        ];
        $material->forceFill(['metadata' => $metadata])->save();

        $context = $this->storage->contextForMaterial($material);
        $contents = $this->storage->read(
            $this->storage->diskForMaterial($material),
            $this->storage->keyForMaterial($material),
            $context,
        );

        try {
            if (! str_starts_with($contents, '%PDF-') || preg_match('/\/Encrypt\b/', $contents) === 1) {
                $this->markMaterialFailed($material, 'pdf_page_index_unavailable');

                return;
            }

            $document = ($this->parser ?? new Parser)->parseContent($contents);
            $pages = array_values($document->getPages());
        } catch (Throwable $exception) {
            Log::warning('Expert PDF page text extraction failed.', [
                'material_id' => (int) $material->id,
                'exception_class' => $exception::class,
                'error_code' => 'pdf_page_index_failed',
            ]);
            $this->markMaterialFailed($material, 'pdf_page_index_failed');

            return;
        }

        $pageCount = count($pages);
        $maxPages = max(1, (int) config('expert.material_page_processing.max_pages_per_pdf', 1000));
        if ($pageCount === 0 || $pageCount > $maxPages) {
            $this->markMaterialFailed(
                $material,
                $pageCount === 0 ? 'pdf_has_no_pages' : 'pdf_page_limit_exceeded',
                $pageCount,
            );

            return;
        }

        $sourceSha256 = hash('sha256', $contents);
        $extractor = 'smalot/pdfparser';
        $extractorVersion = (string) config('expert.material_page_processing.extractor_version', '1');
        $timestamp = now();
        $pendingRows = [];

        foreach ($pages as $index => $_page) {
            $pendingRows[] = [
                'expert_project_material_id' => (int) $material->id,
                'page_number' => $index + 1,
                'status' => 'processing',
                'text_content' => null,
                'text_char_count' => 0,
                'source_sha256' => $sourceSha256,
                'extractor' => $extractor,
                'extractor_version' => $extractorVersion,
                'error_code' => null,
                'render_status' => 'pending',
                'render_source_sha256' => null,
                'render_version' => null,
                'render_image_path' => null,
                'render_thumbnail_path' => null,
                'render_error_code' => null,
                'rendered_at' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        foreach (array_chunk($pendingRows, 100) as $chunk) {
            ExpertMaterialPage::query()->upsert(
                $chunk,
                ['expert_project_material_id', 'page_number'],
                ['status', 'text_content', 'text_char_count', 'source_sha256', 'extractor', 'extractor_version', 'error_code', 'render_status', 'render_source_sha256', 'render_version', 'render_image_path', 'render_thumbnail_path', 'render_error_code', 'rendered_at', 'updated_at'],
            );
        }

        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $metadata['page_count'] = $pageCount;
        $material->forceFill(['metadata' => $metadata])->save();

        $documentTextChars = 0;
        $maxPageChars = max(1, (int) config('expert.material_page_processing.max_page_text_chars', 200000));
        $maxDocumentChars = max(1, (int) config('expert.material_page_processing.max_document_text_chars', 10000000));
        $minUsableChars = max(1, (int) config('expert.material_page_processing.min_usable_text_chars', 16));

        foreach ($pages as $index => $page) {
            $pageNumber = $index + 1;
            try {
                $text = trim((string) $page->getText());
                if (! mb_check_encoding($text, 'UTF-8')) {
                    throw new \UnexpectedValueException('PDF page text is not UTF-8.');
                }

                $charCount = mb_strlen($text, 'UTF-8');
                if ($charCount > $maxPageChars || ($documentTextChars + $charCount) > $maxDocumentChars) {
                    $this->savePageResult($material, $pageNumber, 'failed', null, 0, $sourceSha256, $extractor, $extractorVersion, 'page_text_limit_exceeded');
                } else {
                    $documentTextChars += $charCount;
                    $meaningfulChars = preg_match_all('/[\p{L}\p{N}]/u', $text) ?: 0;
                    $visibleChars = preg_match_all('/\S/u', $text) ?: 0;
                    $status = $meaningfulChars >= $minUsableChars
                        && $meaningfulChars / max(1, $visibleChars) >= (float) config('expert.material_page_ocr.min_alphanumeric_ratio', 0.45)
                        && ! str_contains($text, "\u{FFFD}")
                        ? 'text_extracted'
                        : 'needs_ocr';

                    $this->savePageResult($material, $pageNumber, $status, $text, $charCount, $sourceSha256, $extractor, $extractorVersion, null);
                }
            } catch (Throwable $exception) {
                Log::warning('Expert PDF page text extraction failed.', [
                    'material_id' => (int) $material->id,
                    'page_number' => $pageNumber,
                    'exception_class' => $exception::class,
                    'error_code' => 'page_text_extraction_failed',
                ]);
                $this->savePageResult($material, $pageNumber, 'needs_ocr', null, 0, $sourceSha256, $extractor, $extractorVersion, 'page_text_extraction_failed');
            }
        }

        unset($pages, $document, $page);
        $renderSummary = $this->renderer->renderPages($material, $contents, $pageCount, $sourceSha256);
        $this->ocr->recognizePages($material, $contents, $sourceSha256, $maxDocumentChars - $documentTextChars);
        $counts = $material->pages()->reorder()->where('source_sha256', $sourceSha256)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $textExtractedPages = (int) ($counts['text_extracted'] ?? 0);
        $ocrExtractedPages = (int) ($counts['ocr_extracted'] ?? 0);
        $needsOcrPages = (int) ($counts['needs_ocr'] ?? 0);
        $failedPages = (int) ($counts['failed'] ?? 0);
        $renderedPages = $renderSummary['rendered_pages'];
        $failedRenderPages = $renderSummary['render_failed_pages'];

        $attentionRequired = $needsOcrPages > 0 || $failedPages > 0 || $failedRenderPages > 0;
        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $metadata['page_count'] = $pageCount;
        $metadata['page_processing'] = [
            'status' => $attentionRequired ? 'needs_attention' : 'completed',
            'page_count' => $pageCount,
            'text_extracted_pages' => $textExtractedPages,
            'ocr_extracted_pages' => $ocrExtractedPages,
            'needs_ocr_pages' => $needsOcrPages,
            'failed_pages' => $failedPages,
            'rendered_pages' => $renderedPages,
            'render_failed_pages' => $failedRenderPages,
            'updated_at' => now()->toIso8601String(),
        ];
        $material->forceFill(['metadata' => $metadata])->save();
    }

    private function savePageResult(
        ExpertProjectMaterial $material,
        int $pageNumber,
        string $status,
        ?string $text,
        int $charCount,
        string $sourceSha256,
        string $extractor,
        string $extractorVersion,
        ?string $errorCode,
    ): void {
        ExpertMaterialPage::query()->updateOrCreate(
            [
                'expert_project_material_id' => (int) $material->id,
                'page_number' => $pageNumber,
            ],
            [
                'status' => $status,
                'text_content' => $text,
                'text_char_count' => $charCount,
                'source_sha256' => $sourceSha256,
                'extractor' => $extractor,
                'extractor_version' => $extractorVersion,
                'error_code' => $errorCode,
            ],
        );
    }

    private function markMaterialFailed(ExpertProjectMaterial $material, string $errorCode, int $pageCount = 0): void
    {
        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $metadata['page_count'] = $pageCount;
        $metadata['page_processing'] = [
            'status' => 'failed',
            'page_count' => $pageCount,
            'text_extracted_pages' => 0,
            'ocr_extracted_pages' => 0,
            'needs_ocr_pages' => 0,
            'failed_pages' => 0,
            'rendered_pages' => 0,
            'render_failed_pages' => 0,
            'error_code' => $errorCode,
            'updated_at' => now()->toIso8601String(),
        ];
        $material->forceFill(['metadata' => $metadata])->save();
    }
}
