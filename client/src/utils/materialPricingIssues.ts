export type MaterialPricingIssue = 'missing_price' | 'missing_sheet_dimensions' | 'zero_sheet_area' | 'price_not_pinned' | 'unit_conversion_missing' | 'insufficient_sources'

export interface MaterialPricingIssueRow {
  role: 'plate' | 'edge'
  material_id: number
  name: string
  pricing_issues: MaterialPricingIssue[]
}

export const materialPricingIssueLabels: Record<MaterialPricingIssue, string> = {
  missing_price: 'Цена не указана',
  missing_sheet_dimensions: 'Не указаны размеры листа',
  zero_sheet_area: 'Проверьте размеры листа',
  price_not_pinned: 'Цена взята из каталога',
  unit_conversion_missing: 'Не хватает параметров пересчёта цены',
  insufficient_sources: 'Недостаточно источников для выбранного метода',
}

interface PricingMaterial {
  type: string
  price_per_unit?: number | string | null
  length_mm?: number | string | null
  width_mm?: number | string | null
}

export function getMaterialPricingIssues(material: PricingMaterial): MaterialPricingIssue[] {
  const issues: MaterialPricingIssue[] = []
  if (!(Number(material.price_per_unit) > 0)) issues.push('missing_price')

  if (material.type === 'plate') {
    const { length_mm, width_mm } = material
    if (length_mm == null || width_mm == null) {
      issues.push('missing_sheet_dimensions')
    } else if (Number(length_mm) <= 0 || Number(width_mm) <= 0) {
      issues.push('zero_sheet_area')
    }
  }

  return issues
}
