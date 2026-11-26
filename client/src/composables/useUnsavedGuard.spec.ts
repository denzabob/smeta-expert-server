// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, ref } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { confirmState, settleConfirm } from './useConfirm'
import { useDialogGuard, useUnsavedGuard } from './useUnsavedGuard'

const dirty = ref(false)

const FormPage = defineComponent({
  setup() {
    useUnsavedGuard(dirty)
    return () => h('form')
  },
})

async function mountRouter() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/form', component: FormPage },
      { path: '/other', component: { render: () => h('div') } },
    ],
  })
  const root = document.createElement('div')
  const app = createApp({ render: () => h(RouterView) })
  app.use(router)
  await router.push('/form')
  app.mount(root)
  await router.isReady()
  return { router, app }
}

async function flush() {
  await new Promise((resolve) => setTimeout(resolve, 0))
}

describe('useUnsavedGuard', () => {
  let unmount: (() => void) | undefined

  afterEach(() => {
    unmount?.()
    settleConfirm(false)
    dirty.value = false
  })

  it('пропускает переход без вопроса, если изменений нет', async () => {
    const { router, app } = await mountRouter()
    unmount = () => app.unmount()
    await router.push('/other')
    expect(router.currentRoute.value.path).toBe('/other')
    expect(confirmState.current).toBeNull()
  })

  it('остаётся на странице, если пользователь выбрал «Остаться»', async () => {
    const { router, app } = await mountRouter()
    unmount = () => app.unmount()
    dirty.value = true
    const navigation = router.push('/other')
    await flush()
    expect(confirmState.current?.title).toBe('Уйти без сохранения?')
    settleConfirm(false)
    await navigation
    expect(router.currentRoute.value.path).toBe('/form')
  })

  it('уходит со страницы после подтверждения', async () => {
    const { router, app } = await mountRouter()
    unmount = () => app.unmount()
    dirty.value = true
    const navigation = router.push('/other')
    await flush()
    settleConfirm(true)
    await navigation
    expect(router.currentRoute.value.path).toBe('/other')
  })

  it('просит браузер предупредить при закрытии вкладки, только если есть изменения', async () => {
    const { app } = await mountRouter()
    unmount = () => app.unmount()
    const clean = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(clean)
    expect(clean.defaultPrevented).toBe(false)

    dirty.value = true
    const guarded = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(guarded)
    expect(guarded.defaultPrevented).toBe(true)
  })
})

describe('useDialogGuard', () => {
  afterEach(() => settleConfirm(false))

  function setup() {
    const open = ref(false)
    const form = ref({ name: '' })
    let guard!: ReturnType<typeof useDialogGuard>
    const app = createApp({
      setup() {
        guard = useDialogGuard(open, () => form.value)
        return () => h('div')
      },
    })
    app.mount(document.createElement('div'))
    return { open, form, guard: () => guard, app }
  }

  it('закрывается без вопроса, если форму не меняли', async () => {
    const { open, guard, app } = setup()
    open.value = true
    await flush()
    expect(guard().dialogProps.value.persistent).toBe(false)
    await expect(guard().requestClose()).resolves.toBe(true)
    expect(open.value).toBe(false)
    expect(confirmState.current).toBeNull()
    app.unmount()
  })

  it('с изменениями становится persistent и спрашивает перед закрытием', async () => {
    const { open, form, guard, app } = setup()
    open.value = true
    await flush()
    form.value.name = 'Черновик'
    expect(guard().isDirty.value).toBe(true)
    expect(guard().dialogProps.value.persistent).toBe(true)

    const kept = guard().requestClose()
    await flush()
    expect(confirmState.current?.title).toBe('Закрыть без сохранения?')
    settleConfirm(false)
    await expect(kept).resolves.toBe(false)
    expect(open.value).toBe(true)

    guard().dialogProps.value.onKeydown(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flush()
    settleConfirm(true)
    await flush()
    expect(open.value).toBe(false)
    app.unmount()
  })

  it('берёт за точку отсчёта форму, заполненную при открытии', async () => {
    const { open, form, guard, app } = setup()
    form.value = { name: 'Существующая запись' }
    open.value = true
    await flush()
    expect(guard().isDirty.value).toBe(false)
    app.unmount()
  })
})
