<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { isAxiosError } from 'axios'
import {
  platePurchaseModeLabels, projectMaterialPricesApi,
  type PlatePurchaseMode, type PlatePurchaseRule, type ProjectMaterialPrice, type ProjectMaterialPriceTarget,
} from '@/api/projectMaterialPrices'

const props = defineProps<{
  projectId: string | number
  target: ProjectMaterialPriceTarget | null
  current: PlatePurchaseRule | null
  projectAreaMode: boolean
}>()
const emit = defineEmits<{
  close: []
  changed: [target: ProjectMaterialPriceTarget, pin: ProjectMaterialPrice]
}>()

const mode = ref<PlatePurchaseMode | 'project'>('project')
const reason = ref('')
const minSheets = ref<number | string>('')
const saving = ref(false)
const error = ref('')
const modes = computed(() => [
  { title: `Как в проекте · ${props.projectAreaMode ? 'по площади' : 'по листам'}`, value: 'project' },
  ...Object.entries(platePurchaseModeLabels).map(([value, title]) => ({ title, value })),
])
const valid = computed(() => mode.value === 'project' || Boolean(reason.value.trim()) && (
  mode.value !== 'min_lot' || (
    Number.isInteger(Number(minSheets.value)) && Number(minSheets.value) >= 1 && Number(minSheets.value) <= 1000000
  )
))

watch(() => props.target, target => {
  if (!target) return
  mode.value = props.current?.mode ?? 'project'
  reason.value = props.current?.reason ?? ''
  minSheets.value = props.current?.mode === 'min_lot' ? props.current.min_sheets : ''
  error.value = ''
})

async function save() {
  const target = props.target
  if (!target || !valid.value || saving.value) return
  const rule: PlatePurchaseRule | null = mode.value === 'project' ? null : mode.value === 'min_lot'
    ? { mode: mode.value, reason: reason.value.trim(), min_sheets: Number(minSheets.value) }
    : { mode: mode.value, reason: reason.value.trim() }
  error.value = ''
  saving.value = true
  try {
    const pin = await projectMaterialPricesApi.setPlatePurchaseRule(props.projectId, target.materialId, rule)
    emit('changed', target, pin)
    emit('close')
  } catch (cause) {
    error.value = isAxiosError(cause) && typeof cause.response?.data?.message === 'string'
      ? cause.response.data.message : 'Не удалось сохранить режим закупки.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <v-dialog :model-value="!!target" :persistent="saving" max-width="520"
    @update:model-value="open => { if (!open) emit('close') }">
    <v-card title="Режим закупки плиты" :subtitle="target?.name">
      <v-form @submit.prevent="save">
        <v-card-text>
          <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-3">{{ error }}</v-alert>
          <v-select v-model="mode" :items="modes" label="Способ расчёта" density="compact" :disabled="saving" />
          <v-text-field v-if="mode === 'min_lot'" v-model="minSheets" label="Минимальное число листов"
            type="number" min="1" max="1000000" step="1" density="compact" :disabled="saving" />
          <v-textarea v-if="mode !== 'project'" v-model="reason" label="Обоснование для отчёта" required
            :maxlength="1000" rows="2" auto-grow density="compact" :disabled="saving"
            placeholder="Например, для замены одной детали требуется купить целый лист" />
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="saving" @click="emit('close')">Отмена</v-btn>
          <v-btn type="submit" color="primary" variant="flat" :loading="saving" :disabled="!valid">Сохранить</v-btn>
        </v-card-actions>
      </v-form>
    </v-card>
  </v-dialog>
</template>
