<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\MaterialUploadRequest;
use App\Http\Requests\Expert\MaterialReceiptRequest;
use App\Http\Requests\Expert\MaterialVolumeRequest;
use App\Http\Resources\Expert\MaterialResource;
use App\Jobs\Expert\IndexExpertPdfMaterial;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use App\Models\Expert\ExpertVolume;
use App\Services\Expert\ExpertMaterialService;
use App\Services\Expert\ExpertMaterialDuplicateChecker;
use App\Services\Expert\ExpertMaterialThumbnailException;
use App\Services\Expert\ExpertMaterialThumbnailService;
use App\Services\Expert\ExpertStorageService;
use App\Services\Expert\ExpertStorageException;
use App\Services\Expert\ExpertStorageQuotaException;
use Illuminate\Http\Request;

class MaterialController extends Controller
{
    public function __construct(
        private readonly ExpertMaterialService $service,
        private readonly ExpertMaterialThumbnailService $thumbnails,
        private readonly ExpertStorageService $storage,
        private readonly ExpertMaterialDuplicateChecker $duplicateChecker,
    ) {}

    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return MaterialResource::collection($project->materials()->with('volume')->latest()->get());
    }

    public function selectionLimits(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return response()->json([
            'max_materials_per_message' => max(0, (int) config('expert.material_context.max_materials_per_message', 0)),
            'max_images_per_message' => max(1, (int) config('expert.vision.max_images_per_message', 4)),
        ]);
    }

    public function store(MaterialUploadRequest $request, ExpertProject $project)
    {
        $this->authorize('update', $project);
        $file = $request->file('file');
        $sha256 = $this->duplicateChecker->hashUploadedFile($file);
        $duplicates = $this->duplicateChecker->findDuplicates($project, (int) $file->getSize(), $sha256);
        if ($duplicates !== [] && ! $request->boolean('allow_duplicate')) {
            return response()->json([
                'code' => 'EXPERT_MATERIAL_DUPLICATE',
                'message' => 'Файл с таким содержимым уже есть в этом деле.',
                'duplicates' => $duplicates,
            ], 409);
        }

        try {
            $material = $this->service->store($project, (int) $request->user()->id, $file);
            $this->duplicateChecker->remember($material, $sha256);
            if (strtolower((string) $material->extension) === 'pdf') {
                IndexExpertPdfMaterial::dispatch((int) $material->id)->afterCommit();
            }

            return response()->json(new MaterialResource($material->load('volume')), 201);
        } catch (ExpertStorageQuotaException $exception) {
            $response = $exception->toApiResponse();

            return response()->json($response['body'], $response['status']);
        } catch (ExpertStorageException $exception) {
            return response()->json([
                'code' => $exception->failureCode,
                'message' => 'Хранилище файлов временно недоступно.',
            ], 503);
        }
    }

    public function show(ExpertProjectMaterial $material)
    {
        $this->authorize('view', $material->project);

        return response()->json(new MaterialResource($material->load('volume')));
    }

    public function pages(ExpertProjectMaterial $material)
    {
        $this->authorize('view', $material->project);

        $metadata = is_array($material->metadata) ? $material->metadata : [];
        $summary = $metadata['page_processing'] ?? null;
        $pages = ExpertMaterialPage::query()
            ->where('expert_project_material_id', $material->id)
            ->orderBy('page_number')
            ->get(['page_number', 'status', 'text_char_count', 'error_code', 'render_status', 'render_error_code', 'render_thumbnail_path', 'review_status'])
            ->map(fn (ExpertMaterialPage $page) => [
                'page_number' => (int) $page->page_number,
                'status' => $page->status,
                'text_char_count' => (int) $page->text_char_count,
                'error_code' => $page->error_code,
                'render_status' => $page->render_status,
                'render_error_code' => $page->render_error_code,
                'review_status' => $page->review_status,
                'thumbnail_available' => $page->render_status === 'rendered' && is_string($page->render_thumbnail_path) && $page->render_thumbnail_path !== '',
            ]);
        if (is_array($summary) && ($summary['status'] ?? null) === 'processing') {
            $summary['page_count'] = max((int) ($summary['page_count'] ?? 0), $pages->count());
            $summary['text_extracted_pages'] = $pages->where('status', 'text_extracted')->count();
            $summary['ocr_extracted_pages'] = $pages->where('status', 'ocr_extracted')->count();
            $summary['needs_ocr_pages'] = $pages->where('status', 'needs_ocr')->count();
            $summary['failed_pages'] = $pages->where('status', 'failed')->count();
            $summary['rendered_pages'] = $pages->where('render_status', 'rendered')->count();
            $summary['render_failed_pages'] = $pages->where('render_status', 'failed')->count();
        }

        return response()->json([
            'material_status' => is_array($summary) && is_string($summary['status'] ?? null)
                ? $summary['status']
                : $material->status,
            'page_count' => max((int) ($metadata['page_count'] ?? 0), $pages->count()),
            'processing_summary' => $summary,
            'pages' => $pages,
        ]);
    }

    public function pageImage(Request $request, ExpertProjectMaterial $material, int $pageNumber)
    {
        return $this->pageRenderResponse($request, $material, $pageNumber, thumbnail: false);
    }

    public function pageThumbnail(Request $request, ExpertProjectMaterial $material, int $pageNumber)
    {
        return $this->pageRenderResponse($request, $material, $pageNumber, thumbnail: true);
    }

    public function updateReceipt(MaterialReceiptRequest $request, ExpertProjectMaterial $material)
    {
        $material->update($request->validated());

        return response()->json(new MaterialResource($material->refresh()->load('volume')));
    }

    public function updateVolume(MaterialVolumeRequest $request, ExpertProjectMaterial $material)
    {
        $data = $request->validated();
        if (array_key_exists('volume_public_id', $data)) {
            $volumePublicId = $data['volume_public_id'];
            $volume = $volumePublicId === null
                ? null
                : ExpertVolume::query()
                    ->where('expert_project_id', $material->expert_project_id)
                    ->where('public_id', $volumePublicId)
                    ->firstOrFail();

            $material->volume()->associate($volume);
            $material->save();
        }

        return response()->json(new MaterialResource($material->refresh()->load('volume')));
    }

    public function content(Request $request, ExpertProjectMaterial $material)
    {
        $this->authorize('view', $material->project);
        abort_unless(str_starts_with((string) $material->mime_type, 'image/'), 404);

        return $this->privateImageResponse(
            $request,
            $this->storage->diskForMaterial($material),
            $this->storage->keyForMaterial($material),
            (string) $material->mime_type,
            (string) $material->original_name,
            $material,
        );
    }

    public function thumbnail(Request $request, ExpertProjectMaterial $material)
    {
        $this->authorize('view', $material->project);
        abort_unless(str_starts_with((string) $material->mime_type, 'image/'), 404);
        $sourceDisk = $this->storage->diskForMaterial($material);
        $sourceKey = $this->storage->keyForMaterial($material);
        abort_unless($this->storage->exists($sourceDisk, $sourceKey, $this->storage->contextForMaterial($material)), 404);

        try {
            $thumbnail = $this->thumbnails->ensure($material);
        } catch (ExpertMaterialThumbnailException) {
            return response()->json(['code' => 'material_thumbnail_unavailable', 'message' => 'Миниатюра изображения недоступна.'], 422);
        }

        return $this->privateImageResponse(
            $request,
            $this->storage->cacheDisk(),
            $thumbnail['path'],
            'image/jpeg',
            'thumbnail.jpg',
            $material,
            $thumbnail['fingerprint'],
            $thumbnail['last_modified'],
        );
    }

    public function download(ExpertProjectMaterial $material)
    {
        $this->authorize('view', $material->project);
        $disk = $this->storage->diskForMaterial($material);
        $key = $this->storage->keyForMaterial($material);
        $context = $this->storage->contextForMaterial($material);
        abort_unless($this->storage->exists($disk, $key, $context), 404);

        return $this->storage->downloadResponse($disk, $key, (string) $material->original_name, [
            'Content-Type' => (string) $material->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ], $context);
    }

    public function destroy(ExpertProjectMaterial $material)
    {
        $this->authorize('update', $material->project);
        $this->service->delete($material);

        return response()->noContent();
    }

    private function privateImageResponse(Request $request, string $disk, string $key, string $mimeType, string $name, ExpertProjectMaterial $material, ?string $fingerprint = null, ?int $lastModified = null)
    {
        $context = $this->storage->contextForMaterial($material);
        abort_unless($this->storage->exists($disk, $key, $context), 404);
        $size = $this->storage->size($disk, $key, $context);
        $lastModified ??= $this->storage->lastModified($disk, $key, $context);
        $lastModified = max($lastModified, (int) ($material->updated_at?->timestamp ?: 0), 1);
        $fingerprint ??= hash('sha256', implode('|', [$material->public_id, $disk, $key, (string) $size, (string) $lastModified, (string) ($material->updated_at?->timestamp ?: 0)]));
        $etag = '"'.$fingerprint.'"';
        $headers = [
            'Content-Type' => $mimeType,
            'Cache-Control' => config('expert.material_thumbnails.cache_control', 'private, max-age=3600, must-revalidate'),
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $lastModified).' GMT',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.str_replace(['\\', '"', "\r", "\n"], '_', basename($name)).'"',
            'Content-Length' => (string) $size,
        ];
        $ifNoneMatch = trim((string) $request->header('If-None-Match'));
        $notModified = $ifNoneMatch === '*' || ($ifNoneMatch !== '' && in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true));
        if (! $notModified && ($since = $request->header('If-Modified-Since')) !== null) {
            $notModified = ($parsedSince = strtotime($since)) !== false && $parsedSince >= $lastModified;
        }
        if ($notModified) {
            return response('', 304, $headers);
        }

        $response = $this->storage->streamResponse($disk, $key, $headers, $context);
        $response->setPrivate();
        $response->headers->set('Cache-Control', (string) ($headers['Cache-Control'] ?? 'private, max-age=3600, must-revalidate'));

        return $response;
    }

    private function pageRenderResponse(Request $request, ExpertProjectMaterial $material, int $pageNumber, bool $thumbnail)
    {
        $this->authorize('view', $material->project);
        abort_unless($pageNumber > 0, 404);
        $page = ExpertMaterialPage::query()
            ->where('expert_project_material_id', $material->id)
            ->where('page_number', $pageNumber)
            ->where('render_status', 'rendered')
            ->first();
        abort_unless($page !== null, 404);

        $path = $thumbnail ? $page->render_thumbnail_path : $page->render_image_path;
        abort_unless(is_string($path) && $path !== '', 404);
        $disk = $this->storage->cacheDisk();
        $context = $this->storage->contextForMaterial($material);
        abort_unless($this->storage->exists($disk, $path, $context), 404);
        $fingerprint = hash('sha256', implode('|', [
            (string) $page->render_source_sha256,
            (string) $page->render_version,
            (string) $page->page_number,
            $thumbnail ? 'thumbnail' : 'page',
        ]));

        return $this->privateImageResponse(
            $request,
            $disk,
            $path,
            'image/jpeg',
            ($thumbnail ? 'page-' : 'page-full-').$pageNumber.'.jpg',
            $material,
            $fingerprint,
            $page->rendered_at?->timestamp,
        );
    }
}
