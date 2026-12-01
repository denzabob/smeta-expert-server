<?php

namespace App\Domain\PriceIndices\Application\Services;

use App\Domain\PriceIndices\Application\Data\ParsedConsumerPriceIndexSnapshot;
use App\Domain\PriceIndices\Application\Support\DecimalMath;
use App\Domain\PriceIndices\Domain\Observations\StatisticalObservation;
use App\Domain\PriceIndices\Domain\PublicPages\StatisticalPublicSeriesPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class GetPublicInflationSummary
{
    public const SERIES_SLUG = 'all-items-and-services';

    public function __construct(private readonly DecimalMath $decimal) {}

    public function isAvailable(): bool
    {
        return StatisticalPublicSeriesPage::query()
            ->where('slug', self::SERIES_SLUG)
            ->where('is_indexable', true)
            ->whereNotNull('period_to')
            ->whereRelation('dataset', 'code', ParsedConsumerPriceIndexSnapshot::DATASET_CODE)
            ->exists();
    }

    public function execute(StatisticalPublicSeriesPage $page): array
    {
        $latest = $page->period_to->toImmutable();
        $categoryPages = StatisticalPublicSeriesPage::query()
            ->where('dataset_id', $page->dataset_id)
            ->where('import_id', $page->import_id)
            ->where('is_indexable', true)
            ->where('slug', '!=', self::SERIES_SLUG)
            ->where('period_to', '>=', $latest->toDateString())
            ->with('classifierItem:id,name')
            ->orderBy('slug')
            ->get();
        $observations = StatisticalObservation::query()
            ->where('import_id', $page->import_id)
            ->whereIn('series_id', $categoryPages->pluck('series_id')->push($page->series_id))
            ->whereBetween('period_start', [$latest->subYear()->addMonth()->toDateString(), $latest->toDateString()])
            ->get(['series_id', 'period_start', 'value', 'missing_reason'])
            ->groupBy(['series_id', fn (StatisticalObservation $observation): string => $observation->period_start->format('Y-m')]);

        return [
            'latest' => $latest,
            'metrics' => $this->metrics($latest, $observations->get($page->series_id, collect())),
            'categories' => $categoryPages->map(fn (StatisticalPublicSeriesPage $category): array => [
                'slug' => $category->slug,
                'name' => $category->classifierItem->name,
                'metrics' => $this->metrics($latest, $observations->get($category->series_id, collect())),
            ]),
        ];
    }

    private function metrics(CarbonImmutable $latest, Collection $observations): array
    {
        return [
            $this->metric('За месяц', $latest->subMonth(), $latest, $observations),
            $this->metric('Год к году', $latest->subYear(), $latest, $observations),
            $this->metric('С начала '.$latest->year.' года', $latest->startOfYear()->subMonth(), $latest, $observations),
        ];
    }

    private function metric(string $label, CarbonImmutable $base, CarbonImmutable $end, Collection $observations): array
    {
        $coefficient = '1';
        for ($month = $base->addMonth(); $month <= $end; $month = $month->addMonth()) {
            $matches = $observations->get($month->format('Y-m'), collect());
            $observation = $matches->first();
            $value = $observation?->value;
            if ($matches->count() !== 1 || $observation->missing_reason !== null
                || ! is_string($value) || $this->decimal->compare($value, '0') <= 0) {
                return ['label' => $label, 'base' => $base, 'percent' => null];
            }

            $coefficient = $this->decimal->multiply($coefficient, $this->decimal->divide($value, '100'));
        }

        $percent = $this->decimal->multiply($this->decimal->subtract($coefficient, '1'), '100');

        return ['label' => $label, 'base' => $base, 'percent' => $this->decimal->roundHalfUp($percent, 2)];
    }
}
