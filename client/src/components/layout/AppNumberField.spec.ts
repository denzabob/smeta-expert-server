// @vitest-environment jsdom
import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'

// Заглушка v-text-field: обычный input + вывод первой ошибки правил
vi.mock('vuetify/components/VTextField', () => ({
  VTextField: {
    props: ['modelValue', 'rules', 'suffix', 'inputmode'],
    emits: ['update:modelValue', 'update:focused'],
    computed: {
      error(): string {
        const self = this as unknown as { rules?: ((v: string) => true | string)[]; modelValue?: string }
        for (const rule of self.rules ?? []) {
          const result = rule(self.modelValue ?? '')
          if (result !== true) return result
        }
        return ''
      },
    },
    template: `
      <div>
        <input
          :value="modelValue"
          :inputmode="inputmode"
          :data-suffix="suffix"
          @focus="$emit('update:focused', true)"
          @blur="$emit('update:focused', false)"
          @input="$emit('update:modelValue', $event.target.value)"
        />
        <span class="error">{{ error }}</span>
      </div>
    `,
  },
}))

import AppNumberField from './AppNumberField.vue'
import AppMoneyField from './AppMoneyField.vue'

let unmount: (() => void) | undefined
afterEach(() => unmount?.())

function mountField(component: unknown, initial: number | null, props: Record<string, unknown> = {}) {
  const model = ref<number | null>(initial)
  const root = document.createElement('div')
  const app = createApp({
    render: () =>
      h(component as never, {
        ...props,
        modelValue: model.value,
        'onUpdate:modelValue': (value: number | null) => {
          model.value = value
        },
      }),
  })
  app.mount(root)
  unmount = () => app.unmount()
  const input = root.querySelector('input') as HTMLInputElement
  const error = () => root.querySelector('.error')?.textContent ?? ''
  const type = async (text: string) => {
    input.value = text
    input.dispatchEvent(new Event('input'))
    await nextTick()
  }
  const focus = async () => {
    input.dispatchEvent(new Event('focus'))
    await nextTick()
  }
  const blur = async () => {
    input.dispatchEvent(new Event('blur'))
    await nextTick()
  }
  return { model, input, error, type, focus, blur }
}

const plain = (s: string) => s.replace(/[  ]/g, ' ')

describe('AppNumberField', () => {
  it('вне фокуса — с разделителем тысяч, в фокусе — для правки, с запятой', async () => {
    const f = mountField(AppNumberField, 1234.5)
    expect(plain(f.input.value)).toBe('1 234,5')
    await f.focus()
    expect(f.input.value).toBe('1234,5')
  })

  it('принимает запятую и отдаёт число', async () => {
    const f = mountField(AppNumberField, null)
    await f.focus()
    await f.type('12,75')
    expect(f.model.value).toBe(12.75)
  })

  it('пустое поле — null; мусор не меняет значение и показывает ошибку', async () => {
    const f = mountField(AppNumberField, 5)
    await f.focus()
    await f.type('')
    expect(f.model.value).toBeNull()
    await f.type('12кг')
    expect(f.model.value).toBeNull()
    expect(f.error()).toBe('Введите число')
  })

  it('округляет до разрешённых знаков при выходе из поля', async () => {
    const f = mountField(AppNumberField, null, { decimals: 1 })
    await f.focus()
    await f.type('2,46')
    await f.blur()
    expect(f.model.value).toBe(2.5)
    expect(f.input.value).toBe('2,5')
  })

  it('проверяет границы, обязательность и целое', async () => {
    const f = mountField(AppNumberField, null, { min: 1, max: 10, required: true, integer: true })
    expect(f.error()).toBe('Обязательное поле')
    expect(f.input.inputMode).toBe('numeric')
    await f.focus()
    await f.type('0')
    expect(f.error()).toBe('Не меньше 1')
    await f.type('11')
    expect(f.error()).toBe('Не больше 10')
    await f.type('')
    await f.type('2,5')
    expect(f.error()).toBe('Введите целое число')
  })

  it('дополнительные правила получают число', async () => {
    const f = mountField(AppNumberField, null, { rules: [(v: number | null) => (v !== 7 ? true : 'Только не семь')] })
    await f.focus()
    await f.type('7')
    expect(f.error()).toBe('Только не семь')
  })

  it('дробь в целом поле не округляет молча, а показывает ошибку', async () => {
    const f = mountField(AppNumberField, null, { integer: true })
    await f.focus()
    await f.type('12,5')
    await f.blur()
    expect(f.model.value).toBe(12.5)
    expect(f.error()).toBe('Введите целое число')
  })
})

describe('AppMoneyField', () => {
  it('два знака, рубль, без отрицательных по умолчанию', async () => {
    const f = mountField(AppMoneyField, 1500)
    expect(plain(f.input.value)).toBe('1 500,00')
    expect(f.input.dataset.suffix).toBe('₽')
    expect(f.input.inputMode).toBe('decimal')
    await f.focus()
    await f.type('-3')
    expect(f.error()).toBe('Не меньше 0')
  })

  it('округляет копейки при выходе из поля', async () => {
    const f = mountField(AppMoneyField, null)
    await f.focus()
    await f.type('1,005')
    await f.blur()
    expect(f.model.value).toBe(1.01)
  })
})
