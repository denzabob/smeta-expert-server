<?php

namespace App\Services;

use App\Models\Material;

class PriceUnitConversionService
{
    /**
     * Convert a source price to the material's declared unit.
     * conversion_factor is the number of target units contained in one source unit.
     *
     * @return array{ok: bool, reason?: string, source_price: float, source_unit: string, target_unit: string, conversion_factor?: float, price_per_calc_unit?: float, conversion_formula?: string, conversion_method?: string}
     */
    public function convert(
        Material $material,
        float|int|string $sourcePrice,
        ?string $sourceUnit,
        float|int|string|null $declaredFactor = null,
        bool $allowManualFactor = false,
    ): array {
        $price = (float) $sourcePrice;
        $fromLabel = trim((string) ($sourceUnit ?: $material->unit));
        $toLabel = trim((string) ($material->unit ?: $fromLabel));
        $from = $this->unitCode($fromLabel);
        $to = $this->unitCode($toLabel);
        $factor = null;
        $method = null;
        $formula = null;
        $providedFactor = is_numeric($declaredFactor) ? (float) $declaredFactor : null;

        if ($allowManualFactor && $providedFactor !== null && $providedFactor > 0) {
            $factor = $providedFactor;
            $method = 'manual';
            $formula = $this->factorFormula($fromLabel, $toLabel, $factor, 'коэффициент задан экспертом');
        } elseif ($providedFactor !== null && $providedFactor > 0 && abs($providedFactor - 1.0) > 0.0000005) {
            // Imported MaterialPrice rows already carry a declared conversion factor.
            $factor = $providedFactor;
            $method = 'declared';
            $formula = $this->factorFormula($fromLabel, $toLabel, $factor, 'коэффициент источника');
        } elseif ($from === $to) {
            $factor = 1.0;
            $method = 'identity';
            $formula = $this->factorFormula($fromLabel, $toLabel, $factor, 'без пересчёта');
        } elseif ($from === 'sheet' && $to === 'area') {
            $area = $this->sheetAreaM2($material);
            if ($area !== null) {
                $factor = $area;
                $method = 'sheet_area';
                $formula = $this->factorFormula(
                    $fromLabel,
                    $toLabel,
                    $factor,
                    $this->dimensionFormula($material),
                );
            }
        } elseif ($from === 'area' && $to === 'sheet') {
            $area = $this->sheetAreaM2($material);
            if ($area !== null) {
                $factor = 1 / $area;
                $method = 'sheet_area';
                $formula = $this->factorFormula(
                    $fromLabel,
                    $toLabel,
                    $factor,
                    'обратный пересчёт по площади листа ' . $this->dimensionFormula($material),
                );
            }
        } elseif ($from === 'pack' && $to === 'piece') {
            $packQty = $this->positiveMetadataValue($material, 'pack_qty');
            if ($packQty !== null) {
                $factor = $packQty;
                $method = 'pack_qty';
                $formula = $this->factorFormula($fromLabel, $toLabel, $factor, 'pack_qty');
            }
        } elseif ($from === 'roll' && $to === 'meter') {
            $rollLength = $this->positiveMetadataValue($material, 'roll_length_m');
            if ($rollLength !== null) {
                $factor = $rollLength;
                $method = 'roll_length';
                $formula = $this->factorFormula($fromLabel, $toLabel, $factor, 'roll_length_m');
            }
        }

        if ($factor === null || $factor <= 0) {
            return [
                'ok' => false,
                'reason' => 'unit_conversion_missing',
                'source_price' => $price,
                'source_unit' => $fromLabel,
                'target_unit' => $toLabel,
            ];
        }

        $factor = round($factor, 6, PHP_ROUND_HALF_UP);
        if ($factor <= 0) {
            return [
                'ok' => false,
                'reason' => 'unit_conversion_missing',
                'source_price' => $price,
                'source_unit' => $fromLabel,
                'target_unit' => $toLabel,
            ];
        }

        return [
            'ok' => true,
            'source_price' => $price,
            'source_unit' => $fromLabel,
            'target_unit' => $toLabel,
            'conversion_factor' => $factor,
            'price_per_calc_unit' => round($price / $factor, 4, PHP_ROUND_HALF_UP),
            'conversion_formula' => $formula ?? $this->factorFormula($fromLabel, $toLabel, $factor),
            'conversion_method' => $method ?? 'declared',
        ];
    }

    private function unitCode(string $unit): string
    {
        $unit = mb_strtolower(trim($unit), 'UTF-8');
        $unit = str_replace([' ', 'ё'], ['', 'е'], $unit);

        return match ($unit) {
            'м2', 'm2', 'м²' => 'area',
            'лист', 'лист.', 'листа', 'sheet', 'sheets' => 'sheet',
            'м.п.', 'м.п', 'п.м.', 'п.м', 'пог.м', 'пог.м.', 'м', 'm', 'meter', 'meters' => 'meter',
            'упак', 'упак.', 'уп', 'уп.', 'упаковка', 'упаковка.', 'pack', 'package' => 'pack',
            'шт', 'шт.', 'штука', 'штук', 'piece', 'pieces', 'pcs' => 'piece',
            'рулон', 'рул.', 'roll', 'rolls' => 'roll',
            default => $unit,
        };
    }

    private function sheetAreaM2(Material $material): ?float
    {
        $length = (float) $material->length_mm;
        $width = (float) $material->width_mm;
        $area = ($length * $width) / 1_000_000;

        return $length > 0 && $width > 0 && $area > 0 ? $area : null;
    }

    private function positiveMetadataValue(Material $material, string $key): ?float
    {
        $value = data_get($material->metadata, $key);
        if (!is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return (float) $value;
    }

    private function dimensionFormula(Material $material): string
    {
        $length = $this->format((float) $material->length_mm / 1000);
        $width = $this->format((float) $material->width_mm / 1000);

        return "лист {$length} × {$width} м";
    }

    private function factorFormula(string $from, string $to, float $factor, ?string $note = null): string
    {
        $formula = '1 ' . $from . ' = ' . $this->format($factor) . ' ' . $to;
        if ($note !== null && $note !== '') {
            $formula .= ' (' . $note . ')';
        }

        return $formula;
    }

    private function format(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, ',', ' '), '0'), ',');
    }
}
