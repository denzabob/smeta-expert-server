<?php

namespace App\Services;

class EdgeProcessingService
{
    // Количество торцов по ширине, по длине и подпись новых схем.
    public const ADDITIONAL_SCHEMES = [
        'top' => [0, 1, 'Только верх'],
        'left' => [1, 0, 'Только слева'],
        'top_right' => [1, 1, 'Верх и справа'],
        'bottom_left' => [1, 1, 'Низ и слева'],
        'bottom_right' => [1, 1, 'Низ и справа'],
        'right_bottom_left' => [2, 1, 'Три стороны, кроме верхней'],
        'top_right_bottom' => [1, 2, 'Три стороны, кроме левой'],
        'top_bottom_left' => [1, 2, 'Три стороны, кроме правой'],
    ];

    public static function calculateLength(string $type, float $width, float $length): float
    {
        if ($width <= 0 || $length <= 0) {
            return 0;
        }

        // Исторический расчёт для старого калькулятора.
        if ($type === 'П') {
            return 2 * $length + $width;
        }

        $result = self::calculatePositionLength($type, $width, $length);
        return $result ?? throw new \InvalidArgumentException("Неизвестная схема кромки: {$type}");
    }

    public static function calculatePositionLength(string $type, float $width, float $length): ?float
    {
        if (isset(self::ADDITIONAL_SCHEMES[$type])) {
            [$widthSides, $lengthSides] = self::ADDITIONAL_SCHEMES[$type];
            return $widthSides * $width + $lengthSides * $length;
        }

        return match ($type) {
            'none' => 0,
            'O' => ($width + $length) * 2,
            '=' => $length * 2,
            '||' => $width * 2,
            'L' => $width + $length,
            'П' => 2 * $width + $length,
            'long_one' => $length,
            'short_one' => $width,
            default => null,
        };
    }
}
