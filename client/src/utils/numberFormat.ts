/**
 * Единые правила чисел и денег (дорожная карта, блок 4.2; аудит P2-16).
 *
 * - Вывод: русская локаль, разделитель тысяч — неразрывный пробел, десятичный — запятая.
 * - Пусто (null / undefined / '' / не число) → «—», чтобы в таблицах не было «NaN» и «0,00»
 *   там, где значения на самом деле нет. Ноль — это значение и выводится как ноль.
 * - Ввод: принимаются и «,» и «.», пробелы между разрядами, знак минус.
 *
 * Функции только форматируют — округление здесь для показа, не для расчётов.
 */

export const EMPTY_VALUE = '—'

type NumericInput = number | string | null | undefined

/** Привести значение из API (число или строка-decimal) к числу; null — если значения нет */
export function toNumber(value: NumericInput): number | null {
  if (value === null || value === undefined) return null
  if (typeof value === 'number') return Number.isFinite(value) ? value : null
  return parseDecimal(value)
}

/**
 * Разобрать ввод пользователя: «1 234,5», «1234.5», «-0,25», «1 234,50 ₽».
 * Возвращает null для пустой строки и всего, что не является числом.
 */
export function parseDecimal(input: string): number | null {
  const cleaned = input
    .trim()
    // пробелы и неразрывные пробелы между разрядами, валюта и единицы в конце
    .replace(/[\s  ]/g, '')
    .replace(/[₽%]$/, '')
    .replace(/[−–]/g, '-')
    .replace(',', '.')
  if (cleaned === '' || cleaned === '-' || cleaned === '.') return null
  if (!/^-?(\d+\.?\d*|\.\d+)$/.test(cleaned)) return null
  const value = Number(cleaned)
  return Number.isFinite(value) ? value : null
}

const formatterCache = new Map<string, Intl.NumberFormat>()

function getFormatter(minFraction: number, maxFraction: number): Intl.NumberFormat {
  const key = `${minFraction}:${maxFraction}`
  let formatter = formatterCache.get(key)
  if (!formatter) {
    formatter = new Intl.NumberFormat('ru-RU', {
      minimumFractionDigits: minFraction,
      maximumFractionDigits: maxFraction,
    })
    formatterCache.set(key, formatter)
  }
  return formatter
}

export interface FormatNumberOptions {
  /** Сколько знаков после запятой показывать всегда (по умолчанию 0) */
  minFraction?: number
  /** Сколько знаков после запятой показывать максимум (по умолчанию 2) */
  maxFraction?: number
  /** Единица после числа: «мм», «шт», «ч», «₽» */
  unit?: string
  /** Что показать, если значения нет (по умолчанию «—») */
  empty?: string
}

export function formatNumber(value: NumericInput, options: FormatNumberOptions = {}): string {
  const { minFraction = 0, maxFraction = Math.max(2, minFraction), unit, empty = EMPTY_VALUE } = options
  const num = toNumber(value)
  if (num === null) return empty
  // -0 после округления не должен превращаться в «-0»
  const text = getFormatter(minFraction, maxFraction).format(num === 0 ? 0 : num).replace(/^-(0(,0+)?)$/, '$1')
  return unit ? `${text} ${unit}` : text
}

export interface FormatMoneyOptions {
  /** Показывать знак рубля (по умолчанию нет — валюта обычно в заголовке колонки) */
  currency?: boolean
  empty?: string
}

/** Деньги: всегда два знака после запятой — «1 234,50» или «1 234,50 ₽» */
export function formatMoney(value: NumericInput, options: FormatMoneyOptions = {}): string {
  return formatNumber(value, {
    minFraction: 2,
    maxFraction: 2,
    unit: options.currency ? '₽' : undefined,
    empty: options.empty,
  })
}

export interface FormatQtyOptions {
  /** Максимум знаков после запятой (по умолчанию 3 — для м², м³, кг) */
  maxFraction?: number
  unit?: string
  empty?: string
}

/** Количество: без лишних нулей — «12», «0,5», «1 234,125 м²» */
export function formatQty(value: NumericInput, options: FormatQtyOptions = {}): string {
  return formatNumber(value, {
    minFraction: 0,
    maxFraction: options.maxFraction ?? 3,
    unit: options.unit,
    empty: options.empty,
  })
}

/**
 * Округление «как на бумаге»: 1,005 → 1,01, −2,5 → −3.
 * Десятичный сдвиг через экспоненту обходит двоичную погрешность (1.005 * 100 = 100.4999…).
 */
export function roundHalfAwayFromZero(value: number, decimals: number): number {
  if (!Number.isFinite(value)) return value
  const sign = value < 0 ? -1 : 1
  const shifted = Math.round(Number(`${Math.abs(value)}e${decimals}`))
  const result = sign * Number(`${shifted}e-${decimals}`)
  return result === 0 ? 0 : result
}

/**
 * Число для поля ввода в режиме редактирования: без разделителя тысяч
 * и без хвостовых нулей, с запятой — «1234,5».
 */
export function formatForEditing(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return ''
  return String(value).replace('.', ',')
}
