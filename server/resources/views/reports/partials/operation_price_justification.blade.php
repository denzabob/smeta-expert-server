@php
  /** @var array $operationRows  OperationPriceJustificationPresenter::present()['operations'] (+ pdf_local_path) */
  /** @var array $operationExclusions */
  $money = fn ($value) => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 4, ',', ' '), '0'), ',');
  $date = fn ($value) => $value ? implode('.', array_reverse(explode('-', substr((string) $value, 0, 10)))) : '—';
  $modeLabels = [
    'policy' => 'Цена по базе цен',
    'pinned' => 'Цена закреплена в проекте',
    'mixed' => 'Цена определена несколькими способами',
    'legacy_fallback' => 'Цена не обоснована базой цен (прежний способ)',
    'legacy' => 'Цена рассчитана прежним способом',
  ];
  $methodLabels = [
    'mean' => 'среднее арифметическое',
    'median' => 'медиана',
    'min' => 'минимальная цена',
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
  $cell = 'border:1px solid #bbb;padding:2px 3px;vertical-align:top;';
@endphp

@if(!empty($operationRows) || !empty($operationExclusions))
  <div class="section-title">Обоснование цен операций</div>

  @foreach($operationRows as $operation)
    @php
      $issues = array_values(array_filter(
        (array) ($operation['issues'] ?? []),
        fn ($issue) => !(($operation['mode'] ?? null) === 'legacy_fallback' && $issue === 'not_backed_by_price_base'),
      ));
      $showMaterial = count($operation['parts']) > 1;
    @endphp
    <div style="margin: 0 0 4mm 0; page-break-inside: avoid;">
      <div style="font-weight: bold; font-size: 11px;">{{ $operation['name'] }}</div>
      <div style="font-size: 9px; color: #374151;">
        {{ $modeLabels[$operation['mode'] ?? ''] ?? '' }}.
        Количество: {{ $money($operation['quantity']) }} {{ $operation['unit'] ?? '' }};
        цена: {{ $money($operation['cost_per_unit']) }} ₽;
        сумма: {{ $operation['total_cost'] !== null ? number_format((float) $operation['total_cost'], 2, ',', ' ') : '—' }} ₽.
      </div>

      @foreach($operation['parts'] as $part)
        <div style="font-size: 9px; margin-top: 1.5mm;">
          @if($showMaterial && !empty($part['material_name']))<strong>{{ $part['material_name'] }}:</strong>@endif
          @if(!empty($part['pinned']))
            закреплено {{ $date($part['pinned_at'] ?? null) }} ({{ $pinSourceLabels[$part['pin_source'] ?? ''] ?? 'закреплено' }}) —
            {{ $money($part['price']) }} ₽/{{ $part['unit'] ?? '' }}@if(!empty($part['note']));
            обоснование: {{ $part['note'] }}@endif.
            @if(isset($part['current_price']) && $part['current_price'] !== null)
              Цена на дату отчёта по базе: {{ $money($part['current_price']) }} ₽.
            @endif
          @elseif(!empty($part['legacy']))
            прежний способ расчёта — {{ $money($part['price']) }} ₽.
          @else
            {{ $methodLabels[$part['method'] ?? ''] ?? ($part['method'] ?? '') }} по {{ count($part['sources']) }} источникам —
            {{ $money($part['price']) }} ₽/{{ $part['unit'] ?? '' }}@if(isset($part['min'], $part['max'])) (от {{ $money($part['min']) }} до {{ $money($part['max']) }}@if(isset($part['variation']) && $part['variation'] !== null), коэффициент вариации {{ round($part['variation'] * 100) }}%@endif)@endif
          @endif
        </div>

        @if($part['sources'] !== [])
          <table style="width:100%;border-collapse:collapse;margin-top:1mm;font-size:8px;">
            <thead>
              <tr>
                <th style="{{ $cell }}text-align:left;width:24%;">Организация</th>
                <th style="{{ $cell }}text-align:right;width:14%;">Цена источника</th>
                <th style="{{ $cell }}text-align:right;width:22%;">Применено</th>
                <th style="{{ $cell }}text-align:left;width:14%;">Дата / регион</th>
                <th style="{{ $cell }}text-align:left;width:26%;">Подтверждение</th>
              </tr>
            </thead>
            <tbody>
              @foreach($part['sources'] as $source)
                <tr>
                  <td style="{{ $cell }}">{{ $source['organization_name'] ?? 'Источник' }}</td>
                  <td style="{{ $cell }}text-align:right;" class="nowrap">{{ $money($source['source_price'] ?? null) }} ₽/{{ $source['source_unit'] ?? '' }}</td>
                  <td style="{{ $cell }}text-align:right;">
                    {{ $money($source['price'] ?? null) }} ₽
                    @if(!empty($source['conversion_formula']))<br><span style="color:#555;">{{ $source['conversion_formula'] }}</span>@endif
                  </td>
                  <td style="{{ $cell }}">{{ $date($source['observed_at'] ?? null) }}@if(!empty($source['region']))<br>{{ $source['region'] }}@endif</td>
                  <td style="{{ $cell }}">
                    @if(!empty($source['source_url']))
                      <a href="{{ $source['source_url'] }}" style="color:#1d4ed8;">{{ \Illuminate\Support\Str::limit($source['source_url'], 60) }}</a><br>
                    @endif
                    @foreach($source['evidence_assets'] ?? [] as $asset)
                      {{ str_starts_with((string) ($asset['mime_type'] ?? ''), 'image/') ? 'Скриншот' : 'Файл' }}: {{ $asset['name'] ?? '' }}<br>
                    @endforeach
                    @if(!empty($source['price_list_version_id']) && empty($source['source_url']) && empty($source['evidence_assets']))
                      Прайс-лист организации
                    @endif
                    @if(empty($source['is_documented']))<span style="color:#92400e;">без подтверждения</span>@endif
                    @if(!empty($source['correction_note']))<br><span style="color:#92400e;">{{ $source['correction_note'] }}</span>@endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>

          @foreach($part['sources'] as $source)
            @foreach($source['evidence_assets'] ?? [] as $asset)
              @if(!empty($asset['pdf_local_path']))
                <div style="font-size:8px;color:#555;margin-top:1.5mm;">{{ $source['organization_name'] ?? '' }} — {{ $asset['name'] ?? 'скриншот' }}</div>
                <div class="shot-wrap">
                  <img src="{{ $asset['pdf_local_path'] }}" alt="evidence" />
                </div>
              @endif
            @endforeach
          @endforeach
        @endif
      @endforeach

      @if($issues !== [])
        <div style="font-size: 9px; color: #92400e; margin-top: 1mm;">
          Замечания: {{ implode('; ', array_map(fn ($issue) => $issueLabels[$issue] ?? $issue, $issues)) }}.
        </div>
      @endif
    </div>
  @endforeach

  @if(!empty($operationExclusions))
    <div style="font-weight: bold; font-size: 10px; margin-top: 2mm;">Операции, не учтённые в проекте</div>
    <table style="width:100%;border-collapse:collapse;margin-top:1mm;font-size:8px;">
      <thead>
        <tr>
          <th style="{{ $cell }}text-align:left;">Операция</th>
          <th style="{{ $cell }}text-align:left;">Причина</th>
          <th style="{{ $cell }}text-align:left;">Дата</th>
        </tr>
      </thead>
      <tbody>
        @foreach($operationExclusions as $exclusion)
          <tr>
            <td style="{{ $cell }}">{{ $exclusion['operation_name'] ?? ('Операция #' . ($exclusion['operation_id'] ?? '')) }}</td>
            <td style="{{ $cell }}">{{ $exclusion['note'] ?? '' }}</td>
            <td style="{{ $cell }}">{{ $date($exclusion['excluded_at'] ?? null) }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endif
@endif
