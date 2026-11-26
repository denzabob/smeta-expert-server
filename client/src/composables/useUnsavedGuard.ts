import { onBeforeUnmount, onMounted, toValue, type MaybeRefOrGetter } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { confirmAction, type ConfirmOptions } from './useConfirm'

const LEAVE_CONFIRM: ConfirmOptions = {
  title: 'Уйти без сохранения?',
  text: 'Несохранённые изменения будут потеряны.',
  confirmText: 'Уйти',
  cancelText: 'Остаться',
  tone: 'danger',
}

const DISCARD_CONFIRM: ConfirmOptions = {
  title: 'Отменить несохранённые изменения?',
  text: 'Форма вернётся к последнему сохранённому состоянию.',
  confirmText: 'Отменить изменения',
  cancelText: 'Продолжить редактирование',
  tone: 'danger',
}

/**
 * Защита формы от потери несохранённых изменений:
 * - переход внутри приложения спрашивает подтверждение окном приложения;
 * - закрытие или перезагрузка вкладки вызывает стандартное предупреждение браузера.
 *
 * Возвращает `confirmDiscard()` — то же окно для кнопки «Отменить изменения».
 */
export function useUnsavedGuard(isDirty: MaybeRefOrGetter<boolean>, leaveOptions: Partial<ConfirmOptions> = {}) {
  onBeforeRouteLeave(() => {
    if (!toValue(isDirty)) return true
    return confirmAction({ ...LEAVE_CONFIRM, ...leaveOptions })
  })

  const onBeforeUnload = (event: BeforeUnloadEvent) => {
    if (!toValue(isDirty)) return
    event.preventDefault()
    event.returnValue = ''
  }

  onMounted(() => window.addEventListener('beforeunload', onBeforeUnload))
  onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload))

  return {
    confirmDiscard: (options: Partial<ConfirmOptions> = {}) =>
      confirmAction({ ...DISCARD_CONFIRM, ...options }),
  }
}
