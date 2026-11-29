import api from '@/api/axios'

export type OperationKind = 'cutting' | 'edging' | 'drilling' | 'other'
export type OperationVisibility = 'private' | 'public' | 'curated'

export interface CatalogOperation {
  id: number
  name: string
  category: string | null
  unit: string | null
  operation_kind: OperationKind
  description: string | null
  visibility: Exclude<OperationVisibility, 'private'>
  linked_count: number
  is_own: boolean
  my_operation_id: number | null
}

export interface CatalogOperationRef {
  id: number
  name: string
  unit: string | null
  operation_kind: OperationKind
  visibility: OperationVisibility
}

export async function fetchOperationCatalog(params: {
  search?: string | null
  kind?: OperationKind | null
  limit?: number
}): Promise<CatalogOperation[]> {
  const { data } = await api.get('/api/operation-catalog', {
    params: {
      search: params.search || undefined,
      kind: params.kind || undefined,
      limit: params.limit ?? 50,
    },
  })
  return Array.isArray(data) ? data : []
}

export async function adoptCatalogOperation(catalogOperationId: number) {
  const { data } = await api.post(`/api/operation-catalog/${catalogOperationId}/adopt`)
  return data as { id: number; catalog_operation_id: number }
}

export async function publishOperation(operationId: number) {
  const { data } = await api.post(`/api/operations/${operationId}/publish`)
  return data as { id: number; visibility: OperationVisibility }
}

export async function unpublishOperation(operationId: number) {
  const { data } = await api.post(`/api/operations/${operationId}/unpublish`)
  return data as { id: number; visibility: OperationVisibility }
}

export async function linkOperationToCatalog(operationId: number, catalogOperationId: number | null) {
  const { data } = await api.put(`/api/operations/${operationId}/catalog-link`, {
    catalog_operation_id: catalogOperationId,
  })
  return data as { id: number; catalog_operation_id: number | null; catalog_operation: CatalogOperationRef | null }
}

export async function curateCatalogOperation(operationId: number, curated: boolean) {
  const { data } = await api.post(`/api/admin/operation-catalog/${operationId}/curate`, { curated })
  return data as { id: number; visibility: OperationVisibility }
}

export async function mergeCatalogOperation(sourceId: number, targetId: number) {
  const { data } = await api.post(`/api/admin/operation-catalog/${sourceId}/merge`, { target_id: targetId })
  return data as { moved_links: number; source_id: number; target_id: number }
}
