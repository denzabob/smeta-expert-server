<script setup lang="ts">
import AppNumberField from '@/components/layout/AppNumberField.vue'

defineProps<{ unit?: string; disabled?: boolean }>()
const minOrderQty = defineModel<number | null>('minOrderQty')
const orderStep = defineModel<number | null>('orderStep')
</script>

<template>
  <div class="text-subtitle-2 mb-2">Условия закупки</div>
  <v-row dense>
    <v-col cols="12" sm="6">
      <AppNumberField v-model="minOrderQty" label="Минимальная партия" :suffix="unit"
        :min="0.0001" :max="1000000000" :decimals="4" :disabled="disabled" />
    </v-col>
    <v-col cols="12" sm="6">
      <AppNumberField v-model="orderStep" label="Шаг заказа" :suffix="unit"
        :min="0.0001" :max="1000000000" :decimals="4" :disabled="disabled" />
    </v-col>
  </v-row>
</template>
