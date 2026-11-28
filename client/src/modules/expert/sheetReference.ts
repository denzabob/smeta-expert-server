import type { LocationQuery, RouteLocationRaw } from 'vue-router'

export type ExpertSheetTarget =
  | { reference: string }
  | { materialId: string; page: number; lastPage?: number; citation?: string }

export function expertSheetRoute(projectId: string, target?: ExpertSheetTarget): RouteLocationRaw {
  return {
    name: 'expert-project-sheet-reference',
    params: { projectId },
    query: !target ? {} : 'reference' in target ? { reference: target.reference } : {
      material: target.materialId,
      page: target.page,
      last: target.lastPage,
      citation: target.citation,
    },
  }
}

export function readExpertSheetTarget(query: LocationQuery): ExpertSheetTarget | null {
  const hasPhysicalTarget = ['material', 'page', 'last', 'citation'].some((key) => key in query)
  if (hasPhysicalTarget) {
    if ('reference' in query || typeof query.material !== 'string' || typeof query.page !== 'string' || !/^\d+$/.test(query.page)
      || (query.last !== undefined && (typeof query.last !== 'string' || !/^\d+$/.test(query.last)))) return null
    const page = Number(query.page)
    const lastPage = query.last === undefined ? undefined : Number(query.last)
    if (!Number.isSafeInteger(page) || page < 1
      || (lastPage !== undefined && (!Number.isSafeInteger(lastPage) || lastPage < page))) return null
    return { materialId: query.material, page, lastPage, citation: typeof query.citation === 'string' ? query.citation : undefined }
  }
  if (typeof query.reference === 'string' && query.reference.trim()) {
    return { reference: query.reference.trim() }
  }
  return null
}

export function formatCaseSheet(volume: number, sheet: number, side: 'front' | 'back'): string {
  return 'т. ' + volume + ', л.д. ' + sheet + (side === 'back' ? ' об.' : '')
}
