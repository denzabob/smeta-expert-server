export interface MaterialOrderTerms {
  min_order_qty?: number | string | null
  order_step?: number | string | null
}

export interface MaterialPurchase {
  quantity: number
  min_order_qty: number | null
  order_step: number | null
  group_required?: number
  group_ordered?: number
}

export function calculateMaterialOrder(required: number, terms: MaterialOrderTerms): MaterialPurchase | null {
  const minimum = Number(terms.min_order_qty) || 0
  const step = Number(terms.order_step) || 0
  if (minimum <= 0 && step <= 0) return null

  let quantity = required > 0 ? Math.max(required, minimum) : 0
  if (quantity > 0 && step > 0) {
    const multiples = quantity / step
    const whole = Math.round(multiples)
    const tolerance = 4 * Number.EPSILON * Math.max(1, Math.abs(multiples))
    const count = whole >= 1 && Math.abs(multiples - whole) <= tolerance ? whole : Math.ceil(multiples)
    quantity = Number((count * step).toFixed(4))
  }
  return { quantity, min_order_qty: minimum > 0 ? minimum : null, order_step: step > 0 ? step : null }
}
