/**
 * Безопасные пользовательские тексты ошибок.
 *
 * Сервер иногда возвращает в `message` технические детали (SQL, имена таблиц,
 * хосты, пути к файлам, классы исключений). Такие тексты нельзя показывать
 * пользователю: они непонятны и раскрывают внутреннее устройство системы.
 * Доменные сообщения (обычно на русском, без технических маркеров) сохраняются.
 */

const TECHNICAL_PATTERNS: RegExp[] = [
  /SQLSTATE\[/i,
  /\bSQL:\s/i,
  /\b(select|insert|update|delete)\b[\s\S]*\b(from|into|set)\b[\s\S]*`/i,
  /\bConnection:\s*\w+/i,
  /\bHost:\s*[\w.-]+/i,
  /Base table or view/i,
  /Integrity constraint violation/i,
  /\b[A-Z][A-Za-z]+(Exception|Error)\b/,
  /(^|[\s([])\\?(App|Illuminate|Symfony|Doctrine|PDO)\\[\w\\]+/,
  /No query results for model/i,
  /\b(Call to (undefined|a member)|Undefined (index|variable|array key|property)|Attempt to read property)\b/i,
  /\.php(\s|:|\b)/i,
  /\bstack trace\b/i,
  /\bon line \d+\b/i,
  /(?:\/var\/www|\/home\/|[A-Z]:\\)/,
]

export const GENERIC_ERROR_MESSAGE = 'Не удалось выполнить действие. Повторите попытку.'
export const SERVER_ERROR_MESSAGE = 'Сервис временно недоступен. Повторите попытку через минуту.'
export const NETWORK_ERROR_MESSAGE = 'Нет связи с сервером. Проверьте подключение и повторите попытку.'

const STATUS_MESSAGES: Record<number, string> = {
  401: 'Сеанс завершён. Войдите снова.',
  403: 'Недостаточно прав для этого действия.',
  404: 'Запрошенные данные не найдены.',
  408: 'Сервер не ответил вовремя. Повторите попытку.',
  409: 'Данные изменились. Обновите страницу и повторите попытку.',
  413: 'Файл слишком большой.',
  419: 'Сеанс устарел. Обновите страницу.',
  422: 'Проверьте заполнение полей.',
  429: 'Слишком много запросов. Подождите немного и повторите.',
}

/** true, если текст похож на техническую диагностику, а не на сообщение для человека. */
export function isTechnicalMessage(message: unknown): boolean {
  if (typeof message !== 'string') return false
  const text = message.trim()
  if (!text) return false
  if (text.length > 400) return true
  return TECHNICAL_PATTERNS.some((pattern) => pattern.test(text))
}

/** Текст по HTTP-статусу, когда сервер не дал пригодного сообщения. */
export function messageForStatus(status?: number, fallback = GENERIC_ERROR_MESSAGE): string {
  if (!status) return fallback
  if (STATUS_MESSAGES[status]) return STATUS_MESSAGES[status]
  if (status >= 500) return SERVER_ERROR_MESSAGE
  return fallback
}

/**
 * Возвращает серверное сообщение, если оно пригодно для показа.
 * Иначе — явный `fallback` вызывающего кода, а без него — текст по HTTP-статусу.
 */
export function safeServerMessage(message: unknown, status?: number, fallback?: string): string {
  if (typeof message === 'string' && message.trim() && !isTechnicalMessage(message)) {
    return message
  }
  return fallback ?? messageForStatus(status)
}

type ErrorLike = {
  message?: unknown
  code?: unknown
  response?: { status?: number; data?: unknown }
}

/** Пользовательский текст для любой ошибки запроса. */
export function toUserMessage(error: unknown, fallback = GENERIC_ERROR_MESSAGE): string {
  const err = (error ?? {}) as ErrorLike
  const response = err.response
  if (!response) {
    if (err.code === 'ERR_NETWORK' || err.message === 'Network Error') return NETWORK_ERROR_MESSAGE
    if (err.code === 'ECONNABORTED') return STATUS_MESSAGES[408] ?? fallback
    return fallback
  }
  const data = response.data as { message?: unknown } | undefined
  if (typeof data?.message === 'string' && data.message.trim() && !isTechnicalMessage(data.message)) {
    return data.message
  }
  return messageForStatus(response.status, fallback)
}
