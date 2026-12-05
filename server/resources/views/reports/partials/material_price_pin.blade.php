@php
  $basisUrl = $pin['source_url'] ?? $pin['basis_url'] ?? null;
  $basisLabel = $pin['source_label'] ?? 'Закреплённый источник';
  $basisDate = $pin['price_date'] ?? null;
  $basisRegion = $pin['region_name'] ?? null;
  $appliedUnit = $pin['target_unit']
    ?? (($pin['role'] ?? null) === 'plate' ? 'лист' : 'м');
  $appliedPrice = rtrim(rtrim(number_format($pin['price_per_calc_unit'], 4, ',', ' '), '0'), ',');
  $sourcePrice = rtrim(rtrim(number_format((float) ($pin['source_price'] ?? $pin['price_per_calc_unit']), 4, ',', ' '), '0'), ',');
  $sourceUnit = $pin['source_unit'] ?? $appliedUnit;
  $method = $pin['method'] ?? 'single';
  $methodLabel = match ($method) {
    'median' => 'Медиана',
    'min' => 'Минимум',
    'mean' => 'Среднее',
    default => 'Один источник',
  };
  $sample = is_array($pin['sample_json'] ?? null) ? $pin['sample_json'] : [];
  $indexation = $pin['indexation'] ?? null;
  $sampleRows = is_array($sample['sources'] ?? null) ? $sample['sources'] : [];
  $sampleReasonLabels = [
    'after_valuation_date' => 'основание позже даты оценки',
    'observation_date_missing' => 'не указана дата наблюдения',
    'observation_too_old' => 'наблюдение устарело',
    'candidate_region_missing' => 'не указан регион',
    'region_mismatch' => 'регион не совпадает',
    'unit_conversion_missing' => 'нет коэффициента пересчёта',
    'source_not_in_policy' => 'источник не включён в политику',
  ];
@endphp
<div class="material-price-basis">
  @if($method === 'indexed' && is_array($indexation))
    Исходная цена {{ $sourcePrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $sourceUnit }} от {{ $indexation['basis_date'] }}.
    <br>Основание в единице расчёта {{ $indexation['basis_price_per_calc_unit'] }} ₽/{{ $appliedUnit }}.
    <br>Индексация на {{ $indexation['valuation_date'] }} по ряду
    <a href="{{ $indexation['series']['url'] }}">{{ $indexation['series']['title'] }}</a>.
    <br>Период ({{ $indexation['period']['start'] }}; {{ $indexation['period']['end'] }}], коэффициент {{ $indexation['coefficient'] }}.
    <br>Применено {{ $appliedPrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $appliedUnit }}
  @elseif(($pin['normalization_version'] ?? null) === 'material_unit_v1')
    @if($method !== 'single')
      Итоговая цена {{ $appliedPrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $appliedUnit }}
      @if($sampleRows === [])<br><strong>Метод: {{ $methodLabel }}</strong>@endif
    @else
      Исходная цена {{ $sourcePrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $sourceUnit }}
      <br>
      Пересчёт: {{ $pin['conversion_formula'] ?? "1 {$sourceUnit} = 1 {$appliedUnit}" }}
      <br>
      Применено {{ $appliedPrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $appliedUnit }}
    @endif
  @else
    Применено {{ $appliedPrice }} {{ $pin['currency'] ?? 'RUB' }}/{{ $appliedUnit }}
  @endif
  @if($sampleRows !== [])
    <br><strong>Метод: {{ $methodLabel }} · вошло {{ $sample['source_count'] ?? 0 }} источников</strong>
    @if(!empty($sample['min_sources'])) · минимум {{ $sample['min_sources'] }}@endif
    <table style="width:100%;border-collapse:collapse;margin-top:3px;font-size:8px;">
      <thead>
        <tr>
          <th style="border:1px solid #bbb;padding:2px;text-align:left;">Основание</th>
          <th style="border:1px solid #bbb;padding:2px;text-align:right;">Исходная цена</th>
          <th style="border:1px solid #bbb;padding:2px;text-align:right;">Цена расчёта</th>
          <th style="border:1px solid #bbb;padding:2px;text-align:left;">Дата / регион</th>
          <th style="border:1px solid #bbb;padding:2px;text-align:left;">Статус</th>
        </tr>
      </thead>
      <tbody>
        @foreach($sampleRows as $sampleRow)
          @php
            $sourceUrl = $sampleRow['source_url'] ?? $sampleRow['basis_url'] ?? null;
            $reasons = array_map(fn ($reason) => $sampleReasonLabels[$reason] ?? $reason, $sampleRow['rejection_reasons'] ?? []);
            $status = !empty($sampleRow['included'])
              ? 'Вошёл'
              : (($sampleRow['exclusion_type'] ?? null) === 'manual'
                ? 'Исключён: ' . ($sampleRow['exclusion_reason'] ?? 'причина не указана')
                : 'Не вошёл: ' . (implode(', ', $reasons) ?: 'не выбран методом'));
          @endphp
          <tr>
            <td style="border:1px solid #bbb;padding:2px;">
              @if(is_string($sourceUrl) && preg_match('~^https?://~i', $sourceUrl))
                <a href="{{ $sourceUrl }}">{{ $sampleRow['source_label'] ?? 'Источник' }}</a>
              @else
                {{ $sampleRow['source_label'] ?? 'Источник' }}
              @endif
            </td>
            <td style="border:1px solid #bbb;padding:2px;text-align:right;">
              {{ isset($sampleRow['source_price']) ? number_format((float) $sampleRow['source_price'], 4, ',', ' ') . ' ₽/' . ($sampleRow['source_unit'] ?? '—') : '—' }}
            </td>
            <td style="border:1px solid #bbb;padding:2px;text-align:right;">
              {{ isset($sampleRow['price_per_calc_unit']) ? number_format((float) $sampleRow['price_per_calc_unit'], 4, ',', ' ') . ' ₽/' . ($sampleRow['target_unit'] ?? '—') : '—' }}
            </td>
            <td style="border:1px solid #bbb;padding:2px;">{{ $sampleRow['price_date'] ?? '—' }}@if(!empty($sampleRow['region_name'])) · {{ $sampleRow['region_name'] }}@endif</td>
            <td style="border:1px solid #bbb;padding:2px;">{{ $status }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endif
  <br>
  @if(is_string($basisUrl) && preg_match('~^https?://~i', $basisUrl))
    <a href="{{ $basisUrl }}">{{ $basisLabel }}</a>
  @else
    {{ $basisLabel }}
  @endif
  @if($basisDate)
    <br><span style="white-space: nowrap;">{{ $basisDate }}</span>
  @endif
  @if($basisRegion) · {{ $basisRegion }}@endif
</div>
