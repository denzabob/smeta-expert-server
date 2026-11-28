<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertProjectMaterial;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ExpertSheetCornerOcr
{
    public function __construct(private readonly ExpertStorageService $storage) {}

    /** @return array{sheet_number: int, side: string}|null */
    public function recognize(ExpertProjectMaterial $material, string $imageKey): ?array
    {
        return $this->storage->withTemporaryFile(
            $this->storage->cacheDisk(), $imageKey,
            fn (string $path) => $this->readCorner($path),
            $this->storage->contextForMaterial($material),
        );
    }

    private function readCorner(string $path): ?array
    {
        $size = @getimagesize($path);
        if (! is_array($size) || $size[2] !== IMAGETYPE_JPEG || max($size[0], $size[1]) > 4096) {
            throw new RuntimeException('Invalid sheet preview.');
        }
        $image = @imagecreatefromjpeg($path);
        if ($image === false) {
            throw new RuntimeException('Cannot open sheet preview.');
        }

        $width = max(1, (int) ceil($size[0] * 0.42));
        $height = max(1, (int) ceil($size[1] * 0.18));
        $corner = imagecrop($image, ['x' => $size[0] - $width, 'y' => 0, 'width' => $width, 'height' => $height]);
        $temporary = tempnam(sys_get_temp_dir(), 'expert-sheet-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate sheet crop.');
        }

        try {
            if ($corner === false || ! imagepng($corner, $temporary)) {
                throw new RuntimeException('Cannot render sheet corner.');
            }
            $binary = trim((string) config('expert.material_page_ocr.tesseract', 'tesseract')) ?: 'tesseract';
            $process = new Process(
                [$binary, $temporary, 'stdout', '-l', 'rus+eng', '--psm', '6', '--dpi', '180', 'tsv'],
                env: ['OMP_THREAD_LIMIT' => '1'],
                timeout: 8,
            );
            $process->mustRun();

            return $this->extractNumber($process->getOutput());
        } finally {
            @unlink($temporary);
        }
    }

    private function extractNumber(string $tsv): ?array
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $tsv) ?: [] as $record) {
            $columns = explode("\t", $record, 12);
            if (count($columns) !== 12 || $columns[0] !== '5' || trim($columns[11]) === '' || ! is_numeric($columns[10])) {
                continue;
            }
            $key = implode(':', array_slice($columns, 2, 3));
            $lines[$key][] = ['word' => $columns[11], 'confidence' => (float) $columns[10]];
        }

        $candidates = [];
        foreach ($lines as $words) {
            $line = trim(implode(' ', array_column($words, 'word')));
            $labelled = preg_match('/^(?:л\s*\.?\s*д\s*\.?|лист)\s*[:№#]?\s*/iu', $line, $prefix) === 1;
            if (! $labelled && count($lines) !== 1) {
                continue;
            }
            $numberPart = $labelled ? substr($line, strlen($prefix[0])) : $line;
            if (preg_match('/^(\d{1,7})(?:\s*(об\.?|оборот))?$/iu', $numberPart, $parts) !== 1 || (int) $parts[1] === 0) {
                continue;
            }

            $confidences = array_column(array_filter($words, static fn (array $word) => preg_match('/\d/', $word['word']) === 1), 'confidence');
            if ($confidences === [] || min($confidences) < ($labelled ? 65 : 82)) {
                continue;
            }
            $side = isset($parts[2]) ? 'back' : 'front';
            $candidates[$parts[1].':'.$side] = ['sheet_number' => (int) $parts[1], 'side' => $side];
        }

        return count($candidates) === 1 ? reset($candidates) : null;
    }
}
