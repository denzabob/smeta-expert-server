<template>
  <section class="expert-panel expert-payment">
    <div class="expert-payment__header">
      <div class="expert-panel__title"><v-icon icon="mdi-cash-multiple" size="20" /> Стоимость и оплата</div>
      <v-btn size="small" variant="text" @click="beginEdit">Редактировать</v-btn>
    </div>

    <dl class="expert-payment__details">
      <dt>Сумма по договору или определению</dt><dd>{{ amountLabel(project.cost) }}</dd>
      <dt>Депозит</dt><dd>{{ amountLabel(project.depositAmount) }}</dd>
      <dt>Статус оплаты</dt><dd>{{ statusLabel(project.paymentStatus) }}</dd>
      <dt>Счёт</dt>
      <dd>
        <template v-if="invoiceMaterial">
          <span>{{ invoiceMaterial.name }}</span>
          <v-btn size="x-small" variant="text" prepend-icon="mdi-download" @click="downloadInvoice">Скачать</v-btn>
        </template>
        <span v-else>Не прикреплён</span>
      </dd>
    </dl>
    <v-alert v-if="downloadError" type="error" variant="tonal" density="compact">{{ downloadError }}</v-alert>

    <v-dialog v-model="open" :persistent="busy" max-width="560">
      <v-card>
        <v-card-title>Стоимость и оплата</v-card-title>
        <v-card-text>
          <v-text-field v-model="draft.cost" type="number" min="0" step="0.01" label="Сумма по договору или определению" variant="outlined" />
          <v-text-field v-model="draft.depositAmount" type="number" min="0" step="0.01" label="Депозит" variant="outlined" />
          <v-select
            v-model="draft.paymentStatus"
            :items="paymentStatuses"
            item-title="title"
            item-value="value"
            label="Статус оплаты"
            clearable
            variant="outlined"
          />
          <v-select
            v-model="draft.invoiceMaterialId"
            :items="invoiceMaterials"
            item-title="name"
            item-value="id"
            label="Счёт из материалов дела"
            hint="Выберите документ или скан, загруженный в это дело"
            persistent-hint
            clearable
            variant="outlined"
          />
          <v-alert v-if="error" type="error" variant="tonal" density="compact">{{ error }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="busy" @click="open = false">Отмена</v-btn>
          <v-btn color="primary" :loading="busy" @click="save">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </section>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { expertApi, mapExpertApiError } from '../api'
import { useExpertMaterialTransfers } from '../composables/useExpertMaterialTransfers'
import type { ExpertPaymentDetails, ExpertPaymentStatus, ExpertProject } from '../types'

const props = defineProps<{ project: ExpertProject }>()
const emit = defineEmits<{ saved: [ExpertPaymentDetails] }>()
const transfers = useExpertMaterialTransfers()
const open = ref(false)
const busy = ref(false)
const error = ref('')
const downloadError = ref('')
const draft = reactive({ cost: '', depositAmount: '', paymentStatus: '' as ExpertPaymentStatus | '', invoiceMaterialId: '' })
const paymentStatuses = [
  { value: 'unpaid', title: 'Не оплачено' },
  { value: 'partial', title: 'Оплачено частично' },
  { value: 'paid', title: 'Оплачено' },
]
const invoiceMaterials = computed(() => props.project.materials.filter((material) => material.kind === 'document' || material.kind === 'image'))
const invoiceMaterial = computed(() => props.project.materials.find((material) => material.id === props.project.invoiceMaterialId))

function amountLabel(value?: number): string {
  return value === undefined ? 'Не указана' : new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)
}

function statusLabel(value?: ExpertPaymentStatus): string {
  return paymentStatuses.find((status) => status.value === value)?.title ?? 'Не указан'
}

function beginEdit() {
  draft.cost = props.project.cost === undefined ? '' : String(props.project.cost)
  draft.depositAmount = props.project.depositAmount === undefined ? '' : String(props.project.depositAmount)
  draft.paymentStatus = props.project.paymentStatus ?? ''
  draft.invoiceMaterialId = props.project.invoiceMaterialId ?? ''
  error.value = ''
  open.value = true
}

function amountOrNull(value: string): number | null {
  return value.trim() === '' ? null : Number(value)
}

async function save() {
  const cost = amountOrNull(draft.cost)
  const depositAmount = amountOrNull(draft.depositAmount)
  if ((cost !== null && (!Number.isFinite(cost) || cost < 0))
    || (depositAmount !== null && (!Number.isFinite(depositAmount) || depositAmount < 0))) {
    error.value = 'Укажите неотрицательную числовую сумму.'
    return
  }

  busy.value = true
  error.value = ''
  try {
    const saved = await expertApi.updateProjectPayments(props.project.id, {
      cost,
      depositAmount,
      paymentStatus: draft.paymentStatus || null,
      invoiceMaterialId: draft.invoiceMaterialId || null,
    })
    emit('saved', saved)
    open.value = false
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    error.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    busy.value = false
  }
}

async function downloadInvoice() {
  if (!invoiceMaterial.value) return
  downloadError.value = ''
  const result = await transfers.downloadMaterial(invoiceMaterial.value)
  if (!result.ok && !result.ignored) downloadError.value = mapExpertApiError(result.error).message
}
</script>

<style scoped>
.expert-payment__header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.expert-payment__header .expert-panel__title { margin-bottom: 14px; }
.expert-payment__details { display: grid; grid-template-columns: minmax(190px, 1fr) 1fr; gap: 9px 14px; }
.expert-payment__details dt { color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .78rem; }
.expert-payment__details dd { display: flex; align-items: center; gap: 4px; margin: 0; font-size: .8rem; font-weight: 600; overflow-wrap: anywhere; }
@media (max-width: 600px) { .expert-payment__details { grid-template-columns: 1fr; gap: 4px; } .expert-payment__details dd { margin-bottom: 8px; } }
</style>
