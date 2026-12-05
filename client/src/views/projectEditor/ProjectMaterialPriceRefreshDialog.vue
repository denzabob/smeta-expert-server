<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { isAxiosError } from 'axios'
import {
  formatMaterialPriceDate, materialPriceSourceLabels, projectMaterialPricesApi,
  type ProjectMaterialPrice, type ProjectMaterialPriceChange, type ProjectMaterialPriceRefreshRow,
} from '@/api/projectMaterialPrices'

const props = defineProps<{ modelValue: boolean; projectId: string | number; readonly: boolean }>()
const emit = defineEmits<{
  'update:modelValue': [open: boolean]
  changed: [data: ProjectMaterialPrice[], changedSinceRevision: boolean, message: string]
}>()
const rows = ref<ProjectMaterialPriceRefreshRow[]>([])
const changes = ref<ProjectMaterialPriceChange[]>([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const tab = ref<'preview' | 'history'>('preview')
const page = ref(1)
const lastPage = ref(1)
const checkedRows = computed(() => rows.value.filter(row => row.token))
const changedRows = computed(() => checkedRows.value.filter(row => row.status === 'changed'))
const prices = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 4 })
const changesPercent = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2, signDisplay: 'exceptZero' })
const changeTime = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'short', timeStyle: 'short' })
const priceText = (price: ProjectMaterialPrice) =>
  `${prices.format(Number(price.price_per_calc_unit))} ₽/${price.target_unit || (price.role === 'plate' ? 'лист' : 'м')}`
const sourceText = (price: ProjectMaterialPrice) => price.source_label || materialPriceSourceLabels[price.source_kind]
function message(cause: unknown, fallback: string) {
  return isAxiosError(cause) && typeof cause.response?.data?.message === 'string'
    ? cause.response.data.message : fallback
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    if (tab.value === 'preview') {
      rows.value = await projectMaterialPricesApi.previewRefresh(props.projectId)
    } else {
      const result = await projectMaterialPricesApi.changes(props.projectId, page.value)
      changes.value = result.data
      lastPage.value = result.last_page
    }
  } catch (cause) {
    error.value = message(cause, 'Не удалось загрузить цены.')
  } finally {
    loading.value = false
  }
}

watch(() => props.modelValue, open => {
  if (open) void load()
})
watch([tab, page], () => {
  if (props.modelValue) void load()
})

async function submit(action: 'apply' | 'save_check', selection: ProjectMaterialPriceRefreshRow[]) {
  const payload = selection.flatMap(row => row.token ? [{ pin_id: row.pin_id, token: row.token }] : [])
  if (!payload.length || saving.value || props.readonly) return
  saving.value = true
  error.value = ''
  try {
    const result = await projectMaterialPricesApi.refresh(props.projectId, action, payload)
    emit('changed', result.data, result.changed_since_revision, action === 'apply'
      ? `Обновлено цен: ${result.processed}.`
      : 'Проверка сохранена для следующего обоснования.')
    await load()
  } catch (cause) {
    error.value = message(cause, 'Не удалось сохранить результат проверки.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <v-dialog :model-value="modelValue" :persistent="saving" max-width="940" scrollable
    @update:model-value="emit('update:modelValue', $event)">
    <v-card title="Актуальность цен материалов">
      <v-tabs v-model="tab" :disabled="saving || loading">
        <v-tab value="preview">Проверка цен</v-tab>
        <v-tab value="history">История изменений</v-tab>
      </v-tabs>
      <v-card-text>
        <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-3">{{ error }}</v-alert>
        <v-skeleton-loader v-if="loading" type="list-item-two-line@3" />
        <template v-else-if="tab === 'preview'">
          <div v-if="!rows.length && !error">В проекте нет закреплённых цен плит и кромок.</div>
          <v-table v-if="rows.length" density="compact">
            <thead>
              <tr><th>Материал</th><th>Применено</th><th>Найдено</th><th>Отклонение</th><th></th></tr>
            </thead>
            <tbody>
              <tr v-for="row in rows" :key="row.pin_id">
                <td>{{ row.name }}<div class="text-caption">{{ row.role === 'plate' ? 'Плита' : 'Кромка' }}</div></td>
                <td>{{ priceText(row.current) }}<div class="text-caption">{{ formatMaterialPriceDate(row.current.price_date) }}</div></td>
                <td>
                  <template v-if="row.proposed">
                    {{ priceText(row.proposed) }}<div class="text-caption">{{ formatMaterialPriceDate(row.proposed.price_date) }}</div>
                    <a v-if="row.proposed.source_url || row.proposed.basis_url" :href="row.proposed.source_url || row.proposed.basis_url || undefined"
                      target="_blank" rel="noopener noreferrer" class="text-caption">{{ sourceText(row.proposed) }}</a>
                    <div v-else class="text-caption">{{ sourceText(row.proposed) }}</div>
                    <div v-if="row.status === 'unchanged'" class="text-caption">Без изменений</div>
                  </template>
                  <span v-else>Нет подходящего источника</span>
                </td>
                <td>{{ row.delta_percent === null ? '—' : `${changesPercent.format(row.delta_percent)} %` }}</td>
                <td>
                  <v-btn v-if="row.status === 'changed' && !readonly" variant="text" color="primary" size="small"
                    :disabled="saving || !!error" :aria-label="`Применить цену: ${row.name}`" @click="submit('apply', [row])">Применить</v-btn>
                </td>
              </tr>
            </tbody>
          </v-table>
        </template>
        <template v-else>
          <div v-if="!changes.length && !error">Принятых обновлений пока нет.</div>
          <v-table v-if="changes.length" density="compact">
            <thead><tr><th>Дата</th><th>Материал</th><th>Было</th><th>Стало</th></tr></thead>
            <tbody>
              <tr v-for="change in changes" :key="change.id">
                <td>{{ changeTime.format(new Date(change.changed_at)) }}<div v-if="change.actor" class="text-caption">{{ change.actor.name }}</div></td>
                <td>{{ change.material_name }}</td>
                <td>{{ priceText(change.before) }}<div class="text-caption">{{ sourceText(change.before) }}</div></td>
                <td>{{ priceText(change.after) }}<div class="text-caption">{{ sourceText(change.after) }}</div></td>
              </tr>
            </tbody>
          </v-table>
          <v-pagination v-if="lastPage > 1" v-model="page" :length="lastPage" density="compact" />
        </template>
      </v-card-text>
      <v-card-actions class="flex-wrap">
        <v-btn variant="text" :disabled="loading || saving" @click="load">Обновить</v-btn>
        <v-spacer />
        <template v-if="tab === 'preview' && !readonly">
          <v-btn variant="text" :disabled="loading || saving || !!error || !checkedRows.length"
            @click="submit('save_check', checkedRows)">Сохранить для обоснования</v-btn>
          <v-btn color="primary" variant="flat" :disabled="loading || saving || !!error || !changedRows.length"
            @click="submit('apply', changedRows)">Применить все ({{ changedRows.length }})</v-btn>
        </template>
        <v-btn :disabled="saving" @click="emit('update:modelValue', false)">Закрыть</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>
