<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final class ExpertPdfPageRenderService
{
    public function __construct(private readonly ExpertStorageService $storage) {}

    /** @return array{rendered_pages: int, render_failed_pages: int} */
    public function renderPages(ExpertProjectMaterial $material, string $contents, int $pageCount, string $sourceSha256): array
    {
        $settings = config('expert.material_page_render', []);
        $version = $this->safeVersion((string) ($settings['version'] ?? 'v1'));
        $directory = $this->cacheDirectory($material);
        $context = $this->storage->contextForMaterial($material);
        $cacheDisk = $this->storage->cacheDisk();
        $pageRows = ExpertMaterialPage::query()
            ->where('expert_project_material_id', $material->id)
            ->get(['id', 'expert_project_material_id', 'page_number', 'render_status', 'render_source_sha256', 'render_version', 'render_image_path', 'render_thumbnail_path', 'render_error_code', 'rendered_at'])
            ->keyBy('page_number');
        $missing = [];
        $rendered = 0;
        $failed = 0;

        for ($pageNumber = 1; $pageNumber <= $pageCount; $pageNumber++) {
            /** @var ExpertMaterialPage|null $page */
            $page = $pageRows->get($pageNumber);
            if ($page === null) {
                $failed++;
                continue;
            }

            [$imagePath, $thumbnailPath] = $this->paths($directory, $version, $sourceSha256, $pageNumber);
            try {
                if ($this->storage->exists($cacheDisk, $imagePath, $context)
                    && $this->storage->exists($cacheDisk, $thumbnailPath, $context)) {
                    $this->markRendered($page, $imagePath, $thumbnailPath, $sourceSha256, $version);
                    $rendered++;
                    continue;
                }

                $page->forceFill([
                    'render_status' => 'processing',
                    'render_source_sha256' => $sourceSha256,
                    'render_version' => $version,
                    'render_image_path' => null,
                    'render_thumbnail_path' => null,
                    'render_error_code' => null,
                    'rendered_at' => null,
                ])->save();
                $missing[] = ['page' => $page, 'number' => $pageNumber, 'image_path' => $imagePath, 'thumbnail_path' => $thumbnailPath];
            } catch (Throwable $exception) {
                $this->markFailed($page, $sourceSha256, $version);
                $this->logPageFailure($material, $pageNumber, $exception);
                $failed++;
            }
        }

        if ($missing === []) {
            return ['rendered_pages' => $rendered, 'render_failed_pages' => $failed];
        }

        $binary = trim((string) ($settings['binary'] ?? 'pdftoppm')) ?: 'pdftoppm';
        $resolvedBinary = (new ExecutableFinder)->find($binary);
        if ($resolvedBinary === null) {
            Log::warning('Expert PDF page renderer is unavailable.', [
                'material_id' => (int) $material->id,
                'error_code' => 'pdf_renderer_unavailable',
            ]);
            foreach ($missing as $item) {
                $this->markFailed($item['page'], $sourceSha256, $version);
                $failed++;
            }

            return ['rendered_pages' => $rendered, 'render_failed_pages' => $failed];
        }
        $settings['binary'] = $resolvedBinary;

        $temporaryDirectory = tempnam(sys_get_temp_dir(), 'expert-pdf-render-');
        if (! is_string($temporaryDirectory)) {
            foreach ($missing as $item) {
                $this->markFailed($item['page'], $sourceSha256, $version);
                $failed++;
            }

            return ['rendered_pages' => $rendered, 'render_failed_pages' => $failed];
        }
        @unlink($temporaryDirectory);
        if (! @mkdir($temporaryDirectory, 0700)) {
            foreach ($missing as $item) {
                $this->markFailed($item['page'], $sourceSha256, $version);
                $failed++;
            }

            return ['rendered_pages' => $rendered, 'render_failed_pages' => $failed];
        }

        try {
            $this->storage->withTemporaryFileFromContents(
                $contents,
                function (string $pdfPath) use ($material, $missing, $temporaryDirectory, $settings, $cacheDisk, $context, $sourceSha256, $version, &$rendered, &$failed): void {
                    foreach ($missing as $item) {
                        $page = $item['page'];
                        $pageNumber = (int) $item['number'];
                        $outputPrefix = $temporaryDirectory.DIRECTORY_SEPARATOR.'page-'.$pageNumber;

                        try {
                            [$imageBytes, $thumbnailBytes] = $this->renderOne($pdfPath, $outputPrefix, $pageNumber, $settings);
                            $this->storage->put($cacheDisk, $item['image_path'], $imageBytes, $context);
                            $this->storage->put($cacheDisk, $item['thumbnail_path'], $thumbnailBytes, $context);
                            $this->markRendered($page, $item['image_path'], $item['thumbnail_path'], $sourceSha256, $version);
                            $rendered++;
                        } catch (Throwable $exception) {
                            $this->markFailed($page, $sourceSha256, $version);
                            $this->logPageFailure($material, $pageNumber, $exception);
                            $failed++;
                        } finally {
                            @unlink($outputPrefix.'.jpg');
                        }
                    }
                },
                $context,
            );
        } finally {
            foreach ($missing as $item) {
                @unlink($temporaryDirectory.DIRECTORY_SEPARATOR.'page-'.(int) $item['number'].'.jpg');
            }
            @rmdir($temporaryDirectory);
        }

        return ['rendered_pages' => $rendered, 'render_failed_pages' => $failed];
    }

    public function cacheDirectory(ExpertProjectMaterial $material): string
    {
        $material->loadMissing('project');
        $projectPublicId = $material->project?->public_id ?? (string) $material->expert_project_id;

        return 'expert/'.$projectPublicId.'/page-renders/'.$material->public_id;
    }

    /** @param array<string, mixed> $settings @return array{string, string} */
    private function renderOne(string $pdfPath, string $outputPrefix, int $pageNumber, array $settings): array
    {
        $binary = trim((string) ($settings['binary'] ?? 'pdftoppm')) ?: 'pdftoppm';
        $dpi = max(150, min(200, (int) ($settings['view_dpi'] ?? 180)));
        $maxDimension = max(640, min(4096, (int) ($settings['max_dimension'] ?? 2048)));
        $process = new Process([
            $binary,
            '-f', (string) $pageNumber,
            '-l', (string) $pageNumber,
            '-singlefile',
            '-jpeg',
            '-r', (string) $dpi,
            '-scale-to', (string) $maxDimension,
            '-jpegopt', 'quality=85',
            $pdfPath,
            $outputPrefix,
        ]);
        $process->setTimeout(max(1, (int) ($settings['timeout_seconds'] ?? 90)));
        $process->run();
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('PDF page render process failed.');
        }

        $renderedPath = $outputPrefix.'.jpg';
        $maxBytes = max(1024, (int) ($settings['max_rendered_page_bytes'] ?? 8 * 1024 * 1024));
        $size = @filesize($renderedPath);
        if (! is_int($size) || $size <= 0 || $size > $maxBytes) {
            throw new \RuntimeException('Rendered PDF page is empty or exceeds the size limit.');
        }
        $imageBytes = @file_get_contents($renderedPath);
        if (! is_string($imageBytes) || $imageBytes === '') {
            throw new \RuntimeException('Rendered PDF page could not be read.');
        }

        return [$imageBytes, $this->makeThumbnail($imageBytes, $settings)];
    }

    /** @param array<string, mixed> $settings */
    private function makeThumbnail(string $imageBytes, array $settings): string
    {
        $dimensions = @getimagesizefromstring($imageBytes);
        if (! is_array($dimensions)
            || ($dimensions['mime'] ?? null) !== 'image/jpeg'
            || empty($dimensions[0])
            || empty($dimensions[1])) {
            throw new \RuntimeException('Rendered PDF page is not a valid JPEG image.');
        }

        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        $maxDimension = max(640, min(4096, (int) ($settings['max_dimension'] ?? 2048)));
        if ($width > $maxDimension || $height > $maxDimension || ($width * $height) > ($maxDimension * $maxDimension)) {
            throw new \RuntimeException('Rendered PDF page exceeds the pixel limit.');
        }

        $source = @imagecreatefromstring($imageBytes);
        if (! $source instanceof \GdImage) {
            throw new \RuntimeException('Rendered PDF page could not be decoded.');
        }

        $maxWidth = max(64, min(640, (int) ($settings['thumbnail_width'] ?? 320)));
        $maxHeight = max(64, min(640, (int) ($settings['thumbnail_height'] ?? 320)));
        $scale = min($maxWidth / $width, $maxHeight / $height, 1);
        $outputWidth = max(1, (int) floor($width * $scale));
        $outputHeight = max(1, (int) floor($height * $scale));
        $canvas = imagecreatetruecolor($outputWidth, $outputHeight);
        if (! $canvas instanceof \GdImage) {
            imagedestroy($source);
            throw new \RuntimeException('PDF page thumbnail could not be allocated.');
        }

        try {
            $background = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $background);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $outputWidth, $outputHeight, $width, $height);
            ob_start();
            $written = imagejpeg($canvas, null, max(40, min(95, (int) ($settings['thumbnail_quality'] ?? 82))));
            $thumbnailBytes = ob_get_clean();
            if (! $written || ! is_string($thumbnailBytes) || $thumbnailBytes === '') {
                throw new \RuntimeException('PDF page thumbnail could not be encoded.');
            }

            return $thumbnailBytes;
        } finally {
            imagedestroy($canvas);
            imagedestroy($source);
        }
    }

    /** @return array{0: string, 1: string} */
    private function paths(string $directory, string $version, string $sourceSha256, int $pageNumber): array
    {
        $prefix = $directory.'/'.$version.'/'.$sourceSha256.'/';

        return [$prefix.'page-'.$pageNumber.'.jpg', $prefix.'thumb-'.$pageNumber.'.jpg'];
    }

    private function markRendered(ExpertMaterialPage $page, string $imagePath, string $thumbnailPath, string $sourceSha256, string $version): void
    {
        $page->forceFill([
            'render_status' => 'rendered',
            'render_source_sha256' => $sourceSha256,
            'render_version' => $version,
            'render_image_path' => $imagePath,
            'render_thumbnail_path' => $thumbnailPath,
            'render_error_code' => null,
            'rendered_at' => now(),
        ])->save();
    }

    private function markFailed(ExpertMaterialPage $page, string $sourceSha256, string $version): void
    {
        $page->forceFill([
            'render_status' => 'failed',
            'render_source_sha256' => $sourceSha256,
            'render_version' => $version,
            'render_image_path' => null,
            'render_thumbnail_path' => null,
            'render_error_code' => 'page_render_failed',
            'rendered_at' => null,
        ])->save();
    }

    private function logPageFailure(ExpertProjectMaterial $material, int $pageNumber, Throwable $exception): void
    {
        Log::warning('Expert PDF page rendering failed.', [
            'material_id' => (int) $material->id,
            'page_number' => $pageNumber,
            'exception_class' => $exception::class,
            'error_code' => 'page_render_failed',
        ]);
    }

    private function safeVersion(string $version): string
    {
        return preg_match('/^[a-zA-Z0-9._-]{1,32}$/', $version) === 1 ? $version : 'v1';
    }
}
