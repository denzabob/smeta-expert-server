<?php

namespace App\Dto;

class TotalsDto
{
    public float $materials_cost = 0;
    public float $operations_cost = 0;
    public float $fittings_cost = 0;
    public float $expenses_cost = 0;
    public float $labor_works_cost = 0;  // Монтажно-сборочные работы
    public float $subtotal = 0;
    public ?float $total = 0;
    public ?float $grand_total = 0;
    public ?float $total_amount = 0;
    public bool $total_is_valid = true;
    /** @var list<array{role: string, material_id: int, name: string, pricing_issues: list<string>}> */
    public array $pricing_issues = [];

    public function toArray(): array
    {
        return [
            'materials_cost' => round($this->materials_cost, 2),
            'operations_cost' => round($this->operations_cost, 2),
            'fittings_cost' => round($this->fittings_cost, 2),
            'expenses_cost' => round($this->expenses_cost, 2),
            'labor_works_cost' => round($this->labor_works_cost, 2),
            'subtotal' => round($this->subtotal, 2),
            'total' => $this->roundNullable($this->total),
            'grand_total' => $this->roundNullable($this->grand_total),
            'total_amount' => $this->roundNullable($this->total_amount),
            'total_is_valid' => $this->total_is_valid,
            'pricing_issues_count' => count($this->pricing_issues),
            'pricing_issues' => $this->pricing_issues,
        ];
    }

    private function roundNullable(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }
}
