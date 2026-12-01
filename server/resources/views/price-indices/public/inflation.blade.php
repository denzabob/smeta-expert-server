@extends('price-indices.public.layout')

@section('content')
    <nav class="crumbs" aria-label="Хлебные крошки"><a href="{{ $urls->catalog() }}">Индексы</a> → <span aria-current="page">Инфляция в России</span></nav>
    <div class="eyebrow">По данным Росстата</div>
    <h1>Инфляция в России</h1>
    <p class="lead">Последний месяц в опубликованном ряду ИПЦ — {{ $formatter->period($summary['latest']) }}.</p>

    <section class="grid" aria-label="Изменение потребительских цен">
        @foreach ($summary['metrics'] as $metric)
            <article class="panel card">
                <h2>{{ $metric['label'] }}</h2>
                <p class="metric__value">{{ $metric['percent'] === null ? 'Недостаточно данных' : $formatter->percent($metric['percent']) }}</p>
                <p class="method">База сравнения — {{ $formatter->period($metric['base']) }}.</p>
            </article>
        @endforeach
    </section>

    <section class="panel section">
        <h2>Как рассчитаны показатели</h2>
        <p>Используем общий индекс потребительских цен на товары и услуги по России. Перемножаем месячные индексы, делённые на 100, за месяцы после базы сравнения по последний месяц включительно. Затем вычитаем единицу из результата и переводим его в проценты.</p>
        <p>Из-за округления исходных месячных индексов результат может отличаться от показателя за тот же период, опубликованного Росстатом отдельно.</p>
        @if ($sourceUrl)
            <p><a href="{{ $sourceUrl }}" rel="nofollow noopener">Источник данных — Росстат</a></p>
        @endif
        <p><a href="{{ $seriesUrl }}">Месячный ряд ИПЦ и расчёт за выбранный период</a></p>
        <p><a href="{{ $urls->consumerPrices() }}">Индексы потребительских цен по категориям</a></p>
    </section>
@endsection
