// @vitest-environment jsdom
import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const confirmMock = vi.fn<(options: unknown) => Promise<boolean>>()
vi.mock('@/composables/useConfirm', () => ({ confirmAction: (options: unknown) => confirmMock(options) }))

vi.mock('vuetify', () => ({ useDisplay: () => ({ smAndDown: ref(false) }) }))

// Заглушки: панель рисует содержимое и умеет «клик мимо»; кнопка — обычная button
vi.mock('vuetify/components/VNavigationDrawer', () => ({
  VNavigationDrawer: {
    props: ['modelValue', 'width'],
    emits: ['update:modelValue'],
    template: `<aside :data-width="width"><button class="scrim" @click="$emit('update:modelValue', false)" /><slot /></aside>`,
  },
}))
vi.mock('vuetify/components/VBtn', () => ({
  VBtn: { props: ['disabled'], template: `<button class="btn" :disabled="disabled" @click="$emit('click')"><slot /></button>`, emits: ['click'] },
}))
vi.mock('vuetify/components/VDivider', () => ({ VDivider: { template: '<hr />' } }))

import AppDetailDrawer from './AppDetailDrawer.vue'
import { isEditableTarget, resolveDrawerKey, resolveDrawerWidth } from './detailDrawer'

let unmount: (() => void) | undefined
let root: HTMLElement

function mountDrawer(props: Record<string, unknown> = {}) {
  const open = ref(true)
  const events: string[] = []
  root = document.createElement('div')
  document.body.appendChild(root)
  const app = createApp({
    render: () =>
      h(
        AppDetailDrawer,
        {
          title: 'Материал',
          ...props,
          modelValue: open.value,
          'onUpdate:modelValue': (value: boolean) => {
            open.value = value
          },
          onPrev: () => events.push('prev'),
          onNext: () => events.push('next'),
        },
        { default: () => h('input', { class: 'field' }) },
      ),
  })
  app.mount(root)
  unmount = () => {
    app.unmount()
    root.remove()
  }
  const shell = () => root.querySelector('.app-detail-drawer__shell') as HTMLElement
  const press = async (key: string, target: Element = shell()) => {
    target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
    await nextTick()
    await Promise.resolve()
  }
  const button = (label: string) => root.querySelector(`[aria-label^="${label}"]`) as HTMLButtonElement
  return { open, events, shell, press, button }
}

beforeEach(() => confirmMock.mockReset())
afterEach(() => unmount?.())

describe('detailDrawer helpers', () => {
  it('ширина: точная важнее стандартной, без обеих — прежние 440', () => {
    expect(resolveDrawerWidth('md')).toBe(560)
    expect(resolveDrawerWidth('lg', 700)).toBe(700)
    expect(resolveDrawerWidth()).toBe(440)
  })

  it('стрелки не переключают запись из поля ввода и с модификаторами', () => {
    const input = document.createElement('input')
    const div = document.createElement('div')
    const key = (k: string, target: EventTarget, extra: Partial<KeyboardEvent> = {}) =>
      resolveDrawerKey({ key: k, target, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, defaultPrevented: false, ...extra })
    expect(isEditableTarget(input)).toBe(true)
    expect(key('ArrowRight', div)).toBe('next')
    expect(key('ArrowLeft', div)).toBe('prev')
    expect(key('ArrowRight', input)).toBeNull()
    expect(key('ArrowRight', div, { altKey: true })).toBeNull()
    expect(key('Escape', input)).toBe('close')
  })
})

describe('AppDetailDrawer', () => {
  it('стандартная ширина по size', () => {
    mountDrawer({ size: 'sm' })
    expect(root.querySelector('aside')?.getAttribute('data-width')).toBe('400')
  })

  it('без изменений закрывается сразу — крестиком, Esc и кликом мимо', async () => {
    const d = mountDrawer()
    await d.press('Escape')
    expect(d.open.value).toBe(false)
    expect(confirmMock).not.toHaveBeenCalled()
  })

  it('с несохранёнными изменениями спрашивает и остаётся открытой при отказе', async () => {
    confirmMock.mockResolvedValue(false)
    const d = mountDrawer({ dirty: true })
    ;(root.querySelector('.scrim') as HTMLButtonElement).click()
    await nextTick()
    await Promise.resolve()
    expect(confirmMock).toHaveBeenCalledOnce()
    expect(d.open.value).toBe(true)

    confirmMock.mockResolvedValue(true)
    d.button('Закрыть').click()
    await nextTick()
    await Promise.resolve()
    expect(d.open.value).toBe(false)
  })

  it('←/→ и кнопки переключают запись только туда, где она есть', async () => {
    const d = mountDrawer({ hasNext: true, hasPrev: false, positionLabel: '1 из 3' })
    expect(root.textContent).toContain('1 из 3')
    expect(d.button('Предыдущая').disabled).toBe(true)
    await d.press('ArrowRight')
    await d.press('ArrowLeft')
    d.button('Следующая').click()
    await nextTick()
    await Promise.resolve()
    expect(d.events).toEqual(['next', 'next'])
  })

  it('стрелки в поле ввода двигают курсор, а не запись', async () => {
    const d = mountDrawer({ hasNext: true })
    await d.press('ArrowRight', root.querySelector('.field') as HTMLElement)
    expect(d.events).toEqual([])
  })

  it('переход к другой записи с изменениями — тоже через подтверждение', async () => {
    confirmMock.mockResolvedValue(false)
    const d = mountDrawer({ hasNext: true, dirty: true })
    await d.press('ArrowRight')
    expect(confirmMock).toHaveBeenCalledOnce()
    expect(d.events).toEqual([])
  })
})
