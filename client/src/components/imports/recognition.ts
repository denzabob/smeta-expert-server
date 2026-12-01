// Правила экрана распознавания цен: что можно принять разом, что отправить на сервер
// и какими словами это показать. Без обращений к API и без разметки.
import type {
  AiTokenBalance,
  ExtractionRow,
  ExtractionStatus,
  RowChange,
  RowDecision,
  SourceKind,
  Verification,
} from '@/api/priceExtractions'
import { formatNumber } from '@/utils/numberFormat'

export const TABLE_EXTENSIONS = ['xlsx', 'xls', 'ods', 'csv', 'txt']
export const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp']
export const MAX_IMAGES = 5
export const MAX_FILE_BYTES = 10 * 1024 * 1024

/** Значения строки в полях ввода. */
export interface RowDraft {
  name: string
  price: number | null
  unit: string
}

export function extensionOf(fileName: string): string {
  const dot = fileName.lastIndexOf('.')
  return dot < 0 ? '' : fileName.slice(dot + 1).toLowerCase()
}

/** Почему этот набор файлов нельзя отправить; null — можно. Сервер проверяет то же сам. */
export function filesProblem(files: Array<{ name: string; size: number }>): string | null {
  if (files.length === 0) return 'Выберите файл прайса или скриншоты.'
  if (files.some((file) => file.size > MAX_FILE_BYTES)) return 'Файл не должен превышать 10 МБ.'

  const extensions = files.map((file) => extensionOf(file.name))
  if (extensions.every((ext) => IMAGE_EXTENSIONS.includes(ext))) {
    return files.length > MAX_IMAGES ? `Можно загрузить не более ${MAX_IMAGES} скриншотов за раз.` : null
  }
  if (files.length === 1 && TABLE_EXTENSIONS.includes(extensions[0]!)) return null

  return 'Загрузите один файл таблицы (Excel, ODS, CSV) или скриншоты (PNG, JPG, WebP).'
}

const PASTED_EXTENSIONS: Record<string, string> = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/webp': 'webp' }

/**
 * Добавляет изображения из буфера обмена к уже выбранным скриншотам.
 * При отказе выбор остаётся прежним (возвращается тот же массив), а problem объясняет причину.
 */
export function withPasted(selected: File[], pasted: Blob[]): { files: File[]; problem: string | null } {
  const refuse = (problem: string) => ({ files: selected, problem })
  if (selected.some((file) => !IMAGE_EXTENSIONS.includes(extensionOf(file.name)))) {
    return refuse('Сейчас выбрана таблица. Уберите её, чтобы добавить скриншот.')
  }

  const images: File[] = []
  for (const blob of pasted) {
    const extension = PASTED_EXTENSIONS[blob.type]
    if (!extension) continue
    // Снимок экрана браузер называет «image.png» — такие имена заменяются различимыми.
    // Имя короткое: поле выбора файлов обрезает середину длинных имён.
    const own = blob instanceof File && !/^image\.\w+$/i.test(blob.name) && IMAGE_EXTENSIONS.includes(extensionOf(blob.name))
    const name = own ? blob.name : `Из буфера ${selected.length + images.length + 1}.${extension}`
    images.push(new File([blob], name, { type: blob.type }))
  }
  if (images.length === 0) return refuse('Из буфера можно вставить только изображение PNG, JPG или WebP.')

  const files = [...selected, ...images]
  const problem = filesProblem(files)
  return problem ? refuse(problem) : { files, problem: null }
}

/** «2026-12-01 10:05:00» с сервера → «01.12.2026 10:05», без пересчёта часовых поясов. */
export function formatDateTime(value: string): string {
  const parts = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/.exec(value)
  return parts ? `${parts[3]}.${parts[2]}.${parts[1]} ${parts[4]}` : value
}

/** Почему ссылку нельзя отправить; null — можно. Сервер проверяет адрес сам и строже. */
export function pageUrlProblem(url: string): string | null {
  return /^(https?:\/\/)?[^\s/:]+\.[^\s/]+(\/\S*)?$/i.test(url.trim())
    ? null
    : 'Введите ссылку на страницу, например https://site.ru/price'
}

export function isRunning(status: ExtractionStatus): boolean {
  return status === 'queued' || status === 'processing'
}

export function statusLabel(status: ExtractionStatus): string {
  return {
    queued: 'В очереди',
    processing: 'Распознаётся',
    completed: 'Распознано',
    partial: 'Распознано частично',
    failed: 'Не распознано',
  }[status]
}

export function statusColor(status: ExtractionStatus): string {
  return { queued: 'info', processing: 'info', completed: 'success', partial: 'warning', failed: 'error' }[status]
}

export function verificationLabel(verification: Verification, kind: SourceKind = 'table'): string {
  if (kind === 'url' && verification === 'confirmed') return 'Совпадает с текстом страницы'
  if (kind === 'url' && verification === 'not_found') return 'Цены нет на странице'
  return {
    confirmed: 'Совпадает с файлом',
    mismatch: 'Сверьте строку',
    not_found: 'Цены нет в файле',
    unverifiable: 'Сверьте со снимком',
  }[verification]
}

export function verificationColor(verification: Verification): string {
  return { confirmed: 'success', mismatch: 'warning', not_found: 'error', unverifiable: 'info' }[verification]
}

export function draftOf(row: ExtractionRow): RowDraft {
  return { name: row.final.name, price: row.final.price, unit: row.final.unit ?? '' }
}

/** Поля отличаются от того, что сейчас сохранено на сервере. */
export function isDraftChanged(row: ExtractionRow, draft: RowDraft): boolean {
  const saved = draftOf(row)
  return draft.name.trim() !== saved.name
    || draft.price !== saved.price
    || draft.unit.trim() !== saved.unit
}

export function draftProblem(draft: RowDraft): string | null {
  if (!draft.name.trim()) return 'Укажите название.'
  if (draft.price === null || draft.price <= 0) return 'Укажите цену больше нуля.'
  return null
}

/**
 * Нужно ли подтверждение «сверено с файлом»: цена из таблицы не прошла проверку,
 * и пользователь её не менял (исправленная цена помечается как исправленная).
 */
export function needsVouching(row: ExtractionRow, draft: RowDraft): boolean {
  const unverified = row.verification === 'mismatch' || row.verification === 'not_found'
  return unverified && draft.price === row.price && !row.confirmed_unverified
}

export function changeFor(row: ExtractionRow, draft: RowDraft, decision: RowDecision, vouched = false): RowChange {
  const change: RowChange = { id: row.id, decision }
  if (draft.name.trim()) change.name = draft.name.trim()
  if (draft.price !== null && draft.price > 0) change.price = draft.price
  if (draft.unit.trim()) change.unit = draft.unit.trim()
  if (vouched) change.confirm_unverified = true
  return change
}

/** Строки, которые можно принять все разом: ещё без решения и без замечаний проверки. */
export function bulkAcceptable(rows: ExtractionRow[]): ExtractionRow[] {
  return rows.filter((row) => row.decision === 'pending' && !row.needs_confirmation)
}

export function countDecisions(rows: ExtractionRow[]): Record<RowDecision, number> {
  const counts: Record<RowDecision, number> = { pending: 0, accepted: 0, rejected: 0 }
  rows.forEach((row) => { counts[row.decision] += 1 })
  return counts
}

export function formatTokens(value: number): string {
  return formatNumber(value, { maxFraction: 0 })
}

export function balanceText(balance: AiTokenBalance): string {
  if (balance.unlimited || balance.available === null || balance.limit === null) {
    return `AI-токены без ограничения; в этом месяце использовано ${formatTokens(balance.used)}.`
  }
  return `AI-токены в этом месяце: осталось ${formatTokens(balance.available)} из ${formatTokens(balance.limit)}.`
}

type ApiError = {
  response?: {
    status?: number
    data?: {
      code?: string
      message?: string
      errors?: Record<string, string[]>
      row_ids?: number[]
      required?: number
      balance?: AiTokenBalance
    }
  }
}

/** Текст ошибки сервера: сначала сообщение поля, потом общее. */
export function apiErrorText(error: unknown, fallback: string): string {
  const data = (error as ApiError)?.response?.data
  const fieldError = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
  const message = fieldError ?? data?.message ?? fallback

  if (data?.code === 'ai_tokens_exceeded' && typeof data.required === 'number' && data.balance?.available != null) {
    return `${message} Нужно около ${formatTokens(data.required)}, доступно ${formatTokens(data.balance.available)}.`
  }
  return message
}

export function apiErrorRowIds(error: unknown): number[] {
  return (error as ApiError)?.response?.data?.row_ids ?? []
}
