import axios, { type AxiosInstance, type AxiosProgressEvent } from 'axios'
import type {
  ExpertConversation,
  ExpertFinding,
  ExpertFindingStatus,
  ExpertFindingType,
  ExpertParty,
  ExpertPartyContacts,
  ExpertPartyRole,
  ExpertQuestion,
  ExpertQuestionOrigin,
  ExpertQuestionStatus,
  ExpertPaymentDetails,
  ExpertPaymentStatus,
  ExpertMaterialKind,
  ExpertMaterialPages,
  ExpertMaterialSheets,
  ExpertMaterialSheetChange,
  ExpertSheetRecognition,
  ExpertSheetReference,
  ExpertMaterialPageReview,
  ExpertMaterialAlternateOcr,
  ExpertMaterialPageReviewAction,
  ExpertMaterialPageReviewStatus,
  ExpertMaterialReceivedVia,
  ExpertMaterialStatus,
  ExpertMaterialSource,
  ExpertMessage,
  ExpertMessageFeedback,
  ExpertMessageAttachment,
  ExpertProject,
  ExpertProjectDraft,
  ExpertProjectMaterial,
  ExpertProjectStatus,
  ExpertVolume,
  ExpertVolumeInventoryEntry,
  ExpertVolumeInventoryInput,
  ExpertResearchObject,
  ExpertResearchObjectInput,
  ExpertChatMode,
} from './types'
import type { ExpertSheetTarget } from './sheetReference'
import {
  expertDirectionValues,
  expertWorkTypeLabels,
  supportsExpertContract,
  expertWorkTypeValues,
} from './options'
import { describeProjectMaterial, formatMaterialSize, safeMaterialDisplayName } from './materialPresentation'
import { storageQuotaErrorMessage } from './storagePresentation'
import { notifyStorageUsageChanged } from '@/api/storageUsageEvents'
import { isTechnicalMessage, safeServerMessage } from '@/api/userMessage'
import { parseExpertSseStream } from './chatStreaming'
import type { ExpertReasoningSummaryEvent, ExpertRunActivity } from './chatTimeline'

export type ExpertCountsDto = {
  research_objects: number
  conversations: number
  materials: number
  findings: number
}
export type ExpertQuestionDto = { id: string; order: number; text: string }
export type ExpertQuestionRecordDto = {
  public_id: string
  number: number
  text_verbatim: string
  text_working?: string | null
  source_material_public_id?: string | null
  source_page_number?: number | null
  source_case_sheet?: ExpertQuestion['sourceCaseSheet'] | null
  origin?: ExpertQuestionOrigin | null
  status: ExpertQuestionStatus
  impossible_reason?: string | null
  research_object_public_ids?: string[]
  finding_public_ids?: string[]
}
export type ExpertResearchObjectDto = {
  public_id: string
  name: string
  type?: string | null
  description?: string | null
  sort_order: number
  address?: string | null
  cadastral_numbers?: string[] | null
  characteristics?: string | null
  plan_material_public_id?: string | null
  plan_reference?: string | null
}
export type ExpertPartyDto = {
  public_id: string
  role: ExpertPartyRole
  name: string
  inn_ogrn?: string | null
  contacts?: ExpertPartyContacts | null
}
export type ExpertDeadlineHistoryDto = {
  public_id: string
  old_deadline?: string | null
  new_deadline: string
  basis_material_public_id?: string | null
  created_at?: string
}
export type ExpertConversationDto = {
  public_id: string
  title: string
  messages_count?: number
  last_message_at?: string | null
  created_at?: string
  updated_at?: string
}
export type ExpertMessageDto = {
  public_id: string
  role: string
  content: string
  metadata?: Record<string, unknown> | null
  feedback?: { rating: 'positive' | 'negative'; reason_code?: string | null; comment?: string | null } | null
  attachments?: { material_public_id: string; original_name: string; mime_type: string; size: number; kind: ExpertMaterialKind; available: boolean }[]
  created_at: string
  updated_at?: string
}
export type ExpertChatReplyDto = {
  user_message: ExpertMessageDto
  assistant_message: ExpertMessageDto
}
export type ExpertStreamHandlers = {
  onRun: (runId: string, userMessage: ExpertMessage) => void
  onDelta: (runId: string, seq: number, text: string) => void
  onActivity?: (activity: ExpertRunActivity) => void
  onReasoningSummary?: (summary: ExpertReasoningSummaryEvent) => void
  onDone: (assistantMessage?: ExpertMessage) => void
  onCancelled: (assistantMessage?: ExpertMessage) => void
  onError: (error: ExpertApiError, assistantMessage?: ExpertMessage) => void
}

export class ExpertStreamApiError extends Error {
  public readonly mapped: ExpertApiError
  public constructor(mapped: ExpertApiError) { super(mapped.message); this.mapped = mapped }
}
export type ExpertMaterialDuplicate = { id: string; name: string }
export class ExpertMaterialDuplicateError extends Error {
  public constructor(public readonly duplicates: ExpertMaterialDuplicate[]) {
    super('Файл с таким содержимым уже есть в этом деле.')
    this.name = 'ExpertMaterialDuplicateError'
  }
}
export type ExpertMaterialDto = {
  public_id: string
  original_name: string
  mime_type: string
  extension: string
  size: number
  category: string
  status: string
  metadata?: Record<string, unknown> | null
  source?: ExpertMaterialSource | null
  received_at?: string | null
  received_via?: ExpertMaterialReceivedVia | null
  cover_material_public_id?: string | null
  volume_public_id?: string | null
  created_at: string
  updated_at?: string
}
export type ExpertMaterialPagesDto = {
  material_status: string
  page_count: number
  processing_summary?: {
    status: string
    page_count: number
    text_extracted_pages?: number
    ocr_extracted_pages?: number
    needs_ocr_pages?: number
    failed_pages?: number
    rendered_pages?: number
    render_failed_pages?: number
    error_code?: string
    updated_at?: string
  } | null
  pages: {
    page_number: number
    status: string
    text_char_count: number
    error_code?: string | null
    render_status: string
    render_error_code?: string | null
    thumbnail_available: boolean
    review_status?: ExpertMaterialPageReviewStatus | null
  }[]
}

type ExpertMaterialSheetsDto = {
  volume: { id: string; number: number; title: string; sheet_from: number | null; sheet_to: number | null } | null
  revision: string | null
  pages: {
    page_number: number
    sheet_number: number | null
    side: ExpertMaterialSheets['pages'][number]['side']
    source: ExpertMaterialSheets['pages'][number]['source']
    thumbnail_available: boolean
  }[]
  integrity?: {
    missing_ranges: { from: number; to: number }[]
    duplicates: { sheet_number: number; side: 'front' | 'back'; pages: ExpertSheetLocationDto[] }[]
    out_of_range: { sheet_number: number; side: 'front' | 'back'; page: ExpertSheetLocationDto }[]
    unassigned_pages: number
  }
}

type ExpertSheetLocationDto = { material_id: string; material_name: string; page_number: number }
type ExpertSheetRecognitionDto = Omit<ExpertSheetRecognition, 'proposals'> & {
  proposals: { page_number: number; sheet_number: number; side: 'front' | 'back' }[]
}

function mapSheetLocation(row: ExpertSheetLocationDto) {
  return { materialId: row.material_id, materialName: row.material_name, pageNumber: row.page_number }
}

function mapSheetRecognition(dto: ExpertSheetRecognitionDto | null): ExpertSheetRecognition | null {
  if (!dto) return null
  return {
    ...dto,
    proposals: dto.proposals.map((row) => ({ pageNumber: row.page_number, sheetNumber: row.sheet_number, side: row.side })),
  }
}

function mapMaterialSheets(dto: ExpertMaterialSheetsDto): ExpertMaterialSheets {
  return {
    volume: dto.volume && {
      id: dto.volume.id,
      number: dto.volume.number,
      title: dto.volume.title,
      sheetFrom: dto.volume.sheet_from ?? undefined,
      sheetTo: dto.volume.sheet_to ?? undefined,
    },
    revision: dto.revision,
    pages: dto.pages.map((page) => ({
      pageNumber: page.page_number,
      sheetNumber: page.sheet_number,
      side: page.side,
      source: page.source,
      thumbnailAvailable: page.thumbnail_available,
    })),
    integrity: dto.integrity && {
      missingRanges: dto.integrity.missing_ranges,
      duplicates: dto.integrity.duplicates.map((row) => ({ sheetNumber: row.sheet_number, side: row.side, pages: row.pages.map(mapSheetLocation) })),
      outOfRange: dto.integrity.out_of_range.map((row) => ({ sheetNumber: row.sheet_number, side: row.side, page: mapSheetLocation(row.page) })),
      unassignedPages: dto.integrity.unassigned_pages,
    },
  }
}
export type ExpertVolumeDto = {
  public_id: string
  number: number
  title: string
  sheet_from?: number | null
  sheet_to?: number | null
  materials_count?: number | null
}
export type ExpertMaterialSelectionLimitsDto = {
  max_materials_per_message: number
  max_images_per_message: number
}
export type ExpertFindingDto = {
  public_id: string
  type: ExpertFindingType
  title: string
  description?: string | null
  value?: string | null
  unit?: string | null
  status: string
  research_object?: ExpertResearchObjectDto | null
  materials?: ExpertMaterialDto[]
  created_at: string
  updated_at?: string
}
import { caseDetailsPayload, type ExpertCaseDetails } from './caseDetails'

export type ExpertProjectDto = ExpertCaseDetails & {
  public_id: string
  name: string
  domain: 'commodity' | 'construction' | 'other'
  work_type: string
  customer?: string | null
  contract_number?: string | null
  contract_date?: string | null
  contract_subject?: string | null
  cost?: string | number | null
  deposit_amount?: string | number | null
  payment_status?: ExpertPaymentStatus | null
  invoice_material_public_id?: string | null
  object_summary?: string | null
  address?: string | null
  research_date?: string | null
  research_questions?: ExpertQuestionDto[] | null
  questions?: ExpertQuestionRecordDto[]
  status: string
  received_at?: string | null
  deadline_at?: string | null
  issued_at?: string | null
  deadline_history?: ExpertDeadlineHistoryDto[]
  counts?: ExpertCountsDto
  research_objects?: ExpertResearchObjectDto[]
  conversations?: ExpertConversationDto[]
  materials?: ExpertMaterialDto[]
  findings?: ExpertFindingDto[]
  parties?: ExpertPartyDto[]
  created_at: string
  updated_at: string
}
export type ExpertCollection<T> = { data: T[] }
export type ExpertValidationErrors = Record<string, string[]>
export type ExpertRunDiagnostic = {
  runId: string
  errorCode: string
  retryable: boolean
  lastActivityCode?: string
}
export type ExpertApiError = { status?: number; code?: string; message: string; validationErrors: ExpertValidationErrors; diagnostic?: ExpertRunDiagnostic; storage?: { used_bytes?: number; limit_bytes?: number | null; requested_bytes?: number; remaining_bytes?: number | null } }
const streamErrorMessages: Record<string, string> = {
  provider_auth_failed: 'Провайдер AI недоступен из-за настройки доступа.',
  provider_model_not_found: 'Выбранная модель AI недоступна.',
  provider_validation_failed: 'Провайдер AI отклонил запрос.',
  provider_rate_limited: 'Провайдер AI временно ограничил запросы.',
  provider_timeout: 'Время ожидания ответа AI истекло.',
  provider_connection_failed: 'Не удалось подключиться к провайдеру AI.',
  provider_server_error: 'Провайдер AI временно недоступен.',
  provider_unexpected_content_type: 'Провайдер AI вернул ответ в неожиданном формате.',
  stream_malformed: 'Провайдер AI вернул некорректный поток.',
  stream_eof_without_terminal: 'Ответ AI оборвался до завершения.',
  streaming_not_supported: 'Не удалось получить ответ AI. Повторите запрос.',
  pdf_ocr_failed: 'Не удалось обработать документ. Повторите запрос.',
  pdf_ocr_not_supported: 'Не удалось обработать документ. Повторите запрос.',
  pdf_processing_too_large: 'Документ превышает допустимый объём обработки.',
  vision_not_supported: 'Не удалось обработать изображение. Повторите запрос.',
  material_not_supported: 'Не удалось обработать приложенный материал.',
  expert_capability_unavailable: 'Для выбранного режима AI нет модели, способной обработать эти материалы.',
}
export type ExpertUploadOptions = { onProgress?: (progress: number) => void; allowDuplicate?: boolean }
export type ExpertDownloadOptions = { onProgress?: (progress: number | null) => void }
export type ExpertFindingInput = {
  type: ExpertFindingType
  title: string
  description?: string | null
  value?: string | null
  unit?: string | null
  status?: 'ai_proposed' | 'expert_confirmed' | 'expert_rejected'
  research_object_public_id?: string | null
  material_public_ids?: string[]
}

function isMessageDto(value: unknown): value is ExpertMessageDto {
  return value !== null
    && typeof value === 'object'
    && typeof (value as Record<string, unknown>).public_id === 'string'
    && typeof (value as Record<string, unknown>).content === 'string'
    && typeof (value as Record<string, unknown>).role === 'string'
}

const demoIds = new Set(['demo-commodity', 'demo-construction'])
export const isDemoProjectId = (id: string): boolean => demoIds.has(id)

const domainLabels = {
  commodity: 'Товароведческое',
  construction: 'Строительно-техническое',
  other: 'Иное',
} as const
const statusLabels: Record<string, ExpertProjectStatus> = {
  active: 'В работе',
  draft: 'Черновик',
  review: 'На проверке',
  completed: 'Завершено',
}
const findingTypeLabels: Record<ExpertFindingType, string> = {
  fact: 'Факт',
  measurement: 'Измерение',
  defect: 'Дефект',
  damage: 'Повреждение',
  non_compliance: 'Несоответствие',
  observation: 'Наблюдение',
  calculation: 'Расчёт',
  conclusion: 'Вывод',
}
const findingStatusLabels: Record<string, ExpertFindingStatus> = {
  ai_proposed: 'Предложено AI',
  expert_confirmed: 'Подтверждено экспертом',
  expert_rejected: 'Отклонено экспертом',
}

export function mapResearchObject(dto: ExpertResearchObjectDto): ExpertResearchObject {
  return {
    id: dto.public_id,
    name: dto.name,
    type: dto.type ?? undefined,
    description: dto.description ?? undefined,
    sortOrder: dto.sort_order,
    address: dto.address ?? undefined,
    cadastralNumbers: dto.cadastral_numbers ?? [],
    characteristics: dto.characteristics ?? undefined,
    planMaterialId: dto.plan_material_public_id ?? undefined,
    planReference: dto.plan_reference ?? undefined,
  }
}

function researchObjectPayload(input: Partial<ExpertResearchObjectInput>) {
  return {
    ...(input.name !== undefined ? { name: input.name.trim() } : {}),
    ...(input.type !== undefined ? { type: input.type?.trim() || null } : {}),
    ...(input.description !== undefined ? { description: input.description?.trim() || null } : {}),
    ...(input.address !== undefined ? { address: input.address?.trim() || null } : {}),
    ...(input.cadastralNumbers !== undefined
      ? { cadastral_numbers: input.cadastralNumbers?.map((value) => value.trim()).filter(Boolean) ?? null }
      : {}),
    ...(input.characteristics !== undefined ? { characteristics: input.characteristics?.trim() || null } : {}),
    ...(input.planMaterialId !== undefined ? { plan_material_public_id: input.planMaterialId || null } : {}),
    ...(input.planReference !== undefined ? { plan_reference: input.planReference?.trim() || null } : {}),
  }
}

export function mapParty(dto: ExpertPartyDto): ExpertParty {
  return {
    id: dto.public_id,
    role: dto.role,
    name: dto.name,
    innOgrn: dto.inn_ogrn ?? undefined,
    contacts: dto.contacts ?? {},
  }
}

function partyPayload(input: Partial<Omit<ExpertParty, 'id'>>) {
  const contacts = input.contacts
    ? Object.fromEntries(Object.entries(input.contacts)
      .map(([key, value]) => [key, value?.trim()])
      .filter((entry): entry is [string, string] => Boolean(entry[1])))
    : undefined

  return {
    ...(input.role !== undefined ? { role: input.role } : {}),
    ...(input.name !== undefined ? { name: input.name.trim() } : {}),
    ...(input.innOgrn !== undefined ? { inn_ogrn: input.innOgrn.trim() || null } : {}),
    ...(contacts !== undefined ? { contacts } : {}),
  }
}

export function mapDeadlineHistory(dto: ExpertDeadlineHistoryDto) {
  return {
    id: dto.public_id,
    oldDeadline: dto.old_deadline ?? undefined,
    newDeadline: dto.new_deadline,
    basisMaterialId: dto.basis_material_public_id ?? undefined,
    createdAt: dto.created_at,
  }
}

export function mapExpertQuestion(dto: ExpertQuestionRecordDto): ExpertQuestion {
  return {
    id: dto.public_id,
    number: dto.number,
    textVerbatim: dto.text_verbatim,
    textWorking: dto.text_working ?? undefined,
    sourceMaterialId: dto.source_material_public_id ?? undefined,
    sourcePageNumber: dto.source_page_number ?? undefined,
    sourceCaseSheet: dto.source_case_sheet ?? undefined,
    origin: dto.origin ?? undefined,
    status: dto.status,
    impossibleReason: dto.impossible_reason ?? undefined,
    researchObjectIds: dto.research_object_public_ids ?? [],
    findingIds: dto.finding_public_ids ?? [],
  }
}

export type ExpertQuestionInput = {
  number?: number
  textVerbatim?: string
  textWorking?: string | null
  sourceMaterialId?: string | null
  sourcePageNumber?: number | null
  origin?: ExpertQuestionOrigin | null
  status?: ExpertQuestionStatus
  impossibleReason?: string | null
  researchObjectIds?: string[]
  findingIds?: string[]
}

function questionPayload(input: ExpertQuestionInput) {
  return {
    ...(input.number !== undefined ? { number: input.number } : {}),
    ...(input.textVerbatim !== undefined ? { text_verbatim: input.textVerbatim.trim() } : {}),
    ...(input.textWorking !== undefined ? { text_working: input.textWorking?.trim() || null } : {}),
    ...(input.sourceMaterialId !== undefined ? { source_material_public_id: input.sourceMaterialId || null } : {}),
    ...(input.sourcePageNumber !== undefined ? { source_page_number: input.sourcePageNumber ?? null } : {}),
    ...(input.origin !== undefined ? { origin: input.origin } : {}),
    ...(input.status !== undefined ? { status: input.status } : {}),
    ...(input.impossibleReason !== undefined ? { impossible_reason: input.impossibleReason?.trim() || null } : {}),
    ...(input.researchObjectIds !== undefined ? { research_object_public_ids: input.researchObjectIds } : {}),
    ...(input.findingIds !== undefined ? { finding_public_ids: input.findingIds } : {}),
  }
}

export function mapConversation(dto: ExpertConversationDto): ExpertConversation {
  return {
    id: dto.public_id,
    title: dto.title,
    messages: [],
    messagesCount: dto.messages_count ?? 0,
    lastMessageAt: dto.last_message_at ?? undefined,
    createdAt: dto.created_at,
    updatedAt: dto.updated_at,
  }
}

export function mapMessage(dto: ExpertMessageDto): ExpertMessage {
  const metadata = dto.metadata ?? undefined
  const generationStatus = metadata?.generation_status
  const attachments: ExpertMessageAttachment[] = (dto.attachments ?? []).map((attachment) => ({
    id: attachment.material_public_id,
    name: safeMaterialDisplayName(attachment.original_name, attachment.original_name.split('.').pop() ?? ''),
    mimeType: attachment.mime_type,
    sizeBytes: attachment.size,
    kind: attachment.kind,
    available: attachment.available,
    icon: describeProjectMaterial({ kind: attachment.kind, format: attachment.original_name.split('.').pop() ?? '', mimeType: attachment.mime_type }).icon,
  }))
  return {
    id: dto.public_id,
    role: dto.role === 'user' ? 'user' : 'assistant',
    text: dto.content,
    createdAt: dto.created_at,
    metadata,
    feedback: dto.feedback ? { rating: dto.feedback.rating, reasonCode: dto.feedback.reason_code, comment: dto.feedback.comment } : null,
    attachments,
    clientMessageId: typeof metadata?.client_message_id === 'string' ? metadata.client_message_id : undefined,
    generationStatus: generationStatus === 'completed' || generationStatus === 'stopped' || generationStatus === 'interrupted' ? generationStatus : undefined,
  }
}

export function mapMaterialStatus(status: string): ExpertMaterialStatus {
  if (status === 'uploaded') return 'Загружен'
  if (status === 'processing') return 'Обрабатывается'
  if (status === 'needs_attention') return 'Требует внимания'
  if (status === 'failed') return 'Ошибка'
  return 'Обработан'
}

export function mapMaterial(dto: ExpertMaterialDto): ExpertProjectMaterial {
  const kind: ExpertMaterialKind = dto.mime_type.startsWith('image/')
    ? 'image'
    : dto.category === 'spreadsheet'
      ? 'spreadsheet'
      : dto.category === 'document'
        ? 'document'
        : 'other'
  const presentation = describeProjectMaterial({
    kind,
    format: dto.extension,
    mimeType: dto.mime_type,
  })
  const processingMetadata = dto.metadata?.page_processing as { status?: unknown } | undefined
  const processingStatus = dto.extension.toLowerCase() === 'pdf' && typeof processingMetadata?.status === 'string'
    ? processingMetadata.status
    : dto.status
  return {
    id: dto.public_id,
    name: safeMaterialDisplayName(dto.original_name, dto.extension),
    kind: presentation.kind,
    format: presentation.format,
    meta: dto.mime_type,
    size: formatMaterialSize(dto.size),
    category: dto.category,
    status: mapMaterialStatus(processingStatus),
    pages: typeof dto.metadata?.page_count === 'number' && Number.isFinite(dto.metadata.page_count) ? dto.metadata.page_count : undefined,
    useInAi: false,
    icon: presentation.icon,
    mimeType: dto.mime_type,
    sizeBytes: dto.size,
    createdAt: dto.created_at,
    updatedAt: dto.updated_at,
    source: dto.source ?? undefined,
    receivedAt: dto.received_at ?? undefined,
    receivedVia: dto.received_via ?? undefined,
    coverMaterialId: dto.cover_material_public_id ?? undefined,
    volumeId: dto.volume_public_id ?? undefined,
  }
}

export function mapVolume(dto: ExpertVolumeDto): ExpertVolume {
  return {
    id: dto.public_id,
    number: dto.number,
    title: dto.title,
    sheetFrom: dto.sheet_from ?? undefined,
    sheetTo: dto.sheet_to ?? undefined,
    materialsCount: dto.materials_count ?? undefined,
  }
}

export type ExpertMaterialReceiptInput = {
  source: ExpertMaterialSource | null
  receivedAt: string | null
  receivedVia: ExpertMaterialReceivedVia | null
  coverMaterialId: string | null
}

export type ExpertVolumeInput = {
  number: number
  title: string
  sheetFrom?: number | null
  sheetTo?: number | null
}

type ExpertVolumeInventoryDto = {
  id: string
  material_id: string | null
  source_name: string
  first_page: number
  last_page: number
  title: string
  document_type: string
  document_date: string | null
  document_number: string | null
  author: string | null
}

function volumeInventoryPath(projectId: string, volumeId: string) {
  return `/api/expert/projects/${encodeURIComponent(projectId)}/volumes/${encodeURIComponent(volumeId)}/inventory`
}

function mapInventoryEntry(dto: ExpertVolumeInventoryDto): ExpertVolumeInventoryEntry {
  return {
    id: dto.id,
    materialId: dto.material_id,
    sourceName: dto.source_name,
    firstPage: dto.first_page,
    lastPage: dto.last_page,
    title: dto.title,
    documentType: dto.document_type,
    documentDate: dto.document_date,
    documentNumber: dto.document_number,
    author: dto.author,
  }
}

export function mapFinding(dto: ExpertFindingDto, index = 0): ExpertFinding {
  const value = dto.value ?? undefined
  const unit = dto.unit ?? undefined
  return {
    id: dto.public_id,
    number: index + 1,
    title: dto.title,
    type: dto.type,
    typeLabel: findingTypeLabels[dto.type] ?? dto.type,
    object: dto.research_object?.name ?? 'Объект не выбран',
    researchObjectId: dto.research_object?.public_id,
    description: dto.description ?? '',
    value,
    unit,
    measurement: value ? [value, unit].filter(Boolean).join(' ') : undefined,
    sources: [],
    materialIds: (dto.materials ?? []).map((item) => item.public_id),
    status: findingStatusLabels[dto.status] ?? 'Подтверждено экспертом',
  }
}

export function mapExpertProject(dto: ExpertProjectDto): ExpertProject {
  const questionRecords = (dto.questions ?? []).map(mapExpertQuestion)
  return {
    id: dto.public_id,
    title: dto.name,
    profile: dto.domain,
    direction: domainLabels[dto.domain],
    workType: expertWorkTypeLabels[dto.work_type] ?? dto.work_type,
    customer: dto.customer ?? '—',
    caseDetails: caseDetailsPayload(dto, dto.work_type === 'court_expertise'),
    receivedAt: dto.received_at ?? undefined,
    deadlineAt: dto.deadline_at ?? undefined,
    issuedAt: dto.issued_at ?? undefined,
    deadlineHistory: (dto.deadline_history ?? []).map(mapDeadlineHistory),
    ...mapExpertPaymentDetails(dto),
    contractNumber: dto.contract_number ?? undefined,
    contractDate: dto.contract_date ?? undefined,
    contractSubject: dto.contract_subject ?? undefined,
    object: dto.object_summary ?? '—',
    address: dto.address ?? '—',
    researchDate: dto.research_date ?? '—',
    updatedAt: dto.updated_at,
    status: statusLabels[dto.status] ?? 'В работе',
    questions: questionRecords.length
      ? questionRecords.map((question) => question.textVerbatim)
      : [...(dto.research_questions ?? [])].sort((a, b) => a.order - b.order).map((item) => item.text),
    questionRecords,
    conversations: (dto.conversations ?? []).map(mapConversation),
    materials: (dto.materials ?? []).map(mapMaterial),
    researchObjects: (dto.research_objects ?? []).map(mapResearchObject),
    parties: (dto.parties ?? []).map(mapParty),
    findings: (dto.findings ?? []).map(mapFinding),
    normatives: [],
    reportSections: [],
    revisions: [],
    quickActions: [],
    counts: dto.counts
      ? {
          researchObjects: dto.counts.research_objects,
          conversations: dto.counts.conversations,
          materials: dto.counts.materials,
          findings: dto.counts.findings,
        }
      : {
          researchObjects: dto.research_objects?.length ?? 0,
          conversations: dto.conversations?.length ?? 0,
          materials: dto.materials?.length ?? 0,
          findings: dto.findings?.length ?? 0,
        },
  }
}

function mapExpertPaymentDetails(dto: ExpertProjectDto): ExpertPaymentDetails {
  const cost = dto.cost == null ? undefined : Number(dto.cost)
  const depositAmount = dto.deposit_amount == null ? undefined : Number(dto.deposit_amount)

  return {
    cost: cost !== undefined && Number.isFinite(cost) ? cost : undefined,
    depositAmount: depositAmount !== undefined && Number.isFinite(depositAmount) ? depositAmount : undefined,
    paymentStatus: dto.payment_status ?? undefined,
    invoiceMaterialId: dto.invoice_material_public_id ?? undefined,
  }
}

export function toProjectPayload(draft: ExpertProjectDraft) {
  return {
    name: draft.title.trim(),
    domain: expertDirectionValues[draft.direction as keyof typeof expertDirectionValues] ?? 'other',
    work_type: expertWorkTypeValues[draft.workType] ?? 'other',
    ...(draft.caseDetails ? caseDetailsPayload(draft.caseDetails, expertWorkTypeValues[draft.workType] === 'court_expertise') : {}),
    customer: draft.customer.trim() || null,
    ...(supportsExpertContract(draft.workType) ? {
      contract_number: draft.contractNumber?.trim() || null,
      contract_date: draft.contractDate || null,
      contract_subject: draft.contractSubject?.trim() || null,
    } : {}),
    object_summary: draft.object.trim() || null,
    address: draft.address.trim() || null,
    research_date: draft.researchDate || null,
    research_questions: draft.questions
      .map((text) => text.trim())
      .filter(Boolean)
      .map((text, index) => ({ id: crypto.randomUUID(), order: index + 1, text })),
    initial_research_object: draft.object.trim()
      ? { name: draft.object.trim(), sort_order: 0 }
      : undefined,
  }
}

export function mapExpertApiError(error: unknown): ExpertApiError {
  if (error instanceof ExpertStreamApiError) return error.mapped
  if (error instanceof ExpertMaterialDuplicateError) {
    return { status: 409, code: 'EXPERT_MATERIAL_DUPLICATE', message: error.message, validationErrors: {} }
  }
  if (!axios.isAxiosError(error))
    return { message: 'Не удалось выполнить запрос.', validationErrors: {} }
  const data = error.response?.data as
    | { message?: string; code?: string; errors?: ExpertValidationErrors; storage?: ExpertApiError['storage'] }
    | undefined
  const quotaStorage = data?.storage
  let message = data?.message
  if (data?.code === 'STORAGE_QUOTA_EXCEEDED') {
    const requested = Number(quotaStorage?.requested_bytes)
    const remaining = Number(quotaStorage?.remaining_bytes)
    if (Number.isFinite(requested) && Number.isFinite(remaining)) {
      message = storageQuotaErrorMessage(requested, remaining)
    }
  } else if (data?.code === 'BILLING_LIMIT_CHECK_FAILED') {
    message = 'Не удалось проверить лимит хранилища. Повторите попытку позже.'
  }
  return {
    status: error.response?.status,
    code: data?.code,
    message: safeServerMessage(
      message,
      error.response?.status,
      error.response?.status === 404 ? 'Проект не найден.' : 'Не удалось выполнить запрос.',
    ),
    validationErrors: data?.errors ?? {},
    ...(quotaStorage ? { storage: quotaStorage } : {}),
  }
}

export function isExpertMaterialContextError(code?: string): boolean {
  return code === 'material_context_unsupported'
    || code === 'material_context_temporarily_disabled'
    || code === 'material_context_extraction_failed'
    || code === 'pdf_no_usable_text'
    || code === 'pdf_local_extraction_failed'
    || code === 'pdf_encrypted'
    || code === 'pdf_malformed'
    || code === 'material_context_too_large'
    || code === 'material_context_not_found'
    || code === 'material_not_supported'
    || code === 'vision_not_supported'
    || code === 'pdf_ocr_not_supported'
    || code === 'pdf_ocr_disabled'
    || code === 'pdf_ocr_too_large'
    || code === 'pdf_processing_too_large'
    || code === 'pdf_ocr_too_many_pages'
    || code === 'pdf_ocr_failed'
    || code === 'pdf_ocr_cache_invalid'
    || code === 'vision_material_invalid'
    || code === 'vision_material_too_large'
    || code === 'vision_too_many_images'
    || code === 'vision_preparation_failed'
}

function mapStreamActivity(payload: Record<string, unknown>): ExpertRunActivity | null {
  const status = payload.status
  if (payload.version !== 1
    || typeof payload.run_id !== 'string'
    || !Number.isSafeInteger(payload.seq)
    || (payload.seq as number) < 1
    || typeof payload.activity_id !== 'string'
    || typeof payload.code !== 'string'
    || typeof payload.category !== 'string'
    || !['started', 'completed', 'skipped', 'failed'].includes(String(status))) return null

  return {
    runId: payload.run_id,
    seq: payload.seq as number,
    activityId: payload.activity_id,
    code: payload.code,
    status: status as ExpertRunActivity['status'],
    category: payload.category,
    detail: safeStreamActivityDetail(payload.detail),
  }
}

function safeStreamDiagnosticValue(value: unknown, pattern: RegExp, maxLength: number): string | undefined {
  return typeof value === 'string' && value.length <= maxLength && pattern.test(value) ? value : undefined
}

function mapStreamError(payload: Record<string, unknown>): ExpertApiError {
  const errorCode = safeStreamDiagnosticValue(payload.error_code, /^[a-z][a-z0-9_]{0,99}$/i, 100)
    ?? safeStreamDiagnosticValue(payload.code, /^[a-z][a-z0-9_]{0,99}$/i, 100)
    ?? 'expert_stream_interrupted'
  const runId = safeStreamDiagnosticValue(payload.run_id, /^[a-z0-9_-]{1,100}$/i, 100)
  const lastActivityCode = safeStreamDiagnosticValue(payload.last_activity_code, /^[a-z][a-z0-9._-]{0,99}$/i, 100)

  return {
    code: errorCode,
    message: streamErrorMessages[errorCode] ?? 'Потоковый ответ AI прерван.',
    validationErrors: {},
    diagnostic: runId
      ? { runId, errorCode, retryable: payload.retryable === true, ...(lastActivityCode ? { lastActivityCode } : {}) }
      : undefined,
  }
}

function mapReasoningSummary(payload: Record<string, unknown>): ExpertReasoningSummaryEvent | null {
  if (payload.version !== 1
    || typeof payload.run_id !== 'string'
    || !Number.isSafeInteger(payload.seq)
    || (payload.seq as number) < 1
    || typeof payload.text !== 'string'
    || (payload.final !== undefined && typeof payload.final !== 'boolean')) return null

  return {
    runId: payload.run_id,
    seq: payload.seq as number,
    text: payload.text.slice(0, 4000),
    final: payload.final === true,
  }
}

function safeStreamActivityDetail(value: unknown): string | undefined {
  if (typeof value !== 'string') return undefined
  const segments = value.replace(/\\/g, '/').split('/')
  const filename = (segments[segments.length - 1] ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim()
  return filename ? filename.slice(0, 180) : undefined
}

async function defaultHttp(): Promise<AxiosInstance> {
  return (await import('@/api/axios')).default
}

export function createExpertApi(http?: AxiosInstance) {
  const resolveHttp = async () => http ?? defaultHttp()
  return {
    async listProjects() {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertProjectDto>>(
        '/api/expert/projects',
      )
      return data.data.map(mapExpertProject)
    },
    async getProject(id: string) {
      const { data } = await (await resolveHttp()).get<ExpertProjectDto>(
        `/api/expert/projects/${encodeURIComponent(id)}`,
      )
      return mapExpertProject(data)
    },
    async createProject(draft: ExpertProjectDraft) {
      const { data } = await (await resolveHttp()).post<ExpertProjectDto>(
        '/api/expert/projects',
        toProjectPayload(draft),
      )
      return mapExpertProject(data)
    },
    async updateCaseDetails(id: string, input: ExpertCaseDetails) {
      const { data } = await (await resolveHttp()).patch<ExpertProjectDto>(
        `/api/expert/projects/${encodeURIComponent(id)}`, input,
      )
      return caseDetailsPayload(data, data.work_type === 'court_expertise')
    },
    async updateProjectDates(id: string, input: { receivedAt: string | null; issuedAt: string | null }) {
      const { data } = await (await resolveHttp()).patch<ExpertProjectDto>(
        `/api/expert/projects/${encodeURIComponent(id)}`,
        { received_at: input.receivedAt, issued_at: input.issuedAt },
      )
      return { receivedAt: data.received_at ?? undefined, issuedAt: data.issued_at ?? undefined }
    },
    async updateProjectPayments(id: string, input: {
      cost: number | null
      depositAmount: number | null
      paymentStatus: ExpertPaymentStatus | null
      invoiceMaterialId: string | null
    }) {
      const { data } = await (await resolveHttp()).patch<ExpertProjectDto>(
        `/api/expert/projects/${encodeURIComponent(id)}`,
        {
          cost: input.cost,
          deposit_amount: input.depositAmount,
          payment_status: input.paymentStatus,
          invoice_material_public_id: input.invoiceMaterialId,
        },
      )
      return mapExpertPaymentDetails(data)
    },
    async listQuestions(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertQuestionRecordDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/questions`,
      )
      return data.data.map(mapExpertQuestion)
    },
    async createQuestion(projectId: string, input: ExpertQuestionInput) {
      const { data } = await (await resolveHttp()).post<ExpertQuestionRecordDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/questions`, questionPayload(input),
      )
      return mapExpertQuestion(data)
    },
    async updateQuestion(projectId: string, questionId: string, input: ExpertQuestionInput) {
      const { data } = await (await resolveHttp()).patch<ExpertQuestionRecordDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/questions/${encodeURIComponent(questionId)}`,
        questionPayload(input),
      )
      return mapExpertQuestion(data)
    },
    async deleteQuestion(projectId: string, questionId: string) {
      await (await resolveHttp()).delete(
        `/api/expert/projects/${encodeURIComponent(projectId)}/questions/${encodeURIComponent(questionId)}`,
      )
    },
    async listDeadlineHistory(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertDeadlineHistoryDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/deadline-history`,
      )
      return data.data.map(mapDeadlineHistory)
    },
    async extendDeadline(projectId: string, input: { newDeadline: string; basisMaterialPublicId?: string | null }) {
      const { data } = await (await resolveHttp()).post<ExpertDeadlineHistoryDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/deadline-extensions`,
        { new_deadline: input.newDeadline, basis_material_public_id: input.basisMaterialPublicId ?? null },
      )
      return mapDeadlineHistory(data)
    },
    async deleteProject(id: string) {
      await (await resolveHttp()).delete(`/api/expert/projects/${encodeURIComponent(id)}`)
      notifyStorageUsageChanged()
    },
    async listResearchObjects(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertResearchObjectDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/research-objects`,
      )
      return data.data.map(mapResearchObject)
    },
    async createResearchObject(
      projectId: string,
      input: ExpertResearchObjectInput,
    ) {
      const { data } = await (await resolveHttp()).post<ExpertResearchObjectDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/research-objects`,
        researchObjectPayload(input),
      )
      return mapResearchObject(data)
    },
    async updateResearchObject(
      id: string,
      input: Partial<ExpertResearchObjectInput>,
    ) {
      const { data } = await (await resolveHttp()).patch<ExpertResearchObjectDto>(
        `/api/expert/research-objects/${encodeURIComponent(id)}`,
        researchObjectPayload(input),
      )
      return mapResearchObject(data)
    },
    async deleteResearchObject(id: string) {
      await (await resolveHttp()).delete(
        `/api/expert/research-objects/${encodeURIComponent(id)}`,
      )
    },
    async listParties(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertPartyDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/parties`,
      )
      return data.data.map(mapParty)
    },
    async createParty(projectId: string, input: Omit<ExpertParty, 'id'>) {
      const { data } = await (await resolveHttp()).post<ExpertPartyDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/parties`,
        partyPayload(input),
      )
      return mapParty(data)
    },
    async updateParty(id: string, input: Partial<Omit<ExpertParty, 'id'>>) {
      const { data } = await (await resolveHttp()).patch<ExpertPartyDto>(
        `/api/expert/parties/${encodeURIComponent(id)}`,
        partyPayload(input),
      )
      return mapParty(data)
    },
    async deleteParty(id: string) {
      await (await resolveHttp()).delete(`/api/expert/parties/${encodeURIComponent(id)}`)
    },
    async listConversations(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertConversationDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/conversations`,
      )
      return data.data.map(mapConversation)
    },
    async createConversation(projectId: string, title: string) {
      const { data } = await (await resolveHttp()).post<ExpertConversationDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/conversations`,
        { title },
      )
      return mapConversation(data)
    },
    async updateConversation(id: string, title: string) {
      const { data } = await (await resolveHttp()).patch<ExpertConversationDto>(
        `/api/expert/conversations/${encodeURIComponent(id)}`,
        { title },
      )
      return mapConversation(data)
    },
    async deleteConversation(id: string) {
      await (await resolveHttp()).delete(`/api/expert/conversations/${encodeURIComponent(id)}`)
    },
    async getConversationContext(projectId: string, conversationId: string) {
      const { data } = await (await resolveHttp()).get<{ active_materials: Array<{ id: string; name: string; mime_type: string }> }>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/conversations/${encodeURIComponent(conversationId)}/context`,
      )
      return data.active_materials
    },
    async updateConversationContext(projectId: string, conversationId: string, ids: string[]) {
      const { data } = await (await resolveHttp()).put<{ active_materials: Array<{ id: string; name: string; mime_type: string }> }>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/conversations/${encodeURIComponent(conversationId)}/context`,
        { active_material_ids: ids },
      )
      return data.active_materials
    },
    async listMessages(conversationId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertMessageDto>>(
        `/api/expert/conversations/${encodeURIComponent(conversationId)}/messages`,
      )
      return data.data.map(mapMessage)
    },
    async saveMessageFeedback(messageId: string, input: ExpertMessageFeedback) {
      const { data } = await (await resolveHttp()).put<NonNullable<ExpertMessageDto['feedback']>>(
        `/api/expert/messages/${encodeURIComponent(messageId)}/feedback`,
        { rating: input.rating, reason_code: input.reasonCode ?? null, comment: input.comment ?? null },
      )
      return { rating: data.rating, reasonCode: data.reason_code, comment: data.comment } satisfies ExpertMessageFeedback
    },
    async deleteMessageFeedback(messageId: string) {
      await (await resolveHttp()).delete(`/api/expert/messages/${encodeURIComponent(messageId)}/feedback`)
    },
    async sendMessage(
      conversationId: string,
      content: string,
      clientMessageId: string,
      materialPublicIds: string[] = [],
      mode: ExpertChatMode = 'auto',
    ) {
      const payload = materialPublicIds.length
        ? { content, mode, material_public_ids: materialPublicIds }
        : { content, mode }
      const { data } = await (await resolveHttp()).post<ExpertChatReplyDto>(
        `/api/expert/conversations/${encodeURIComponent(conversationId)}/messages`,
        payload,
        { headers: { 'X-Expert-Message-Id': clientMessageId } },
      )
      return {
        userMessage: mapMessage(data.user_message),
        assistantMessage: mapMessage(data.assistant_message),
      }
    },
    async streamMessage(
      conversationId: string,
      content: string,
      clientMessageId: string,
      materialPublicIds: string[],
      handlers: ExpertStreamHandlers,
      signal?: AbortSignal,
      assistantId?: string,
      mode: ExpertChatMode = 'auto',
    ) {
      const instance = await resolveHttp()
      const path = assistantId
        ? `/api/expert/conversations/${encodeURIComponent(conversationId)}/messages/${encodeURIComponent(assistantId)}/continue/stream`
        : `/api/expert/conversations/${encodeURIComponent(conversationId)}/messages/stream`
      const csrf = document.cookie.split('; ').find((item) => item.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)
      const response = await fetch(instance.getUri({ url: path }), {
        method: 'POST',
        credentials: 'include',
        signal,
        headers: {
          Accept: 'text/event-stream',
          'Content-Type': 'application/json',
          'X-Expert-Message-Id': clientMessageId,
          ...(csrf ? { 'X-XSRF-TOKEN': decodeURIComponent(csrf) } : {}),
        },
        body: JSON.stringify(assistantId ? {} : materialPublicIds.length ? { content, mode, material_public_ids: materialPublicIds } : { content, mode }),
      })
      if (!response.ok || !response.body) {
        let data: { message?: unknown; code?: unknown; error_code?: unknown; run_id?: unknown; retryable?: unknown; errors?: ExpertValidationErrors } = {}
        try { data = await response.json() as typeof data } catch { /* stable fallback below */ }
        const errorCode = safeStreamDiagnosticValue(data.error_code, /^[a-z][a-z0-9_]{0,99}$/i, 100)
          ?? safeStreamDiagnosticValue(data.code, /^[a-z][a-z0-9_]{0,99}$/i, 100)
        const runId = safeStreamDiagnosticValue(data.run_id, /^[a-z0-9_-]{1,100}$/i, 100)
        throw new ExpertStreamApiError({
          status: response.status,
          code: errorCode,
          message: typeof data.message === 'string' && !isTechnicalMessage(data.message) ? data.message : 'Не удалось начать потоковый ответ.',
          validationErrors: data.errors ?? {},
          ...(runId && errorCode
            ? { diagnostic: { runId, errorCode, retryable: data.retryable === true } }
            : {}),
        })
      }
      let runId = ''
      let terminalReceived = false
      for await (const event of parseExpertSseStream(response.body)) {
        if (terminalReceived) continue
        const payload = event.data
        if (event.event === 'run' && typeof payload.run_id === 'string' && isMessageDto(payload.user_message)) {
          runId = payload.run_id
          handlers.onRun(runId, mapMessage(payload.user_message))
        } else if (event.event === 'delta' && runId && typeof payload.seq === 'number' && typeof payload.text === 'string') {
          handlers.onDelta(runId, payload.seq, payload.text)
        } else if (event.event === 'activity' && runId) {
          const activity = mapStreamActivity(payload)
          if (activity && activity.runId === runId) handlers.onActivity?.(activity)
        } else if (event.event === 'reasoning_summary' && runId) {
          const summary = mapReasoningSummary(payload)
          if (summary && summary.runId === runId) handlers.onReasoningSummary?.(summary)
        } else if (event.event === 'done') {
          terminalReceived = true
          handlers.onDone(isMessageDto(payload.assistant_message) ? mapMessage(payload.assistant_message) : undefined)
          break
        } else if (event.event === 'cancelled') {
          terminalReceived = true
          handlers.onCancelled(isMessageDto(payload.assistant_message) ? mapMessage(payload.assistant_message) : undefined)
          break
        } else if (event.event === 'error') {
          terminalReceived = true
          handlers.onError(mapStreamError(payload), isMessageDto(payload.assistant_message) ? mapMessage(payload.assistant_message) : undefined)
          break
        }
      }
      if (!terminalReceived) throw new ExpertStreamApiError({ code: 'stream_eof_without_terminal', message: 'Ответ AI оборвался до завершения.', validationErrors: {} })
    },
    async cancelStream(conversationId: string, runId: string) {
      await (await resolveHttp()).post(`/api/expert/conversations/${encodeURIComponent(conversationId)}/runs/${encodeURIComponent(runId)}/cancel`)
    },
    async listVolumes(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertVolumeDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/volumes`,
      )
      return data.data.map(mapVolume)
    },
    async createVolume(projectId: string, input: ExpertVolumeInput) {
      const { data } = await (await resolveHttp()).post<ExpertVolumeDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/volumes`,
        { number: input.number, title: input.title, sheet_from: input.sheetFrom ?? null, sheet_to: input.sheetTo ?? null },
      )
      return mapVolume(data)
    },
    async updateVolume(projectId: string, id: string, input: ExpertVolumeInput) {
      const { data } = await (await resolveHttp()).patch<ExpertVolumeDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/volumes/${encodeURIComponent(id)}`,
        { number: input.number, title: input.title, sheet_from: input.sheetFrom ?? null, sheet_to: input.sheetTo ?? null },
      )
      return mapVolume(data)
    },
    async deleteVolume(projectId: string, id: string) {
      await (await resolveHttp()).delete(`/api/expert/projects/${encodeURIComponent(projectId)}/volumes/${encodeURIComponent(id)}`)
    },
    async listVolumeInventory(projectId: string, volumeId: string, page: number, perPage: number) {
      const { data } = await (await resolveHttp()).get<{
        data: ExpertVolumeInventoryDto[]
        meta: { total: number; last_page: number }
      }>(volumeInventoryPath(projectId, volumeId), { params: { page, per_page: perPage } })
      return { entries: data.data.map(mapInventoryEntry), total: data.meta.total, lastPage: data.meta.last_page }
    },
    async saveVolumeInventoryEntry(projectId: string, volumeId: string, input: ExpertVolumeInventoryInput, id?: string) {
      const path = volumeInventoryPath(projectId, volumeId)
      const payload = {
        material_id: input.materialId,
        first_page: input.firstPage,
        last_page: input.lastPage,
        title: input.title.trim(),
        document_type: input.documentType.trim(),
        document_date: input.documentDate || null,
        document_number: input.documentNumber?.trim() || null,
        author: input.author?.trim() || null,
      }
      const http = await resolveHttp()
      if (id) await http.put(`${path}/${encodeURIComponent(id)}`, payload)
      else await http.post(path, payload)
    },
    async deleteVolumeInventoryEntry(projectId: string, volumeId: string, id: string) {
      await (await resolveHttp()).delete(`${volumeInventoryPath(projectId, volumeId)}/${encodeURIComponent(id)}`)
    },
    async listMaterials(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertMaterialDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/materials`,
      )
      return data.data.map(mapMaterial)
    },
    async getMaterialSelectionLimits(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertMaterialSelectionLimitsDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/material-selection-limits`,
      )
      return {
        maxMaterials: Math.max(0, Number(data.max_materials_per_message) || 0),
        maxImages: Math.max(1, Number(data.max_images_per_message) || 1),
      }
    },
    async uploadMaterial(projectId: string, file: File, options: ExpertUploadOptions = {}) {
      const form = new FormData()
      form.append('file', file)
      if (options.allowDuplicate) form.append('allow_duplicate', '1')
      let data: ExpertMaterialDto
      try {
        const response = await (await resolveHttp()).post<ExpertMaterialDto>(
          `/api/expert/projects/${encodeURIComponent(projectId)}/materials`,
          form,
          {
            headers: { 'Content-Type': 'multipart/form-data' },
            onUploadProgress: (event: AxiosProgressEvent) => options.onProgress?.(toProgress(event)),
          },
        )
        data = response.data
      } catch (error) {
        if (axios.isAxiosError(error)) {
          const payload = error.response?.data as { code?: string; duplicates?: ExpertMaterialDuplicate[] } | undefined
          if (error.response?.status === 409 && payload?.code === 'EXPERT_MATERIAL_DUPLICATE' && Array.isArray(payload.duplicates)) {
            throw new ExpertMaterialDuplicateError(payload.duplicates)
          }
        }
        throw error
      }
      notifyStorageUsageChanged()
      return mapMaterial(data)
    },
    async downloadMaterial(id: string, options: ExpertDownloadOptions = {}) {
      const response = await (await resolveHttp()).get<Blob>(
        `/api/expert/materials/${encodeURIComponent(id)}/download`,
        {
          responseType: 'blob',
          onDownloadProgress: (event: AxiosProgressEvent) => options.onProgress?.(toOptionalProgress(event)),
        },
      )
      return response.data
    },
    async getMaterialImageContent(id: string) {
      const response = await (await resolveHttp()).get<Blob>(
        `/api/expert/materials/${encodeURIComponent(id)}/content`,
        { responseType: 'blob' },
      )
      return response.data
    },
    async getMaterialThumbnail(id: string) {
      const response = await (await resolveHttp()).get<Blob>(
        `/api/expert/materials/${encodeURIComponent(id)}/thumbnail`,
        { responseType: 'blob' },
      )
      return response.data
    },
    async getMaterialPages(id: string): Promise<ExpertMaterialPages> {
      const { data } = await (await resolveHttp()).get<ExpertMaterialPagesDto>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages`,
      )
      return {
        materialStatus: data.material_status,
        pageCount: data.page_count,
        processingSummary: data.processing_summary ? {
          status: data.processing_summary.status,
          pageCount: data.processing_summary.page_count,
          textExtractedPages: data.processing_summary.text_extracted_pages,
          ocrExtractedPages: data.processing_summary.ocr_extracted_pages,
          needsOcrPages: data.processing_summary.needs_ocr_pages,
          failedPages: data.processing_summary.failed_pages,
          renderedPages: data.processing_summary.rendered_pages,
          renderFailedPages: data.processing_summary.render_failed_pages,
          errorCode: data.processing_summary.error_code,
          updatedAt: data.processing_summary.updated_at,
        } : null,
        pages: data.pages.map((page) => ({
          pageNumber: page.page_number,
          status: page.status as ExpertMaterialPages['pages'][number]['status'],
          textCharCount: page.text_char_count,
          errorCode: page.error_code,
          renderStatus: page.render_status as ExpertMaterialPages['pages'][number]['renderStatus'],
          renderErrorCode: page.render_error_code,
          thumbnailAvailable: page.thumbnail_available,
          reviewStatus: page.review_status,
        })),
      }
    },
    async resolveSheetReference(projectId: string, target: ExpertSheetTarget): Promise<ExpertSheetReference> {
      const params = 'reference' in target ? target : {
        material_id: target.materialId, page: target.page, last_page: target.lastPage, citation: target.citation,
      }
      const { data } = await (await resolveHttp()).get<{
        label: string; numbering_changed: boolean; pages: (ExpertSheetLocationDto & { label: string; rendered: boolean })[]
      }>(`/api/expert/projects/${encodeURIComponent(projectId)}/sheet-reference`, { params })
      return {
        label: data.label,
        numberingChanged: data.numbering_changed,
        pages: data.pages.map((row) => ({ ...mapSheetLocation(row), label: row.label, rendered: row.rendered })),
      }
    },
    async getMaterialSheets(id: string) {
      const { data } = await (await resolveHttp()).get<ExpertMaterialSheetsDto>(
        `/api/expert/materials/${encodeURIComponent(id)}/sheets`,
      )
      return mapMaterialSheets(data)
    },
    async saveMaterialSheets(id: string, volumeId: string, revision: string, change: ExpertMaterialSheetChange) {
      const target = change.action === 'fill_range'
        ? { from_page: change.fromPage, to_page: change.toPage, start_sheet: change.startSheet, overwrite: change.overwrite }
        : {
            page_number: change.pageNumber,
            ...(change.action === 'set' ? { side: change.side, sheet_number: change.sheetNumber } : {}),
            ...(change.action === 'accept_recognized' ? { recognition_id: change.recognitionId } : {}),
          }
      const { data } = await (await resolveHttp()).patch<ExpertMaterialSheetsDto>(
        `/api/expert/materials/${encodeURIComponent(id)}/sheets`,
        { action: change.action, volume_id: volumeId, revision, ...target },
      )
      return mapMaterialSheets(data)
    },
    async getMaterialSheetRecognition(id: string) {
      const { data } = await (await resolveHttp()).get<{ result: ExpertSheetRecognitionDto | null }>(
        `/api/expert/materials/${encodeURIComponent(id)}/sheets/recognition`,
      )
      return mapSheetRecognition(data.result)
    },
    async startMaterialSheetRecognition(id: string, volumeId: string) {
      const { data } = await (await resolveHttp()).post<{ result: ExpertSheetRecognitionDto }>(
        `/api/expert/materials/${encodeURIComponent(id)}/sheets/recognition`,
        { volume_id: volumeId },
      )
      return mapSheetRecognition(data.result)
    },
    async getMaterialPageReview(id: string, pageNumber: number) {
      const { data } = await (await resolveHttp()).get<ExpertMaterialPageReview>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/review`,
      )
      return data
    },
    async saveMaterialPageReview(id: string, pageNumber: number, payload: { action: ExpertMaterialPageReviewAction; revision: number; text?: string }) {
      const { data } = await (await resolveHttp()).patch<ExpertMaterialPageReview>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/review`, payload,
      )
      return data
    },
    async getMaterialPageAlternateOcr(id: string, pageNumber: number) {
      const { data } = await (await resolveHttp()).get<{ result: ExpertMaterialAlternateOcr | null }>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/review/ocr`,
      )
      return data.result
    },
    async startMaterialPageAlternateOcr(id: string, pageNumber: number) {
      const { data } = await (await resolveHttp()).post<{ result: ExpertMaterialAlternateOcr }>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/review/ocr`,
      )
      return data.result
    },
    async getMaterialPageThumbnail(id: string, pageNumber: number) {
      const response = await (await resolveHttp()).get<Blob>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/thumbnail`,
        { responseType: 'blob' },
      )
      return response.data
    },
    async getMaterialPageImage(id: string, pageNumber: number) {
      const response = await (await resolveHttp()).get<Blob>(
        `/api/expert/materials/${encodeURIComponent(id)}/pages/${pageNumber}/image`,
        { responseType: 'blob' },
      )
      return response.data
    },
    async deleteMaterial(id: string) {
      await (await resolveHttp()).delete(`/api/expert/materials/${encodeURIComponent(id)}`)
      notifyStorageUsageChanged()
    },
    async updateMaterialReceipt(id: string, input: ExpertMaterialReceiptInput) {
      const { data } = await (await resolveHttp()).patch<ExpertMaterialDto>(
        `/api/expert/materials/${encodeURIComponent(id)}/receipt`,
        {
          source: input.source,
          received_at: input.receivedAt,
          received_via: input.receivedVia,
          cover_material_public_id: input.coverMaterialId,
        },
      )
      return mapMaterial(data)
    },
    async updateMaterialVolume(id: string, volumeId: string | null) {
      const { data } = await (await resolveHttp()).patch<ExpertMaterialDto>(
        `/api/expert/materials/${encodeURIComponent(id)}/volume`,
        { volume_public_id: volumeId },
      )
      return mapMaterial(data)
    },
    async listFindings(projectId: string) {
      const { data } = await (await resolveHttp()).get<ExpertCollection<ExpertFindingDto>>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/findings`,
      )
      return data.data.map(mapFinding)
    },
    async createFinding(projectId: string, input: ExpertFindingInput) {
      const { data } = await (await resolveHttp()).post<ExpertFindingDto>(
        `/api/expert/projects/${encodeURIComponent(projectId)}/findings`,
        input,
      )
      return mapFinding(data)
    },
    async updateFinding(id: string, input: Partial<ExpertFindingInput>) {
      const { data } = await (await resolveHttp()).patch<ExpertFindingDto>(
        `/api/expert/findings/${encodeURIComponent(id)}`,
        input,
      )
      return mapFinding(data)
    },
    async deleteFinding(id: string) {
      await (await resolveHttp()).delete(`/api/expert/findings/${encodeURIComponent(id)}`)
    },
  }
}

export const expertApi = createExpertApi()

function toProgress(event: AxiosProgressEvent): number {
  return event.total && event.total > 0
    ? Math.min(100, Math.round((event.loaded / event.total) * 100))
    : 0
}

function toOptionalProgress(event: AxiosProgressEvent): number | null {
  return event.total && event.total > 0 ? toProgress(event) : null
}
