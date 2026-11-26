<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Expert\IndexExpertPdfMaterial;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Console\Command;

final class ReprocessExpertPdfPagesCommand extends Command
{
    protected $signature = 'expert:pdf-pages:reprocess
        {--limit=100 : Maximum number of PDF materials to queue}
        {--after-id=0 : Continue after this internal material ID}
        {--material= : Process only this material UUID}
        {--force : Include completed PDF materials; versioned caches are reused}';

    protected $description = 'Queue page extraction, rendering and OCR for existing Expert PDF materials.';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $force = (bool) $this->option('force');
        $material = $this->option('material');
        $lastId = max(0, (int) $this->option('after-id'));
        $query = ExpertProjectMaterial::query()
            ->where('extension', 'pdf')
            ->where('status', 'uploaded')
            ->where('id', '>', $lastId)
            ->when($material !== null, fn ($query) => $query->where('public_id', $material))
            ->when(! $force && $material === null, function ($query): void {
                $query->where(function ($pending): void {
                    $pending->whereDoesntHave('pages')
                        ->orWhereHas('pages', fn ($pages) => $pages->whereIn('render_status', ['pending', 'failed'])
                            ->orWhere('status', 'needs_ocr'));
                });
            })
            ->orderBy('id');

        $queued = 0;
        $query->chunkById(50, function ($materials) use (&$queued, &$lastId, $limit): bool {
            foreach ($materials as $material) {
                if ($queued >= $limit) {
                    return false;
                }
                IndexExpertPdfMaterial::dispatch((int) $material->id);
                $queued++;
                $lastId = (int) $material->id;
            }

            return $queued < $limit;
        });

        $this->info("Материалов передано диспетчеру очереди: {$queued}.");
        if ($queued > 0 && $material === null) {
            $this->line("Следующая партия: --after-id={$lastId}");
        }

        return self::SUCCESS;
    }
}
