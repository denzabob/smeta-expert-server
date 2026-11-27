// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, nextTick, type Ref } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { useQueryState } from './useQueryState'

let search!: Ref<string>
let status!: Ref<string | null>
let domain!: Ref<'all' | 'materials'>

const Page = defineComponent({
  setup() {
    search = useQueryState('q', '')
    status = useQueryState<string | null>('status', null)
    domain = useQueryState<'all' | 'materials'>('domain', 'all', ['all', 'materials'])
    return () => h('div')
  },
})

async function mountAt(path: string) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/list', component: Page }] })
  const app = createApp({ render: () => h(RouterView) })
  app.use(router)
  await router.push(path)
  app.mount(document.createElement('div'))
  await router.isReady()
  return { router, app }
}

async function settle() {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}

describe('useQueryState', () => {
  let unmount: (() => void) | undefined
  afterEach(() => unmount?.())

  it('берёт начальные значения из адреса', async () => {
    const { app } = await mountAt('/list?q=Красная&status=draft')
    unmount = () => app.unmount()
    expect(search.value).toBe('Красная')
    expect(status.value).toBe('draft')
  })

  it('без параметров — значения по умолчанию', async () => {
    const { app } = await mountAt('/list')
    unmount = () => app.unmount()
    expect(search.value).toBe('')
    expect(status.value).toBeNull()
  })

  it('пишет изменения в адрес и убирает пустые параметры', async () => {
    const { router, app } = await mountAt('/list?keep=1')
    unmount = () => app.unmount()
    search.value = '2-1457'
    status.value = 'active'
    await settle()
    expect(router.currentRoute.value.query).toEqual({ keep: '1', q: '2-1457', status: 'active' })

    search.value = ''
    status.value = null
    await settle()
    expect(router.currentRoute.value.query).toEqual({ keep: '1' })
  })

  it('подхватывает переход по ссылке с другим фильтром', async () => {
    const { router, app } = await mountAt('/list')
    unmount = () => app.unmount()
    await router.push('/list?status=done')
    await settle()
    expect(status.value).toBe('done')
  })
})

describe('useQueryState со списком допустимых значений', () => {
  it('подставляет значение по умолчанию вместо недопустимого', async () => {
    const { app } = await mountAt('/list?domain=hack')
    expect(domain.value).toBe('all')
    app.unmount()
  })

  it('принимает допустимое значение', async () => {
    const { app } = await mountAt('/list?domain=materials')
    expect(domain.value).toBe('materials')
    app.unmount()
  })
})
