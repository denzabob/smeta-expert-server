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

export const EDGE_SIDES: EdgeSide[] = ['top', 'right', 'bottom', 'left']

// Верх и низ идут по длине, левая и правая стороны — по ширине.
const edgeSchemes = {
  none: { label: 'Без кромки', sides: [], icon: 'mdi-minus' },
  O: { label: 'Вкруг', sides: EDGE_SIDES, icon: 'mdi-crop-square' },
  top: { label: 'Только верх', sides: ['top'], icon: 'mdi-arrow-up' },
  long_one: { label: 'Только низ', sides: ['bottom'], icon: 'mdi-arrow-down' },
  left: { label: 'Только слева', sides: ['left'], icon: 'mdi-arrow-left' },
  short_one: { label: 'Только справа', sides: ['right'], icon: 'mdi-arrow-right' },
  '=': { label: 'Две длинные стороны', sides: ['top', 'bottom'], icon: 'mdi-arrow-left-right' },
  '||': { label: 'Две короткие стороны', sides: ['right', 'left'], icon: 'mdi-arrow-up-down' },
  L: { label: 'Верх и слева', sides: ['top', 'left'], icon: 'mdi-vector-square' },
  top_right: { label: 'Верх и справа', sides: ['top', 'right'], icon: 'mdi-vector-square' },
  bottom_left: { label: 'Низ и слева', sides: ['bottom', 'left'], icon: 'mdi-vector-square' },
  bottom_right: { label: 'Низ и справа', sides: ['right', 'bottom'], icon: 'mdi-vector-square' },
  П: { label: 'Три стороны, кроме нижней', sides: ['top', 'right', 'left'], icon: 'mdi-alpha-p-box-outline' },
  right_bottom_left: { label: 'Три стороны, кроме верхней', sides: ['right', 'bottom', 'left'], icon: 'mdi-alpha-p-box-outline' },
  top_right_bottom: { label: 'Три стороны, кроме левой', sides: ['top', 'right', 'bottom'], icon: 'mdi-alpha-p-box-outline' },
  top_bottom_left: { label: 'Три стороны, кроме правой', sides: ['top', 'bottom', 'left'], icon: 'mdi-alpha-p-box-outline' },
} satisfies Record<string, { label: string; sides: EdgeSide[]; icon: string }>

export type EdgeScheme = keyof typeof edgeSchemes

export const edgeSchemeOptions = (Object.keys(edgeSchemes) as EdgeScheme[]).map(value => ({
  value,
  ...edgeSchemes[value],
}))

const isEdgeScheme = (scheme?: string | null): scheme is EdgeScheme =>
  !!scheme && Object.prototype.hasOwnProperty.call(edgeSchemes, scheme)

export const getEdgeSidesForScheme = (scheme?: string | null): EdgeSide[] =>
  isEdgeScheme(scheme) ? [...edgeSchemes[scheme].sides] : []

export const isEdgeSideActive = (scheme?: string | null, side?: EdgeSide) =>
  side !== undefined && getEdgeSidesForScheme(scheme).includes(side)

export const getEdgeSchemeForSides = (sides: readonly EdgeSide[]): EdgeScheme => {
  const selected = new Set(sides)
  return edgeSchemeOptions.find(option =>
    option.sides.length === selected.size && option.sides.every(side => selected.has(side)),
  )?.value ?? 'none'
}

export const getEdgeSchemeSummary = (scheme?: string | null) => {
  if (!scheme || scheme === 'none') return 'Кромка не применяется'
  if (scheme === 'O') return 'Кромка по периметру: верх, низ, левая и правая стороны'
  if (scheme === '=') return 'Кромка по двум длинным сторонам детали'
  if (scheme === '||') return 'Кромка по двум коротким сторонам детали'
  if (scheme === 'long_one') return 'Кромка по нижней стороне детали'
  if (scheme === 'short_one') return 'Кромка по правой стороне детали'
  if (scheme === 'L') return 'Кромка по схеме L: верх и левая сторона'
  if (scheme === 'П') return 'Кромка по схеме П: верх, левая и правая стороны'
  if (!isEdgeScheme(scheme)) return 'Схема не распознана'
  const names: Record<EdgeSide, string> = { top: 'верх', right: 'правая сторона', bottom: 'низ', left: 'левая сторона' }
  return `Кромка: ${getEdgeSidesForScheme(scheme).map(side => names[side]).join(', ')}`
}

export const getEdgeLengthMeters = (scheme: string, width: number, length: number): number =>
  getEdgeSidesForScheme(scheme).reduce((total, side) =>
    total + (side === 'top' || side === 'bottom' ? length : width) / 1000, 0)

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
