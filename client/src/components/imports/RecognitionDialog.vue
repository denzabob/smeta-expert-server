<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="smAndDown"
    max-width="1200"
    scrollable
    :persistent="hasUnsaved"
    @update:model-value="emit('update:modelValue', $event)"
    @click:outside="closeIfUnsaved"
    @keydown="onKeydown"
  >
    <v-card class="recognition-dialog">
      <header class="recognition-dialog__header">
        <div class="recognition-dialog__heading">
          <h2 class="recognition-dialog__title">
            {{ step === 'confirm' ? 'Создать импорт' : 'Проверка распознанных цен' }}
          </h2>
          <div v-if="extraction" class="recognition-dialog__subtitle">
            <StatusChip :label="statusLabel(extraction.status)" :color="statusColor(extraction.status)" size="x-small" />
            <template v-if="extraction.page">
              <a
                class="recognition-dialog__link"
                :href="extraction.page.final_url ?? extraction.page.source_url"
                target="_blank"
                rel="noopener noreferrer"
              >{{ extraction.page.final_url ?? extraction.page.source_url }}</a>
              <span v-if="extraction.page.captured_at">Снято {{ formatDateTime(extraction.page.captured_at) }}</span>
            </template>
            <span v-else>{{ extraction.sources.map((source) => source.name).join(', ') }}</span>
            <span v-if="extraction.tokens.charged">Списано AI-токенов: {{ formatTokens(extraction.tokens.charged) }}</span>
          </div>
        </div>
        <v-btn icon="mdi-close" variant="text" size="small" aria-label="Закрыть" @click="requestClose" />
      </header>
      <v-divider />

      <v-card-text class="recognition-dialog__body">
        <AppStateBlock
          v-if="!extraction && !loadError"
          title="Загружаем распознавание"
          loading
        />
        <AppStateBlock
          v-else-if="!extraction"
          title="Не удалось открыть распознавание"
          :description="loadError ?? undefined"
          icon="mdi-alert-circle-outline"
          tone="error"
        >
          <template #actions>
            <v-btn variant="outlined" @click="load">Повторить</v-btn>
          </template>
        </AppStateBlock>

        <AppStateBlock
          v-else-if="extraction.price_import_id !== null"
          title="Импорт уже создан"
          description="Строки этого распознавания перенесены в импорт. Привяжите их к операциям."
          icon="mdi-check-circle-outline"
          tone="success"
        >
          <template #actions>
            <v-btn color="primary" variant="flat" @click="openImport(extraction.price_import_id)">Открыть импорт</v-btn>
          </template>
        </AppStateBlock>

        <!-- Шаг 2: откуда цены -->
        <form v-else-if="step === 'confirm'" class="recognition-dialog__confirm" novalidate @submit.prevent="submitImport">
          <p class="recognition-dialog__lead">
            В импорт перейдёт строк: {{ counts.accepted }}. Цены попадут в базу, когда вы привяжете строки к операциям.
          </p>
          <v-text-field
            v-model="form.organization_name"
            label="Организация — источник цен"
            placeholder="Например: ООО «Раскрой-Урал»"
            variant="outlined"
            density="comfortable"
            :error-messages="attempted && !form.organization_name.trim() ? ['Укажите организацию'] : []"
          />
          <v-text-field
            v-model="form.price_date"
            type="date"
            label="Дата прайса"
            variant="outlined"
            density="comfortable"
          />
          <!-- Доказательством служит снятая страница, поэтому её адрес не меняется. -->
          <v-text-field
            v-model="form.source_url"
            :label="extraction.page ? 'Снятая страница' : 'Ссылка на прайс или страницу (необязательно)'"
            placeholder="https://"
            variant="outlined"
            density="comfortable"
            :readonly="Boolean(extraction.page)"
            :error-messages="attempted && urlProblem ? [urlProblem] : []"
          />
          <v-text-field
            v-if="rowsWithoutUnit > 0"
            v-model="form.default_unit"
            :label="`Единица для строк без единицы (${rowsWithoutUnit})`"
            placeholder="м², м.п., шт., лист"
            variant="outlined"
            density="comfortable"
            :error-messages="attempted && !form.default_unit.trim() ? ['Укажите единицу'] : []"
          />
          <v-switch
            v-model="form.shared"
            color="primary"
            density="compact"
            hide-details
            :label="extraction.page
              ? 'Общие цены — видны другим пользователям в базе цен вместе со снимком страницы'
              : 'Общие цены — видны другим пользователям в базе цен (файл прайса остаётся только у вас)'"
          />
          <v-alert v-if="confirmError" type="error" variant="tonal" density="compact">{{ confirmError }}</v-alert>
        </form>

        <!-- Шаг 1: проверка строк -->
        <div v-else class="recognition-dialog__review">
          <div v-if="running" class="recognition-dialog__progress" role="status">
            <v-progress-linear
              :model-value="progressPercent"
              :indeterminate="extraction.progress.total < 2"
              color="primary"
              rounded
            />
            <span v-if="capturing">
              Снимаем страницу — это занимает до минуты. Можно закрыть окно — работа продолжится.
            </span>
            <span v-else>
              Распознано частей: {{ extraction.progress.done + extraction.progress.failed }} из
              {{ extraction.progress.total }}. Можно закрыть окно — распознавание продолжится.
            </span>
            <v-alert v-if="waitingTooLong" type="warning" variant="tonal" density="compact">
              Задача всё ещё ждёт обработчика. Если это затянется, сообщите администратору.
            </v-alert>
          </div>

          <v-alert v-if="pollError" type="warning" variant="tonal" density="compact">
            {{ pollError }}
            <v-btn variant="text" size="small" @click="load">Повторить</v-btn>
          </v-alert>

          <v-alert v-if="extraction.error_message" type="error" variant="tonal" density="compact">
            {{ extraction.error_message }}
          </v-alert>
          <v-alert v-if="extraction.page?.truncated" type="info" variant="tonal" density="compact">
            Страница снята не полностью: распознаётся только то, что видно на снимках.
          </v-alert>

          <v-alert
            v-for="part in failedParts"
            :key="part.position"
            type="error"
            variant="tonal"
            density="compact"
          >
            {{ partName(part) }}: {{ part.error_message }}
          </v-alert>
          <v-alert v-if="skippedRows > 0" type="info" variant="tonal" density="compact">
            Пропущено строк без названия или цены: {{ skippedRows }}.
          </v-alert>

          <AppStateBlock
            v-if="!running && extraction.rows.length === 0"
            title="Строки с ценами не получены"
            :description="extraction.page
              ? 'Проверьте, что на странице видны названия и цены, или загрузите скриншот. Этот черновик можно удалить.'
              : 'Проверьте, что в файле есть названия и цены, и запустите распознавание ещё раз. Этот черновик можно удалить.'"
            icon="mdi-text-box-search-outline"
          />

          <div v-if="extraction.rows.length" class="recognition-dialog__columns">
            <div class="recognition-dialog__source">
              <v-btn
                v-if="smAndDown"
                variant="outlined"
                size="small"
                block
                :prepend-icon="showSource ? 'mdi-chevron-up' : 'mdi-file-eye-outline'"
                :aria-expanded="showSource"
                @click="showSource = !showSource"
              >
                {{ showSource ? 'Скрыть источник' : 'Показать источник' }}
              </v-btn>
              <RecognitionSourceViewer
                v-if="!smAndDown || showSource"
                :sources="extraction.sources"
                :selected-id="selectedSourceId"
                :page="Boolean(extraction.page)"
                @select="selectedSourceId = $event"
              />
            </div>

            <div class="recognition-dialog__rows">
              <div class="recognition-dialog__toolbar">
                <span class="recognition-dialog__counts">
                  Принято {{ counts.accepted }} из {{ extraction.rows.length }} · отклонено {{ counts.rejected }}
                </span>
                <v-btn
                  v-if="bulkRows.length > 0"
                  variant="outlined"
                  size="small"
                  prepend-icon="mdi-check-all"
                  :loading="bulkBusy"
                  @click="acceptAll"
                >
                  Принять все без замечаний ({{ bulkRows.length }})
                </v-btn>
              </div>

              <RecognitionRowCard
                v-for="row in extraction.rows"
                :key="row.id"
                :row="row"
                :draft="drafts[row.id] ?? draftOf(row)"
                :busy="bulkBusy || busyRows.has(row.id)"
                :flagged="flaggedRows.has(row.id)"
                :source-label="sourceLabel(row.source_id)"
                :source-kind="extraction.source_kind"
                @update:draft="drafts[row.id] = $event"
                @decide="decide([$event])"
                @focus-source="selectedSourceId = row.source_id"
              />
            </div>
          </div>
        </div>
      </v-card-text>

      <AppActionFooter v-if="extraction && extraction.price_import_id === null">
        <template #status>
          <span v-if="reviewError && step === 'review'" class="recognition-dialog__footer-error" role="alert">
            {{ reviewError }}
          </span>
        </template>
        <template v-if="step === 'confirm'">
          <v-btn variant="text" :disabled="confirming" @click="step = 'review'">Назад к строкам</v-btn>
          <v-btn color="primary" variant="flat" :loading="confirming" @click="submitImport">Создать импорт</v-btn>
        </template>
        <template v-else>
          <v-btn
            variant="text"
            color="error"
            :disabled="extraction.status === 'processing'"
            :loading="deleting"
            @click="remove"
          >
            Удалить черновик
          </v-btn>
          <v-btn
            color="primary"
            variant="flat"
            :disabled="running || counts.accepted === 0 || bulkBusy"
            @click="goToConfirm"
          >
            Дальше: принято {{ counts.accepted }}
          </v-btn>
        </template>
      </AppActionFooter>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useDisplay } from 'vuetify'

import {
  confirmExtraction,
  decideExtractionRows,
  deleteExtraction,
  getExtraction,
  type Extraction,
  type ExtractionPart,
  type RowChange,
} from '@/api/priceExtractions'
import AppActionFooter from '@/components/layout/AppActionFooter.vue'
import AppStateBlock from '@/components/layout/AppStateBlock.vue'
import StatusChip from '@/components/layout/StatusChip.vue'
import { confirmAction } from '@/composables/useConfirm'
import { notify } from '@/composables/useNotify'
import RecognitionRowCard from './RecognitionRowCard.vue'
import RecognitionSourceViewer from './RecognitionSourceViewer.vue'
import {
  apiErrorRowIds,
  apiErrorText,
  bulkAcceptable,
  changeFor,
  countDecisions,
  draftOf,
  draftProblem,
  formatDateTime,
  formatTokens,
  isDraftChanged,
  isRunning,
  statusColor,
  statusLabel,
  type RowDraft,
} from './recognition'

const POLL_MS = 3000
const WAITING_HINT_MS = 60000

const props = defineProps<{
  modelValue: boolean
  extractionId: number | null
}>()

const emit = defineEmits<{
  (event: 'update:modelValue', open: boolean): void
  /** Черновик изменился или удалён: список черновиков устарел. */
  (event: 'changed'): void
  /** Открыть созданный импорт для привязки строк. */
  (event: 'open-import', importId: number): void
}>()

const { smAndDown } = useDisplay()

const extraction = ref<Extraction | null>(null)
const loadError = ref<string | null>(null)
const pollError = ref<string | null>(null)
const drafts = reactive<Record<number, RowDraft>>({})
const busyRows = ref(new Set<number>())
const flaggedRows = ref(new Set<number>())
const bulkBusy = ref(false)
const deleting = ref(false)
const reviewError = ref<string | null>(null)
const selectedSourceId = ref<number | null>(null)
const showSource = ref(false)
const waitingTooLong = ref(false)

const step = ref<'review' | 'confirm'>('review')
const form = reactive(emptyForm())
const attempted = ref(false)
const confirming = ref(false)
const confirmError = ref<string | null>(null)

let timer: ReturnType<typeof setTimeout> | undefined
let queuedSince: number | null = null
/** Растёт при каждом открытии и закрытии: ответы прежнего окна игнорируются. */
let session = 0

const running = computed(() => !!extraction.value && isRunning(extraction.value.status))
/** Страница ещё снимается: частей для модели пока нет. */
const capturing = computed(() => !!extraction.value?.page && extraction.value.progress.total === 0)
const counts = computed(() => countDecisions(extraction.value?.rows ?? []))
const failedParts = computed(() => extraction.value?.parts.filter((part) => part.status === 'failed') ?? [])
const skippedRows = computed(() => extraction.value?.parts.reduce((sum, part) => sum + part.skipped_rows, 0) ?? 0)
const progressPercent = computed(() => {
  const progress = extraction.value?.progress
  return progress?.total ? ((progress.done + progress.failed) / progress.total) * 100 : 0
})
const bulkRows = computed(() => bulkAcceptable(extraction.value?.rows ?? [])
  .filter((row) => !draftProblem(drafts[row.id] ?? draftOf(row))))
/** Принятые строки, где поля изменены, но не сохранены. */
const unsavedAccepted = computed(() => (extraction.value?.rows ?? [])
  .filter((row) => row.decision === 'accepted' && drafts[row.id] && isDraftChanged(row, drafts[row.id]!)))
const hasUnsaved = computed(() => (extraction.value?.rows ?? [])
  .some((row) => drafts[row.id] && isDraftChanged(row, drafts[row.id]!)))
const rowsWithoutUnit = computed(() => (extraction.value?.rows ?? [])
  .filter((row) => row.decision === 'accepted' && !row.final.unit).length)
const urlProblem = computed(() => {
  const url = form.source_url.trim()
  return url && !/^https?:\/\/\S+\.\S+/i.test(url) ? 'Введите корректную ссылку (https://…)' : null
})

function emptyForm() {
  return {
    organization_name: '',
    price_date: new Date().toISOString().slice(0, 10),
    source_url: '',
    default_unit: '',
    shared: true,
  }
}

function stopPolling(): void {
  if (timer) clearTimeout(timer)
  timer = undefined
}

function reset(): void {
  stopPolling()
  session += 1
  queuedSince = null
  extraction.value = null
  loadError.value = null
  pollError.value = null
  Object.keys(drafts).forEach((key) => delete drafts[Number(key)])
  busyRows.value = new Set()
  flaggedRows.value = new Set()
  bulkBusy.value = false
  deleting.value = false
  reviewError.value = null
  selectedSourceId.value = null
  showSource.value = false
  waitingTooLong.value = false
  step.value = 'review'
  Object.assign(form, emptyForm())
  attempted.value = false
  confirming.value = false
  confirmError.value = null
}

/** Принять ответ сервера, не теряя несохранённые правки в полях. */
function apply(next: Extraction): void {
  const previous = new Map((extraction.value?.rows ?? []).map((row) => [row.id, row]))
  next.rows.forEach((row) => {
    const old = previous.get(row.id)
    const draft = drafts[row.id]
    const untouched = !old || !draft || !isDraftChanged(old, draft)
    const savedChanged = !!old && JSON.stringify(old.final) !== JSON.stringify(row.final)
    if (untouched || savedChanged) drafts[row.id] = draftOf(row)
  })
  extraction.value = next
  if (selectedSourceId.value === null) selectedSourceId.value = next.sources[0]?.id ?? null

  if (next.status === 'queued') {
    queuedSince ??= Date.now()
    waitingTooLong.value = Date.now() - queuedSince > WAITING_HINT_MS
  } else {
    queuedSince = null
    waitingTooLong.value = false
  }
}

async function load(): Promise<void> {
  const id = props.extractionId
  if (!props.modelValue || id === null) return
  stopPolling()
  const current = session
  loadError.value = null

  try {
    const next = await getExtraction(id)
    if (current !== session) return
    const wasRunning = running.value
    apply(next)
    pollError.value = null
    if (wasRunning && !isRunning(next.status)) emit('changed')
  } catch (error) {
    if (current !== session) return
    const message = apiErrorText(error, 'Не удалось получить состояние распознавания.')
    if (extraction.value) pollError.value = message
    else loadError.value = message
  }

  // После ошибки опрос идущего распознавания продолжается: связь могла пропасть ненадолго.
  if (current === session && running.value) {
    timer = setTimeout(() => { void load() }, POLL_MS)
  }
}

async function decide(changes: RowChange[]): Promise<void> {
  const id = extraction.value?.id
  if (!id || changes.length === 0) return
  const current = session
  const ids = changes.map((change) => change.id)
  busyRows.value = new Set([...busyRows.value, ...ids])
  reviewError.value = null

  try {
    const next = await decideExtractionRows(id, changes)
    if (current !== session) return
    flaggedRows.value = new Set([...flaggedRows.value].filter((rowId) => !ids.includes(rowId)))
    // Сохранённые значения становятся значениями полей.
    next.rows.filter((row) => ids.includes(row.id)).forEach((row) => { drafts[row.id] = draftOf(row) })
    apply(next)
    emit('changed')
  } catch (error) {
    if (current !== session) return
    flaggedRows.value = new Set(apiErrorRowIds(error))
    reviewError.value = apiErrorText(error, 'Не удалось сохранить решение.')
  } finally {
    if (current === session) {
      busyRows.value = new Set([...busyRows.value].filter((rowId) => !ids.includes(rowId)))
    }
  }
}

async function acceptAll(): Promise<void> {
  bulkBusy.value = true
  try {
    await decide(bulkRows.value.map((row) => changeFor(row, drafts[row.id] ?? draftOf(row), 'accepted')))
  } finally {
    bulkBusy.value = false
  }
}

function goToConfirm(): void {
  if (unsavedAccepted.value.length > 0) {
    flaggedRows.value = new Set(unsavedAccepted.value.map((row) => row.id))
    reviewError.value = 'Сначала сохраните изменения в отмеченных строках.'
    return
  }
  reviewError.value = null
  confirmError.value = null
  const page = extraction.value?.page
  if (page) {
    form.source_url = page.final_url ?? page.source_url
    // Цены действуют на день снимка.
    form.price_date = page.captured_at?.slice(0, 10) ?? form.price_date
  }
  step.value = 'confirm'
}

async function submitImport(): Promise<void> {
  const id = extraction.value?.id
  if (!id || confirming.value) return
  attempted.value = true
  confirmError.value = null
  if (!form.organization_name.trim() || urlProblem.value || (rowsWithoutUnit.value > 0 && !form.default_unit.trim())) {
    return
  }

  const current = session
  confirming.value = true
  try {
    const result = await confirmExtraction(id, {
      organization_name: form.organization_name.trim(),
      price_date: form.price_date || null,
      source_url: form.source_url.trim() || null,
      visibility: form.shared ? 'shared' : 'private',
      default_unit: form.default_unit.trim() || null,
    })
    if (current !== session) return
    notify.success(`Импорт #${result.import.id} создан. Привяжите строки к операциям.`)
    emit('changed')
    openImport(result.import.id)
  } catch (error) {
    if (current !== session) return
    const rowIds = apiErrorRowIds(error)
    const message = apiErrorText(error, 'Не удалось создать импорт.')
    if (rowIds.length > 0) {
      // Причина в строках: вернуться к ним и отметить.
      flaggedRows.value = new Set(rowIds)
      reviewError.value = message
      step.value = 'review'
    } else {
      confirmError.value = message
    }
  } finally {
    if (current === session) confirming.value = false
  }
}

async function remove(): Promise<void> {
  const target = extraction.value
  if (!target || deleting.value) return
  const names = target.page
    ? `снимок страницы «${target.page.final_url ?? target.page.source_url}»`
    : target.sources.map((source) => `«${source.name}»`).join(', ')
  const confirmed = await confirmAction({
    title: 'Удалить черновик распознавания?',
    text: `Будут удалены ${names} и распознанные строки. Это нельзя отменить. Потраченные AI-токены не возвращаются.`,
    tone: 'danger',
  })
  if (!confirmed) return

  deleting.value = true
  try {
    await deleteExtraction(target.id)
    notify.success('Черновик распознавания удалён.')
    emit('changed')
    emit('update:modelValue', false)
  } catch (error) {
    reviewError.value = apiErrorText(error, 'Не удалось удалить черновик.')
  } finally {
    deleting.value = false
  }
}

function openImport(importId: number): void {
  emit('update:modelValue', false)
  emit('open-import', importId)
}

async function requestClose(): Promise<void> {
  if (hasUnsaved.value && extraction.value?.price_import_id === null) {
    const confirmed = await confirmAction({
      title: 'Закрыть без сохранения правок?',
      text: 'Изменения в полях строк, для которых не нажаты «Принять» или «Сохранить изменения», пропадут.',
      confirmText: 'Закрыть',
    })
    if (!confirmed) return
  }
  emit('update:modelValue', false)
}

// Окно с несохранёнными правками не закрывается молча ни щелчком мимо, ни Escape.
function closeIfUnsaved(): void {
  if (hasUnsaved.value) void requestClose()
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') closeIfUnsaved()
}

function partName(part: ExtractionPart): string {
  if (part.first_line !== null) return `Строки ${part.first_line}–${part.last_line}`
  const source = extraction.value?.sources.find((item) => item.id === part.source_id)
  return source ? `Файл «${source.name}»` : `Часть ${part.position}`
}

function sourceLabel(sourceId: number): string | null {
  const sources = extraction.value?.sources ?? []
  if (sources.length < 2) return null
  const source = sources.find((item) => item.id === sourceId)
  if (!source) return null
  return extraction.value?.page ? `экран ${source.position}` : `файл ${source.position}`
}

watch(
  () => [props.modelValue, props.extractionId] as const,
  ([open]) => {
    reset()
    if (open) void load()
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  stopPolling()
  session += 1
})
</script>

<style scoped>
.recognition-dialog__header {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  padding: var(--space-4) var(--space-5) var(--space-3);
}

.recognition-dialog__heading {
  flex: 1 1 auto;
  min-width: 0;
  display: grid;
  gap: var(--space-1);
}

.recognition-dialog__title {
  margin: 0;
  font-size: var(--font-size-title);
  font-weight: 700;
}

.recognition-dialog__subtitle {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1) var(--space-3);
  color: var(--color-text-secondary);
  font-size: var(--font-size-small);
  overflow-wrap: anywhere;
}

.recognition-dialog__link {
  color: var(--color-primary);
}

.recognition-dialog__body {
  padding: var(--space-4) var(--space-5);
}

.recognition-dialog__review,
.recognition-dialog__progress,
.recognition-dialog__rows {
  display: grid;
  gap: var(--space-3);
  min-width: 0;
}

.recognition-dialog__progress {
  gap: var(--space-2);
  color: var(--color-text-secondary);
  font-size: var(--font-size-small);
}

.recognition-dialog__columns {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
  gap: var(--space-4);
  align-items: start;
}

.recognition-dialog__source {
  position: sticky;
  top: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-2);
  min-width: 0;
}

.recognition-dialog__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.recognition-dialog__counts {
  color: var(--color-text-secondary);
  font-size: var(--font-size-small);
  font-variant-numeric: tabular-nums;
}

.recognition-dialog__confirm {
  display: grid;
  gap: var(--space-2);
  max-width: 560px;
}

.recognition-dialog__lead {
  margin: 0 0 var(--space-2);
  color: var(--color-text-secondary);
  font-size: var(--font-size-body);
}

.recognition-dialog__footer-error {
  color: var(--color-danger);
}

@media (max-width: 960px) {
  .recognition-dialog__columns {
    grid-template-columns: minmax(0, 1fr);
  }

  /* Источник остаётся на виду при прокрутке строк: цены сверяются с ним. */
  .recognition-dialog__source {
    top: calc(-1 * var(--space-4));
    z-index: 2;
    padding-block: var(--space-2);
    background: var(--color-surface);
  }

  /* Закреплённый источник не должен закрывать собой строки, которые по нему сверяют. */
  .recognition-dialog__source :deep(.recognition-source__frame) {
    min-height: 120px;
    max-height: 22vh;
  }

  .recognition-dialog__header,
  .recognition-dialog__body {
    padding-inline: var(--space-4);
  }
}
</style>
