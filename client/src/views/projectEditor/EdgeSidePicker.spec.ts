// @vitest-environment jsdom
import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import EdgeSidePicker from './EdgeSidePicker.vue'

let unmount: (() => void) | undefined
afterEach(() => unmount?.())

function mountPicker(initial: string | null, extra: Record<string, unknown> = {}) {
  const scheme = ref<string | null>(initial)
  const emitted: string[] = []
  const root = document.createElement('div')
  const app = createApp({
    render: () =>
      h(EdgeSidePicker, {
        scheme: scheme.value,
        width: 500,
        length: 600,
        ...extra,
        'onUpdate:scheme': (value: string) => {
          emitted.push(value)
          scheme.value = value
        },
      }),
  })
  app.mount(root)
  unmount = () => app.unmount()
  const side = (name: string) => root.querySelector(`.edge-picker__side--${name}`) as HTMLButtonElement
  const click = async (name: string) => {
    side(name).click()
    await nextTick()
  }
  const active = () =>
    ['top', 'right', 'bottom', 'left'].filter((name) => side(name).getAttribute('aria-pressed') === 'true')
  return { root, scheme, emitted, side, click, active }
}

describe('EdgeSidePicker', () => {
  it('показывает стороны текущей схемы', () => {
    const p = mountPicker('П')
    expect(p.active()).toEqual(['top', 'right', 'left'])
  })

  it('нажатие на сторону добавляет и убирает кромку, отдавая существующую схему', async () => {
    const p = mountPicker('none')
    await p.click('top')
    await p.click('bottom')
    await p.click('left')
    expect(p.emitted).toEqual(['long_one', '=', null].filter(Boolean))
    expect(p.root.querySelector('[role="alert"]')?.textContent).toContain('не поддерживаются')
    expect(p.active()).toEqual(['top', 'bottom'])

    // Убираем верх, затем добавляем обе короткие: низ + левая + правая = «П»
    await p.click('top')
    await p.click('left')
    await p.click('right')
    expect(p.emitted.slice(-3)).toEqual(['long_one', 'L', 'П'])
    expect(p.active()).toEqual(['right', 'bottom', 'left'])
    expect(p.root.querySelector('[role="alert"]')).toBeNull()
  })

  it('держит выбранные стороны, а не «каноническую» раскладку схемы', async () => {
    const p = mountPicker('none')
    await p.click('top')
    // long_one по умолчанию рисуется снизу, но человек выбрал верх
    expect(p.scheme.value).toBe('long_one')
    expect(p.active()).toEqual(['top'])
  })

  it('схема, изменённая извне (через список), перерисовывает стороны', async () => {
    const p = mountPicker('L')
    p.scheme.value = 'O'
    await nextTick()
    expect(p.active()).toEqual(['top', 'right', 'bottom', 'left'])
  })

  it('подписи сторон называют действие и длину стороны', () => {
    const p = mountPicker('=')
    expect(p.side('top').getAttribute('aria-label')).toBe('Убрать кромку: верхняя сторона по длине, 600 мм')
    expect(p.side('left').getAttribute('aria-label')).toBe('Добавить кромку: левая сторона по ширине, 500 мм')
  })

  it('недоступна, если отключена', () => {
    const p = mountPicker('O', { disabled: true })
    expect(p.side('top').disabled).toBe(true)
  })
})
