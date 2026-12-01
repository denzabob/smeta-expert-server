<?php

namespace App\Domain\PriceIndices\Application\Services;

use App\Domain\PriceIndices\Domain\Datasets\StatisticalDataset;

final class ListActiveStatisticalDatasets
{
    /** @return list<array{public_id: string, code: string, name: string}> */
    public function execute(): array
    {
        return StatisticalDataset::query()
            ->where('is_enabled', true)
            ->whereHas('activeImport')
            ->orderBy('name')
            ->get(['public_id', 'code', 'name'])
            ->map(static fn (StatisticalDataset $dataset): array => [
                'public_id' => (string) $dataset->public_id,
                'code' => (string) $dataset->code,
                'name' => (string) $dataset->name,
            ])
            ->all();
    }
}
