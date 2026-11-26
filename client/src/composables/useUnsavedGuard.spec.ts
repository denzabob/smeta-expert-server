// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, ref } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { confirmState, settleConfirm } from './useConfirm'
import { useUnsavedGuard } from './useUnsavedGuard'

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
