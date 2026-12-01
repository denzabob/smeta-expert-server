// @vitest-environment jsdom
import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
  createExtraction: vi.fn(),
  createExtractionFromUrl: vi.fn(),
  getAiTokenBalance: vi.fn(),
  listSheetNames: vi.fn(),
}))
vi.mock('@/api/priceExtractions', () => api)

// Заглушки Vuetify: проверяется приём файлов из буфера, а не сами компоненты.
vi.mock('vuetify/components/VFileInput', () => ({
  VFileInput: {
    props: ['modelValue', 'errorMessages'],
    template: '<div><span v-for="f in modelValue" :key="f.name">[{{ f.name }}]</span><b v-for="m in errorMessages" :key="m">{{ m }}</b></div>',
  },
}))
vi.mock('vuetify/components/VBtn', () => ({
  VBtn: { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' },
}))
vi.mock('vuetify/components/VTextField', () => ({
  VTextField: {
    props: ['modelValue', 'errorMessages'],
    emits: ['update:modelValue'],
    template: '<div><input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /><em v-for="m in errorMessages" :key="m">{{ m }}</em></div>',
  },
}))
vi.mock('vuetify/components/VAlert', () => ({ VAlert: { template: '<div><slot /></div>' } }))
vi.mock('vuetify/components/VSelect', () => ({ VSelect: { template: '<div />' } }))
vi.mock('vuetify/components/VIcon', () => ({ VIcon: { template: '<i />' } }))

import RecognitionStartForm from './RecognitionStartForm.vue'

let unmount: (() => void) | undefined
let root: HTMLElement
const form = ref<{ submit: () => Promise<unknown> } | null>(null)

async function settle(): Promise<void> {
  for (let i = 0; i < 6; i += 1) {
    await Promise.resolve()
    await nextTick()
  }
}

async function open(): Promise<void> {
  root = document.createElement('div')
  document.body.appendChild(root)
  const app = createApp({ render: () => h(RecognitionStartForm, { ref: form }) })
  app.mount(root)
  unmount = () => { app.unmount(); root.remove() }
  await settle()
}

/** jsdom не умеет создавать ClipboardEvent с содержимым, поэтому буфер подставляется вручную. */
function paste(items: Array<{ kind: string; type: string; file?: File }>): Event {
  const event = new Event('paste', { bubbles: true, cancelable: true })
  Object.defineProperty(event, 'clipboardData', {
    value: { items: items.map((item) => ({ kind: item.kind, type: item.type, getAsFile: () => item.file ?? null })) },
  })
  document.body.dispatchEvent(event)
  return event
}

const screenshot = () => ({ kind: 'file', type: 'image/png', file: new File(['x'], 'image.png', { type: 'image/png' }) })

beforeEach(() => {
  vi.clearAllMocks()
  api.getAiTokenBalance.mockResolvedValue({ unlimited: true, limit: null, used: 0, reserved: 0, available: null })
})

afterEach(() => {
  unmount?.()
  unmount = undefined
  vi.unstubAllGlobals()
})

describe('RecognitionStartForm', () => {
  it('takes pasted screenshots and sends them for recognition', async () => {
    await open()

    const event = paste([screenshot()])
    await settle()
    paste([screenshot()])
    await settle()
    await form.value!.submit()

    expect(event.defaultPrevented).toBe(true)
    expect(root.textContent).toContain('[Из буфера 1.png][Из буфера 2.png]')
    expect(api.createExtraction.mock.calls[0]![0].map((file: File) => file.name))
      .toEqual(['Из буфера 1.png', 'Из буфера 2.png'])
  })

  it('sends either a page address or files, never both', async () => {
    await open()
    const type = async (value: string) => {
      const input = root.querySelector('input')!
      input.value = value
      input.dispatchEvent(new Event('input'))
      await settle()
    }

    await type('не ссылка')
    expect(await form.value!.submit()).toBeNull()
    expect(root.textContent).toContain('Введите ссылку на страницу')

    await type(' shop.example.ru/price ')
    api.createExtractionFromUrl.mockResolvedValue({ id: 3 })
    expect(await form.value!.submit()).toEqual({ id: 3 })
    expect(api.createExtractionFromUrl).toHaveBeenCalledWith('shop.example.ru/price')

    paste([screenshot()])
    await settle()
    expect(await form.value!.submit()).toBeNull()
    await settle()
    expect(root.textContent).toContain('Укажите что-то одно')
    expect(api.createExtraction).not.toHaveBeenCalled()
    expect(api.createExtractionFromUrl).toHaveBeenCalledTimes(1)
  })

  it('leaves pasted text alone and stops listening when closed', async () => {
    await open()
    expect(paste([{ kind: 'string', type: 'text/plain' }]).defaultPrevented).toBe(false)

    unmount!()
    unmount = undefined

    expect(paste([screenshot()]).defaultPrevented).toBe(false)
  })

  it('reads the clipboard on the button and explains a refusal', async () => {
    const read = vi.fn()
      .mockRejectedValueOnce(new Error('denied'))
      .mockResolvedValueOnce([{ types: ['image/png'], getType: async () => new Blob(['x'], { type: 'image/png' }) }])
    vi.stubGlobal('navigator', { ...window.navigator, clipboard: { read } })
    vi.resetModules()
    const { default: Form } = await import('./RecognitionStartForm.vue')
    root = document.createElement('div')
    document.body.appendChild(root)
    const app = createApp({ render: () => h(Form) })
    app.mount(root)
    unmount = () => { app.unmount(); root.remove() }
    await settle()

    root.querySelector('button')!.click()
    await settle()
    expect(root.textContent).toContain('Браузер не дал прочитать буфер обмена')

    root.querySelector('button')!.click()
    await settle()
    expect(root.textContent).toContain('[Из буфера 1.png]')
    expect(root.textContent).not.toContain('Браузер не дал')
  })
})
