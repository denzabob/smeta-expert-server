<template>
  <!-- Поле суммы: два знака после запятой, «₽», по умолчанию без отрицательных (блок 4.2) -->
  <AppNumberField
    v-bind="$attrs"
    :model-value="modelValue"
    :decimals="2"
    :fixed-decimals="2"
    :min="allowNegative ? undefined : 0"
    :suffix="suffix"
    @update:model-value="emit('update:modelValue', $event)"
  />
</template>

<script setup lang="ts">
import AppNumberField from './AppNumberField.vue'

defineOptions({ inheritAttrs: false })

withDefaults(
  defineProps<{
    modelValue: number | null | undefined
    /** Разрешить отрицательные суммы (корректировки, скидки) */
    allowNegative?: boolean
    suffix?: string
  }>(),
  { allowNegative: false, suffix: '₽' },
)

const emit = defineEmits<{ (e: 'update:modelValue', value: number | null): void }>()
</script>
