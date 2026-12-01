<?php

namespace App\Domain\PriceIndices\Http\Controllers;

use App\Domain\PriceIndices\Application\Services\GetPublicIndexPage;
use App\Domain\PriceIndices\Application\Services\GetPublicInflationSummary;
use App\Domain\PriceIndices\Application\Services\PublicIndexFamilyRegistry;
use App\Domain\PriceIndices\Application\Support\PublicIndexFormatter;
use App\Domain\PriceIndices\Application\Support\PublicPriceIndexUrl;
use Illuminate\Contracts\View\View;

final class PublicInflationController
{
    public function __invoke(
        GetPublicIndexPage $pages,
        GetPublicInflationSummary $inflation,
        PublicPriceIndexUrl $urls,
        PublicIndexFormatter $formatter,
    ): View {
        $family = PublicIndexFamilyRegistry::CONSUMER_PRICES;
        $slug = GetPublicInflationSummary::SERIES_SLUG;
        $page = $pages->execute($family, $slug);
        abort_if($page->period_to === null, 404);
        $summary = $inflation->execute($page);
        $period = $formatter->period($summary['latest']);
        $sourceUrl = $page->sourceFile?->source?->source_page_url ?: $page->sourceFile?->source_url;

        return view('price-indices.public.inflation', [
            'title' => 'Инфляция в России — '.$period.' | ПРИЗМА',
            'description' => 'Инфляция в России за месяц, год к году и с начала года. Последний месяц в данных Росстата — '.$period.'.',
            'canonical' => $urls->inflation(),
            'urls' => $urls,
            'formatter' => $formatter,
            'summary' => $summary,
            'family' => $family,
            'seriesUrl' => $urls->detail($slug, $family),
            'sourceUrl' => is_string($sourceUrl) && preg_match('~^https?://~i', $sourceUrl)
                && filter_var($sourceUrl, FILTER_VALIDATE_URL) ? $sourceUrl : null,
        ]);
    }
}
