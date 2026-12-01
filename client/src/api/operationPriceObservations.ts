import api from '@/api/axios'

export type ObservationVisibility = 'shared' | 'private'
export type ObservationOrigin = 'manual' | 'price_list' | 'legacy_source'
export type ConversionMethod = 'identity' | 'declared' | 'sheet_area' | 'missing'

export interface ObservationEvidenceAsset {
  id: number
  name: string | null
  mime_type: string | null
  url: string
}

export interface OperationPriceObservation {
  id: number
  operation_id: number
  organization_name: string
  origin: ObservationOrigin
  visibility: ObservationVisibility
  is_own: boolean
  source_price: number
  source_unit: string
  currency: string
  conversion_method: ConversionMethod
  conversion_factor: number | null
  price_per_unit: number | null
  region: { id: number; name: string } | null
  observed_at: string | null
  age_days: number | null
  source_url: string | null
  is_documented: boolean
  note: string | null
  evidence_assets: ObservationEvidenceAsset[]
}

export interface MarketHint {
  unit: string | null
  accounts: number
  sources: number
  min: number
  max: number
  mean: number
  median: number
}

export interface OperationObservationsResponse {
  operation_id: number
  unit: string | null
  observations: OperationPriceObservation[]
  market_hint: MarketHint | null
}

export interface NewObservationPayload {
  organization_name: string
  price: number
  source_unit: string
  conversion_factor?: number | null
  observed_at?: string | null
  region_id?: number | null
  visibility: ObservationVisibility
  source_url?: string | null
  note?: string | null
  files: File[]
}

export async function fetchOperationObservations(operationId: number): Promise<OperationObservationsResponse> {
  const { data } = await api.get(`/api/operations/${operationId}/price-observations`)
  return data
}

export async function createOperationObservation(operationId: number, payload: NewObservationPayload) {
  const form = new FormData()
  form.append('organization_name', payload.organization_name)
  form.append('price', String(payload.price))
  form.append('source_unit', payload.source_unit)
  form.append('visibility', payload.visibility)
  if (payload.conversion_factor) form.append('conversion_factor', String(payload.conversion_factor))
  if (payload.observed_at) form.append('observed_at', payload.observed_at)
  if (payload.region_id) form.append('region_id', String(payload.region_id))
  if (payload.source_url) form.append('source_url', payload.source_url)
  if (payload.note) form.append('note', payload.note)
  payload.files.forEach((file) => form.append('files[]', file))

  // Без этого заголовка axios превратит форму в JSON и приложенные файлы не дойдут.
  const { data } = await api.post(`/api/operations/${operationId}/price-observations`, form, {
    headers: { 'Content-Type': undefined },
  })
  return data as OperationPriceObservation
}

export async function setObservationVisibility(observationId: number, visibility: ObservationVisibility) {
  const { data } = await api.patch(`/api/operation-price-observations/${observationId}`, { visibility })
  return data as OperationPriceObservation
}

export async function deleteOperationObservation(observationId: number) {
  await api.delete(`/api/operation-price-observations/${observationId}`)
}
