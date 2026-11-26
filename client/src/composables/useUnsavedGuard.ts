import { computed, nextTick, onBeforeUnmount, onMounted, ref, toValue, watch, type MaybeRefOrGetter, type Ref } from 'vue'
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

const CLOSE_CONFIRM: ConfirmOptions = {
  title: 'Закрыть без сохранения?',
  text: 'Введённые данные будут потеряны.',
  confirmText: 'Закрыть',
  cancelText: 'Продолжить редактирование',
  tone: 'danger',
}

/**
 * Защита диалога-формы. При открытии запоминает состояние формы; пока оно изменено,
 * клик мимо окна, Escape и `requestClose()` (кнопки «Отмена», «×») спрашивают подтверждение.
 * Без изменений окно закрывается как обычно.
 *
 * Использование:
 *   const guard = useDialogGuard(dialog, () => form.value)
 *   <v-dialog v-model="dialog" v-bind="guard.dialogProps.value"> … <v-btn @click="guard.requestClose()">Отмена</v-btn>
 *
 * Если форма заполняется асинхронно уже после открытия, вызовите `markClean()` после загрузки.
 */
export function useDialogGuard(open: Ref<boolean>, source: () => unknown, closeOptions: Partial<ConfirmOptions> = {}) {
  const serialize = () => JSON.stringify(source() ?? null)
  const baseline = ref<string | null>(null)

  const markClean = () => {
    baseline.value = serialize()
  }

  watch(
    open,
    async (isOpen) => {
      if (!isOpen) {
        baseline.value = null
        return
      }
      // Форма обычно заполняется в том же тике, что и открытие окна.
      await nextTick()
      if (open.value) markClean()
    },
    { immediate: true },
  )

  const isDirty = computed(() => baseline.value !== null && serialize() !== baseline.value)

  async function requestClose(): Promise<boolean> {
    if (isDirty.value && !(await confirmAction({ ...CLOSE_CONFIRM, ...closeOptions }))) return false
    open.value = false
    return true
  }

  const dialogProps = computed(() => ({
    persistent: isDirty.value,
    'onClick:outside': () => {
      if (isDirty.value) void requestClose()
    },
    onKeydown: (event: KeyboardEvent) => {
      if (event.key === 'Escape' && isDirty.value) void requestClose()
    },
  }))

  return { isDirty, requestClose, markClean, dialogProps }
}
