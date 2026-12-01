// @vitest-environment jsdom
import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import type { Extraction, ExtractionRow } from '@/api/priceExtractions'

const api = vi.hoisted(() => ({
  getExtraction: vi.fn(),
  decideExtractionRows: vi.fn(),
  confirmExtraction: vi.fn(),
  deleteExtraction: vi.fn(),
  loadExtractionSource: vi.fn(),
}))
vi.mock('@/api/priceExtractions', () => api)
const confirmMock = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useConfirm', () => ({ confirmAction: confirmMock }))
vi.mock('@/composables/useNotify', () => ({ notify: { success: vi.fn(), error: vi.fn() } }))
vi.mock('vuetify', () => ({ useDisplay: () => ({ smAndDown: ref(false) }) }))

// Заглушки Vuetify: проверяется поведение экрана, а не сами компоненты.
const stubs = vi.hoisted(() => ({
  box: { template: '<div><slot /></div>' },
  button: {
    props: ['disabled', 'loading'],
    emits: ['click'],
    template: '<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
  },
  field: {
    props: ['modelValue', 'label', 'disabled', 'errorMessages'],
    emits: ['update:modelValue', 'update:focused'],
    template: '<label>{{ label }}<input :value="modelValue" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)" /><span v-for="m in errorMessages" :key="m">{{ m }}</span></label>',
  },
}))
vi.mock('vuetify/components/VDialog', () => ({ VDialog: { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' } }))
vi.mock('vuetify/components/VCard', () => ({ VCard: stubs.box, VCardText: stubs.box, VCardTitle: stubs.box }))
vi.mock('vuetify/components/VBtn', () => ({ VBtn: stubs.button }))
vi.mock('vuetify/components/VTextField', () => ({ VTextField: stubs.field }))
vi.mock('vuetify/components/VSwitch', () => ({ VSwitch: stubs.box }))
vi.mock('vuetify/components/VAlert', () => ({ VAlert: stubs.box }))
vi.mock('vuetify/components/VChip', () => ({ VChip: stubs.box }))
vi.mock('vuetify/components/VDivider', () => ({ VDivider: stubs.box }))
vi.mock('vuetify/components/VIcon', () => ({ VIcon: { template: '<i />' } }))
vi.mock('vuetify/components/VProgressLinear', () => ({ VProgressLinear: stubs.box }))
vi.mock('vuetify/components/VProgressCircular', () => ({ VProgressCircular: stubs.box }))

import RecognitionDialog from './RecognitionDialog.vue'

function row(id: number, overrides: Partial<ExtractionRow> = {}): ExtractionRow {
  return {
    id, part: 1, source_id: 5, name: `Услуга ${id}`, price: 100 + id, unit: 'м²', price_text: String(100 + id), note: null,
    source_line: id + 1, source_excerpt: `Услуга ${id} | м² | ${100 + id}`, verification: 'confirmed', decision: 'pending',
    final: { name: `Услуга ${id}`, price: 100 + id, unit: 'м²' }, needs_confirmation: false, confirmed_unverified: false,
    correction_note: null, price_import_item_id: null, ...overrides,
  }
}

function extraction(rows: ExtractionRow[], overrides: Partial<Extraction> = {}): Extraction {
  return {
    id: 7, status: 'completed', source_kind: 'table', sheet_name: null, page: null, error_code: null, error_message: null,
    created_at: null, finished_at: null,
    price_import_id: null, confirmed_at: null, progress: { total: 1, done: 1, failed: 0 }, tokens: { charged: 1200 },
    sources: [{ id: 5, position: 1, name: 'price.csv', mime_type: 'text/csv', size: 10, url: '/api/x' }],
    parts: [], rows, ...overrides,
  }
}

let unmount: (() => void) | undefined
let root: HTMLElement
const events: string[] = []

async function settle(): Promise<void> {
  for (let i = 0; i < 4; i += 1) {
    await Promise.resolve()
    await nextTick()
  }
}

async function open(initial: Extraction) {
  api.getExtraction.mockResolvedValue(initial)
  root = document.createElement('div')
  document.body.appendChild(root)
  const visible = ref(true)
  const app = createApp({
    render: () => h(RecognitionDialog, {
      modelValue: visible.value,
      extractionId: initial.id,
      'onUpdate:modelValue': (value: boolean) => { visible.value = value },
      onOpenImport: (id: number) => events.push(`import:${id}`),
      onChanged: () => events.push('changed'),
    }),
  })
  app.mount(root)
  unmount = () => { app.unmount(); root.remove() }
  await settle()
}

const buttons = (title: string) => Array.from(root.querySelectorAll('button')).filter((item) => item.textContent?.trim() === title)
const click = async (title: string) => { buttons(title)[0]?.click(); await settle() }
const type = async (label: string, value: string) => {
  const input = Array.from(root.querySelectorAll('label')).find((item) => item.textContent?.startsWith(label))!.querySelector('input')!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await settle()
}

beforeEach(() => {
  events.length = 0
  vi.clearAllMocks()
  confirmMock.mockResolvedValue(true)
})

afterEach(() => {
  unmount?.()
  unmount = undefined
  vi.useRealTimers()
})

describe('RecognitionDialog', () => {
  it('accepts clean rows together and a suspicious one only by an explicit confirmation', async () => {
    const rows = [row(1), row(2, { verification: 'not_found', needs_confirmation: true })]
    await open(extraction(rows))
    api.decideExtractionRows.mockResolvedValueOnce(extraction([row(1, { decision: 'accepted' }), rows[1]!]))

    await click('Принять все без замечаний (1)')
    expect(api.decideExtractionRows).toHaveBeenLastCalledWith(7, [
      { id: 1, decision: 'accepted', name: 'Услуга 1', price: 101, unit: 'м²' },
    ])
    expect(root.textContent).toContain('Принято 1 из 2')

    api.decideExtractionRows.mockResolvedValueOnce(extraction([
      row(1, { decision: 'accepted' }),
      row(2, { verification: 'not_found', decision: 'accepted', confirmed_unverified: true }),
    ]))
    await click('Сверено, принять')
    expect(api.decideExtractionRows).toHaveBeenLastCalledWith(7, [
      { id: 2, decision: 'accepted', name: 'Услуга 2', price: 102, unit: 'м²', confirm_unverified: true },
    ])
  })

  it('does not go on while an accepted row has unsaved edits', async () => {
    await open(extraction([row(1, { decision: 'accepted' })]))

    await type('Название', 'Новое название')
    await click('Дальше: принято 1')

    expect(root.textContent).toContain('Сначала сохраните изменения')
    expect(root.textContent).not.toContain('Организация — источник цен')
    expect(buttons('Сохранить изменения')).toHaveLength(1)
  })

  it('asks for the source and opens the created import', async () => {
    await open(extraction([row(1, { decision: 'accepted', unit: null, final: { name: 'Услуга 1', price: 101, unit: null } })]))
    await click('Дальше: принято 1')

    await click('Создать импорт')
    expect(api.confirmExtraction).not.toHaveBeenCalled()
    expect(root.textContent).toContain('Укажите организацию')
    expect(root.textContent).toContain('Укажите единицу')

    await type('Организация', ' ООО Цех ')
    await type('Единица для строк без единицы', 'м²')
    api.confirmExtraction.mockResolvedValue({ import: { id: 42, items_count: 1 } })
    await click('Создать импорт')

    expect(api.confirmExtraction).toHaveBeenCalledWith(7, expect.objectContaining({
      organization_name: 'ООО Цех', default_unit: 'м²', visibility: 'shared', source_url: null,
    }))
    expect(events).toContain('import:42')
  })

  it('returns to the rows the server refused', async () => {
    await open(extraction([row(1, { decision: 'accepted' })]))
    await click('Дальше: принято 1')
    await type('Организация', 'ООО Цех')
    api.confirmExtraction.mockRejectedValue({ response: { status: 422, data: {
      code: 'price_precision', message: 'Цена в импорте хранится с точностью до копеек.', row_ids: [1],
    } } })

    await click('Создать импорт')

    expect(root.textContent).toContain('Цена в импорте хранится с точностью до копеек.')
    expect(root.querySelector('.recognition-row--flagged')).not.toBeNull()
  })

  it('follows a running recognition until it finishes and shows failed parts', async () => {
    vi.useFakeTimers()
    const running = extraction([], { status: 'processing', progress: { total: 2, done: 1, failed: 0 } })
    await open(running)
    expect(root.textContent).toContain('Распознано частей: 1 из 2')

    api.getExtraction.mockResolvedValue(extraction([row(1)], {
      status: 'partial',
      progress: { total: 2, done: 1, failed: 1 },
      parts: [{ position: 2, source_id: 5, status: 'failed', error_code: 'timeout', error_message: 'Модель не ответила вовремя.', first_line: 81, last_line: 160, rows_count: 0, skipped_rows: 0 }],
    }))
    await vi.advanceTimersByTimeAsync(3000)
    await settle()

    expect(root.textContent).toContain('Строки 81–160: Модель не ответила вовремя.')
    expect(root.textContent).toContain('Принято 0 из 1')
    expect(events).toContain('changed')

    const calls = api.getExtraction.mock.calls.length
    await vi.advanceTimersByTimeAsync(10000)
    expect(api.getExtraction.mock.calls.length).toBe(calls)
  })

  it('keeps the captured page as the source of its prices', async () => {
    const page = {
      source_url: 'https://shop.example.ru/price', final_url: 'https://shop.example.ru/price/now', title: 'Прайс',
      captured_at: '2026-11-30 14:20:00', truncated: true,
    }
    await open(extraction([row(1, { decision: 'accepted' })], { source_kind: 'url', page }))

    expect(root.querySelector('a')?.getAttribute('href')).toBe(page.final_url)
    expect(root.querySelector('a')?.getAttribute('rel')).toBe('noopener noreferrer')
    expect(root.textContent).toContain('Снято 30.11.2026 14:20')
    expect(root.textContent).toContain('Страница снята не полностью')
    expect(root.textContent).toContain('Совпадает с текстом страницы')

    await click('Дальше: принято 1')
    await type('Организация', 'ООО Цех')
    api.confirmExtraction.mockResolvedValue({ import: { id: 43, items_count: 1 } })
    await click('Создать импорт')

    expect(api.confirmExtraction).toHaveBeenCalledWith(7, expect.objectContaining({
      source_url: page.final_url, price_date: '2026-11-30',
    }))
  })

  it('shows that the page is being captured and why it could not be', async () => {
    const page = { source_url: 'https://shop.example.ru/', final_url: null, title: null, captured_at: null, truncated: false }
    const waiting = { source_kind: 'url' as const, page, sources: [], progress: { total: 0, done: 0, failed: 0 } }
    vi.useFakeTimers()
    await open(extraction([], { ...waiting, status: 'processing' }))
    expect(root.textContent).toContain('Снимаем страницу')

    api.getExtraction.mockResolvedValue(extraction([], {
      ...waiting, status: 'failed', error_code: 'blocked_by_site', error_message: 'Сайт не отдаёт страницу автоматически.',
    }))
    await vi.advanceTimersByTimeAsync(3000)
    await settle()

    expect(root.textContent).toContain('Сайт не отдаёт страницу автоматически.')
    expect(root.textContent).not.toContain('Снимаем страницу')
  })

  it('deletes a draft only after a confirmation', async () => {
    await open(extraction([row(1)]))
    confirmMock.mockResolvedValueOnce(false)
    await click('Удалить черновик')
    expect(api.deleteExtraction).not.toHaveBeenCalled()

    api.deleteExtraction.mockResolvedValue(undefined)
    await click('Удалить черновик')

    expect(api.deleteExtraction).toHaveBeenCalledWith(7)
    expect(confirmMock.mock.calls[1]![0].text).toContain('«price.csv»')
    expect(root.textContent).toBe('')
  })
})
