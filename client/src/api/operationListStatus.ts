import api from '@/api/axios'

export type OperationRuleState = 'automatic' | 'disabled' | 'manual'

export interface OperationRuleDescription {
  applies_to: 'material_type' | 'material_id'
  material_type: 'plate' | 'edge' | 'facade' | 'hardware' | null
  material_names: string[]
  materials_count: number
  thickness_min: number | null
  thickness_max: number | null
  quantity_source: string
  pricing_unit: string | null
}

export interface OperationIssue {
  code: 'unit_mismatch' | 'rule_unit_invalid' | 'rule_materials_missing'
  expected?: string | null
  actual?: string | null
}

export interface OperationListStatus {
  operation_id: number
  /** Price used by projects without a price policy and without a project price list. */
  price: number | null
  unit: string | null
  price_origin: 'selected' | 'fallback' | 'project' | null
  price_source_name: string | null
  sources_count: number
  /** Prices of the operation available to a project price policy. */
  base_prices_count: number
  rule_state: OperationRuleState
  rules: OperationRuleDescription[]
  issues: OperationIssue[]
}

export async function fetchOperationListStatus(): Promise<Record<number, OperationListStatus>> {
  const { data } = await api.get('/api/operations/list-status')
  const rows: OperationListStatus[] = Array.isArray(data?.operations) ? data.operations : []

  return Object.fromEntries(rows.map((row) => [row.operation_id, row]))
}
