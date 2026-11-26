<?php

declare(strict_types=1);

namespace App\Jobs\Expert;

use App\Models\Expert\ExpertProjectMaterial;
use App\Models\Expert\ExpertMaterialPage;
use App\Services\Expert\ExpertPdfPageIndexService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class IndexExpertPdfMaterial implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $timeout = 3600;
    public int $uniqueFor = 86400;

    public function __construct(public int $materialId)
    {
        if (config('queue.default') !== 'sync') {
            $this->onConnection('expert-pdf');
        }
    }

    public function uniqueId(): string
    {
        return 'expert-pdf-page-index-'.$this->materialId;
    }

    public function handle(ExpertPdfPageIndexService $indexer): void
    {
        $material = ExpertProjectMaterial::query()->find($this->materialId);
        if ($material !== null) {
            $indexer->index($material);
        }
    }

    public function failed(Throwable $exception): void
    {
        $material = ExpertProjectMaterial::query()->find($this->materialId);
        if ($material === null || $material->status !== 'uploaded') {
            return;
        }

        ExpertMaterialPage::query()
            ->where('expert_project_material_id', $material->id)
            ->where('status', 'processing')
            ->update(['status' => 'failed', 'error_code' => 'pdf_page_job_failed']);
        ExpertMaterialPage::query()
            ->where('expert_project_material_id', $material->id)
            ->whereIn('render_status', ['pending', 'processing'])
            ->update(['render_status' => 'failed', 'render_error_code' => 'page_render_job_failed']);

        $pageRows = ExpertMaterialPage::query()->where('expert_project_material_id', $material->id)->get(['status', 'render_status']);
        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $metadata['page_processing'] = [
            'status' => 'failed',
            'page_count' => max((int) ($metadata['page_count'] ?? 0), $pageRows->count()),
            'text_extracted_pages' => $pageRows->where('status', 'text_extracted')->count(),
            'ocr_extracted_pages' => $pageRows->where('status', 'ocr_extracted')->count(),
            'needs_ocr_pages' => $pageRows->where('status', 'needs_ocr')->count(),
            'failed_pages' => $pageRows->where('status', 'failed')->count(),
            'rendered_pages' => $pageRows->where('render_status', 'rendered')->count(),
            'render_failed_pages' => $pageRows->where('render_status', 'failed')->count(),
            'error_code' => 'pdf_page_job_failed',
            'updated_at' => now()->toIso8601String(),
        ];
        $material->forceFill(['metadata' => $metadata])->save();
    }
}
