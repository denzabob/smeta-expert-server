@php
  /** @var array $pricing  OperationAggregateDto::pricing (project operation price policy / pins) */
  $money = fn ($value) => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 2, ',', ' '), '0'), ',');
  $date = fn ($value) => $value ? implode('.', array_reverse(explode('-', substr((string) $value, 0, 10)))) : null;
  $methodLabels = [
    'mean' => 'среднее',
    'median' => 'медиана',
    'min' => 'минимум',
    'single' => 'один источник',
    'manual' => 'цена эксперта',
  ];
  $pinSourceLabels = [
    'policy' => 'по базе цен',
    'legacy' => 'прежним способом',
    'manual' => 'цена эксперта для проекта',
  ];
  $issueLabels = [
    'insufficient_sources' => 'источников меньше установленного минимума',
    'high_variation' => 'разброс цен выше допустимого',
    'unverified_sources' => 'использованы цены без подтверждения',
    'not_backed_by_price_base' => 'часть цены рассчитана прежним способом',
    'pinned_differs' => 'текущая цена отличается от закреплённой более чем на 10%',
  ];
  $mode = $pricing['mode'] ?? null;
  $parts = is_array($pricing['parts'] ?? null) ? $pricing['parts'] : [];
  $showMaterial = count($parts) > 1;
  $issues = array_values(array_filter(
    (array) ($pricing['issues'] ?? []),
    fn ($issue) => !($mode === 'legacy_fallback' && $issue === 'not_backed_by_price_base'),
  ));
@endphp
<div style="margin-top: 1mm; font-size: 9px; color: #374151; line-height: 1.35;">
  @if($mode === 'legacy_fallback')
    <div style="color: #92400e;">Цена не обоснована базой цен: применён прежний способ расчёта.</div>
  @elseif($mode === 'legacy')
    <div>Цена рассчитана прежним способом.</div>
  @endif

  @foreach($parts as $part)
    @php
      $prefix = $showMaterial && !empty($part['material_name']) ? $part['material_name'] . ': ' : '';
      $used = is_array($part['used'] ?? null) ? $part['used'] : (is_array($part['sample']['used'] ?? null) ? $part['sample']['used'] : []);
    @endphp
    @if(!empty($part['pinned']))
      <div>
        {{ $prefix }}закреплено {{ $date($part['pinned_at'] ?? null) }}
        ({{ $pinSourceLabels[$part['pin_source'] ?? ''] ?? 'закреплено' }}):
        {{ $money($part['price']) }} ₽/{{ $part['unit'] ?? '' }}
        @if(!empty($part['note']))<br>Обоснование: {{ $part['note'] }}@endif
      </div>
    @elseif(!empty($part['legacy']))
      @if($mode !== 'legacy_fallback' && $mode !== 'legacy')
        <div>{{ $prefix }}прежний способ: {{ $money($part['price']) }} ₽</div>
      @endif
    @else
      <div>
        {{ $prefix }}{{ $methodLabels[$part['method'] ?? ''] ?? ($part['method'] ?? '') }}
        по {{ count($used) }} {{ count($used) === 1 ? 'источнику' : 'источникам' }}:
        {{ $money($part['price']) }} ₽/{{ $part['unit'] ?? '' }}
      </div>
    @endif

    @foreach($used as $source)
      <div style="padding-left: 3mm;">
        • {{ $source['organization_name'] ?? 'Источник' }} — {{ $money($source['source_price'] ?? null) }} ₽/{{ $source['source_unit'] ?? '' }}
        @if(!empty($source['conversion_formula'])) ({{ $source['conversion_formula'] }})@endif
        @if(!empty($source['observed_at'])), {{ $date($source['observed_at']) }}@endif
        @if(!empty($source['region'])), {{ $source['region'] }}@endif
        @if(empty($source['is_documented'])) <span style="color:#92400e;">[без подтверждения]</span>@endif
        @if(!empty($source['source_url']))
          <br><span style="padding-left: 3mm; color:#1d4ed8;">{{ \Illuminate\Support\Str::limit($source['source_url'], 90) }}</span>
        @endif
      </div>
    @endforeach
  @endforeach

  @if($issues !== [])
    <div style="color: #92400e;">Замечания: {{ implode('; ', array_map(fn ($issue) => $issueLabels[$issue] ?? $issue, $issues)) }}</div>
  @endif
</div>
