@php
  $rule = $plate['purchase_rule'];
  $isArea = $rule['mode'] === 'by_area';
  $label = match ($rule['mode']) {
      'by_area' => 'По площади',
      'min_lot' => 'Минимальная партия',
      default => 'Целые листы',
  };
@endphp
<div>
  <strong>Режим закупки: {{ $label }}</strong>
  @if($rule['mode'] === 'min_lot') (минимум {{ $rule['min_sheets'] }} лист.) @endif
  <br>Обоснование: {{ $rule['reason'] }}
  <br>К закупке:
  @if($isArea)
    {{ number_format($plate['area_with_waste'] ?? 0, 4, ',', ' ') }} м² ×
    {{ number_format($plate['price_per_m2'] ?? 0, 2, ',', ' ') }} ₽/м²
  @else
    {{ $plate['sheets_count'] ?? 0 }} лист. ×
    {{ number_format($plate['price_per_sheet'] ?? 0, 2, ',', ' ') }} ₽/лист
  @endif
  = {{ number_format($plate['total_cost'] ?? 0, 2, ',', ' ') }} ₽
</div>
