@php
  $quantityText = static fn ($value) => rtrim(rtrim(number_format((float) $value, 4, ',', ' '), '0'), ',');
@endphp
<div>
  Потребность: {{ $quantityText($required) }} {{ $unit }} · к закупке: {{ $quantityText($purchase['quantity']) }} {{ $unit }}
  @if(isset($purchase['group_ordered']))
    <br>По всей партии: {{ $quantityText($purchase['group_required']) }} → {{ $quantityText($purchase['group_ordered']) }} {{ $unit }}
  @endif
  @if(!empty($purchase['min_order_qty']) || !empty($purchase['order_step']))
    <br>
    @if(!empty($purchase['min_order_qty'])) Минимум: {{ $quantityText($purchase['min_order_qty']) }} {{ $unit }}. @endif
    @if(!empty($purchase['order_step'])) Шаг: {{ $quantityText($purchase['order_step']) }} {{ $unit }}. @endif
  @endif
</div>
