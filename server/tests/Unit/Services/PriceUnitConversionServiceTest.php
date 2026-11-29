<?php

namespace Tests\Unit\Services;

use App\Models\Material;
use App\Services\PriceUnitConversionService;
use Tests\TestCase;

class PriceUnitConversionServiceTest extends TestCase
{
    public function test_sheet_price_is_normalized_to_square_metres_with_four_decimal_places(): void
    {
        $result = app(PriceUnitConversionService::class)->convert(
            $this->material('м²', ['type' => 'plate', 'length_mm' => 2750, 'width_mm' => 2110]),
            2400,
            'лист',
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(5.8025, $result['conversion_factor']);
        $this->assertSame(413.6148, $result['price_per_calc_unit']);
        $this->assertSame('м²', $result['target_unit']);
        $this->assertSame('1 лист = 5,8025 м² (лист 2,75 × 2,11 м)', $result['conversion_formula']);
    }

    public function test_square_metre_price_can_be_converted_to_sheet_price(): void
    {
        $result = app(PriceUnitConversionService::class)->convert(
            $this->material('лист', ['type' => 'plate', 'length_mm' => 2000, 'width_mm' => 1000]),
            120,
            'м²',
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(0.5, $result['conversion_factor']);
        $this->assertSame(240.0, $result['price_per_calc_unit']);
    }

    public function test_package_quantity_and_roll_length_convert_using_material_metadata(): void
    {
        $converter = app(PriceUnitConversionService::class);
        $piecePrice = $converter->convert($this->material('шт', ['metadata' => ['pack_qty' => 8]]), 100, 'упак.');
        $meterPrice = $converter->convert($this->material('м.п.', ['metadata' => ['roll_length_m' => 25]]), 120, 'рулон');

        $this->assertTrue($piecePrice['ok']);
        $this->assertSame(8.0, $piecePrice['conversion_factor']);
        $this->assertSame(12.5, $piecePrice['price_per_calc_unit']);
        $this->assertTrue($meterPrice['ok']);
        $this->assertSame(25.0, $meterPrice['conversion_factor']);
        $this->assertSame(4.8, $meterPrice['price_per_calc_unit']);
    }

    public function test_linear_metre_aliases_need_no_conversion(): void
    {
        $result = app(PriceUnitConversionService::class)->convert($this->material('м.п.'), 15.1254, 'п.м.');

        $this->assertTrue($result['ok']);
        $this->assertSame(1.0, $result['conversion_factor']);
        $this->assertSame(15.1254, $result['price_per_calc_unit']);
    }

    public function test_missing_dimensions_or_metadata_returns_a_conversion_issue(): void
    {
        $sheet = app(PriceUnitConversionService::class)->convert($this->material('м²', ['type' => 'plate']), 2400, 'лист');
        $pack = app(PriceUnitConversionService::class)->convert($this->material('шт'), 100, 'упак.');

        $this->assertFalse($sheet['ok']);
        $this->assertSame('unit_conversion_missing', $sheet['reason']);
        $this->assertFalse($pack['ok']);
        $this->assertSame('unit_conversion_missing', $pack['reason']);
    }

    public function test_explicit_manual_factor_is_used_and_marked_as_expert_provided(): void
    {
        $result = app(PriceUnitConversionService::class)->convert(
            $this->material('м²', ['type' => 'plate']),
            2400,
            'лист',
            5.8,
            allowManualFactor: true,
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(5.8, $result['conversion_factor']);
        $this->assertSame(413.7931, $result['price_per_calc_unit']);
        $this->assertSame('manual', $result['conversion_method']);
        $this->assertStringContainsString('коэффициент задан экспертом', $result['conversion_formula']);
    }

    private function material(string $unit, array $attributes = []): Material
    {
        $material = new Material(array_replace(['unit' => $unit, 'metadata' => []], $attributes));
        return $material;
    }
}
