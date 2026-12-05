<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { isAxiosError } from 'axios'
import {
  formatMaterialPriceDate,
  materialPriceSourceLabels,
  projectMaterialPricesApi,
  type AggregatablePriceSourceKind,
  type ExcludedMaterialPriceCandidate,
  type MaterialPriceSource,
  type PinMaterialPriceRequest,
  type ProjectMaterialPrice,
  type ProjectMaterialPriceTarget,
} from '@/api/projectMaterialPrices'

const props = defineProps<{
  projectId: string | number
  target: ProjectMaterialPriceTarget | null
  current: ProjectMaterialPrice | null
}>()
const emit = defineEmits<{
  close: []
  changed: [target: ProjectMaterialPriceTarget, price: ProjectMaterialPrice | null]
}>()

const sources = ref<MaterialPriceSource[]>([])
const resolution = ref<Awaited<ReturnType<typeof projectMaterialPricesApi.candidates>> | null>(null)
const selected = ref<string | null>(null)
const note = ref('')
const exclusionReasons = ref<Record<string, string>>({})
const manualPrice = ref('')
const manualSourceUnit = ref('м²')
const manualConversionFactor = ref('')
const indexSeriesUrl = ref('')
const indexedSourceKey = ref<string | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const unit = computed(() => props.target?.unit || (props.target?.role === 'plate' ? 'м²' : 'м.п.'))
const currentUnit = computed(() => props.current?.target_unit || (props.current?.role === 'plate' ? 'лист' : 'м'))
const manualUnitOptions = computed(() => [...new Set([
  unit.value, 'м²', 'лист', 'м.п.', 'м', 'п.м.', 'рулон', 'шт', 'упак.',
])])
const selectedSource = computed(() => sources.value.find(source =>
  sourceKey(source) === (selected.value === 'indexation' ? indexedSourceKey.value : selected.value),
))
const indexableSources = computed(() => sources.value.filter(source => source.indexable))
const needsIndexSeries = computed(() => selected.value === 'indexation' || selectedSource.value?.eligible === false)
const aggregationMode = computed(() => (resolution.value?.price_policy.aggregation ?? 'single') !== 'single')
const aggregationMethod = computed(() => resolution.value?.price_policy.aggregation ?? 'single')
const aggregationLabel = computed(() => ({ median: 'Медиана', min: 'Минимум', mean: 'Среднее', single: 'Один источник' })[aggregationMethod.value])
const isAggregatableSource = (source: MaterialPriceSource): source is MaterialPriceSource & { source_kind: AggregatablePriceSourceKind } =>
  ['catalog_reference', 'observation', 'price_list_row'].includes(source.source_kind)
const aggregateSources = computed(() => sources.value.filter(isAggregatableSource))
const aggregateIncludedSources = computed(() => aggregateSources.value.filter(source => source.automatic_eligible && !isExcluded(source)))
const excludedCandidates = computed<ExcludedMaterialPriceCandidate[]>(() => aggregateSources.value
  .filter(isExcluded)
  .map(source => ({
    source_kind: source.source_kind,
    source_id: source.source_id,
    note: exclusionReasons.value[sourceKey(source)]?.trim() ?? '',
  })))
const aggregatePreview = computed(() => {
  const prices = aggregateIncludedSources.value.map(source => Number(source.price_per_calc_unit)).sort((a, b) => a - b)
  if (!prices.length) return null
  let price: number
  if (aggregationMethod.value === 'min') price = prices[0]!
  else if (aggregationMethod.value === 'mean') price = prices.reduce((sum, value) => sum + value, 0) / prices.length
  else if (prices.length % 2) price = prices[Math.floor(prices.length / 2)]!
  else price = (prices[prices.length / 2 - 1]! + prices[prices.length / 2]!) / 2
  return Number(price.toFixed(4))
})
const insufficientSources = computed(() => aggregateIncludedSources.value.length < (resolution.value?.price_policy.min_sources ?? 1))
const exclusionsNeedReason = computed(() => excludedCandidates.value.some(candidate => !candidate.note))
const validSelection = computed(() => {
  if (selected.value === 'manual') {
    return Number(manualPrice.value) > 0
      && (!manualConversionFactor.value || (Number(manualConversionFactor.value) > 0 && !!note.value.trim()))
  }
  if (selected.value === 'aggregation') return aggregateIncludedSources.value.length > 0 && !exclusionsNeedReason.value
  if (needsIndexSeries.value) return !!selectedSource.value?.indexable && !!indexSeriesUrl.value.trim()
  return !!selectedSource.value && selectedSource.value.selectable !== false
})

const sourceKey = (source: MaterialPriceSource) => `${source.source_kind}:${source.source_id ?? ''}`
function isExcluded(source: MaterialPriceSource) {
  return Object.prototype.hasOwnProperty.call(exclusionReasons.value, sourceKey(source))
}
function setSourceIncluded(source: MaterialPriceSource, included: boolean | null) {
  const key = sourceKey(source)
  if (included) delete exclusionReasons.value[key]
  else if (!isExcluded(source)) exclusionReasons.value[key] = ''
}
const formatPrice = (price: string | number) => Number(price).toLocaleString('ru-RU', { maximumFractionDigits: 4 })
const getError = (cause: unknown, fallback: string) => isAxiosError(cause) && typeof cause.response?.data?.message === 'string'
  ? cause.response.data.message
  : fallback
const rejectionLabels: Record<string, string> = {
  unit_conversion_missing: 'Не хватает размеров или коэффициента пересчёта',
  after_valuation_date: 'Цена получена после даты оценки проекта',
  observation_date_missing: 'У наблюдения нет даты',
  observation_too_old: 'Наблюдение старше допустимого срока',
  candidate_region_missing: 'У основания не указан регион',
  region_mismatch: 'Регион основания не совпадает с регионом проекта',
  insufficient_sources: 'Недостаточно источников для выбранного метода',
}
const candidateStatus = (source: MaterialPriceSource) => {
  if (source.rejection_reasons?.length) return source.rejection_reasons.map(reason => rejectionLabels[reason] || reason).join(', ')
  if (source.automatic_rejection_reasons?.length) return 'Вне порядка автоматического выбора. Можно закрепить вручную.'
  return source.selected_by_policy ? 'Выбрано ценовой политикой' : ''
}

watch(() => props.target, async (target, _, onCleanup) => {
  let active = true
  onCleanup(() => { active = false })
  sources.value = []
  resolution.value = null
  selected.value = null
  manualPrice.value = ''
  exclusionReasons.value = Object.fromEntries((props.current?.sample_json?.sources ?? [])
    .filter(source => !source.included && source.exclusion_type === 'manual')
    .map(source => [`${source.source_kind}:${source.source_id ?? ''}`, source.exclusion_reason ?? '']))
  manualSourceUnit.value = target?.unit || (target?.role === 'plate' ? 'м²' : 'м.п.')
  manualConversionFactor.value = ''
  indexSeriesUrl.value = ''
  indexedSourceKey.value = null
  note.value = ''
  error.value = ''
  loading.value = !!target
  if (!target) return

  try {
    const result = await projectMaterialPricesApi.candidates(props.projectId, target)
    if (active) {
      resolution.value = result
      sources.value = result.data
      selected.value = result.price_policy.aggregation === 'single'
        ? (result.selected ? sourceKey(result.selected) : null)
        : 'aggregation'
    }
  } catch (cause) {
    if (active) error.value = getError(cause, 'Не удалось загрузить основания цены.')
  } finally {
    if (active) loading.value = false
  }
})

async function save() {
  const target = props.target
  if (!target || !validSelection.value) return

  const comment = note.value.trim() || undefined
  const source = selectedSource.value
  const indexSeries = source?.indexable ? indexSeriesUrl.value.trim() || undefined : undefined
  let payload: PinMaterialPriceRequest
  if (selected.value === 'manual') {
    payload = {
      source_kind: 'manual',
      price: Number(manualPrice.value),
      source_unit: manualSourceUnit.value,
      ...(manualConversionFactor.value ? { conversion_factor: Number(manualConversionFactor.value) } : {}),
      note: comment,
    }
  } else if (aggregationMode.value && selected.value === 'aggregation') {
    payload = { source_kind: 'aggregation', excluded_candidates: excludedCandidates.value }
  } else if (source?.source_kind === 'catalog_reference') {
    payload = { source_kind: 'catalog_reference', note: comment, index_series_url: indexSeries }
  } else if ((source?.source_kind === 'observation' || source?.source_kind === 'price_list_row') && source.source_id != null) {
    payload = { source_kind: source.source_kind, source_id: source.source_id, note: comment, index_series_url: indexSeries }
  } else {
    return
  }

  saving.value = true
  error.value = ''
  try {
    const price = await projectMaterialPricesApi.pin(props.projectId, target, payload)
    emit('changed', target, price)
  } catch (cause) {
    error.value = (isAxiosError(cause) ? cause.response?.data?.errors?.index_series_url?.[0] : undefined)
      ?? getError(cause, 'Не удалось закрепить цену.')
  } finally {
    saving.value = false
  }
}

async function unpin() {
  const target = props.target
  if (!target) return
  saving.value = true
  error.value = ''
  try {
    await projectMaterialPricesApi.unpin(props.projectId, target)
    emit('changed', target, null)
  } catch (cause) {
    error.value = getError(cause, 'Не удалось снять закрепление.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <v-dialog :model-value="!!target" :persistent="saving" max-width="640" scrollable
    @update:model-value="value => { if (!value) emit('close') }">
    <v-card title="Сменить основание цены" :subtitle="target?.name">
      <v-card-text>
        <p v-if="current" class="mb-4">
          Закреплено {{ formatPrice(current.price_per_calc_unit) }} ₽/{{ currentUnit }} · {{ current.source_label }}
          <template v-if="current.indexation">
            <br>Индексация по ряду «{{ current.indexation.series.title }}»,
            {{ current.indexation.period.start }} — {{ current.indexation.period.end }}, коэффициент {{ current.indexation.coefficient }}.
          </template>
        </p>
        <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-4">{{ error }}</v-alert>
        <v-skeleton-loader v-if="loading" type="list-item-two-line" />
        <v-alert v-if="resolution && !loading" type="info" variant="tonal" density="compact" class="mb-3">
          <template v-if="aggregationMode">
            Метод: {{ aggregationLabel }} · включено {{ aggregateIncludedSources.length }} из {{ aggregateSources.length }} оснований.
            <template v-if="aggregatePreview !== null">Предварительная цена: {{ formatPrice(aggregatePreview) }} ₽/{{ unit }}.</template>
          </template>
          <template v-else>
            Автовыбор учитывает порядок источников, дату оценки, давность наблюдения и регион. Выбор другого доступного основания закрепит его только в этом проекте.
          </template>
        </v-alert>
        <v-alert v-if="aggregationMode && insufficientSources" type="warning" variant="tonal" density="compact" class="mb-3">
          Недостаточно источников: требуется {{ resolution?.price_policy.min_sources }}, сейчас включено {{ aggregateIncludedSources.length }}. Цена будет отмечена в смете.
        </v-alert>
        <v-radio-group v-if="!loading && aggregationMode" v-model="selected" label="Способ закрепления" hide-details :disabled="saving">
          <v-radio value="aggregation" :label="`Использовать метод «${aggregationLabel}»`" />
          <v-radio v-if="indexableSources.length" value="indexation" label="Индексировать одно основание" />
          <v-radio value="manual" label="Ввести цену вручную" />
        </v-radio-group>
        <div v-if="aggregationMode && selected === 'aggregation'" class="d-flex flex-column ga-3 mt-3">
          <v-card v-for="source in aggregateSources" :key="sourceKey(source)" variant="outlined" class="pa-3">
            <v-checkbox
              :model-value="!!source.automatic_eligible && !isExcluded(source)"
              :disabled="saving || !source.automatic_eligible"
              density="compact"
              hide-details
              @update:model-value="included => setSourceIncluded(source, included)"
            >
              <template #label>
                <div>
                  <div>{{ source.source_label || materialPriceSourceLabels[source.source_kind] }} · {{ formatPrice(source.price_per_calc_unit) }} ₽/{{ source.target_unit || unit }}</div>
                  <div class="text-caption text-medium-emphasis">
                    {{ formatMaterialPriceDate(source.price_date) }}<template v-if="source.region_name"> · {{ source.region_name }}</template>
                  </div>
                  <div v-if="candidateStatus(source)" class="text-caption text-medium-emphasis">{{ candidateStatus(source) }}</div>
                </div>
              </template>
            </v-checkbox>
            <v-text-field
              v-if="isExcluded(source)"
              v-model="exclusionReasons[sourceKey(source)]"
              label="Причина исключения"
              density="compact"
              hide-details
              :maxlength="1000"
              :disabled="saving"
              class="mt-2"
            />
          </v-card>
          <p v-if="aggregateSources.length === 0" class="text-body-2 text-medium-emphasis">
            Подходящих оснований пока нет. Можно ввести цену вручную.
          </p>
        </div>
        <v-radio-group v-else-if="!loading && !aggregationMode" v-model="selected" label="Основание цены" hide-details :disabled="saving">
          <v-radio v-for="source in sources" :key="sourceKey(source)" :value="sourceKey(source)" :disabled="source.selectable === false || (source.eligible === false && !source.indexable)">
            <template #label>
              <div class="py-2">
                <div>{{ source.source_label || materialPriceSourceLabels[source.source_kind] }} · {{ formatPrice(source.price_per_calc_unit) }} ₽/{{ source.target_unit || unit }}</div>
                <div class="text-caption text-medium-emphasis">
                  {{ formatMaterialPriceDate(source.price_date) }}<template v-if="source.region_name"> · {{ source.region_name }}</template>
                </div>
                <div v-if="candidateStatus(source)" class="text-caption text-medium-emphasis">{{ candidateStatus(source) }}</div>
              </div>
            </template>
          </v-radio>
          <v-radio value="manual" label="Ввести цену вручную" />
        </v-radio-group>
        <v-select v-if="selected === 'indexation'" v-model="indexedSourceKey" :items="indexableSources"
          :item-value="sourceKey" :item-title="source => `${source.source_label} · ${formatMaterialPriceDate(source.price_date)} · ${formatPrice(source.price_per_calc_unit)} ₽/${source.target_unit || unit}`"
          label="Основание для индексации" density="compact" class="mt-3" :disabled="saving" />
        <div v-if="selectedSource?.indexable" class="mt-3">
          <v-text-field v-model="indexSeriesUrl" :label="needsIndexSeries ? 'Ссылка на ряд «Призма Индексы»' : 'Ссылка на ряд для индексации (необязательно)'"
            type="url" :maxlength="500" density="compact" hide-details :disabled="saving" />
          <p class="text-caption text-medium-emphasis mt-1">
            Выберите ряд для этого материала и скопируйте ссылку с его страницы.
            <a v-if="resolution?.index_catalog_url" :href="resolution.index_catalog_url" target="_blank" rel="noopener noreferrer">Открыть каталог индексов</a>
          </p>
        </div>
        <template v-if="selected === 'manual'">
          <v-row dense class="mt-2">
            <v-col cols="12" sm="6">
              <v-text-field v-model="manualPrice" :label="`Цена, ₽/${manualSourceUnit}`" type="number"
                min="0.0001" step="0.0001" density="compact" :disabled="saving" />
            </v-col>
            <v-col cols="12" sm="6">
              <v-select v-model="manualSourceUnit" :items="manualUnitOptions" label="Единица источника"
                density="compact" :disabled="saving" />
            </v-col>
            <v-col cols="12">
              <v-text-field v-model="manualConversionFactor" label="Коэффициент пересчёта вручную (необязательно)"
                type="number" min="0.000001" step="0.000001" density="compact" :disabled="saving"
                hint="Количество единиц материала на одну единицу источника" persistent-hint />
            </v-col>
          </v-row>
        </template>
        <v-textarea v-if="selected" v-model="note" label="Комментарий к основанию" rows="2" auto-grow
          :maxlength="1000" density="compact" class="mt-2" :disabled="saving" />
        <p v-if="current" class="text-caption text-medium-emphasis">После снятия закрепления будет применяться текущая цена каталога.</p>
      </v-card-text>
      <v-card-actions class="flex-wrap">
        <v-btn v-if="current" :disabled="saving" @click="unpin">Снять закрепление</v-btn>
        <v-spacer />
        <v-btn :disabled="saving" @click="emit('close')">Отмена</v-btn>
        <v-btn color="primary" variant="flat" :disabled="loading || !validSelection" :loading="saving" @click="save">
          Закрепить цену
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>
