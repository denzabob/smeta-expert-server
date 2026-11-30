<template>
  <div class="import-items-table">
    <AppStateBlock
      v-if="loading"
      title="Загрузка строк"
      description="Получаем строки выбранного импорта."
      loading
      density="compact"
    />

    <AppStateBlock
      v-else-if="error"
      title="Не удалось загрузить строки"
      :description="error"
      icon="mdi-alert-circle-outline"
      tone="error"
      density="compact"
    />

    <AppStateBlock
      v-else-if="items.length === 0"
      title="Строки не найдены"
      description="В этом импорте нет строк для привязки."
      icon="mdi-table-off"
      density="compact"
    />

    <div v-if="!loading && !error && confidentCount > 0" class="import-items-table__bulk">
      <span>
        Совпадают с прошлыми привязками: {{ confidentCount }} {{ pluralRows(confidentCount) }}
      </span>
      <v-btn
        color="primary"
        variant="tonal"
        size="small"
        prepend-icon="mdi-link-variant"
        :loading="bulkBinding"
        @click="bindConfident"
      >
        Привязать уверенные
      </v-btn>
      <span v-if="bulkMessage" class="import-items-table__bulk-message">{{ bulkMessage }}</span>
    </div>

    <v-table v-if="!loading && !error && items.length > 0" density="compact" class="import-items-table__table">
      <thead>
        <tr>
          <th>Название</th>
          <th class="text-right">Цена</th>
          <th>Ед.</th>
          <th>Статус</th>
          <th>Действие</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="item in items" :key="item.id">
          <td class="import-items-table__name">{{ item.name }}</td>
          <td class="text-right">{{ formatValue(item.value) }}</td>
          <td>{{ item.unit }}</td>
          <td>
            <StatusChip
              :status="item.status"
              :label="statusLabel(item.status)"
              :color="statusColor(item.status)"
              size="x-small"
            />
          </td>
          <td class="import-items-table__actions">
            <template v-if="item.status === 'pending'">
              <div class="import-items-table__pending">
                <div v-if="item.suggestions?.length" class="import-items-table__suggestions">
                  <span class="import-items-table__suggestions-label">Похоже на:</span>
                  <v-chip
                    v-for="suggestion in item.suggestions"
                    :key="`${suggestion.operation_id ?? 'c'}-${suggestion.catalog_operation_id ?? 'o'}`"
                    size="small"
                    :color="suggestion.score >= 90 ? 'success' : suggestion.reason === 'catalog' ? 'info' : undefined"
                    variant="tonal"
                    :disabled="isRowBusy(item.id)"
                    :title="suggestionHint(suggestion)"
                    @click="applySuggestion(item, suggestion)"
                  >
                    <v-icon start size="14" :icon="suggestion.reason === 'catalog' ? 'mdi-book-open-variant' : suggestion.reason.startsWith('previous') ? 'mdi-history' : 'mdi-text-search'" />
                    {{ suggestion.name }} · {{ suggestion.unit || '—' }}
                    <span class="import-items-table__suggestion-meta">
                      {{ reasonLabel(suggestion) }}<template v-if="suggestion.unit_status !== 'same'"> · {{ unitStatusLabel(suggestion) }}</template>
                    </span>
                  </v-chip>
                </div>

                <v-select
                  :model-value="selectedOperationIds[item.id] ?? null"
                  :items="operationOptions"
                  :loading="operationsLoading"
                  item-title="title"
                  item-value="value"
                  label="Выбрать операцию"
                  density="comfortable"
                  variant="outlined"
                  hide-details
                  clearable
                  :disabled="isRowBusy(item.id)"
                  @update:model-value="setSelectedOperation(item.id, $event)"
                />

                <div class="import-items-table__pending-actions">
                  <v-btn
                    color="primary"
                    variant="flat"
                    size="small"
                    :disabled="!selectedOperationIds[item.id] || isRowBusy(item.id)"
                    :loading="isBinding(item.id)"
                    @click="bindItem(item)"
                  >
                    Привязать
                  </v-btn>

                  <v-btn
                    variant="text"
                    size="small"
                    color="secondary"
                    :disabled="isRowBusy(item.id)"
                    :loading="isIgnoring(item.id)"
                    @click="ignoreItem(item)"
                  >
                    Игнор
                  </v-btn>
                </div>

                <div v-if="unitPrompts[item.id]" class="import-items-table__factor">
                  <v-text-field
                    v-model.number="unitPrompts[item.id]!.factor"
                    type="number"
                    min="0"
                    step="0.0001"
                    :label="`Сколько «${unitPrompts[item.id]!.operation_unit}» в одной «${unitPrompts[item.id]!.item_unit}»`"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                  <v-btn
                    size="small"
                    color="primary"
                    variant="tonal"
                    :disabled="!(Number(unitPrompts[item.id]!.factor) > 0) || isRowBusy(item.id)"
                    :loading="isBinding(item.id)"
                    @click="bindItem(item)"
                  >
                    Привязать с пересчётом
                  </v-btn>
                </div>

                <div v-if="rowErrors[item.id]" class="import-items-table__row-error">
                  {{ rowErrors[item.id] }}
                </div>
              </div>
            </template>

            <div v-else-if="item.status === 'linked'" class="import-items-table__linked">
              Привязано к: {{ item.operation_name || `операция #${item.operation_id}` }}
            </div>

            <div v-else class="import-items-table__ignored">
              Игнорировано
            </div>
          </td>
        </tr>
      </tbody>
    </v-table>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'

import api from '@/api/axios'
import AppStateBlock from '@/components/layout/AppStateBlock.vue'
import StatusChip from '@/components/layout/StatusChip.vue'

type ImportItemStatus = 'pending' | 'linked' | 'ignored'

export type ImportItemRow = {
  id: number
  import_id: number
  operation_id: number | null
  name: string
  value: number | null
  unit: string
  parsed_operation_hint: string | null
  status: ImportItemStatus
  operation_name?: string | null
  suggestions?: ImportSuggestion[]
}

export type ImportSuggestion = {
  operation_id: number | null
  catalog_operation_id: number | null
  name: string
  unit: string | null
  reason: 'previous_same_organization' | 'previous' | 'name' | 'catalog'
  score: number
  unit_status: 'same' | 'sheet' | 'factor'
  curated?: boolean
}

type OperationApiRow = {
  id: number
  name: string
  unit: string | null
  origin?: string | null
  user_id?: number | null
}

type OperationOption = {
  title: string
  value: number
}

type RowActionState = 'bind' | 'ignore' | null

const props = defineProps<{
  items: ImportItemRow[]
  loading?: boolean
  error?: string | null
}>()

const emit = defineEmits<{
  (event: 'updated', importId: number): void
}>()

const operationOptions = ref<OperationOption[]>([])
const operationsLoading = ref(false)
const selectedOperationIds = ref<Record<number, number | null>>({})
const rowErrors = ref<Record<number, string | null>>({})
const rowActionState = ref<Record<number, RowActionState>>({})

const hasPendingItems = computed(() => props.items.some((item) => item.status === 'pending'))

watch(
  () => props.items,
  (items) => {
    const knownIds = new Set(items.map((item) => item.id))

    items.forEach((item) => {
      if (!(item.id in selectedOperationIds.value)) {
        selectedOperationIds.value[item.id] = null
      }
      if (!(item.id in rowErrors.value)) {
        rowErrors.value[item.id] = null
      }
      if (!(item.id in rowActionState.value)) {
        rowActionState.value[item.id] = null
      }
    })

    Object.keys(selectedOperationIds.value).forEach((key) => {
      if (!knownIds.has(Number(key))) {
        delete selectedOperationIds.value[Number(key)]
      }
    })

    Object.keys(rowErrors.value).forEach((key) => {
      if (!knownIds.has(Number(key))) {
        delete rowErrors.value[Number(key)]
      }
    })

    Object.keys(rowActionState.value).forEach((key) => {
      if (!knownIds.has(Number(key))) {
        delete rowActionState.value[Number(key)]
      }
    })
  },
  { immediate: true }
)

watch(
  hasPendingItems,
  (value) => {
    if (value && operationOptions.value.length === 0 && !operationsLoading.value) {
      void fetchOperations()
    }
  },
  { immediate: true }
)

onMounted(() => {
  if (hasPendingItems.value && operationOptions.value.length === 0) {
    void fetchOperations()
  }
})

function statusLabel(status: ImportItemStatus): string {
  if (status === 'linked') return 'Привязано'
  if (status === 'ignored') return 'Игнор'
  return 'Не обработано'
}

function statusColor(status: ImportItemStatus): string {
  if (status === 'linked') return 'success'
  if (status === 'ignored') return 'default'
  return 'warning'
}

function formatValue(value: number | null): string {
  if (typeof value !== 'number') return '—'
  return new Intl.NumberFormat('ru-RU', {
    maximumFractionDigits: 2,
  }).format(value)
}

function setSelectedOperation(itemId: number, value: unknown): void {
  selectedOperationIds.value[itemId] = typeof value === 'number' ? value : null
  rowErrors.value[itemId] = null
}

function isRowBusy(itemId: number): boolean {
  return rowActionState.value[itemId] !== null
}

function isBinding(itemId: number): boolean {
  return rowActionState.value[itemId] === 'bind'
}

function isIgnoring(itemId: number): boolean {
  return rowActionState.value[itemId] === 'ignore'
}

async function fetchOperations(): Promise<void> {
  operationsLoading.value = true
  try {
    const response = await api.get('/api/operations')
    const rows = Array.isArray(response.data) ? (response.data as OperationApiRow[]) : []

    operationOptions.value = rows
      .filter((row) => row.origin === 'user' && row.user_id !== null)
      .map((row) => ({
        title: `${row.name} · ${row.unit || '—'}`,
        value: row.id,
      }))
  } catch {
    operationOptions.value = []
  } finally {
    operationsLoading.value = false
  }
}

// Units of the row and the operation differ: ask for the conversion factor.
const unitPrompts = ref<Record<number, { item_unit: string; operation_unit: string; factor: number | null } | null>>({})

async function bindItem(item: ImportItemRow): Promise<void> {
  const operationId = selectedOperationIds.value[item.id]
  if (!operationId) return

  rowErrors.value[item.id] = null
  rowActionState.value[item.id] = 'bind'
  const prompt = unitPrompts.value[item.id]
  const factor = prompt && Number(prompt.factor) > 0 ? Number(prompt.factor) : null

  try {
    await api.post(`/api/price-import-items/${item.id}/bind`, {
      operation_id: operationId,
      ...(factor ? { conversion_factor: factor } : {}),
    })
    unitPrompts.value[item.id] = null
    emit('updated', item.import_id)
  } catch (error: unknown) {
    const status =
      typeof error === 'object' && error !== null ? (error as { response?: { status?: number } }).response?.status : undefined
    const message =
      typeof error === 'object' && error !== null
        ? (error as { response?: { data?: { message?: string } } }).response?.data?.message
        : undefined
    const data =
      typeof error === 'object' && error !== null
        ? (error as { response?: { data?: { code?: string; item_unit?: string; operation_unit?: string } } }).response?.data
        : undefined

    if (status === 422 && data?.code === 'unit_mismatch') {
      unitPrompts.value[item.id] = {
        item_unit: data.item_unit ?? '',
        operation_unit: data.operation_unit ?? '',
        factor: null,
      }
      rowErrors.value[item.id] = 'Единицы различаются: укажите коэффициент пересчёта'
    } else if (status === 422) {
      rowErrors.value[item.id] = 'Единицы не совпадают с операцией'
      if (typeof message === 'string' && !message.toLowerCase().includes('единиц')) {
        rowErrors.value[item.id] = message
      }
    } else {
      rowErrors.value[item.id] = 'Не удалось привязать строку'
    }
  } finally {
    rowActionState.value[item.id] = null
  }
}

// Same rule as the backend bulk bind: a previous binding that needs no conversion factor.
function isConfident(item: ImportItemRow): boolean {
  const best = item.suggestions?.[0]
  return item.status === 'pending' && !!best?.operation_id && best.score >= 90 && best.unit_status !== 'factor'
}

const confidentCount = computed(() => props.items.filter(isConfident).length)
const bulkBinding = ref(false)
const bulkMessage = ref<string | null>(null)

function pluralRows(count: number): string {
  const mod10 = count % 10
  const mod100 = count % 100
  if (mod10 === 1 && mod100 !== 11) return 'строка'
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return 'строки'
  return 'строк'
}

function reasonLabel(suggestion: ImportSuggestion): string {
  if (suggestion.reason === 'previous_same_organization') return 'прошлая привязка этой организации'
  if (suggestion.reason === 'previous') return 'прошлая привязка'
  if (suggestion.reason === 'catalog') return suggestion.curated ? 'из каталога (проверено)' : 'из каталога'
  return `похоже по названию ${suggestion.score}%`
}

function unitStatusLabel(suggestion: ImportSuggestion): string {
  return suggestion.unit_status === 'sheet' ? 'пересчёт листа в м²' : 'нужен коэффициент'
}

function suggestionHint(suggestion: ImportSuggestion): string {
  const action = suggestion.reason === 'catalog' ? 'Добавить операцию из каталога и привязать' : 'Привязать к этой операции'
  return `${action} (${reasonLabel(suggestion)})`
}

async function applySuggestion(item: ImportItemRow, suggestion: ImportSuggestion): Promise<void> {
  rowErrors.value[item.id] = null
  let operationId = suggestion.operation_id

  if (!operationId && suggestion.catalog_operation_id) {
    rowActionState.value[item.id] = 'bind'
    try {
      const response = await api.post(`/api/operation-catalog/${suggestion.catalog_operation_id}/adopt`)
      operationId = Number(response.data?.id) || null
      void fetchOperations()
    } catch {
      rowErrors.value[item.id] = 'Не удалось добавить операцию из каталога'
    } finally {
      rowActionState.value[item.id] = null
    }
  }

  if (!operationId) return
  if (!operationOptions.value.some((option) => option.value === operationId)) {
    operationOptions.value = [...operationOptions.value, { title: `${suggestion.name} · ${suggestion.unit || '—'}`, value: operationId }]
  }
  selectedOperationIds.value[item.id] = operationId
  unitPrompts.value[item.id] = null
  await bindItem(item)
}

async function bindConfident(): Promise<void> {
  const importId = props.items[0]?.import_id
  if (!importId) return

  bulkBinding.value = true
  bulkMessage.value = null
  try {
    const response = await api.post(`/api/price-imports/${importId}/bind-suggested`)
    const bound = Number(response.data?.bound ?? 0)
    bulkMessage.value = `Привязано: ${bound}`
    emit('updated', importId)
  } catch {
    bulkMessage.value = 'Не удалось привязать строки'
  } finally {
    bulkBinding.value = false
  }
}

async function ignoreItem(item: ImportItemRow): Promise<void> {
  rowErrors.value[item.id] = null
  rowActionState.value[item.id] = 'ignore'

  try {
    await api.post(`/api/price-import-items/${item.id}/ignore`)
    emit('updated', item.import_id)
  } catch {
    rowErrors.value[item.id] = 'Не удалось отметить строку как игнор'
  } finally {
    rowActionState.value[item.id] = null
  }
}
</script>

<style scoped>
.import-items-table__bulk {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--ds-space-8);
  margin-bottom: var(--ds-space-10);
  font-size: 13px;
  color: var(--ds-text-secondary);
}

.import-items-table__bulk-message {
  color: var(--ds-text-primary);
}

.import-items-table__suggestions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.import-items-table__suggestions :deep(.v-chip) {
  height: auto;
  min-height: 24px;
  max-width: 100%;
  padding-block: 2px;
  white-space: normal;
}

.import-items-table__suggestions-label {
  font-size: 12px;
  color: var(--ds-text-secondary);
}

.import-items-table__suggestion-meta {
  margin-left: 6px;
  font-size: 11px;
  opacity: 0.75;
}

.import-items-table__factor {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 6px;
}

.import-items-table {
  width: 100%;
  min-width: 0;
  overflow-x: auto;
}

.import-items-table__table {
  border: 1px solid var(--ds-border-color);
  border-radius: var(--ds-radius-16);
  overflow: hidden;
  background: rgba(var(--v-theme-surface-container-lowest), 0.8);
  min-width: 720px;
}

.import-items-table__name {
  font-weight: 600;
  color: var(--ds-text-primary);
}

.import-items-table__actions {
  min-width: 320px;
}

.import-items-table__pending {
  display: grid;
  gap: var(--ds-space-8);
  padding: var(--ds-space-10) 0;
}

.import-items-table__pending-actions {
  display: flex;
  gap: var(--ds-space-8);
  align-items: center;
  flex-wrap: wrap;
}

.import-items-table__row-error {
  font-size: 12px;
  line-height: 1.4;
  color: rgb(var(--v-theme-error));
}

.import-items-table__linked,
.import-items-table__ignored {
  font-size: 13px;
  color: var(--ds-text-secondary);
}

@media (max-width: 960px) {
  .import-items-table__actions {
    min-width: 240px;
  }
}
</style>
