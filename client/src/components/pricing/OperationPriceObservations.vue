<template>
  <div class="observations">
    <div class="observations__head">
      <div class="observations__hint">
        Цены организаций с подтверждением: ссылкой, файлом прайса или скриншотом.
        Расчёт берёт их в проектах с политикой цен операций, в остальных — основную цену.
      </div>
      <v-btn
        size="small"
        variant="tonal"
        color="primary"
        prepend-icon="mdi-plus"
        :disabled="!operation"
        @click="openForm"
      >
        Добавить цену
      </v-btn>
    </div>

    <div v-if="marketHint" class="observations__market">
      <v-icon size="16" color="info">mdi-chart-box-outline</v-icon>
      <div>
        <div class="observations__market-title">
          Рыночный ориентир: {{ formatPrice(marketHint.mean) }} ₽ / {{ marketHint.unit || unitLabel }}
        </div>
        <div class="observations__market-text">
          Среднее по {{ marketHint.sources }} {{ plural(marketHint.sources, 'цене', 'ценам', 'ценам') }} других пользователей
          ({{ marketHint.accounts }} {{ plural(marketHint.accounts, 'аккаунт', 'аккаунта', 'аккаунтов') }}),
          от {{ formatPrice(marketHint.min) }} до {{ formatPrice(marketHint.max) }} ₽. Только для ориентира, в расчёт не входит.
        </div>
      </div>
    </div>

    <v-alert v-if="loadError" type="error" variant="tonal" density="compact">{{ loadError }}</v-alert>

    <div v-if="loading" class="observations__state">
      <v-progress-circular indeterminate size="20" width="2" color="primary" />
    </div>
    <div v-else-if="!observations.length && !loadError" class="observations__empty">
      Цен пока нет. Добавьте цену организации со ссылкой или скриншотом — так она станет обоснованной.
    </div>

    <div v-else class="observations__list">
      <div v-for="item in observations" :key="item.id" class="observation">
        <div class="observation__main">
          <div class="observation__org">{{ item.organization_name }}</div>
          <div class="observation__price">
            {{ formatPrice(item.source_price) }} ₽ / {{ item.source_unit }}
            <span v-if="conversionText(item)" class="observation__conversion">{{ conversionText(item) }}</span>
          </div>
        </div>

        <div class="observation__meta">
          <StatusChip size="x-small" variant="tonal" :color="item.visibility === 'shared' ? 'secondary' : 'grey'">
            {{ item.visibility === 'shared' ? 'Общая' : 'Личная' }}
          </StatusChip>
          <StatusChip size="x-small" variant="tonal" color="primary">{{ originLabel(item.origin) }}</StatusChip>
          <StatusChip v-if="!item.is_documented" size="x-small" variant="tonal" color="warning">Без подтверждения</StatusChip>
          <span v-if="item.observed_at">{{ formatDate(item.observed_at) }}<template v-if="item.age_days !== null"> · {{ ageLabel(item.age_days) }}</template></span>
          <span v-if="item.region">{{ item.region.name }}</span>
          <span v-if="!item.is_own">другой пользователь</span>
        </div>

        <div v-if="item.source_url || item.evidence_assets.length" class="observation__evidence">
          <a v-if="item.source_url" :href="item.source_url" target="_blank" rel="noopener noreferrer">
            <v-icon size="14">mdi-link-variant</v-icon> Источник
          </a>
          <a
            v-for="asset in item.evidence_assets"
            :key="asset.id"
            :href="asset.url"
            target="_blank"
            rel="noopener noreferrer"
          >
            <v-icon size="14">{{ asset.mime_type?.startsWith('image/') ? 'mdi-image-outline' : 'mdi-file-document-outline' }}</v-icon>
            {{ asset.name || 'Файл' }}
          </a>
        </div>

        <div v-if="item.is_own" class="observation__actions">
          <v-btn
            size="x-small"
            variant="text"
            :loading="pendingId === item.id"
            @click="toggleVisibility(item)"
          >
            {{ item.visibility === 'shared' ? 'Сделать личной' : 'Сделать общей' }}
          </v-btn>
          <v-btn
            v-if="item.origin !== 'price_list'"
            size="x-small"
            variant="text"
            color="error"
            :loading="pendingId === item.id"
            @click="remove(item)"
          >
            Удалить
          </v-btn>
        </div>
      </div>
    </div>

    <v-dialog v-model="form.open" max-width="600" scrollable>
      <v-card>
        <v-card-title>Цена операции</v-card-title>
        <v-card-subtitle class="observations__form-subtitle">
          {{ operation?.name }} · расчёт в «{{ unitLabel }}»
        </v-card-subtitle>
        <v-card-text class="observations__form">
          <v-alert v-if="form.error" type="error" variant="tonal" density="compact">{{ form.error }}</v-alert>

          <v-text-field
            v-model="form.organization_name"
            label="Организация — источник цены"
            variant="outlined"
            density="compact"
            :error-messages="fieldError('organization_name')"
          />
          <div class="observations__row">
            <v-text-field
              v-model.number="form.price"
              type="number"
              min="0"
              step="0.01"
              label="Цена, ₽"
              variant="outlined"
              density="compact"
              :error-messages="fieldError('price')"
            />
            <v-select
              v-model="form.source_unit"
              :items="unitOptions"
              label="За единицу"
              variant="outlined"
              density="compact"
              :error-messages="fieldError('source_unit')"
            />
          </div>

          <div v-if="unitNeedsFactor" class="observations__factor">
            <v-text-field
              v-model.number="form.conversion_factor"
              type="number"
              min="0"
              step="0.0001"
              :label="`Сколько «${unitLabel}» в одной «${form.source_unit}»`"
              variant="outlined"
              density="compact"
              :error-messages="fieldError('conversion_factor')"
            />
          </div>
          <div v-else-if="unitIsSheet" class="observations__note">
            Цена за лист пересчитается в ₽/м² по размеру листа материала в каждой детали проекта.
          </div>

          <div class="observations__row">
            <v-text-field
              v-model="form.observed_at"
              type="date"
              label="Дата цены"
              variant="outlined"
              density="compact"
              :error-messages="fieldError('observed_at')"
            />
            <v-select
              v-model="form.region_id"
              :items="regions"
              item-title="name"
              item-value="id"
              label="Регион"
              variant="outlined"
              density="compact"
              clearable
              placeholder="Из настроек профиля"
              persistent-placeholder
            />
          </div>

          <div class="observations__evidence-title">Подтверждение цены (обязательно)</div>
          <v-text-field
            v-model="form.source_url"
            label="Ссылка на прайс или страницу"
            placeholder="https://"
            variant="outlined"
            density="compact"
            :error-messages="fieldError('source_url')"
          />
          <v-file-input
            v-model="form.files"
            label="Файл прайса или скриншот"
            variant="outlined"
            density="compact"
            multiple
            chips
            accept="image/*,.pdf,.xls,.xlsx,.csv,.doc,.docx,.html,.htm,.txt"
            prepend-icon=""
            prepend-inner-icon="mdi-paperclip"
            :error-messages="fieldError('files')"
          />
          <div class="observations__note observations__paste" tabindex="0" @paste="onPaste">
            Можно вставить скриншот из буфера: щёлкните здесь и нажмите Ctrl+V.
          </div>

          <v-textarea
            v-model="form.note"
            label="Комментарий"
            variant="outlined"
            density="compact"
            rows="2"
            auto-grow
          />
          <v-switch
            v-model="form.shared"
            color="primary"
            density="compact"
            hide-details
            label="Общая цена — видна другим пользователям в базе цен"
          />
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="form.open = false">Отмена</v-btn>
          <v-btn color="primary" variant="flat" :loading="form.saving" :disabled="!canSubmit" @click="submit">
            Сохранить
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import type { AxiosError } from 'axios'
import api from '@/api/axios'
import StatusChip from '@/components/layout/StatusChip.vue'
import { notifyByColor } from '@/composables/useNotify'
import {
  createOperationObservation,
  deleteOperationObservation,
  fetchOperationObservations,
  setObservationVisibility,
  type MarketHint,
  type ObservationOrigin,
  type OperationPriceObservation,
} from '@/api/operationPriceObservations'

const props = defineProps<{
  operation: { id: number; name: string; unit?: string | null } | null
}>()

const emit = defineEmits<{
  /** A price was added or removed. */
  (event: 'changed'): void
}>()

const SHEET_UNITS = ['лист', 'лист.', 'листа', 'листов']

const observations = ref<OperationPriceObservation[]>([])
const marketHint = ref<MarketHint | null>(null)
const loading = ref(false)
const loadError = ref<string | null>(null)
const pendingId = ref<number | null>(null)
const regions = ref<Array<{ id: number; name: string }>>([])

const form = reactive({
  open: false,
  saving: false,
  error: null as string | null,
  errors: {} as Record<string, string[]>,
  organization_name: '',
  price: null as number | null,
  source_unit: '',
  conversion_factor: null as number | null,
  observed_at: today(),
  region_id: null as number | null,
  source_url: '',
  files: [] as File[],
  note: '',
  shared: true,
})

const unitLabel = computed(() => props.operation?.unit || 'ед.')
const unitOptions = computed(() => Array.from(new Set([unitLabel.value, 'м²', 'м.п.', 'шт.', 'лист', 'деталь', 'рез', 'комплект'])))
const normalizedSourceUnit = computed(() => normalizeUnit(form.source_unit))
const unitIsSheet = computed(() => SHEET_UNITS.includes(normalizedSourceUnit.value) && normalizeUnit(unitLabel.value) === 'м²')
const unitNeedsFactor = computed(() => (
  !!form.source_unit
  && normalizedSourceUnit.value !== normalizeUnit(unitLabel.value)
  && !unitIsSheet.value
))
const canSubmit = computed(() => (
  !!form.organization_name.trim()
  && !!form.price && form.price > 0
  && !!form.source_unit
  && (!!form.source_url.trim() || form.files.length > 0)
  && (!unitNeedsFactor.value || (!!form.conversion_factor && form.conversion_factor > 0))
))

function today(): string {
  return new Date().toISOString().slice(0, 10)
}

function normalizeUnit(unit?: string | null): string {
  const value = (unit ?? '').toLowerCase().replace(/\s+/g, '').replace(/[.,·]/g, '')
  const map: Record<string, string> = {
    м2: 'м²', 'м²': 'м²', m2: 'м²', квм: 'м²',
    мп: 'м.п.', пм: 'м.п.', погм: 'м.п.',
    шт: 'шт.',
    лист: 'лист', листа: 'лист', листов: 'лист',
  }
  return map[value] ?? value
}

function formatPrice(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(value)
}

function formatDate(value: string): string {
  const [y, m, d] = value.split('-')
  return d && m && y ? `${d}.${m}.${y}` : value
}

function plural(n: number, one: string, few: string, many: string): string {
  const mod10 = n % 10
  const mod100 = n % 100
  if (mod10 === 1 && mod100 !== 11) return one
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20)) return few
  return many
}

function ageLabel(days: number): string {
  if (days < 1) return 'сегодня'
  if (days < 31) return `${days} дн. назад`
  const months = Math.floor(days / 30)
  return `${months} мес. назад`
}

function originLabel(origin: ObservationOrigin): string {
  if (origin === 'price_list') return 'Прайс'
  if (origin === 'legacy_source') return 'Старая цена'
  return 'Вручную'
}

function conversionText(item: OperationPriceObservation): string {
  if (item.conversion_method === 'sheet_area') return '→ ₽/м² по размеру листа'
  if (item.conversion_method === 'declared' && item.price_per_unit !== null) {
    return `→ ${formatPrice(item.price_per_unit)} ₽ / ${unitLabel.value}`
  }
  if (item.conversion_method === 'missing') return '→ единица не пересчитывается'
  return ''
}

function errorMessage(err: unknown, fallback: string): string {
  const axiosError = err as AxiosError<{ message?: string; errors?: Record<string, string[]> }>
  const validation = axiosError.response?.data?.errors
    ? Object.values(axiosError.response.data.errors).flat()[0]
    : null
  return validation ?? axiosError.response?.data?.message ?? fallback
}

function fieldError(field: string): string[] {
  return form.errors[field] ?? form.errors[`${field}.0`] ?? []
}

async function load() {
  if (!props.operation) return
  loading.value = true
  loadError.value = null
  try {
    const data = await fetchOperationObservations(props.operation.id)
    observations.value = data.observations
    marketHint.value = data.market_hint
  } catch (err) {
    loadError.value = errorMessage(err, 'Не удалось загрузить цены')
  } finally {
    loading.value = false
  }
}

async function loadRegions() {
  if (regions.value.length) return
  try {
    const { data } = await api.get('/api/regions')
    const rows = Array.isArray(data) ? data : (data?.data ?? [])
    regions.value = rows.map((row: { id: number; name?: string; region_name?: string }) => ({
      id: row.id,
      name: row.name || row.region_name || `Регион #${row.id}`,
    }))
  } catch {
    regions.value = []
  }
}

function openForm() {
  Object.assign(form, {
    open: true,
    saving: false,
    error: null,
    errors: {},
    organization_name: '',
    price: null,
    source_unit: unitLabel.value,
    conversion_factor: null,
    observed_at: today(),
    region_id: null,
    source_url: '',
    files: [],
    note: '',
    shared: true,
  })
  void loadRegions()
}

function onPaste(event: ClipboardEvent) {
  const items = Array.from(event.clipboardData?.items ?? [])
  const images = items
    .filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
    .map((item) => item.getAsFile())
    .filter((file): file is File => !!file)
    .map((file, index) => new File([file], `screenshot-${Date.now()}-${index}.png`, { type: file.type }))
  if (images.length) {
    form.files = [...form.files, ...images]
    event.preventDefault()
  }
}

async function submit() {
  if (!props.operation || !canSubmit.value) return
  form.saving = true
  form.error = null
  form.errors = {}
  try {
    await createOperationObservation(props.operation.id, {
      organization_name: form.organization_name.trim(),
      price: Number(form.price),
      source_unit: form.source_unit,
      conversion_factor: unitNeedsFactor.value ? form.conversion_factor : null,
      observed_at: form.observed_at || null,
      region_id: form.region_id,
      visibility: form.shared ? 'shared' : 'private',
      source_url: form.source_url.trim() || null,
      note: form.note.trim() || null,
      files: form.files,
    })
    form.open = false
    notifyByColor('Цена добавлена', 'success')
    emit('changed')
    await load()
  } catch (err) {
    const axiosError = err as AxiosError<{ errors?: Record<string, string[]> }>
    form.errors = axiosError.response?.data?.errors ?? {}
    form.error = errorMessage(err, 'Не удалось сохранить цену')
  } finally {
    form.saving = false
  }
}

async function toggleVisibility(item: OperationPriceObservation) {
  pendingId.value = item.id
  try {
    const updated = await setObservationVisibility(item.id, item.visibility === 'shared' ? 'private' : 'shared')
    item.visibility = updated.visibility
  } catch (err) {
    notifyByColor(errorMessage(err, 'Не удалось изменить видимость'), 'error')
  } finally {
    pendingId.value = null
  }
}

async function remove(item: OperationPriceObservation) {
  pendingId.value = item.id
  try {
    await deleteOperationObservation(item.id)
    observations.value = observations.value.filter((row) => row.id !== item.id)
    emit('changed')
  } catch (err) {
    notifyByColor(errorMessage(err, 'Не удалось удалить цену'), 'error')
  } finally {
    pendingId.value = null
  }
}

watch(() => props.operation?.id, () => {
  observations.value = []
  marketHint.value = null
  void load()
}, { immediate: true })

defineExpose({ reload: load })
</script>

<style scoped>
.observations {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.observations__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}

.observations__hint,
.observations__empty,
.observations__note {
  font-size: 0.8rem;
  opacity: 0.75;
}

.observations__market {
  display: flex;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 8px;
  background: rgba(var(--v-theme-info), 0.08);
}

.observations__market-title {
  font-weight: 600;
  font-size: 0.85rem;
}

.observations__market-text {
  font-size: 0.78rem;
  opacity: 0.8;
}

.observations__state {
  display: flex;
  justify-content: center;
  padding: 12px 0;
}

.observations__list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.observation {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 8px 10px;
  border-radius: 8px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.observation__main {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.observation__org {
  font-weight: 600;
  font-size: 0.88rem;
}

.observation__price {
  font-weight: 600;
  font-size: 0.88rem;
  white-space: nowrap;
}

.observation__conversion {
  display: block;
  font-weight: 400;
  font-size: 0.75rem;
  opacity: 0.7;
  text-align: right;
}

.observation__meta,
.observation__evidence {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: 0.75rem;
  opacity: 0.85;
}

.observation__evidence a {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  color: rgb(var(--v-theme-primary));
  text-decoration: none;
}

.observation__actions {
  display: flex;
  gap: 4px;
}

.observations__form {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.observations__form-subtitle {
  white-space: normal;
}

.observations__row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.observations__paste {
  padding: 8px;
  border: 1px dashed rgba(var(--v-border-color), 0.4);
  border-radius: 6px;
  cursor: text;
}

.observations__paste:focus {
  outline: 2px solid rgba(var(--v-theme-primary), 0.5);
}

.observations__evidence-title {
  font-weight: 600;
  font-size: 0.85rem;
  margin-top: 4px;
}

@media (max-width: 600px) {
  .observations__row {
    grid-template-columns: 1fr;
  }

  .observations__head {
    flex-direction: column;
  }
}
</style>
