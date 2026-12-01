import type { OperationIssue, OperationListStatus, OperationRuleDescription } from '@/api/operationListStatus'

const MATERIAL_TYPE_LABELS: Record<string, string> = {
  plate: 'Плитные детали',
  edge: 'Кромочные материалы',
  facade: 'Фасады',
  hardware: 'Фурнитура',
}

const QUANTITY_LABELS: Record<string, string> = {
  position_area_m2: 'по площади детали',
  position_quantity: 'по количеству деталей',
  edge_length: 'по длине кромки',
  holes_count: 'по количеству отверстий',
}

function formatNumber(value: number): string {
  return new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(value)
}

function thicknessLabel(min: number | null, max: number | null): string {
  if (min !== null && max !== null) {
    return min === max ? `${formatNumber(min)} мм` : `${formatNumber(min)}–${formatNumber(max)} мм`
  }
  if (min !== null) return `от ${formatNumber(min)} мм`
  if (max !== null) return `до ${formatNumber(max)} мм`
  return ''
}

/** «Плитные детали · толщина 16–18 мм», «Плитные детали с кромкой 0,4–2 мм». */
export function ruleConditionLabel(rule: OperationRuleDescription): string {
  let target: string
  if (rule.applies_to === 'material_id') {
    const hidden = rule.materials_count - rule.material_names.length
    target = rule.material_names.length
      ? `${rule.material_names.join(', ')}${hidden > 0 ? ` и ещё ${hidden}` : ''}`
      : 'Выбранные материалы'
  } else {
    target = MATERIAL_TYPE_LABELS[rule.material_type ?? ''] ?? 'Все материалы'
  }

  const thickness = thicknessLabel(rule.thickness_min, rule.thickness_max)
  // The thickness condition of an edging rule is checked against the edge material.
  if (rule.quantity_source === 'edge_length') {
    return thickness ? `${target} с кромкой ${thickness}` : `${target} с любой кромкой`
  }

  return thickness ? `${target} · толщина ${thickness}` : target
}

export function ruleQuantityLabel(rule: OperationRuleDescription): string {
  return QUANTITY_LABELS[rule.quantity_source] ?? ''
}

/** Text shown when an operation has no automatic rule to describe. */
export function manualApplicationLabel(status: OperationListStatus): string {
  return status.rule_state === 'disabled' ? 'Автоприменение выключено' : 'Только вручную'
}

export function issueLabel(issue: OperationIssue): string {
  if (issue.code === 'unit_mismatch') {
    return `Единица цены (${issue.actual}) не совпадает с расчётом (${issue.expected})`
  }
  if (issue.code === 'rule_unit_invalid') {
    return `Неверная единица в правиле применения${issue.actual ? ` (${issue.actual})` : ''}`
  }
  return 'Материалы из правила удалены'
}

/** No price for any project: neither the previous pricing nor the price base has one. */
export function hasNoPrice(status: OperationListStatus): boolean {
  return status.price === null && status.base_prices_count === 0
}

export function hasErrors(status: OperationListStatus): boolean {
  return status.issues.length > 0
}
