import api from './axios'

type Amount = number | string | null

interface ProjectIdentity {
  public_id: string
  number: string | null
  address: string | null
  archived_at: string | null
  updated_at: string
}

export interface AdminUserProjectRow extends ProjectIdentity {
  positions_count: number
  latest_revision: { number: number; status: string } | null
}

interface ProjectPage {
  projects: AdminUserProjectRow[]
  pagination: { current_page: number; last_page: number; total: number }
}

export interface AdminUserProjectDetails {
  project: ProjectIdentity & {
    expert_name: string | null
    region: string | null
    created_at: string
  }
  positions: Array<{
    id: number
    name: string | null
    kind: string
    material: string | null
    edge_material: string | null
    edge_scheme: string | null
    width: Amount
    length: Amount
    quantity: Amount
  }>
  operations: Array<{
    name: string
    source: string
    unit: string | null
    quantity: Amount
    effective_price: Amount
    amount: Amount
    note?: string | null
  }>
  fittings: Array<{
    id: number
    name: string | null
    article: string | null
    unit: string | null
    quantity: Amount
    unit_price: Amount
  }>
  labor_works: Array<{
    id: number
    title: string
    basis: string | null
    hours: Amount
    rate_per_hour: Amount
    cost: Amount
  }>
  expenses: Array<{ id: number; name: string; description: string | null; amount: Amount }>
  revisions: Array<{ id: string; number: number; status: string; created_at: string }>
}

export async function getAdminUserProjects(userId: number, page: number, signal: AbortSignal) {
  const { data } = await api.get<ProjectPage>(`/api/admin/system/users/${userId}/projects`, {
    params: { page },
    signal,
  })
  return data
}

export async function getAdminUserProject(userId: number, publicId: string, signal: AbortSignal) {
  const { data } = await api.get<AdminUserProjectDetails>(
    `/api/admin/system/users/${userId}/projects/${encodeURIComponent(publicId)}`,
    { signal },
  )
  return data
}
