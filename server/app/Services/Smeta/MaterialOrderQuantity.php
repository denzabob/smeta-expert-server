<?php

namespace App\Services\Smeta;

final class MaterialOrderQuantity
{
    /** @return array{quantity: float, min_order_qty: ?float, order_step: ?float}|null */
    public static function calculate(float $required, string|float|null $minimum, string|float|null $step): ?array
    {
        $minimum = (float) $minimum;
        $step = (float) $step;
        if ($minimum <= 0 && $step <= 0) {
            return null;
        }

        $quantity = 0.0;
        if ($required > 0) {
            $quantity = max($required, $minimum);
            if ($step > 0) {
                $multiples = $quantity / $step;
                $whole = round($multiples);
                // Ignore floating point noise at an exact multiple.
                $tolerance = 4 * PHP_FLOAT_EPSILON * max(1, abs($multiples));
                $multiples = $whole >= 1 && abs($multiples - $whole) <= $tolerance ? $whole : ceil($multiples);
                $quantity = round($multiples * $step, 4);
            }
        }

        return [
            'quantity' => $quantity,
            'min_order_qty' => $minimum > 0 ? $minimum : null,
            'order_step' => $step > 0 ? $step : null,
        ];
    }
}
