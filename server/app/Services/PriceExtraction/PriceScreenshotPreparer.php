<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Services\LLM\DTO\LLMImageContent;

/**
 * Checks a screenshot and shrinks a large one before it is sent to the model. The stored
 * source file stays untouched. EXIF rotation of photographs is not applied.
 */
class PriceScreenshotPreparer
{
    private const DECODERS = [
        'image/png' => 'imagecreatefrompng',
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/webp' => 'imagecreatefromwebp',
    ];

    private const MIN_SIDE = 50;
    private const JPEG_QUALITY = 90;

    /**
     * @return array{mime: string, width: int, height: int}
     * @throws PriceExtractionException
     */
    public function inspect(string $path, string $name): array
    {
        $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '');
        $size = isset(self::DECODERS[$mime]) ? @getimagesize($path) : false;

        if (! is_array($size) || (int) $size[0] < self::MIN_SIDE || (int) $size[1] < self::MIN_SIDE) {
            throw new PriceExtractionException('unsupported_image', "«{$name}»: нужен скриншот в формате PNG, JPEG или WebP.");
        }

        [$width, $height] = [(int) $size[0], (int) $size[1]];

        if ($width * $height > (int) config('price_extraction.max_image_pixels')) {
            throw new PriceExtractionException('image_too_large', "«{$name}»: изображение слишком большое.");
        }
        if ($height > $width * (float) config('price_extraction.max_image_aspect')) {
            throw new PriceExtractionException(
                'image_too_tall',
                "«{$name}»: слишком длинный скриншот, текст станет нечитаемым. Разделите его на несколько.",
            );
        }

        return ['mime' => $mime, 'width' => $width, 'height' => $height];
    }

    /** @throws PriceExtractionException */
    public function prepare(string $path, string $name, string $reference): LLMImageContent
    {
        ['mime' => $mime, 'width' => $width, 'height' => $height] = $this->inspect($path, $name);
        $sourceBytes = (int) filesize($path);
        $longSide = (int) config('price_extraction.image_long_side');

        if (max($width, $height) <= $longSide) {
            return new LLMImageContent($reference, $name, $mime, (string) file_get_contents($path), $width, $height, $sourceBytes);
        }

        $scale = $longSide / max($width, $height);
        [$targetWidth, $targetHeight] = [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
        $source = @(self::DECODERS[$mime])($path);
        if (! $source) {
            throw new PriceExtractionException('unsupported_image', "«{$name}»: не удалось прочитать изображение.");
        }

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        // Transparent areas become white, as on a page.
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, self::JPEG_QUALITY);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);
        imagedestroy($source);

        return new LLMImageContent($reference, $name, 'image/jpeg', $bytes, $targetWidth, $targetHeight, $sourceBytes);
    }
}
