// @vitest-environment jsdom
import { createApp, h, nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('vuetify/components/VDataTable', () => ({
  VDataTableServer: {
    props: ['itemsPerPage', 'itemsPerPageOptions', 'itemsLength'],
    template: `<div class="table table--server" :data-per-page="itemsPerPage" :data-length="itemsLength" :data-options="itemsPerPageOptions.map((o) => o.value).join(',')" />`,
  },
  VDataTable: {
    props: ['itemsPerPage', 'itemsPerPageOptions', 'density', 'noDataText', 'items'],
    emits: ['update:itemsPerPage'],
    template: `
      <div class="table" :data-per-page="itemsPerPage" :data-density="density" :data-no-data="noDataText" :data-items="items ? items.length : 0">
        <button class="set-100" @click="$emit('update:itemsPerPage', 100)" />
        <slot name="item.name" :item="{ name: 'Полка' }" />
      </div>
    `,
  },
}))

import AppDataTable from './AppDataTable.vue'

let root: HTMLElement
let unmount: (() => void) | undefined

function mountTable(props: Record<string, unknown> = {}, slots: Record<string, (scope: { item: { name: string } }) => unknown> = {}) {
  root = document.createElement('div')
  const app = createApp({ render: () => h(AppDataTable, props, slots) })
  app.mount(root)
  unmount = () => app.unmount()
  return root
}

describe('AppDataTable', () => {
  beforeEach(() => window.localStorage.clear())
  afterEach(() => unmount?.())

  it('по умолчанию: 50 строк, плотные строки, понятный текст пустой таблицы', () => {
    const table = mountTable({ items: [1, 2] }).querySelector('.table') as HTMLElement
    expect(table.dataset.perPage).toBe('50')
    expect(table.dataset.density).toBe('compact')
    expect(table.dataset.noData).toBe('Ничего не найдено')
    expect(table.dataset.items).toBe('2')
  })

  it('запоминает выбранное число строк для таблицы с ключом', async () => {
    const el = mountTable({ storageKey: 'projects' })
    ;(el.querySelector('.set-100') as HTMLButtonElement).click()
    await nextTick()
    expect(window.localStorage.getItem('app-table:projects:per-page')).toBe('100')
    unmount?.()

    const again = mountTable({ storageKey: 'projects' }).querySelector('.table') as HTMLElement
    expect(again.dataset.perPage).toBe('100')
  })

  it('игнорирует сохранённое значение вне списка вариантов', () => {
    window.localStorage.setItem('app-table:projects:per-page', '7')
    const table = mountTable({ storageKey: 'projects' }).querySelector('.table') as HTMLElement
    expect(table.dataset.perPage).toBe('50')
  })

  it('передаёт слоты ячеек в таблицу', () => {
    const el = mountTable({}, { 'item.name': ({ item }) => h('span', { class: 'cell' }, item.name) })
    expect(el.querySelector('.cell')?.textContent).toBe('Полка')
  })
})

describe('AppDataTable с внешней пагинацией', () => {
  afterEach(() => unmount?.())

  it('не перехватывает число строк, если его задаёт страница', () => {
    window.localStorage.setItem('app-table:server:per-page', '100')
    const table = mountTable({ storageKey: 'server', itemsPerPage: 20 }).querySelector('.table') as HTMLElement
    expect(table.dataset.perPage).toBe('20')
  })
})

describe('AppDataTable в серверном режиме', () => {
  afterEach(() => unmount?.())

  it('рисует серверную таблицу с общим числом записей и без варианта «Все»', () => {
    const table = mountTable({ server: true, itemsPerPage: 25, itemsLength: 240 }).querySelector('.table--server') as HTMLElement
    expect(table).not.toBeNull()
    expect(table.dataset.perPage).toBe('25')
    expect(table.dataset.length).toBe('240')
    expect(table.dataset.options).toBe('25,50,100')
  })
})
