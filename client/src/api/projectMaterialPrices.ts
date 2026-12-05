import api from './axios'

export type ProjectMaterialRole = 'plate' | 'edge'
export type PlatePurchaseMode = 'by_sheet' | 'by_area' | 'min_lot'
export type PlatePurchaseRule =
  | { mode: 'by_sheet' | 'by_area'; reason: string }
  | { mode: 'min_lot'; reason: string; min_sheets: number }
export const platePurchaseModeLabels: Record<PlatePurchaseMode, string> = {
  by_sheet: 'Целые листы',
  by_area: 'По площади',
  min_lot: 'Минимальная партия',
}
export type MaterialPriceAggregation = 'single' | 'median' | 'min' | 'mean'
export type AggregatablePriceSourceKind = 'catalog_reference' | 'observation' | 'price_list_row'
export type MaterialPriceSourceKind = AggregatablePriceSourceKind | 'manual' | 'pinned' | 'aggregation'

export interface MaterialPriceSampleSource {
  source_kind: AggregatablePriceSourceKind
  source_id: number | null
  source_label: string
  source_url: string | null
  basis_url: string | null
  source_price: string | number | null
  source_unit: string | null
  conversion_factor: string | number | null
  price_per_calc_unit: string | number | null
  target_unit: string | null
  conversion_formula: string | null
  price_date: string | null
  region_id: number | null
  region_name: string | null
  included: boolean
  exclusion_type: 'manual' | 'policy' | 'single' | null
  exclusion_reason: string | null
  rejection_reasons: string[]
  observation_visibility?: string | null
}

export interface MaterialPriceSample {
  method: MaterialPriceAggregation
  min_sources: number
  source_count: number
  candidate_count: number
  pricing_issues: string[]
  sources: MaterialPriceSampleSource[]
}

export interface ExcludedMaterialPriceCandidate {
  source_kind: AggregatablePriceSourceKind
  source_id: number | null
  note: string
}

export interface MaterialPriceSource {
  source_kind: MaterialPriceSourceKind
  source_id: number | null
  source_label: string
  source_url: string | null
  basis_url?: string | null
  region_name: string | null
  region_id?: number | null
  price_date: string | null
  source_price: string | number
  price_per_calc_unit: string | number
  source_unit: string
  target_unit?: string | null
  conversion_formula?: string | null
  normalization_version?: string | null
  pricing_issues?: string[]
  method?: MaterialPriceAggregation | 'indexed'
  indexable?: boolean
  indexation?: {
    series: { family: string; slug: string; title: string; url: string }
    valuation_date: string
    basis_date: string
    basis_price_per_calc_unit: string
    period: { start: string; end: string }
    coefficient: string
  }
  sample_json?: MaterialPriceSample | null
  currency: string
  selection_source?: string
  policy_priority?: number | null
  eligible?: boolean
  automatic_eligible?: boolean
  selected_by_policy?: boolean
  rejection_reasons?: string[]
  automatic_rejection_reasons?: string[]
  selectable?: boolean
}

export interface MaterialPriceResolution {
  data: MaterialPriceSource[]
  selected: MaterialPriceSource | null
  pricing_issues: string[]
  valuation_date: string
  index_catalog_url?: string
  price_policy: {
    sources: string[]
    max_observation_age_days: number
    region_strict: boolean
    aggregation: MaterialPriceAggregation
    min_sources: number
    indexation_enabled?: boolean
  }
}

export interface ProjectMaterialPrice extends Omit<MaterialPriceSource, 'source_id'> {
  material_id: number
  role: ProjectMaterialRole
  pinned_at: string
  note?: string | null
  purchase_rule?: PlatePurchaseRule
}

export interface ProjectMaterialPriceTarget {
  materialId: number
  role: ProjectMaterialRole
  name: string
  unit?: string
}

export interface ProjectMaterialPricesResponse {
  enabled: boolean
  data: ProjectMaterialPrice[]
  changed_since_revision?: boolean
}

export interface ProjectMaterialPriceRefreshRow {
  pin_id: number
  material_id: number
  role: ProjectMaterialRole
  name: string
  current: ProjectMaterialPrice
  proposed: ProjectMaterialPrice | null
  delta_percent: number | null
  status: 'changed' | 'unchanged' | 'unavailable'
  token: string | null
}

export interface ProjectMaterialPriceChange {
  id: number
  material_name: string
  role: ProjectMaterialRole
  changed_by: number | null
  actor: { id: number; name: string } | null
  changed_at: string
  before: ProjectMaterialPrice
  after: ProjectMaterialPrice
}

export type PinMaterialPriceRequest =
  | { source_kind: 'catalog_reference'; note?: string; index_series_url?: string }
  | { source_kind: 'observation' | 'price_list_row'; source_id: number; note?: string; index_series_url?: string }
  | { source_kind: 'aggregation'; excluded_candidates?: ExcludedMaterialPriceCandidate[]; note?: string }
  | { source_kind: 'manual'; price: number; source_unit?: string; conversion_factor?: number; note?: string }

export const materialPriceSourceLabels: Record<MaterialPriceSourceKind, string> = {
  catalog_reference: 'Каталог',
  observation: 'Наблюдение',
  price_list_row: 'Прайс проекта',
  manual: 'Ручная цена',
  pinned: 'Уже закреплённая цена',
  aggregation: 'Агрегация источников',
}

export function formatMaterialPriceDate(date: string | null) {
  return date?.slice(0, 10).split('-').reverse().join('.') || 'Дата не указана'
}

const projectPricesPath = (projectId: string | number) => `/api/projects/${projectId}/material-prices`
const materialPricePath = (projectId: string | number, target: ProjectMaterialPriceTarget) =>
  `${projectPricesPath(projectId)}/${target.role}/${target.materialId}`

export const projectMaterialPricesApi = {
  async list(projectId: string | number) {
    const { data } = await api.get<ProjectMaterialPricesResponse>(projectPricesPath(projectId))
    return data
  },
  async pinCurrent(projectId: string | number) {
    const { data } = await api.post<ProjectMaterialPricesResponse>(`${projectPricesPath(projectId)}/pin-current`)
    return data
  },
  async previewRefresh(projectId: string | number) {
    const { data } = await api.get<{ data: ProjectMaterialPriceRefreshRow[] }>(`${projectPricesPath(projectId)}/refresh`)
    return data.data
  },
  async refresh(projectId: string | number, action: 'apply' | 'save_check', rows: { pin_id: number; token: string }[]) {
    const { data } = await api.post<{
      processed: number
      data: ProjectMaterialPrice[]
      changed_since_revision: boolean
    }>(`${projectPricesPath(projectId)}/refresh`, { action, rows })
    return data
  },
  async changes(projectId: string | number, page: number) {
    const { data } = await api.get<{ data: ProjectMaterialPriceChange[]; last_page: number }>(
      `${projectPricesPath(projectId)}/changes`, { params: { page } },
    )
    return data
  },
  async sources(projectId: string | number, target: ProjectMaterialPriceTarget) {
    const { data } = await api.get<{ data: MaterialPriceSource[] }>(`${materialPricePath(projectId, target)}/sources`)
    return data.data
  },
  async setPlatePurchaseRule(projectId: string | number, materialId: number, rule: PlatePurchaseRule | null) {
    const { data } = await api.put<{ data: ProjectMaterialPrice }>(
      `${projectPricesPath(projectId)}/plate/${materialId}/purchase-rule`, rule ?? { mode: null },
    )
    return data.data
  },
  async candidates(projectId: string | number, target: ProjectMaterialPriceTarget) {
    const { data } = await api.get<MaterialPriceResolution>(`${materialPricePath(projectId, target)}/candidates`)
    return data
  },
  async pin(projectId: string | number, target: ProjectMaterialPriceTarget, payload: PinMaterialPriceRequest) {
    const { data } = await api.put<{ data: ProjectMaterialPrice }>(materialPricePath(projectId, target), payload)
    return data.data
  },
  async unpin(projectId: string | number, target: ProjectMaterialPriceTarget) {
    await api.delete(materialPricePath(projectId, target))
  },
}
