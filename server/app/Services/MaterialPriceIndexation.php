<?php

namespace App\Services;

use App\Domain\PriceIndices\Application\Services\CalculatePublicStatisticalIndex;
use App\Domain\PriceIndices\Application\Services\PublicIndexFamilyRegistry;
use App\Domain\PriceIndices\Application\Support\DecimalMath;
use App\Domain\PriceIndices\Application\Support\PublicPriceIndexUrl;
use App\Domain\PriceIndices\Domain\Exceptions\PriceIndicesApiException;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use Illuminate\Validation\ValidationException;

final class MaterialPriceIndexation
{
    public function __construct(
        private readonly CalculatePublicStatisticalIndex $calculator,
        private readonly PublicIndexFamilyRegistry $families,
        private readonly PublicPriceIndexUrl $urls,
        private readonly DecimalMath $decimal,
    ) {}

    public static function allows(Project $project, array $candidate): bool
    {
        $valuationMonth = ($project->valuation_date ?? today())->format('Y-m');
        $basisDate = $candidate['price_date'] ?? null;

        return (bool) ($project->price_policy['indexation_enabled'] ?? false)
            && in_array($candidate['source_kind'], [ProjectMaterialPrice::SOURCE_CATALOG, ProjectMaterialPrice::SOURCE_OBSERVATION, ProjectMaterialPrice::SOURCE_PRICE_LIST], true)
            && $basisDate && substr($basisDate, 0, 7) < $valuationMonth
            && array_diff($candidate['rejection_reasons'], ['observation_too_old']) === [];
    }

    public function apply(Project $project, array $candidate, string $seriesUrl): array
    {
        if (!self::allows($project, $candidate)) {
            throw ValidationException::withMessages(['index_series_url' => 'Индексация доступна для подходящего основания из месяца, предшествующего месяцу оценки, при включённой индексации в проекте.']);
        }

        $series = $this->seriesFromUrl($seriesUrl);
        $valuationDate = ($project->valuation_date ?? today())->toDateString();
        try {
            $index = $this->calculator->execute(
                $series['family'], $series['slug'], substr($candidate['price_date'], 0, 7), substr($valuationDate, 0, 7), null,
            );
        } catch (PriceIndicesApiException $exception) {
            throw ValidationException::withMessages(['index_series_url' => $exception->errorCode === 'public_series_not_available'
                ? 'Опубликованный ряд по этой ссылке недоступен.'
                : 'Ряд не содержит полной цепочки индексов за период от даты основания до даты оценки.']);
        }

        $base = (string) $candidate['price_per_calc_unit'];
        $coefficient = $index['coefficient'];
        $adjusted = $this->decimal->roundHalfUp($this->decimal->multiply($base, $coefficient), 4);
        if ($this->decimal->compare($adjusted, '0') <= 0 || $this->decimal->compare($adjusted, '9999999999.9999') > 0) {
            throw ValidationException::withMessages(['index_series_url' => 'Цена после индексации выходит за допустимые пределы.']);
        }

        return [
            ...$candidate,
            'method' => ProjectMaterialPrice::METHOD_INDEXED,
            'price_per_calc_unit' => $adjusted,
            'indexation' => [
                'series' => [...$series, 'title' => $index['page']['title'] ?? $series['slug']],
                'basis_price_per_calc_unit' => $base,
                'basis_date' => $candidate['price_date'],
                'valuation_date' => $valuationDate,
                'period' => $index['period'],
                'coefficient' => $coefficient,
                'provenance' => $index['provenance'],
            ],
        ];
    }

    private function seriesFromUrl(string $input): array
    {
        $url = rtrim(trim($input), '/');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $slug = basename($path);
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
            foreach ($this->families->all() as $family) {
                $canonical = $this->urls->detail($slug, $family->code);
                if ($url === $canonical) {
                    return ['slug' => $slug, 'family' => $family->code, 'url' => $canonical];
                }
            }
        }

        throw ValidationException::withMessages(['index_series_url' => 'Укажите ссылку на страницу ряда в каталоге «Призма Индексы».']);
    }
}
