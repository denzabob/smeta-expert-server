<?php

namespace App\Dto;

final class ResolvedMaterialPrice
{
    public function __construct(
        public readonly float $price,
        public readonly string $unit,
        public readonly float $conversionFactor,
        public readonly string $sourceKind,
        public readonly ?int $sourceId,
        public readonly ?string $basisUrl,
        public readonly ?string $priceDate,
        public readonly ?int $regionId,
        public readonly array $rejectedCandidates,
        public readonly array $candidate,
    ) {}

    public function toArray(): array
    {
        return [
            ...$this->candidate,
            'price' => $this->price,
            'unit' => $this->unit,
            'conversion_factor' => $this->conversionFactor,
            'basis_url' => $this->basisUrl,
            'price_date' => $this->priceDate,
            'region_id' => $this->regionId,
            'rejected_candidates' => $this->rejectedCandidates,
        ];
    }
}
