@php echo '<?xml version="1.0" encoding="UTF-8"?>'; @endphp
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    @foreach ([$urls->catalog(), $urls->producerPrices(), $urls->producerPriceProducts(), $urls->consumerPrices()] as $topLevelUrl)
        <url>
            <loc>{{ $topLevelUrl }}</loc>
            @if ($lastModifiedAt)<lastmod>{{ $lastModifiedAt->toAtomString() }}</lastmod>@endif
        </url>
    @endforeach
    @if ($inflationEntry)
        <url>
            <loc>{{ $urls->inflation() }}</loc>
            <lastmod>{{ $inflationEntry->generated_at->toAtomString() }}</lastmod>
        </url>
    @endif
@foreach ($entries as $entry)
    <url>
        <loc>{{ $urls->detailForPage($entry) }}</loc>
        <lastmod>{{ $entry->generated_at->toAtomString() }}</lastmod>
    </url>
@endforeach
</urlset>
