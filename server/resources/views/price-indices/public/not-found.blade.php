@extends('price-indices.public.layout')

@push('styles')
    <style>
        .not-found { display:grid; grid-template-columns:minmax(0, 3fr) minmax(0, 2fr); align-items:center; gap:24px; padding:clamp(20px, 5vw, 56px); }
        .not-found__code { display:grid; place-items:center; min-height:180px; border-radius:14px; background:var(--primary-soft); color:var(--primary); font-size:clamp(72px, 11vw, 152px); font-weight:800; letter-spacing:-.07em; line-height:1; font-variant-numeric:tabular-nums; }
        .not-found__links { align-items:center; }
        .not-found__links .button { margin:0; }
        .not-found__links .button:hover { background:var(--ink); }
        .not-found__secondary { display:inline-flex; min-height:44px; align-items:center; padding:0 12px; font-weight:650; }
        @media (max-width:760px) {
            .not-found { grid-template-columns:1fr; }
            .not-found__code { grid-row:1; min-height:120px; }
        }
    </style>
@endpush

@section('content')
    <section class="panel not-found" aria-labelledby="not-found-title">
        <div>
            <h1 id="not-found-title">Страница не найдена</h1>
            <p class="lead">Откройте каталог, чтобы найти индекс по названию или коду ОКПД2.</p>
            <div class="actions not-found__links">
                <a class="button" href="{{ $urls->catalog() }}#public-index-search">В каталог индексов</a>
                <a class="not-found__secondary" href="{{ $urls->consumerPrices() }}">Потребительские цены</a>
            </div>
        </div>
        <div class="not-found__code">404</div>
    </section>
@endsection
