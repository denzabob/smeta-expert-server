<template>
  <v-dialog
    :model-value="modelValue"
    max-width="820"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <v-card>
      <v-card-title class="catalog-dialog__title">
        {{ mode === 'pick' ? 'Связать с операцией каталога' : 'Каталог операций' }}
      </v-card-title>
      <v-card-subtitle class="catalog-dialog__subtitle">
        <template v-if="mode === 'pick'">
          Выберите общую операцию, которая означает то же самое. Её общие цены смогут применяться к вашей операции.
        </template>
        <template v-else>
          Операции, опубликованные пользователями и проверенные администратором. Добавленная операция появится у вас и останется связанной с каталогом.
        </template>
      </v-card-subtitle>

      <v-card-text class="catalog-dialog__body">
        <div class="catalog-dialog__filters">
          <v-text-field
            v-model="search"
            prepend-inner-icon="mdi-magnify"
            label="Поиск по названию"
            variant="outlined"
            density="compact"
            hide-details
            clearable
          />
          <v-select
            v-model="kind"
            :items="kindOptions"
            item-title="label"
            item-value="value"
            label="Вид"
            variant="outlined"
            density="compact"
            hide-details
            clearable
            :disabled="mode === 'pick' && !!fixedKind"
            class="catalog-dialog__kind"
          />
        </div>

        <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-3">
          {{ error }}
        </v-alert>

        <div v-if="loading" class="catalog-dialog__state">
          <v-progress-circular indeterminate size="22" width="2" color="primary" />
        </div>
        <div v-else-if="!items.length" class="catalog-dialog__state text-medium-emphasis">
          Ничего не найдено
        </div>

        <v-list v-else density="compact" class="catalog-dialog__list">
          <v-list-item
            v-for="item in items"
            :key="item.id"
            class="catalog-dialog__item"
          >
            <v-list-item-title class="catalog-dialog__name">
              {{ item.name }}
            </v-list-item-title>
            <v-list-item-subtitle class="catalog-dialog__meta">
              <StatusChip
                size="x-small"
                :color="item.visibility === 'curated' ? 'success' : 'secondary'"
                variant="tonal"
              >
                {{ item.visibility === 'curated' ? 'Проверено' : 'Общая' }}
              </StatusChip>
              <span>{{ kindLabel(item.operation_kind) }}</span>
              <span>{{ item.unit || '—' }}</span>
              <span>Используют: {{ item.linked_count }}</span>
              <span v-if="item.is_own">Ваша операция</span>
            </v-list-item-subtitle>

            <template #append>
              <div class="catalog-dialog__actions">
                <template v-if="mode === 'pick'">
                  <v-btn
                    size="small"
                    variant="tonal"
                    color="primary"
                    :disabled="item.id === excludeId"
                    @click="emit('picked', item)"
                  >
                    Выбрать
                  </v-btn>
                </template>
                <template v-else>
                  <v-btn
                    v-if="item.is_own"
                    size="small"
                    variant="text"
                    disabled
                  >
                    Ваша
                  </v-btn>
                  <v-btn
                    v-else-if="item.my_operation_id"
                    size="small"
                    variant="text"
                    disabled
                  >
                    Уже у вас
                  </v-btn>
                  <v-btn
                    v-else
                    size="small"
                    variant="tonal"
                    color="primary"
                    :loading="pendingId === item.id"
                    @click="adopt(item)"
                  >
                    Добавить себе
                  </v-btn>
                </template>

                <v-menu v-if="isAdmin" location="bottom end">
                  <template #activator="{ props: menuProps }">
                    <v-btn v-bind="menuProps" icon="mdi-dots-vertical" size="small" variant="text" />
                  </template>
                  <v-list density="compact">
                    <v-list-item
                      :title="item.visibility === 'curated' ? 'Снять отметку «Проверено»' : 'Отметить «Проверено»'"
                      @click="toggleCurated(item)"
                    />
                    <v-list-item title="Объединить с другой…" @click="openMerge(item)" />
                  </v-list>
                </v-menu>
              </div>
            </template>
          </v-list-item>
        </v-list>

        <v-expand-transition>
          <div v-if="mergeSource" ref="mergePanel" class="catalog-dialog__merge">
            <div class="catalog-dialog__merge-title">
              Объединить «{{ mergeSource.name }}» с другой операцией каталога
            </div>
            <div class="catalog-dialog__merge-hint">
              Все связи пользователей перейдут на выбранную операцию, а «{{ mergeSource.name }}» станет личной операцией автора, связанной с ней.
            </div>
            <v-select
              v-model="mergeTargetId"
              :items="mergeTargets"
              item-title="name"
              item-value="id"
              label="Основная операция"
              variant="outlined"
              density="compact"
              hide-details
            />
            <div class="catalog-dialog__merge-actions">
              <v-btn variant="text" @click="mergeSource = null">Отмена</v-btn>
              <v-btn
                color="primary"
                variant="flat"
                :disabled="!mergeTargetId"
                :loading="pendingId === mergeSource.id"
                @click="confirmMerge"
              >
                Объединить
              </v-btn>
            </div>
          </div>
        </v-expand-transition>
      </v-card-text>

      <v-card-actions>
        <v-spacer />
        <v-btn variant="text" @click="emit('update:modelValue', false)">Закрыть</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { AxiosError } from 'axios'
import StatusChip from '@/components/layout/StatusChip.vue'
import { notifyByColor } from '@/composables/useNotify'
import { useAuthStore } from '@/stores/auth'
import { canAccessServiceConsole } from '@/utils/serviceAccess'
import {
  adoptCatalogOperation,
  curateCatalogOperation,
  fetchOperationCatalog,
  mergeCatalogOperation,
  type CatalogOperation,
  type OperationKind,
} from '@/api/operationCatalog'

const props = withDefaults(defineProps<{
  modelValue: boolean
  mode?: 'browse' | 'pick'
  fixedKind?: OperationKind | null
  excludeId?: number | null
}>(), {
  mode: 'browse',
  fixedKind: null,
  excludeId: null,
})

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  picked: [operation: CatalogOperation]
  adopted: [operationId: number]
}>()

const authStore = useAuthStore()
const isAdmin = computed(() => canAccessServiceConsole(authStore.user))

const kindOptions: Array<{ label: string; value: OperationKind }> = [
  { label: 'Распил', value: 'cutting' },
  { label: 'Кромление', value: 'edging' },
  { label: 'Присадка', value: 'drilling' },
  { label: 'Другое', value: 'other' },
]

const search = ref('')
const kind = ref<OperationKind | null>(null)
const items = ref<CatalogOperation[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
const pendingId = ref<number | null>(null)
const mergeSource = ref<CatalogOperation | null>(null)
const mergeTargetId = ref<number | null>(null)
const mergePanel = ref<HTMLElement | null>(null)

let searchTimer: ReturnType<typeof setTimeout> | null = null
let requestSeq = 0

const mergeTargets = computed(() => items.value.filter((item) => (
  mergeSource.value
  && item.id !== mergeSource.value.id
  && item.operation_kind === mergeSource.value.operation_kind
)))

function kindLabel(value: OperationKind): string {
  return kindOptions.find((option) => option.value === value)?.label ?? value
}

function errorMessage(err: unknown, fallback: string): string {
  const axiosError = err as AxiosError<{ message?: string; errors?: Record<string, string[]> }>
  const validation = axiosError.response?.data?.errors
    ? Object.values(axiosError.response.data.errors).flat()[0]
    : null
  return validation ?? axiosError.response?.data?.message ?? fallback
}

async function load() {
  const seq = ++requestSeq
  loading.value = true
  error.value = null
  try {
    const result = await fetchOperationCatalog({ search: search.value, kind: kind.value, limit: 100 })
    if (seq !== requestSeq) return
    // In pick mode only operations of the same kind can be linked.
    items.value = props.mode === 'pick' && props.fixedKind
      ? result.filter((item) => item.operation_kind === props.fixedKind)
      : result
  } catch (err) {
    if (seq === requestSeq) error.value = errorMessage(err, 'Не удалось загрузить каталог')
  } finally {
    if (seq === requestSeq) loading.value = false
  }
}

async function adopt(item: CatalogOperation) {
  pendingId.value = item.id
  try {
    const created = await adoptCatalogOperation(item.id)
    item.my_operation_id = created.id
    notifyByColor('Операция добавлена в ваш список', 'success')
    emit('adopted', created.id)
  } catch (err) {
    notifyByColor(errorMessage(err, 'Не удалось добавить операцию'), 'error')
  } finally {
    pendingId.value = null
  }
}

async function toggleCurated(item: CatalogOperation) {
  pendingId.value = item.id
  try {
    const updated = await curateCatalogOperation(item.id, item.visibility !== 'curated')
    item.visibility = updated.visibility === 'curated' ? 'curated' : 'public'
  } catch (err) {
    notifyByColor(errorMessage(err, 'Не удалось изменить отметку'), 'error')
  } finally {
    pendingId.value = null
  }
}

function openMerge(item: CatalogOperation) {
  mergeSource.value = item
  mergeTargetId.value = null
  void nextTick(() => mergePanel.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
}

async function confirmMerge() {
  if (!mergeSource.value || !mergeTargetId.value) return
  pendingId.value = mergeSource.value.id
  try {
    const result = await mergeCatalogOperation(mergeSource.value.id, mergeTargetId.value)
    notifyByColor(`Операции объединены, перенесено связей: ${result.moved_links}`, 'success')
    mergeSource.value = null
    await load()
  } catch (err) {
    notifyByColor(errorMessage(err, 'Не удалось объединить операции'), 'error')
  } finally {
    pendingId.value = null
  }
}

watch(() => props.modelValue, (open) => {
  if (!open) return
  mergeSource.value = null
  kind.value = props.mode === 'pick' ? props.fixedKind : null
  void load()
})

watch([search, kind], () => {
  if (!props.modelValue) return
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { void load() }, 300)
})
</script>

<style scoped>
.catalog-dialog__title {
  padding-bottom: 0;
}

.catalog-dialog__subtitle {
  white-space: normal;
  padding-bottom: 8px;
}

.catalog-dialog__body {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 320px;
}

.catalog-dialog__filters {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 180px;
  gap: 8px;
}

.catalog-dialog__state {
  display: flex;
  justify-content: center;
  padding: 32px 0;
}

.catalog-dialog__item {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.catalog-dialog__name {
  white-space: normal;
  font-weight: 500;
}

.catalog-dialog__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 4px;
}

.catalog-dialog__actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.catalog-dialog__merge {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  border-radius: 8px;
  background: rgba(var(--v-theme-warning), 0.08);
}

.catalog-dialog__merge-title {
  font-weight: 600;
}

.catalog-dialog__merge-hint {
  font-size: 0.85rem;
  opacity: 0.8;
}

.catalog-dialog__merge-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 600px) {
  .catalog-dialog__filters {
    grid-template-columns: 1fr;
  }
}
</style>
