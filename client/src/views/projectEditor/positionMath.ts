/**
 * Чистые функции позиции сметы, вынесенные из `ProjectEditorView.vue` без изменения логики,
 * чтобы зафиксировать текущее поведение тестами (`positionMath.spec.ts`) перед правками диалогов позиции.
 * Меняя что-либо здесь, обновляйте тесты осознанно: они описывают поведение, на которое опирается расчёт.
 */

/** Поля позиции, которые читают функции площади и суммы. */
export type PositionAmounts = {
  kind?: 'panel' | 'facade' | string
  width?: number | null
  length?: number | null
  quantity?: number | null
  unit_price?: number | null
  price_per_m2?: number | null
}

export type EdgeSide = 'top' | 'right' | 'bottom' | 'left'

/**
 * Вычисляет выражение в поле размера (например `600-32`, `2400/2`).
 * Возвращает `null` для пустого ввода, ввода с ведущим нулём, недопустимых символов и нечислового результата.
 */
export const evaluateExpression = (expr: string): number | null => {
  if (!expr || typeof expr !== 'string') return null

  const trimmed = expr.trim()
  if (!trimmed) return null
  if (/^0/.test(trimmed)) return null

  // Если это просто число, возвращаем его
  const numValue = parseFloat(trimmed)
  if (!isNaN(numValue) && trimmed === numValue.toString()) {
    return numValue
  }

  // Проверяем, что выражение содержит только допустимые символы и операции
  if (!/^[\d+\-*/.().\s]+$/.test(trimmed)) {
    return null
  }

  try {
    // Используем Function вместо eval для безопасности (всё равно ограничено символами выше)
    const result = Function('"use strict"; return (' + trimmed + ')')()

    // Проверяем, что результат - число
    if (typeof result === 'number' && !isNaN(result) && isFinite(result)) {
      return result
    }
    return null
  } catch {
    return null
  }
}

/** Площадь позиции, м²: ширина × длина (мм) × количество. */
export const getPositionAreaTotal = (item: PositionAmounts): number => {
  return ((item.width || 0) / 1000) * ((item.length || 0) / 1000) * (item.quantity || 0)
}

/** Сумма позиции: фасад с ценой за м² — площадь × цена; иначе — цена за единицу × количество. */
export const getPositionTotalPrice = (item: PositionAmounts): number => {
  const areaTotal = getPositionAreaTotal(item)
  if (item.kind === 'facade' && (item.price_per_m2 || 0) > 0) {
    return areaTotal * (item.price_per_m2 || 0)
  }
  return (item.unit_price || 0) * (item.quantity || 0)
}

export const getPositionPricePerM2Display = (item: PositionAmounts): { value: number; kind: 'direct' | 'derived' } | null => {
  if ((item.price_per_m2 || 0) > 0) {
    return { value: item.price_per_m2 || 0, kind: 'direct' }
  }

  const areaTotal = getPositionAreaTotal(item)
  const totalPrice = getPositionTotalPrice(item)
  if (areaTotal > 0 && totalPrice > 0) {
    return { value: totalPrice / areaTotal, kind: 'derived' }
  }

  return null
}

export const isEdgeSideActive = (scheme?: string | null, side?: EdgeSide) => {
  if (!scheme || scheme === 'none' || !side) return false

  if (scheme === 'O') return true
  if (scheme === '=') return side === 'top' || side === 'bottom'
  if (scheme === '||') return side === 'left' || side === 'right'
  if (scheme === 'long_one') return side === 'bottom'
  if (scheme === 'short_one') return side === 'right'
  if (scheme === 'L') return side === 'top' || side === 'left'
  if (scheme === 'П') return side === 'top' || side === 'left' || side === 'right'

  return false
}

export const EDGE_SIDES: EdgeSide[] = ['top', 'right', 'bottom', 'left']

/** Стороны, оклеенные по схеме (для отрисовки и выбора нажатием) */
export const getEdgeSidesForScheme = (scheme?: string | null): EdgeSide[] =>
  EDGE_SIDES.filter((side) => isEdgeSideActive(scheme, side))

/**
 * Схема по выбранным сторонам. Верх и низ — стороны по длине, левая и правая — по ширине.
 * Метраж кромки на сервере зависит только от числа сторон по длине и по ширине
 * (SmetaCalculator::calculateEdgePerimeter), поэтому любая раскладка сводится к схеме.
 * null — комбинации нет в модели (обе длины + одна ширина): сохранять её нельзя.
 */
export const getEdgeSchemeForSides = (sides: readonly EdgeSide[]): string | null => {
  const set = new Set(sides)
  const lengthSides = Number(set.has('top')) + Number(set.has('bottom'))
  const widthSides = Number(set.has('left')) + Number(set.has('right'))
  const key = `${lengthSides}:${widthSides}`
  const schemes: Record<string, string> = {
    '0:0': 'none',
    '2:2': 'O',
    '2:0': '=',
    '0:2': '||',
    '1:0': 'long_one',
    '0:1': 'short_one',
    '1:1': 'L',
    '1:2': 'П',
  }
  return schemes[key] ?? null
}

export const getEdgeSchemeSummary = (scheme?: string | null) => {
  if (!scheme || scheme === 'none') return 'Кромка не применяется'
  if (scheme === 'O') return 'Кромка по периметру: верх, низ, левая и правая стороны'
  if (scheme === '=') return 'Кромка по двум длинным сторонам детали'
  if (scheme === '||') return 'Кромка по двум коротким сторонам детали'
  if (scheme === 'long_one') return 'Кромка по одной длинной стороне детали'
  if (scheme === 'short_one') return 'Кромка по одной короткой стороне детали'
  if (scheme === 'L') return 'Кромка по схеме L: верх и левая сторона'
  if (scheme === 'П') return 'Кромка по схеме П: верх, левая и правая стороны'
  return 'Схема не распознана'
}

/**
 * Превышает ли деталь размер листа. Разворот детали допускается:
 * важны только большая и меньшая стороны листа.
 */
export const detailExceedsSheet = (
  detailWidth: number,
  detailLength: number,
  materialWidth: number,
  materialLength: number,
): boolean => {
  const maxMaterialDim = Math.max(materialWidth, materialLength)
  const minMaterialDim = Math.min(materialWidth, materialLength)

  return (detailWidth > maxMaterialDim || detailLength > maxMaterialDim) ||
    (Math.min(detailWidth, detailLength) > minMaterialDim && Math.max(detailWidth, detailLength) > maxMaterialDim)
}

/** Допустимые значения `finish_type` на бэкенде. */
export const ALLOWED_FINISH_TYPES = ['pvc_film', 'plastic', 'enamel', 'veneer', 'solid_wood', 'aluminum_frame', 'other']

/**
 * Готовит данные позиции к отправке на сервер (POST/PUT) из модели формы.
 * Модель не изменяется: возвращается копия.
 */
export function buildPositionPayload<T extends object>(model: T): T {
  // Sanitize payload — extract IDs from possible return-object values
  const payload = { ...model } as Record<string, unknown>
  if (payload.material_id && typeof payload.material_id === 'object') {
    payload.material_id = (payload.material_id as { id: unknown }).id
  }
  if (payload.edge_material_id && typeof payload.edge_material_id === 'object') {
    payload.edge_material_id = (payload.edge_material_id as { id: unknown }).id
  }
  if (payload.kind === 'panel' && (!payload.edge_scheme || payload.edge_scheme === 'none')) {
    payload.edge_scheme = 'none'
    payload.edge_material_id = null
  }
  // Ensure numeric types for dimensions
  if (payload.thickness_mm != null) payload.thickness_mm = Number(payload.thickness_mm) || null

  // Sanitize finish_type — must be one of backend enum values or null
  if (payload.finish_type && !ALLOWED_FINISH_TYPES.includes(payload.finish_type as string)) {
    // Free-text value (e.g. Russian "Эмаль") — move to finish_name, clear finish_type
    if (!payload.finish_name) {
      payload.finish_name = payload.finish_type
    }
    payload.finish_type = null
  }

  if (payload.kind === 'facade') {
    payload.facade_material_id = null
    payload.material_price_id = null
  }
  // Strip relation data if it came from editing
  delete payload.price_quotes
  delete payload.facade_material
  delete payload.finished_product_specification
  delete payload.material_price
  delete payload.material

  return payload as T
}
