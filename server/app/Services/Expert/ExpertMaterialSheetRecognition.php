<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Jobs\Expert\RecognizeExpertMaterialSheets;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class ExpertMaterialSheetRecognition
{
    private const TTL = 86400;

    public function __construct(private readonly ExpertSheetCornerOcr $ocr) {}

    public function status(ExpertProjectMaterial $material): ?array
    {
        return $material->expert_volume_id === null
            ? null
            : Cache::get($this->key((int) $material->id, (int) $material->expert_volume_id));
    }

    public function enqueue(ExpertProjectMaterial $material, string $volumeUuid): array
    {
        $volume = $material->volume()->where('expert_project_id', $material->expert_project_id)->first();
        if ($volume === null || $volume->public_id !== $volumeUuid) {
            throw new ConflictHttpException('Том изменился. Обновите список листов.');
        }

        $key = $this->key((int) $material->id, (int) $volume->id);

        return Cache::lock($key.':enqueue', 15)->block(3, function () use ($material, $volume, $key): array {
            $existing = Cache::get($key);
            if (in_array($existing['status'] ?? null, ['queued', 'running'], true)) {
                return $existing;
            }
            $state = [
                'id' => (string) Str::uuid(), 'status' => 'queued',
                'total' => 0, 'processed' => 0, 'skipped' => 0, 'errors' => 0, 'proposals' => [],
            ];
            Cache::put($key, $state, self::TTL);
            try {
                RecognizeExpertMaterialSheets::dispatch((int) $material->id, (int) $volume->id, $state['id']);
            } catch (Throwable $exception) {
                $state['status'] = 'failed';
                Cache::put($key, $state, self::TTL);
                $this->logFailure((int) $material->id, $exception);
            }

            return Cache::get($key, $state);
        });
    }

    public function run(RecognizeExpertMaterialSheets $job): void
    {
        $key = $this->key($job->materialId, $job->volumeId);
        $state = Cache::get($key);
        if (($state['id'] ?? null) !== $job->recognitionId || $state['status'] !== 'queued') {
            return;
        }
        $material = ExpertProjectMaterial::query()->with('project', 'volume')->find($job->materialId);
        if ($material === null || $material->volume === null || (int) $material->expert_volume_id !== $job->volumeId) {
            $state['status'] = 'failed';
            Cache::put($key, $state, self::TTL);

            return;
        }

        $pages = DB::table('expert_material_pages as p')
            ->leftJoin('expert_material_page_sheets as s', function ($join) use ($job): void {
                $join->on('p.id', '=', 's.expert_material_page_id')->where('s.expert_volume_id', '=', $job->volumeId);
            })
            ->where('p.expert_project_material_id', $material->id)->whereNull('s.id')
            ->orderBy('p.page_number')
            ->get(['p.page_number', 'p.source_sha256', 'p.render_status', 'p.render_source_sha256', 'p.render_image_path']);

        $state['status'] = 'running';
        $state['total'] = $pages->count();
        Cache::put($key, $state, self::TTL);
        foreach ($pages as $page) {
            $state['processed']++;
            if ($page->render_status !== 'rendered' || ! $page->render_image_path
                || ! $page->source_sha256 || $page->source_sha256 !== $page->render_source_sha256) {
                $state['skipped']++;
            } else {
                try {
                    $candidate = $this->ocr->recognize($material, $page->render_image_path);
                    if ($candidate !== null) {
                        $state['proposals'][(int) $page->page_number] = $candidate + [
                            'page_number' => (int) $page->page_number, 'source_sha256' => $page->source_sha256,
                        ];
                    }
                } catch (Throwable $exception) {
                    if ($state['errors'] === 0) {
                        $this->logFailure($job->materialId, $exception);
                    }
                    $state['errors']++;
                }
            }
            if ($state['processed'] % 10 === 0) {
                Cache::put($key, $state, self::TTL);
            }
        }
        $state['status'] = $state['errors'] > 0 && $state['errors'] + $state['skipped'] === $state['total']
            ? 'failed' : 'completed';
        Cache::put($key, $state, self::TTL);
    }

    public function fail(RecognizeExpertMaterialSheets $job, Throwable $exception): void
    {
        $key = $this->key($job->materialId, $job->volumeId);
        $state = Cache::get($key);
        if (($state['id'] ?? null) === $job->recognitionId) {
            $state['status'] = 'failed';
            Cache::put($key, $state, self::TTL);
        }
        $this->logFailure($job->materialId, $exception);
    }

    private function key(int $materialId, int $volumeId): string
    {
        return "expert:sheet-recognition:{$materialId}:{$volumeId}";
    }

    private function logFailure(int $materialId, Throwable $exception): void
    {
        Log::warning('Expert sheet number OCR failed.', ['material_id' => $materialId, 'exception_class' => $exception::class]);
    }
}
