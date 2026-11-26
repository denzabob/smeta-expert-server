import { reactive, readonly } from 'vue'

export type ConfirmOptions = {
  title: string
  /** Последствия действия: что именно произойдёт и можно ли это отменить. */
  text?: string
  confirmText?: string
  cancelText?: string
  /** `danger` — красная кнопка для необратимых действий. */
  tone?: 'default' | 'danger'
}

type ConfirmRequest = Required<Pick<ConfirmOptions, 'title' | 'confirmText' | 'cancelText' | 'tone'>> & {
  text: string
  resolve: (value: boolean) => void
}

const state = reactive<{ current: ConfirmRequest | null }>({ current: null })

/**
 * Показывает диалог подтверждения в стиле приложения вместо `window.confirm`.
 * Возвращает `true`, если пользователь подтвердил действие.
 * Отображается компонентом `AppConfirmDialog`, смонтированным в `App.vue`.
 */
export function confirmAction(options: ConfirmOptions | string): Promise<boolean> {
  const normalized: ConfirmOptions = typeof options === 'string' ? { title: options } : options
  // Если уже открыт другой запрос — предыдущий считается отменённым.
  state.current?.resolve(false)
  return new Promise<boolean>((resolve) => {
    state.current = {
      title: normalized.title,
      text: normalized.text ?? '',
      confirmText: normalized.confirmText ?? (normalized.tone === 'danger' ? 'Удалить' : 'Подтвердить'),
      cancelText: normalized.cancelText ?? 'Отмена',
      tone: normalized.tone ?? 'default',
      resolve,
    }
  })
}

export function settleConfirm(value: boolean) {
  const current = state.current
  if (!current) return
  state.current = null
  current.resolve(value)
}

export const confirmState = readonly(state)

export function useConfirm() {
  return confirmAction
}
