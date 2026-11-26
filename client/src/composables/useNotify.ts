import { reactive, readonly } from 'vue'

export type NotifyTone = 'success' | 'error' | 'info' | 'warning'

export type NotifyAction = {
  label: string
  run: () => unknown
}

export type NotifyOptions = {
  /** Кнопка в уведомлении, например «Повторить» или «Отменить». */
  action?: NotifyAction
  /** Время показа в мс; 0 — пока пользователь не закроет. */
  timeout?: number
}

export type NotifyItem = {
  id: number
  tone: NotifyTone
  text: string
  action?: NotifyAction
  timeout: number
}

const DEFAULT_TIMEOUT: Record<NotifyTone, number> = {
  success: 4000,
  info: 5000,
  warning: 7000,
  // Ошибки висят дольше: пользователь должен успеть прочитать и нажать «Повторить».
  error: 9000,
}

const MAX_QUEUE = 5

const state = reactive<{ queue: NotifyItem[] }>({ queue: [] })
let nextId = 1

function push(tone: NotifyTone, text: string, options: NotifyOptions = {}): number {
  const item: NotifyItem = {
    id: nextId++,
    tone,
    text,
    action: options.action,
    timeout: options.timeout ?? (options.action ? Math.max(DEFAULT_TIMEOUT[tone], 7000) : DEFAULT_TIMEOUT[tone]),
  }
  // Одинаковое сообщение подряд не дублируем.
  const last = state.queue[state.queue.length - 1]
  if (last && last.text === item.text && last.tone === item.tone) return last.id
  state.queue.push(item)
  if (state.queue.length > MAX_QUEUE) state.queue.splice(1, state.queue.length - MAX_QUEUE)
  return item.id
}

export function dismissNotification(id: number) {
  const index = state.queue.findIndex((item) => item.id === id)
  if (index >= 0) state.queue.splice(index, 1)
}

export const notify = {
  success: (text: string, options?: NotifyOptions) => push('success', text, options),
  error: (text: string, options?: NotifyOptions) => push('error', text, options),
  info: (text: string, options?: NotifyOptions) => push('info', text, options),
  warning: (text: string, options?: NotifyOptions) => push('warning', text, options),
  dismiss: dismissNotification,
}

const COLOR_TONES: Record<string, NotifyTone> = {
  success: 'success',
  green: 'success',
  error: 'error',
  red: 'error',
  warning: 'warning',
  orange: 'warning',
  amber: 'warning',
}

/**
 * Переходник для старых экранов, где уведомление задавалось цветом Vuetify-снэкбара
 * (`'success' | 'error' | 'warning' | 'info' | …`). Неизвестный цвет — нейтральное `info`.
 */
export function notifyByColor(text: string, color?: string | null, options?: NotifyOptions) {
  return push(COLOR_TONES[color ?? ''] ?? 'info', text, options)
}

export const notificationState = readonly(state)

/**
 * Единый сервис уведомлений (toast).
 * Отображается компонентом `AppToaster`, смонтированным один раз в `App.vue`.
 */
export function useNotify() {
  return notify
}

/** Только для тестов. */
export function resetNotificationsForTests() {
  state.queue.splice(0)
  nextId = 1
}
