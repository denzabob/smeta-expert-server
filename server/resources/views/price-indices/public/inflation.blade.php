@extends('price-indices.public.layout')

@push('styles')
    <style>
        .inflation-summary { margin-bottom:20px; }
        .inflation-summary .metric { padding:clamp(16px, 2.5vw, 24px); }
        .inflation-summary .metric__value { margin-inline-start:0; font-size:clamp(26px, 4vw, 40px); line-height:1.15; color:var(--primary); }
        .inflation-summary .metric__value--missing { font-size:inherit; color:var(--muted); }
        .inflation-summary .method { margin:8px 0 0; font-size:14px; }
        .inflation-calculator { margin:0 0 28px; }
        .inflation-calculator .button { margin:0; }
        .inflation-groups .summary-grid { margin-bottom:0; }
        .inflation-group { display:flex; flex-direction:column; padding:16px; }
        .inflation-group h3 { margin:0; font-size:17px; }
        .inflation-group dl { margin:10px 0 14px; }
        .inflation-group dl div { display:flex; flex-wrap:wrap; justify-content:space-between; gap:0 12px; padding:7px 0; border-bottom:1px solid var(--outline); }
        .inflation-group dd { margin:0; font-weight:700; font-variant-numeric:tabular-nums; }
        .inflation-group > a { display:inline-flex; align-items:center; align-self:flex-start; min-height:44px; margin-top:auto; }
    </style>
@endpush

@section('content')
    <nav class="crumbs" aria-label="Хлебные крошки"><a href="{{ $urls->catalog() }}">Индексы</a> → <span aria-current="page">Инфляция в России</span></nav>
    <div class="eyebrow">По данным Росстата</div>
    <h1>Инфляция в России</h1>
    <p class="lead">Последний месяц в опубликованном ряду ИПЦ — {{ $formatter->period($summary['latest']) }}.</p>

    <dl class="summary-grid inflation-summary" aria-label="Общая инфляция">
        @foreach ($summary['metrics'] as $metric)
            <div class="metric">
                <dt>{{ $metric['label'] }}</dt>
                <dd @class(['metric__value', 'metric__value--missing' => $metric['percent'] === null])>
                    {{ $metric['percent'] === null ? 'Недостаточно данных' : $formatter->percent($metric['percent']) }}
                </dd>
                <dd class="method">База сравнения — {{ $formatter->period($metric['base']) }}.</dd>
            </div>
        @endforeach
    </dl>
    <div class="inflation-calculator">
        <a class="button" href="{{ $seriesUrl }}#public-index-calculator">Рассчитать инфляцию за свой период</a>
    </div>

    @if ($summary['categories']->isNotEmpty())
        <section class="panel section inflation-groups" aria-labelledby="inflation-groups-title">
            <h2 id="inflation-groups-title">Инфляция по группам товаров и услуг</h2>
            <p class="method">Периоды сравнения те же, что для общего ИПЦ.</p>
            <div class="summary-grid">
                @foreach ($summary['categories'] as $category)
                    <article class="metric inflation-group">
                        <h3>{{ $category['name'] }}</h3>
                        <dl>
                            @foreach ($category['metrics'] as $metric)
                                <div>
                                    <dt>{{ $metric['label'] }}</dt>
                                    <dd>{{ $metric['percent'] === null ? 'Недостаточно данных' : $formatter->percent($metric['percent']) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        <a href="{{ $urls->detail($category['slug'], $family) }}#public-index-calculator"
                           aria-label="Рассчитать за период: {{ $category['name'] }}">Рассчитать за период</a>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <section class="panel section">
        <h2>Как рассчитаны показатели</h2>
        <p>Для общего показателя используем ИПЦ на все товары и услуги, для каждой категории — её месячный ряд. Перемножаем месячные индексы, делённые на 100, со следующего месяца после базы сравнения по последний доступный месяц включительно. Затем вычитаем единицу из результата и переводим его в проценты.</p>
        <p>Из-за округления исходных месячных индексов результат может отличаться от показателя за тот же период, опубликованного Росстатом отдельно.</p>
        @if ($sourceUrl)
            <p><a href="{{ $sourceUrl }}" rel="nofollow noopener">Источник данных — Росстат</a></p>
        @endif
        <p><a href="{{ $urls->consumerPrices() }}">Индексы потребительских цен по категориям</a></p>
    </section>
@endsection
