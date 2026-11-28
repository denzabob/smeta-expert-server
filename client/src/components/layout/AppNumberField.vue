<template>
  <!--
    Поле числа (дорожная карта, блок 4.2; концепция §4).
    Ввод с «,» и «.», цифровая клавиатура на телефоне, колесо мыши значение не меняет,
    вне фокуса — разделитель тысяч. v-model — число или null, не строка.
  -->
  <v-text-field
    v-bind="$attrs"
    :model-value="text"
    type="text"
    :inputmode="isInteger ? 'numeric' : 'decimal'"
    autocomplete="off"
    :suffix="suffix"
    :rules="fieldRules"
    class="app-number-field"
    @update:model-value="onInput"
    @update:focused="onFocus"
    @keydown.enter="commit"
  />
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { formatForEditing, formatNumber, parseDecimal, roundHalfAwayFromZero } from '@/utils/numberFormat'

defineOptions({ inheritAttrs: false })

type NumberRule = (value: number | null) => true | string

const props = withDefaults(
  defineProps<{
    modelValue: number | null | undefined
    /** Знаков после запятой: значение округляется до них при выходе из поля. undefined — без ограничения */
    decimals?: number
    /** Всегда показывать столько знаков вне фокуса (деньги — 2) */
    fixedDecimals?: number
    /** Только целые числа */
    integer?: boolean
    min?: number
    max?: number
    required?: boolean
    /** Единица после числа: «мм», «₽», «ч», «%» */
    suffix?: string
    /** Дополнительные правила — получают уже число (или null), а не строку */
    rules?: NumberRule[]
  }>(),
  {
    decimals: undefined,
    fixedDecimals: 0,
    integer: false,
    min: undefined,
    max: undefined,
    required: false,
    suffix: undefined,
    rules: () => [],
  },
)

const emit = defineEmits<{ (e: 'update:modelValue', value: number | null): void }>()

const isInteger = computed(() => props.integer || props.decimals === 0)
const maxDecimals = computed(() => (isInteger.value ? 0 : props.decimals))

const focused = ref(false)
/** Текст, который пользователь видит во время ввода */
const draft = ref(formatForEditing(props.modelValue ?? null))

function formatDisplay(value: number | null | undefined): string {
  if (value === null || value === undefined) return ''
  return formatNumber(value, {
    minFraction: props.fixedDecimals,
    // В целом поле показываем дробь как есть, чтобы ошибка «Введите целое число» была видна
    maxFraction: isInteger.value ? 6 : (maxDecimals.value ?? 6),
    empty: '',
  })
}

const text = computed(() => (focused.value ? draft.value : formatDisplay(props.modelValue)))

// Значение поменяли снаружи — обновить черновик, если он с ним уже не совпадает
watch(
  () => props.modelValue,
  (value) => {
    if (parseDecimal(draft.value) !== (value ?? null)) draft.value = formatForEditing(value ?? null)
  },
)

function round(value: number): number {
  // Дробь в целом поле не округляем молча (12,5 мм → 13 мм) — правило покажет ошибку
  if (maxDecimals.value === undefined || isInteger.value) return value
  return roundHalfAwayFromZero(value, maxDecimals.value)
}

function onInput(raw: string | null) {
  draft.value = raw ?? ''
  const parsed = parseDecimal(draft.value)
  // Непустой мусор — не отправляем, правило ниже покажет ошибку
  if (parsed === null && draft.value.trim() !== '') return
  if (parsed !== (props.modelValue ?? null)) emit('update:modelValue', parsed)
}

/** Выход из поля или Enter: округлить до разрешённых знаков и показать аккуратно */
function commit() {
  const parsed = parseDecimal(draft.value)
  if (parsed === null) return
  const rounded = round(parsed)
  if (rounded !== props.modelValue) emit('update:modelValue', rounded)
  draft.value = formatForEditing(rounded)
}

function onFocus(isFocused: boolean) {
  if (isFocused) {
    draft.value = formatForEditing(props.modelValue ?? null)
  } else {
    commit()
  }
  focused.value = isFocused
}

const fieldRules = computed(() => [
  (raw: string) => {
    const value = parseDecimal(raw ?? '')
    if ((raw ?? '').trim() !== '' && value === null) return 'Введите число'
    if (value === null) return props.required ? 'Обязательное поле' : true
    if (isInteger.value && !Number.isInteger(value)) return 'Введите целое число'
    if (props.min !== undefined && value < props.min) return `Не меньше ${formatNumber(props.min)}`
    if (props.max !== undefined && value > props.max) return `Не больше ${formatNumber(props.max)}`
    for (const rule of props.rules) {
      const result = rule(value)
      if (result !== true) return result
    }
    return true
  },
])
</script>

<style scoped>
/* Числа выравниваются по правому краю и одинаковой ширины цифр — столбцы читаются */
.app-number-field :deep(input) {
  font-variant-numeric: tabular-nums;
  text-align: right;
}

.app-number-field :deep(.v-text-field__suffix) {
  padding-inline-start: 4px;
}
</style>
