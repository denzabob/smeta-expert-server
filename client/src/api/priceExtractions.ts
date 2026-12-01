// AI-распознавание цен: черновики, проверка строк и подтверждение в импорт.
import api from '@/api/axios'
import { previewPriceImport } from '@/api/priceImports'

export type ExtractionStatus = 'queued' | 'processing' | 'completed' | 'partial' | 'failed'
export type PartStatus = 'pending' | 'processing' | 'done' | 'empty' | 'failed'
export type Verification = 'confirmed' | 'mismatch' | 'not_found' | 'unverifiable'
export type RowDecision = 'pending' | 'accepted' | 'rejected'
/** Откуда читаются цены: таблица, скриншоты или веб-страница, снятая сервером. */
export type SourceKind = 'table' | 'images' | 'url'

/** Веб-страница как источник. */
export interface ExtractionPage {
  source_url: string
  final_url: string | null
  title: string | null
  captured_at: string | null
  /** Часть страницы не попала в снимки и не распознавалась. */
  truncated: boolean
}

export interface ExtractionSource {
  id: number
  position: number
  name: string
  mime_type: string
  size: number
  url: string
}

export interface ExtractionPart {
  position: number
  source_id: number
  status: PartStatus
  error_code: string | null
  error_message: string | null
  first_line: number | null
  last_line: number | null
  rows_count: number
  skipped_rows: number
}

export interface ExtractionRowValues {
  name: string
  price: number
  unit: string | null
}

export interface ExtractionRow extends ExtractionRowValues {
  id: number
  part: number
  source_id: number
  /** Цена символ в символ, как в источнике. */
  price_text: string
  note: string | null
  source_line: number | null
  source_excerpt: string | null
  verification: Verification
  decision: RowDecision
  /** То, что попадёт в импорт: распознанное с исправлениями пользователя. */
  final: ExtractionRowValues
  needs_confirmation: boolean
  confirmed_unverified: boolean
  correction_note: string | null
  price_import_item_id: number | null
}

export interface Extraction {
  id: number
  status: ExtractionStatus
  source_kind: SourceKind
  sheet_name: string | null
  page: ExtractionPage | null
  /** Причина отказа до обращения к модели (например, страницу не удалось открыть). */
  error_code: string | null
  error_message: string | null
  created_at: string | null
  finished_at: string | null
  price_import_id: number | null
  confirmed_at: string | null
  progress: { total: number; done: number; failed: number }
  tokens: { charged: number }
  sources: ExtractionSource[]
  parts: ExtractionPart[]
  rows: ExtractionRow[]
}

export interface ExtractionSummary {
  id: number
  status: ExtractionStatus
  source_kind: SourceKind
  files: string[]
  rows_count: number
  accepted_count: number
  price_import_id: number | null
  created_at: string | null
}

export interface AiTokenBalance {
  unlimited: boolean
  limit: number | null
  used: number
  reserved: number
  available: number | null
  period_start: string
  period_end: string
}

export interface RowChange {
  id: number
  decision: RowDecision
  name?: string
  price?: number
  unit?: string
  confirm_unverified?: boolean
}

export interface ConfirmPayload {
  organization_name: string
  price_date: string | null
  source_url: string | null
  visibility: 'shared' | 'private'
  default_unit: string | null
}

export async function getAiTokenBalance(): Promise<AiTokenBalance> {
  const { data } = await api.get('/api/ai-tokens/balance')
  return data as AiTokenBalance
}

/** Названия листов таблицы (тот же предпросмотр, что и у обычного импорта; ничего не сохраняет). */
export async function listSheetNames(file: File): Promise<string[]> {
  const form = new FormData()
  form.append('file', file)
  const data = await previewPriceImport(form)
  return Array.isArray(data?.sheets) ? data.sheets : []
}

export async function listExtractions(): Promise<ExtractionSummary[]> {
  const { data } = await api.get('/api/price-extractions')
  return Array.isArray(data?.extractions) ? data.extractions : []
}

export async function getExtraction(id: number): Promise<Extraction> {
  const { data } = await api.get(`/api/price-extractions/${id}`)
  return data.extraction as Extraction
}

export async function createExtraction(files: File[], sheetIndex = 0): Promise<Extraction> {
  const form = new FormData()
  files.forEach((file) => form.append('files[]', file))
  form.append('sheet_index', String(sheetIndex))

  // Без этого заголовка axios превратит форму в JSON и файлы не дойдут.
  const { data } = await api.post('/api/price-extractions', form, {
    headers: { 'Content-Type': undefined },
    timeout: 120000,
  })
  return data.extraction as Extraction
}

/** Сервер сам снимет страницу в очереди; состояние читается как у файлов. */
export async function createExtractionFromUrl(url: string): Promise<Extraction> {
  const { data } = await api.post('/api/price-extractions', { url })
  return data.extraction as Extraction
}

export async function decideExtractionRows(id: number, rows: RowChange[]): Promise<Extraction> {
  const { data } = await api.patch(`/api/price-extractions/${id}/rows`, { rows })
  return data.extraction as Extraction
}

export async function confirmExtraction(
  id: number,
  payload: ConfirmPayload,
): Promise<{ import: { id: number; items_count: number }; extraction: Extraction }> {
  const { data } = await api.post(`/api/price-extractions/${id}/confirm`, payload)
  return data
}

export async function deleteExtraction(id: number): Promise<void> {
  await api.delete(`/api/price-extractions/${id}`)
}

/** Файл источника; открыт только владельцу, поэтому загружается через API, а не по ссылке. */
export async function loadExtractionSource(url: string): Promise<Blob> {
  const { data } = await api.get(url, { responseType: 'blob', timeout: 60000 })
  return data as Blob
}
