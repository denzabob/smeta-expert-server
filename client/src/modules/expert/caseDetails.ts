export interface ExpertCaseDetails {
  procedure_basis?: string | null
  case_number?: string | null
  court_name?: string | null
  judge?: string | null
  ruling_date?: string | null
  expertise_kind?: string | null
  expertise_composition?: string | null
  expert_organization?: string | null
  appointed_experts?: string[] | null
  ruling_material_public_id?: string | null
}

export const expertiseKinds = [
  { value: 'primary', title: 'Первичная' },
  { value: 'additional', title: 'Дополнительная' },
  { value: 'repeat', title: 'Повторная' },
]
export const expertiseCompositions = [
  { value: 'single', title: 'Единоличная' },
  { value: 'commission', title: 'Комиссионная' },
  { value: 'complex', title: 'Комплексная' },
]

export function caseDetailsPayload(details: ExpertCaseDetails, judicial: boolean): ExpertCaseDetails {
  const basis = { procedure_basis: details.procedure_basis?.trim() || null }
  if (!judicial) return basis
  return {
    ...basis,
    case_number: details.case_number?.trim() || null,
    court_name: details.court_name?.trim() || null,
    judge: details.judge?.trim() || null,
    ruling_date: details.ruling_date?.trim() || null,
    expertise_kind: details.expertise_kind?.trim() || null,
    expertise_composition: details.expertise_composition?.trim() || null,
    expert_organization: details.expert_organization?.trim() || null,
    appointed_experts: details.appointed_experts?.map(name => name.trim()).filter(Boolean) ?? null,
    ruling_material_public_id: details.ruling_material_public_id?.trim() || null,
  }
}

