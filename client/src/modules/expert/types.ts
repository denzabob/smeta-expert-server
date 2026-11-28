export type ExpertDomainProfile = 'commodity' | 'construction' | 'other'

export type ExpertProjectStatus = 'В работе' | 'Черновик' | 'На проверке' | 'Завершено'

export interface ExpertSource {
  id: string
  label: string
  detail?: string
  icon?: string
}

export interface ExpertMessage {
  id: string
  role: 'user' | 'assistant'
  text: string
  createdAt: string
  metadata?: Record<string, unknown>
  feedback?: ExpertMessageFeedback | null
  generationStatus?: 'completed' | 'stopped' | 'interrupted'
  deliveryState?: ExpertMessageDeliveryState
  deliveryError?: string
  diagnostic?: ExpertRunDiagnostic
  clientMessageId?: string
  runtimeMaterialContext?: ExpertMessageMaterialContext[]
  attachments?: ExpertMessageAttachment[]
  sources?: ExpertSource[]
}

export interface ExpertMessageFeedback {
  rating: 'positive' | 'negative'
  reasonCode?: string | null
  comment?: string | null
}

export interface ExpertRunDiagnostic {
  runId: string
  errorCode: string
  retryable: boolean
  lastActivityCode?: string
}

export type ExpertMessageDeliveryState = 'sending' | 'sent' | 'error'

export interface ExpertMessageMaterialContext {
  id: string
  name: string
  kind: ExpertMaterialKind
  format: string
  icon: string
}

export interface ExpertMessageAttachment {
  id: string
  name: string
  mimeType: string
  sizeBytes: number
  kind: ExpertMaterialKind
  available: boolean
  icon: string
}

export interface ExpertConversation {
  id: string
  title: string
  messages: ExpertMessage[]
  messagesCount?: number
  lastMessageAt?: string
  createdAt?: string
  updatedAt?: string
}

export type ExpertMaterialKind = 'document' | 'image' | 'spreadsheet' | 'video' | 'other'
export type ExpertMaterialStatus = 'Загружен' | 'Обработан' | 'Обрабатывается' | 'Требует внимания' | 'Ошибка'
export type ExpertMaterialPageStatus = 'processing' | 'text_extracted' | 'ocr_extracted' | 'needs_ocr' | 'failed'
export type ExpertMaterialPageReviewStatus = 'corrected' | 'uninformative'
export type ExpertMaterialPageReviewAction = 'correct' | 'mark_uninformative' | 'reopen'
export type ExpertMaterialAlternateOcr = { status: 'idle' | 'queued' | 'running' | 'ready' | 'failed'; text?: string }

export interface ExpertMaterialPageReview {
  status: ExpertMaterialPageReviewStatus | null
  revision: number
  text: string
}
export type ExpertMaterialRenderStatus = 'pending' | 'processing' | 'rendered' | 'failed'
export type ExpertMaterialSource = 'court' | 'party' | 'customer' | 'expert'
export type ExpertMaterialReceivedVia = 'paper' | 'electronic' | 'court_review'

export interface ExpertProjectMaterial {
  id: string
  name: string
  kind: ExpertMaterialKind
  format: string
  meta: string
  size: string
  pages?: number
  category: string
  status: ExpertMaterialStatus
  useInAi: boolean
  icon: string
  mimeType?: string
  sizeBytes?: number
  createdAt?: string
  updatedAt?: string
  source?: ExpertMaterialSource
  receivedAt?: string
  receivedVia?: ExpertMaterialReceivedVia
  coverMaterialId?: string
  volumeId?: string
}

export interface ExpertMaterialPage {
  pageNumber: number
  status: ExpertMaterialPageStatus
  textCharCount: number
  errorCode?: string | null
  renderStatus: ExpertMaterialRenderStatus
  renderErrorCode?: string | null
  thumbnailAvailable: boolean
  reviewStatus?: ExpertMaterialPageReviewStatus | null
}

export interface ExpertMaterialPageProcessingSummary {
  status: string
  pageCount: number
  textExtractedPages?: number
  ocrExtractedPages?: number
  needsOcrPages?: number
  failedPages?: number
  renderedPages?: number
  renderFailedPages?: number
  errorCode?: string
  updatedAt?: string
}

export interface ExpertMaterialPages {
  materialStatus: string
  pageCount: number
  processingSummary?: ExpertMaterialPageProcessingSummary | null
  pages: ExpertMaterialPage[]
}

export type ExpertMaterialSheetSide = 'front' | 'back' | 'unnumbered'
export type ExpertMaterialSheetSource = 'manual' | 'range' | 'recognized'

export interface ExpertMaterialSheet {
  pageNumber: number
  sheetNumber: number | null
  side: ExpertMaterialSheetSide | null
  source: ExpertMaterialSheetSource | null
  thumbnailAvailable: boolean
}

export interface ExpertMaterialSheets {
  volume: ExpertVolume | null
  revision: string | null
  pages: ExpertMaterialSheet[]
  integrity?: ExpertVolumeSheetIntegrity
}

export interface ExpertSheetLocation {
  materialId: string
  materialName: string
  pageNumber: number
}

export interface ExpertVolumeSheetIntegrity {
  missingRanges: { from: number; to: number }[]
  duplicates: { sheetNumber: number; side: 'front' | 'back'; pages: ExpertSheetLocation[] }[]
  outOfRange: { sheetNumber: number; side: 'front' | 'back'; page: ExpertSheetLocation }[]
  unassignedPages: number
}

export interface ExpertSheetRecognition {
  id: string
  status: 'queued' | 'running' | 'completed' | 'failed'
  total: number
  processed: number
  skipped: number
  errors: number
  proposals: { pageNumber: number; sheetNumber: number; side: 'front' | 'back' }[]
}

export interface ExpertSheetReference {
  label: string
  numberingChanged: boolean
  pages: (ExpertSheetLocation & { label: string; rendered: boolean })[]
}

export type ExpertMaterialSheetChange =
  | { action: 'set'; pageNumber: number; side: ExpertMaterialSheetSide; sheetNumber: number | null }
  | { action: 'clear'; pageNumber: number }
  | { action: 'fill_range'; fromPage: number; toPage: number; startSheet: number; overwrite: boolean }
  | { action: 'accept_recognized'; pageNumber: number; recognitionId: string }

export interface ExpertVolume {
  id: string
  number: number
  title: string
  sheetFrom?: number
  sheetTo?: number
  materialsCount?: number
}

export interface ExpertVolumeInventoryInput {
  materialId: string | null
  firstPage: number | null
  lastPage: number | null
  title: string
  documentType: string
  documentDate: string | null
  documentNumber: string | null
  author: string | null
}

export interface ExpertVolumeInventoryEntry extends ExpertVolumeInventoryInput {
  id: string
  sourceName: string
  firstPage: number
  lastPage: number
}

export interface ExpertResearchObject {
  id: string
  name: string
  type?: string
  description?: string
  sortOrder?: number
  address?: string
  cadastralNumbers?: string[]
  characteristics?: string
  planMaterialId?: string
  planReference?: string
}

export interface ExpertResearchObjectInput {
  name: string
  type?: string | null
  description?: string | null
  address?: string | null
  cadastralNumbers?: string[] | null
  characteristics?: string | null
  planMaterialId?: string | null
  planReference?: string | null
}

export type ExpertPartyRole = 'plaintiff' | 'defendant' | 'third_party' | 'representative' | 'customer'

export interface ExpertPartyContacts {
  phone?: string
  email?: string
  address?: string
}

export interface ExpertParty {
  id: string
  role: ExpertPartyRole
  name: string
  innOgrn?: string
  contacts: ExpertPartyContacts
}

export type ExpertPaymentStatus = 'unpaid' | 'partial' | 'paid'

export interface ExpertPaymentDetails {
  cost?: number
  depositAmount?: number
  paymentStatus?: ExpertPaymentStatus
  invoiceMaterialId?: string
}

export type ExpertQuestionOrigin = 'ruling' | 'additional' | 'court_session' | 'expert_initiative'
export type ExpertQuestionStatus = 'not_started' | 'in_progress' | 'conclusion_formulated' | 'conclusion_confirmed' | 'impossible_to_answer'

export interface ExpertQuestion {
  id: string
  number: number
  textVerbatim: string
  textWorking?: string
  sourceMaterialId?: string
  sourcePageNumber?: number
  sourceCaseSheet?: { volume: number; number: number; side: 'front' | 'back' }
  origin?: ExpertQuestionOrigin
  status: ExpertQuestionStatus
  impossibleReason?: string
  researchObjectIds: string[]
  findingIds: string[]
}

export type ExpertProjectMode = 'demo' | 'real'
export type ExpertChatMode = 'fast' | 'auto' | 'deep'
export interface ExpertProjectCounts { researchObjects: number; conversations: number; materials: number; findings: number }

export type ExpertFindingType =
  | 'fact'
  | 'measurement'
  | 'defect'
  | 'damage'
  | 'non_compliance'
  | 'observation'
  | 'calculation'
  | 'conclusion'

export type ExpertFindingStatus = 'Предложено AI' | 'Подтверждено экспертом' | 'Отклонено экспертом'

export interface ExpertFinding {
  id: string
  number: number
  title: string
  type: ExpertFindingType
  typeLabel: string
  object: string
  researchObjectId?: string
  description: string
  factualData?: string
  measurement?: string
  value?: string
  unit?: string
  cause?: string
  normativeComparison?: string
  recommendation?: string
  calculation?: string
  sources: ExpertSource[]
  materialIds?: string[]
  normativeReferenceIds?: string[]
  images?: string[]
  status: ExpertFindingStatus
}

export type ExpertNormativeStatus = 'Действующий' | 'Требует проверки'

export interface ExpertNormative {
  id: string
  code: string
  title: string
  applicability: string
  connected: boolean
  recommended?: boolean
  recommendationReason?: string
  status?: ExpertNormativeStatus
}

export type ExpertReportEntityType =
  | 'finding'
  | 'measurement'
  | 'research_object'
  | 'normative'
  | 'material'
  | 'conclusion'

export interface ExpertReportEntityReference {
  entityType: ExpertReportEntityType
  entityId: string
}

export interface ExpertReportSection {
  id: string
  number: number
  title: string
  content: string
  entityReferences?: ExpertReportEntityReference[]
}

export interface ExpertReportRevision {
  id: string
  label: string
  createdAt: string
  current?: boolean
  description?: string
}

interface ExpertContractDetails {
  contractNumber?: string
  contractDate?: string
  contractSubject?: string
}

export interface ExpertProject extends ExpertContractDetails, ExpertPaymentDetails {
  caseDetails?: import('./caseDetails').ExpertCaseDetails
  questionRecords?: ExpertQuestion[]
  receivedAt?: string
  deadlineAt?: string
  issuedAt?: string
  deadlineHistory?: ExpertDeadlineHistory[]
  id: string
  title: string
  profile: ExpertDomainProfile
  direction: string
  workType: string
  customer: string
  object: string
  address: string
  researchDate: string
  updatedAt: string
  status: ExpertProjectStatus
  questions: string[]
  conversations: ExpertConversation[]
  materials: ExpertProjectMaterial[]
  researchObjects: ExpertResearchObject[]
  parties?: ExpertParty[]
  findings: ExpertFinding[]
  normatives: ExpertNormative[]
  reportSections: ExpertReportSection[]
  revisions: ExpertReportRevision[]
  quickActions: string[]
  counts?: ExpertProjectCounts
}

export interface ExpertProjectDraft extends ExpertContractDetails {
  caseDetails?: import('./caseDetails').ExpertCaseDetails
  title: string
  direction: string
  workType: string
  customer: string
  object: string
  address: string
  researchDate: string
  questions: string[]
}

export interface ExpertDeadlineHistory {
  id: string
  oldDeadline?: string
  newDeadline: string
  basisMaterialId?: string
  createdAt?: string
}
