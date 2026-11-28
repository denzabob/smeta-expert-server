<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class ExpertPdfPageOcrService
{
    private const ENGINE = 'tesseract';
    private const LANGUAGES = 'rus+eng';
    private const DPI = 300;
    private const MAX_SIDE = 6000;
    private const MAX_PIXELS = 24_000_000;

    public function __construct(
        private readonly ExpertStorageService $storage,
        private readonly ExpertPdfOcrCache $cache,
    ) {}

    public function recognizePages(ExpertProjectMaterial $material, string $contents, string $sha256, int $textBudget): void
    {
        $candidates = $material->pages()->reorder()
            ->where('status', 'needs_ocr')
            ->where('source_sha256', $sha256);
        if (! config('expert.material_page_ocr.enabled', true) || ! (clone $candidates)->exists()) {
            return;
        }
        $material->loadMissing('project');

        try {
            $versionProcess = new Process([$this->tesseract(), '--version'], timeout: 5);
            $versionProcess->mustRun();
            $engineVersion = strtok($versionProcess->getOutput(), "\r\n");
            if (! is_string($engineVersion) || $engineVersion === '') {
                throw new RuntimeException('Tesseract did not report a version.');
            }
            $version = substr(hash('sha256', implode('|', [
                $engineVersion,
                self::LANGUAGES,
                (string) self::DPI,
                (string) config('expert.material_page_ocr.version', 'v1'),
                (string) config('expert.material_page_render.version', 'v1'),
            ])), 0, 32);
        } catch (Throwable $exception) {
            Log::warning('Expert page OCR engine unavailable.', [
                'material_id' => $material->id,
                'exception_class' => $exception::class,
            ]);
            $candidates->update(['error_code' => 'page_ocr_unavailable']);

            return;
        }

        $this->storage->withTemporaryFileFromContents(
            $contents,
            function (string $pdfPath) use ($material, $candidates, $sha256, $version, $textBudget): void {
                foreach ($candidates->lazyById(25, 'page_number') as $page) {
                    try {
                        $result = $this->cache->rememberPage(
                            $material,
                            $page->page_number,
                            $sha256,
                            self::ENGINE,
                            $version,
                            fn (): array => $this->recognizePage($pdfPath, $page->page_number),
                        );
                    } catch (Throwable $exception) {
                        Log::warning('Expert page OCR failed.', [
                            'material_id' => $material->id,
                            'page_number' => $page->page_number,
                            'exception_class' => $exception::class,
                        ]);
                        $page->update(['error_code' => 'page_ocr_failed']);

                        continue;
                    }

                    $delta = $this->applyResult($page, $result, $version, $textBudget);
                    $textBudget -= $delta;
                }
            },
            $this->storage->contextForMaterial($material),
        );
    }

    private function applyResult(ExpertMaterialPage $page, array $result, string $version, int $textBudget): int
    {
        $text = $result['text'];
        $length = mb_strlen($text, 'UTF-8');
        $meaningful = preg_match_all('/[\p{L}\p{N}]/u', $text) ?: 0;
        $visible = preg_match_all('/\S/u', $text) ?: 0;
        $minChars = max(1, (int) config('expert.material_page_processing.min_usable_text_chars', 16));
        $minConfidence = max(0, min(100, (float) config('expert.material_page_ocr.min_confidence', 60)));
        $minRatio = max(0, min(1, (float) config('expert.material_page_ocr.min_alphanumeric_ratio', 0.45)));
        $delta = $length - $page->text_char_count;
        $fitsBudget = $delta <= $textBudget
            && $length <= max(1, (int) config('expert.material_page_processing.max_page_text_chars', 200000));
        $textFields = [
            'text_content' => $text,
            'text_char_count' => $length,
            'extractor' => self::ENGINE,
            'extractor_version' => $version,
        ];

        if ($meaningful < $minChars
            || $meaningful / max(1, $visible) < $minRatio
            || $result['confidence'] < $minConfidence) {
            $error = ['error_code' => $length === 0 ? 'page_ocr_empty' : 'page_ocr_low_quality'];
            if ($meaningful > 0 && $fitsBudget) {
                $page->update($error + $textFields);

                return $delta;
            }
            $page->update($error);

            return 0;
        }

        if (! $fitsBudget) {
            $page->update(['error_code' => 'page_ocr_text_limit']);

            return 0;
        }

        $page->update($textFields + [
            'status' => 'ocr_extracted',
            'error_code' => null,
        ]);

        return $delta;
    }

    public function recognizeWithLegacyEngine(ExpertProjectMaterial $material, int $number, string $sourceSha256, string $modelDirectory): array
    {
        foreach (['rus', 'eng'] as $language) {
            if (! is_readable($modelDirectory.DIRECTORY_SEPARATOR.$language.'.traineddata')) {
                throw new RuntimeException('Legacy Tesseract language model is missing.');
            }
        }

        $disk = $this->storage->diskForMaterial($material);
        $key = $this->storage->keyForMaterial($material);
        $context = $this->storage->contextForMaterial($material);
        if ($this->storage->size($disk, $key, $context) > (int) config('expert.material_max_kib', 51200) * 1024) {
            throw new RuntimeException('PDF exceeds the OCR source size limit.');
        }

        return $this->storage->withTemporaryFile(
            $disk,
            $key,
            function (string $pdfPath) use ($number, $sourceSha256, $modelDirectory): array {
                if (hash_file('sha256', $pdfPath) !== $sourceSha256) {
                    throw new RuntimeException('PDF changed since it was indexed.');
                }

                return $this->recognizePage($pdfPath, $number, $modelDirectory);
            },
            $context,
        );
    }

    private function recognizePage(string $pdfPath, int $number, ?string $legacyModelDirectory = null): array
    {
        $this->assertPageSize($pdfPath, $number);
        $prefix = $pdfPath.'-ocr';
        $image = $prefix.'.png';
        $tsv = $prefix.'.tsv';

        try {
            $renderer = trim((string) config('expert.material_page_render.binary', 'pdftoppm')) ?: 'pdftoppm';
            $this->run([
                $renderer, '-f', (string) $number, '-l', (string) $number, '-singlefile',
                '-cropbox', '-r', (string) self::DPI, '-gray', '-png', $pdfPath, $prefix,
            ]);
            $size = @getimagesize($image);
            if (! is_array($size) || ($size['mime'] ?? null) !== 'image/png') {
                throw new RuntimeException('Invalid OCR raster.');
            }
            [$width, $height] = $size;
            $this->assertRasterSize($width, $height);

            $engineOptions = $legacyModelDirectory === null
                ? ['tsv']
                : ['--oem', '0', '--tessdata-dir', $legacyModelDirectory, '-c', 'tessedit_create_tsv=1'];
            $this->run([
                $this->tesseract(), $image, $prefix, '-l', self::LANGUAGES, '--dpi', (string) self::DPI,
                ...$engineOptions,
            ]);
            $bytes = @filesize($tsv);
            if (! is_int($bytes) || $bytes > 2 * 1024 * 1024) {
                throw new RuntimeException('OCR output is missing or exceeds the size limit.');
            }
            $output = @file_get_contents($tsv);
            if (! is_string($output)) {
                throw new RuntimeException('Could not read OCR output.');
            }

            return $this->parseTsv($output, $width, $height);
        } finally {
            @unlink($image);
            @unlink($tsv);
        }
    }

    private function assertPageSize(string $pdfPath, int $number): void
    {
        $binary = trim((string) config('expert.material_page_ocr.pdfinfo', 'pdfinfo')) ?: 'pdfinfo';
        $process = new Process(
            [$binary, '-f', (string) $number, '-l', (string) $number, $pdfPath],
            env: ['LC_ALL' => 'C'],
            timeout: 10,
        );
        $process->mustRun();
        if (preg_match('/^Page(?:[ \t]+\d+)?[ \t]+size:[ \t]*([0-9.]+) x ([0-9.]+) pts/m', $process->getOutput(), $size) !== 1) {
            throw new RuntimeException('Unknown PDF page dimensions.');
        }
        $this->assertRasterSize(ceil((float) $size[1] * self::DPI / 72), ceil((float) $size[2] * self::DPI / 72));
    }

    private function assertRasterSize(int|float $width, int|float $height): void
    {
        if ($width < 1 || $height < 1 || max($width, $height) > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('OCR raster exceeds the pixel limit.');
        }
    }

    private function parseTsv(string $output, int $width, int $height): array
    {
        $records = preg_split('/\r?\n/', rtrim($output, "\r\n"));
        $header = array_shift($records);
        if ($header !== "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext"
            || ! mb_check_encoding($output, 'UTF-8')) {
            throw new RuntimeException('Invalid Tesseract TSV output.');
        }

        $words = [];
        $lines = [];
        $confidenceSum = 0.0;
        $confidenceWeight = 0;
        foreach ($records as $record) {
            $columns = explode("\t", $record, 12);
            if ($columns[0] !== '5') {
                continue;
            }
            if (count($columns) !== 12
                || ! ctype_digit($columns[6]) || ! ctype_digit($columns[7])
                || ! ctype_digit($columns[8]) || ! ctype_digit($columns[9])
                || ! is_numeric($columns[10])) {
                throw new RuntimeException('Invalid Tesseract word record.');
            }
            $text = trim($columns[11]);
            if ($text === '') {
                continue;
            }

            [$x, $y, $w, $h] = array_map('intval', array_slice($columns, 6, 4));
            $confidence = (float) $columns[10];
            if ($x < 0 || $y < 0 || $w < 1 || $h < 1 || $x + $w > $width || $y + $h > $height
                || ! is_finite($confidence) || $confidence < 0 || $confidence > 100) {
                throw new RuntimeException('Invalid Tesseract word coordinates or confidence.');
            }
            $words[] = compact('text', 'x', 'y', 'w', 'h', 'confidence');
            $lineKey = implode(':', array_slice($columns, 2, 3));
            $lines[$lineKey][] = $text;
            $weight = mb_strlen($text, 'UTF-8');
            $confidenceSum += $confidence * $weight;
            $confidenceWeight += $weight;
        }

        return [
            'width' => $width,
            'height' => $height,
            'dpi' => self::DPI,
            'text' => implode("\n", array_map(static fn (array $line): string => implode(' ', $line), $lines)),
            'confidence' => $confidenceWeight > 0 ? $confidenceSum / $confidenceWeight : 0.0,
            'words' => $words,
        ];
    }

    private function tesseract(): string
    {
        return trim((string) config('expert.material_page_ocr.tesseract', self::ENGINE)) ?: self::ENGINE;
    }

    private function run(array $command): void
    {
        $process = new Process(
            $command,
            env: ['OMP_THREAD_LIMIT' => '1'],
            timeout: max(1, (int) config('expert.material_page_ocr.timeout_seconds', 30)),
        );
        $process->disableOutput()->mustRun();
    }
}
