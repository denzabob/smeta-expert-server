<template>
  <PageContainer class="price-imports-view">
    <PageHeader
      title="Импорты"
      subtitle="История загруженных прайсов и текущий статус привязки строк к операциям."
    >
      <template #actions>
        <v-btn color="primary" variant="flat" prepend-icon="mdi-plus" @click="openCreateDialog">
          Создать импорт
        </v-btn>
      </template>
    </PageHeader>

    <v-alert
      v-if="pageError"
      type="error"
      variant="tonal"
      density="comfortable"
      class="mb-4"
    >
      {{ pageError }}
    </v-alert>

    <SectionCard
      v-if="drafts.length"
      title="Распознавания, ожидающие проверки"
      subtitle="Эти строки ещё не стали импортом: проверьте их или удалите черновик."
    >
      <ul class="price-imports-view__drafts">
        <li v-for="draft in drafts" :key="draft.id" class="price-imports-view__draft">
          <div class="price-imports-view__draft-main">
            <div class="price-imports-view__draft-title">{{ draft.files.join(', ') }}</div>
            <div class="price-imports-view__item-meta">
              Строк: {{ draft.rows_count }} | принято: {{ draft.accepted_count }}
            </div>
          </div>
          <StatusChip :label="recognitionStatusLabel(draft.status)" :color="recognitionStatusColor(draft.status)" />
          <v-btn variant="tonal" color="primary" size="small" @click="openRecognition(draft.id)">Продолжить</v-btn>
        </li>
      </ul>
    </SectionCard>

    <SectionCard
      class="price-imports-view__card"
      subtitle="Журнал импортов, прогресс обработки и быстрый переход к строкам для ручной привязки."
    >
      <AppStateBlock
        v-if="loading"
        title="Загрузка импортов"
        description="Получаем историю загруженных прайсов."
        loading
      />

      <AppStateBlock
        v-else-if="imports.length === 0"
        title="История импортов пока пуста"
        description="Создайте первый импорт, чтобы привязать строки прайса к операциям."
        icon="mdi-file-import-outline"
      >
        <template #actions>
          <v-btn color="primary" variant="flat" prepend-icon="mdi-plus" @click="openCreateDialog">
            Создать импорт
          </v-btn>
        </template>
      </AppStateBlock>

      <div v-else class="price-imports-view__list">
        <button
          v-for="item in imports"
          :key="item.id"
          type="button"
          class="price-imports-view__item"
          @click="openImport(item)"
        >
          <div class="price-imports-view__item-main">
            <div class="price-imports-view__item-title">Импорт #{{ item.id }}</div>
            <div class="price-imports-view__item-meta">
              {{ item.items_count }} строк | {{ item.linked_count }} привязано | {{ item.pending_count }} осталось
            </div>
          </div>

          <div class="price-imports-view__item-side">
            <StatusChip v-if="item.type === 'ai'" label="Распознан ИИ" color="info" />
            <StatusChip :status="item.status" :label="statusLabel(item.status)" :color="statusColor(item.status)" />
            <span class="price-imports-view__open-link">Открыть</span>
          </div>
        </button>
      </div>
    </SectionCard>

    <AppDetailDrawer
      :model-value="drawer.open"
      :width="760"
      title="Строки импорта"
      @update:model-value="handleDrawerToggle"
    >
      <template #title>
        Импорт #{{ drawer.importItem?.id ?? '—' }}
      </template>
      <template #subtitle>
        <span v-if="drawer.importItem">
          {{ drawer.importItem.items_count }} строк | {{ drawer.importItem.linked_count }} привязано |
          {{ drawer.importItem.pending_count }} осталось
        </span>
      </template>

      <AppDetailMetaGrid
        v-if="drawer.importItem"
        class="mb-4"
        :items="drawerMetaItems"
      />

      <ImportItemsTable
        :items="drawer.items"
        :loading="drawer.loading"
        :error="drawer.error"
        @updated="handleImportUpdated"
      />
    </AppDetailDrawer>

    <v-dialog v-model="createDialog.open" max-width="860">
      <v-card class="price-imports-view__dialog-card" rounded="xl">
        <v-card-title class="price-imports-view__dialog-title">
          Создать импорт
        </v-card-title>

        <v-card-text class="price-imports-view__dialog-body md3-form-stack">
          <v-alert
            v-if="createDialog.error"
            type="error"
            variant="tonal"
            density="comfortable"
          >
            {{ createDialog.error }}
          </v-alert>

          <AppFormSection v-if="createDialog.mode !== 'ai'" title="Источник цен" compact>
            <div class="price-imports-view__source">
              <v-text-field
                v-model="createDialog.source.organization_name"
                label="Организация"
                @blur="selectedFile() && loadFilePreview(false)"
                placeholder="Например: ООО «Раскрой-Урал»"
                variant="outlined"
                density="comfortable"
                :error-messages="createDialog.attempted && !createDialog.source.organization_name.trim() ? ['Укажите организацию — источник цен'] : []"
              />
              <v-text-field
                v-model="createDialog.source.price_date"
                type="date"
                label="Дата прайса"
                variant="outlined"
                density="comfortable"
              />
              <v-text-field
                v-model="createDialog.source.source_url"
                label="Ссылка на прайс или страницу"
                placeholder="https://"
                variant="outlined"
                density="comfortable"
                class="price-imports-view__source-wide"
                :error-messages="createDialog.attempted && sourceUrlError ? [sourceUrlError] : []"
                :hint="createDialog.source.source_url.trim() ? '' : 'Без ссылки цены попадут в базу как «без подтверждения» и не войдут в расчёт новых смет'"
                persistent-hint
              />
              <v-switch
                v-model="createDialog.source.shared"
                color="primary"
                density="compact"
                hide-details
                class="price-imports-view__source-wide"
                label="Общие цены — видны другим пользователям в базе цен (файл прайса остаётся только у вас)"
              />
            </div>
          </AppFormSection>

          <v-btn-toggle
            v-model="createDialog.mode"
            mandatory
            density="comfortable"
            color="primary"
            variant="outlined"
            divided
            class="price-imports-view__modes"
          >
            <v-btn value="file" prepend-icon="mdi-file-excel-outline">Из файла</v-btn>
            <v-btn value="manual" prepend-icon="mdi-format-list-bulleted">Вручную</v-btn>
            <v-btn value="ai" prepend-icon="mdi-text-recognition">Распознать (ИИ)</v-btn>
          </v-btn-toggle>

          <RecognitionStartForm v-if="createDialog.mode === 'ai'" ref="recognitionForm" />

          <AppFormSection v-if="createDialog.mode === 'file'" title="Файл прайса" compact>
            <div class="md3-form-stack">
              <v-file-input
                v-model="fileImport.file"
                label="Excel (xlsx, xls), ODS или CSV"
                accept=".xlsx,.xls,.ods,.csv,.txt"
                variant="outlined"
                density="comfortable"
                prepend-icon=""
                prepend-inner-icon="mdi-paperclip"
                hide-details="auto"
                :loading="fileImport.loading"
                :error-messages="fileImport.error ? [fileImport.error] : []"
                @update:model-value="loadFilePreview()"
              />

              <template v-if="fileImport.preview">
                <v-alert v-if="fileImport.preview.source === 'profile'" type="success" variant="tonal" density="compact">
                  Колонки взяты из прошлого импорта «{{ fileImport.preview.profile?.organization_name }}». Проверьте и сохраните.
                </v-alert>
                <v-alert v-else-if="fileImport.preview.source === 'headers'" type="info" variant="tonal" density="compact">
                  Колонки определены по заголовкам. Проверьте выбор — для этой организации он запомнится.
                </v-alert>
                <v-alert v-else type="warning" variant="tonal" density="compact">
                  Не удалось определить колонки автоматически — выберите их вручную.
                </v-alert>

                <div class="price-imports-view__mapping">
                  <v-select
                    v-if="fileImport.preview.sheets.length > 1"
                    v-model="fileImport.sheetIndex"
                    :items="fileImport.preview.sheets.map((title, value) => ({ title, value }))"
                    label="Лист"
                    variant="outlined"
                    density="compact"
                    @update:model-value="loadFilePreview(false)"
                  />
                  <v-select
                    v-model="fileImport.headerRowIndex"
                    :items="headerRowOptions"
                    label="Строка заголовков"
                    variant="outlined"
                    density="compact"
                  />
                  <v-select
                    v-for="field in mappingFields"
                    :key="field.key"
                    v-model="fileImport.mapping[field.key]"
                    :items="columnOptions"
                    :label="field.label"
                    variant="outlined"
                    density="compact"
                    :clearable="!field.required"
                    :error-messages="createDialog.attempted && field.required && fileImport.mapping[field.key] === null ? ['Выберите колонку'] : []"
                  />
                  <v-text-field
                    v-if="fileImport.mapping.unit === null"
                    v-model="fileImport.defaultUnit"
                    label="Единица для всех строк"
                    placeholder="м², м.п., шт., лист"
                    variant="outlined"
                    density="compact"
                    :error-messages="createDialog.attempted && !fileImport.defaultUnit.trim() ? ['Укажите единицу или колонку с единицей'] : []"
                  />
                </div>

                <div class="price-imports-view__parsed">
                  <div class="text-caption text-medium-emphasis mb-1">
                    Будет загружено строк: {{ parsedFileRows.count }}<template v-if="parsedFileRows.skipped">, пропущено без названия, цены или единицы: {{ parsedFileRows.skipped }}</template>
                  </div>
                  <v-table density="compact">
                    <thead>
                      <tr><th>Название</th><th class="text-right">Цена</th><th>Ед.</th></tr>
                    </thead>
                    <tbody>
                      <tr v-for="(row, index) in parsedFileRows.sample" :key="index">
                        <td>{{ row.name }}</td>
                        <td class="text-right">{{ row.price }}</td>
                        <td>{{ row.unit }}</td>
                      </tr>
                    </tbody>
                  </v-table>
                </div>
              </template>
            </div>
          </AppFormSection>

          <div v-if="createDialog.mode === 'manual'" class="price-imports-view__rows md3-section-stack">
            <AppFormSection
              v-for="(row, index) in createDialog.rows"
              :key="row.id"
              :title="`Строка ${index + 1}`"
              compact
            >
              <div class="price-imports-view__row">
                <v-text-field
                  v-model="row.name"
                  label="Название"
                  variant="outlined"
                  density="comfortable"
                  :error-messages="createDialog.attempted ? rowErrors[index]?.name : []"
                />

                <v-text-field
                  :model-value="row.value"
                  label="Цена"
                  variant="outlined"
                  density="comfortable"
                  inputmode="decimal"
                  :error-messages="createDialog.attempted ? rowErrors[index]?.value : []"
                  @update:model-value="updateDraftValue(index, $event)"
                />

                <v-text-field
                  v-model="row.unit"
                  label="Ед."
                  variant="outlined"
                  density="comfortable"
                  :error-messages="createDialog.attempted ? rowErrors[index]?.unit : []"
                />

                <div class="price-imports-view__row-actions">
                  <v-btn
                    variant="text"
                    color="error"
                    size="small"
                    :disabled="createDialog.rows.length <= 1 || createDialog.submitting"
                    @click="removeDraftRow(index)"
                  >
                    Удалить
                  </v-btn>
                </div>
              </div>
            </AppFormSection>
          </div>

          <v-btn
            v-if="createDialog.mode === 'manual'"
            variant="text"
            color="primary"
            prepend-icon="mdi-plus"
            :disabled="createDialog.submitting"
            @click="addDraftRow"
          >
            Добавить строку
          </v-btn>
        </v-card-text>

        <AppActionFooter>
          <v-btn variant="text" :disabled="createDialog.submitting" @click="closeCreateDialog">
            Отмена
          </v-btn>
          <v-btn
            v-if="createDialog.mode === 'ai'"
            color="primary"
            variant="flat"
            :loading="recognitionForm?.submitting"
            @click="startRecognition"
          >
            Распознать
          </v-btn>
          <v-btn
            v-else
            color="primary"
            variant="flat"
            :loading="createDialog.submitting"
            @click="submitCreateImport"
          >
            Сохранить
          </v-btn>
        </AppActionFooter>
      </v-card>
    </v-dialog>

    <RecognitionDialog
      v-model="recognition.open"
      :extraction-id="recognition.id"
      @changed="fetchDrafts"
      @open-import="openImportById"
    />
  </PageContainer>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

import api from '@/api/axios'
import { listExtractions, type ExtractionSummary } from '@/api/priceExtractions'
import { createPriceImportFromFile, previewPriceImport } from '@/api/priceImports'
import RecognitionDialog from '@/components/imports/RecognitionDialog.vue'
import RecognitionStartForm from '@/components/imports/RecognitionStartForm.vue'
import {
  apiErrorText,
  statusColor as recognitionStatusColor,
  statusLabel as recognitionStatusLabel,
} from '@/components/imports/recognition'
import AppActionFooter from '@/components/layout/AppActionFooter.vue'
import AppDetailDrawer from '@/components/layout/AppDetailDrawer.vue'
import AppDetailMetaGrid from '@/components/layout/AppDetailMetaGrid.vue'
import AppFormSection from '@/components/layout/AppFormSection.vue'
import AppStateBlock from '@/components/layout/AppStateBlock.vue'
import PageContainer from '@/components/layout/PageContainer.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionCard from '@/components/layout/SectionCard.vue'
import StatusChip from '@/components/layout/StatusChip.vue'
import ImportItemsTable, { type ImportItemRow } from '@/components/imports/ImportItemsTable.vue'

type ImportStatus = 'pending' | 'processed' | 'failed'

type ImportListRow = {
  id: number
  type: 'manual' | 'excel' | 'ai'
  status: ImportStatus
  created_at: string | null
  items_count: number
  linked_count: number
  pending_count: number
}

type DraftImportRow = {
  id: number
  name: string
  value: string
  unit: string
}

type DraftRowErrors = {
  name: string[]
  value: string[]
  unit: string[]
}

const imports = ref<ImportListRow[]>([])
const loading = ref(false)
const pageError = ref<string | null>(null)
let draftRowId = 1

const drawer = ref({
  open: false,
  importItem: null as ImportListRow | null,
  items: [] as ImportItemRow[],
  loading: false,
  error: null as string | null,
})

function createEmptySource() {
  return {
    organization_name: '',
    price_date: new Date().toISOString().slice(0, 10),
    source_url: '',
    shared: true,
  }
}

// ── Распознавание ИИ: черновики и окно проверки ─────────────────────────────
const recognitionForm = ref<InstanceType<typeof RecognitionStartForm> | null>(null)
const recognition = ref({ open: false, id: null as number | null })
const drafts = ref<ExtractionSummary[]>([])

async function fetchDrafts(): Promise<void> {
  try {
    drafts.value = (await listExtractions()).filter((item) => item.price_import_id === null)
  } catch {
    // Список черновиков вспомогательный: сам журнал импортов от него не зависит.
    drafts.value = []
  }
}

function openRecognition(extractionId: number): void {
  recognition.value = { open: true, id: extractionId }
}

async function startRecognition(): Promise<void> {
  const extraction = await recognitionForm.value?.submit()
  if (!extraction) return

  closeCreateDialog()
  openRecognition(extraction.id)
  void fetchDrafts()
}

/** Созданный из распознавания импорт открывается для привязки строк к операциям. */
async function openImportById(importId: number): Promise<void> {
  void fetchDrafts()
  await fetchImports()
  const created = imports.value.find((item) => item.id === importId)
  if (created) await openImport(created)
}

const createDialog = ref({
  mode: 'file' as 'file' | 'manual' | 'ai',
  open: false,
  submitting: false,
  error: null as string | null,
  attempted: false,
  rows: [createEmptyDraftRow()] as DraftImportRow[],
  source: createEmptySource(),
})

// ── Import from a file: preview, column mapping, parsed sample ──────────────
type MappingKey = 'name' | 'price' | 'unit' | 'note'

interface FilePreview {
  sheets: string[]
  sheet_index: number
  rows: string[][]
  total_rows: number
  mapping: Record<MappingKey, number | null>
  header_row_index: number
  default_unit: string | null
  source: 'profile' | 'headers' | null
  profile: { organization_name: string; last_used_at: string | null } | null
}

const mappingFields: Array<{ key: MappingKey; label: string; required: boolean }> = [
  { key: 'name', label: 'Колонка с названием', required: true },
  { key: 'price', label: 'Колонка с ценой', required: true },
  { key: 'unit', label: 'Колонка с единицей', required: false },
  { key: 'note', label: 'Колонка с кодом / примечанием', required: false },
]

function emptyMapping(): Record<MappingKey, number | null> {
  return { name: null, price: null, unit: null, note: null }
}

const fileImport = ref({
  file: null as File | File[] | null,
  loading: false,
  error: null as string | null,
  preview: null as FilePreview | null,
  sheetIndex: 0,
  headerRowIndex: 0,
  mapping: emptyMapping(),
  defaultUnit: '',
})

function resetFileImport(): void {
  fileImport.value = {
    file: null,
    loading: false,
    error: null,
    preview: null,
    sheetIndex: 0,
    headerRowIndex: 0,
    mapping: emptyMapping(),
    defaultUnit: '',
  }
}

function selectedFile(): File | null {
  const value = fileImport.value.file
  if (Array.isArray(value)) return value[0] ?? null
  return value ?? null
}

async function loadFilePreview(resetSheet = true): Promise<void> {
  const file = selectedFile()
  fileImport.value.error = null
  if (!file) {
    fileImport.value.preview = null
    return
  }
  if (resetSheet) fileImport.value.sheetIndex = 0

  fileImport.value.loading = true
  try {
    const form = new FormData()
    form.append('file', file)
    form.append('sheet_index', String(fileImport.value.sheetIndex))
    const organization = createDialog.value.source.organization_name.trim()
    if (organization) form.append('organization_name', organization)

    const preview = (await previewPriceImport(form)) as FilePreview
    fileImport.value.preview = preview
    fileImport.value.sheetIndex = preview.sheet_index
    fileImport.value.headerRowIndex = preview.header_row_index
    fileImport.value.mapping = { ...emptyMapping(), ...preview.mapping }
    fileImport.value.defaultUnit = preview.default_unit ?? ''
  } catch (error: any) {
    fileImport.value.preview = null
    fileImport.value.error = error?.response?.data?.errors?.file?.[0]
      ?? error?.response?.data?.message
      ?? 'Не удалось прочитать файл'
  } finally {
    fileImport.value.loading = false
  }
}

const headerRowOptions = computed(() => {
  const rows = fileImport.value.preview?.rows ?? []
  return rows.slice(0, 15).map((row, index) => ({
    title: `Строка ${index + 1}: ${row.filter(Boolean).slice(0, 3).join(' · ').slice(0, 60) || '—'}`,
    value: index,
  }))
})

const columnOptions = computed(() => {
  const rows = fileImport.value.preview?.rows ?? []
  const header = rows[fileImport.value.headerRowIndex] ?? []
  const width = Math.max(0, ...rows.map((row) => row.length))
  return Array.from({ length: width }, (_, index) => ({
    title: `Колонка ${index + 1}${header[index] ? `: ${String(header[index]).slice(0, 40)}` : ''}`,
    value: index,
  }))
})

function parsePreviewPrice(value: string | undefined): number | null {
  if (!value) return null
  const match = String(value).match(/\d[\d\s\u00a0.,]*/)
  if (!match) return null
  let number = match[0].replace(/[\s\u00a0]/g, '').replace(/[.,]$/, '')
  const lastComma = number.lastIndexOf(',')
  const lastDot = number.lastIndexOf('.')
  if (lastComma >= 0 && lastDot >= 0) {
    number = lastComma > lastDot ? number.replace(/\./g, '').replace(',', '.') : number.replace(/,/g, '')
  } else if (lastComma >= 0) {
    number = /^[1-9]\d{0,2}(,\d{3})+$/.test(number) ? number.replace(/,/g, '') : number.replace(',', '.')
  }
  const parsed = Number(number)
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null
}

const parsedFileRows = computed(() => {
  const preview = fileImport.value.preview
  const mapping = fileImport.value.mapping
  if (!preview || mapping.name === null || mapping.price === null) return { count: 0, skipped: 0, sample: [] as Array<{ name: string; price: number; unit: string }> }

  const rows = preview.rows.slice(fileImport.value.headerRowIndex + 1)
  const parsed: Array<{ name: string; price: number; unit: string }> = []
  let skipped = 0
  for (const row of rows) {
    const name = String(row[mapping.name] ?? '').trim()
    const price = parsePreviewPrice(row[mapping.price])
    const unit = (mapping.unit !== null ? String(row[mapping.unit] ?? '').trim() : '') || fileImport.value.defaultUnit.trim()
    if (!name || price === null || !unit) {
      skipped++
      continue
    }
    parsed.push({ name, price, unit })
  }
  // The preview holds only the first rows; the server parses the whole file.
  return { count: parsed.length, skipped, sample: parsed.slice(0, 8) }
})

const fileImportValid = computed(() => (
  !!selectedFile()
  && !!fileImport.value.preview
  && fileImport.value.mapping.name !== null
  && fileImport.value.mapping.price !== null
  && (fileImport.value.mapping.unit !== null || !!fileImport.value.defaultUnit.trim())
))

const sourceUrlError = computed<string | null>(() => {
  const url = createDialog.value.source.source_url.trim()
  if (!url) return null
  return /^https?:\/\/\S+\.\S+/i.test(url) ? null : 'Введите корректную ссылку (https://…)'
})

const rowErrors = computed<DraftRowErrors[]>(() =>
  createDialog.value.rows.map((row) => validateDraftRow(row))
)

const drawerMetaItems = computed(() => {
  const item = drawer.value.importItem
  if (!item) return []

  return [
    { key: 'items', label: 'Строк', value: item.items_count },
    { key: 'linked', label: 'Привязано', value: item.linked_count },
    { key: 'pending', label: 'Осталось', value: item.pending_count },
  ]
})

onMounted(() => {
  void fetchImports()
  void fetchDrafts()
})

async function fetchImports(): Promise<void> {
  loading.value = true
  pageError.value = null

  try {
    const response = await api.get('/api/price-imports')
    imports.value = Array.isArray(response.data?.imports) ? response.data.imports : []
  } catch {
    imports.value = []
    pageError.value = 'Не удалось загрузить историю импортов'
  } finally {
    loading.value = false
  }
}

async function fetchImportItems(importId: number): Promise<void> {
  drawer.value.loading = true
  drawer.value.error = null

  try {
    const response = await api.get(`/api/price-imports/${importId}/items`)
    drawer.value.items = Array.isArray(response.data?.items) ? response.data.items : []
  } catch {
    drawer.value.items = []
    drawer.value.error = 'Не удалось загрузить строки импорта'
  } finally {
    drawer.value.loading = false
  }
}

async function openImport(item: ImportListRow): Promise<void> {
  drawer.value.open = true
  drawer.value.importItem = item
  await fetchImportItems(item.id)
}

function closeDrawer(): void {
  drawer.value.open = false
}

function handleDrawerToggle(value: boolean): void {
  drawer.value.open = value
}

function syncDrawerImportMeta(): void {
  const importId = drawer.value.importItem?.id
  if (!importId) return

  const freshItem = imports.value.find((item) => item.id === importId)
  if (freshItem) {
    drawer.value.importItem = freshItem
  }
}

async function handleImportUpdated(importId: number): Promise<void> {
  await fetchImports()
  syncDrawerImportMeta()

  if (drawer.value.open && drawer.value.importItem?.id === importId) {
    await fetchImportItems(importId)
  }
}

function createEmptyDraftRow(): DraftImportRow {
  const row = {
    id: draftRowId,
    name: '',
    value: '',
    unit: '',
  }
  draftRowId += 1
  return row
}

function validateDraftRow(row: DraftImportRow): DraftRowErrors {
  const errors: DraftRowErrors = {
    name: [],
    value: [],
    unit: [],
  }

  if (!row.name.trim()) {
    errors.name.push('Укажите название')
  }

  const numericValue = Number.parseFloat(String(row.value).replace(',', '.'))
  if (!String(row.value).trim()) {
    errors.value.push('Укажите цену')
  } else if (!Number.isFinite(numericValue) || numericValue <= 0) {
    errors.value.push('Цена должна быть больше 0')
  }

  if (!row.unit.trim()) {
    errors.unit.push('Укажите единицу')
  }

  return errors
}

function resetCreateDialog(): void {
  resetFileImport()
  createDialog.value = {
    mode: 'file',
    open: false,
    submitting: false,
    error: null,
    attempted: false,
    rows: [createEmptyDraftRow()],
    source: createEmptySource(),
  }
}

function openCreateDialog(): void {
  createDialog.value.open = true
  createDialog.value.error = null
  createDialog.value.attempted = false

  if (createDialog.value.rows.length === 0) {
    createDialog.value.rows = [createEmptyDraftRow()]
  }
}

function closeCreateDialog(): void {
  resetCreateDialog()
}

function addDraftRow(): void {
  createDialog.value.rows.push(createEmptyDraftRow())
}

function removeDraftRow(index: number): void {
  if (createDialog.value.rows.length <= 1) return
  createDialog.value.rows.splice(index, 1)
}

function updateDraftValue(index: number, rawValue: unknown): void {
  const row = createDialog.value.rows[index]
  if (!row) return
  row.value = typeof rawValue === 'string' ? rawValue : String(rawValue ?? '')
}

async function submitCreateImport(): Promise<void> {
  createDialog.value.attempted = true
  createDialog.value.error = null

  const hasErrors = createDialog.value.mode === 'file'
    ? !fileImportValid.value
    : rowErrors.value.some(
      (errors) => errors.name.length > 0 || errors.value.length > 0 || errors.unit.length > 0
    )

  if (hasErrors || !createDialog.value.source.organization_name.trim() || sourceUrlError.value) {
    return
  }

  createDialog.value.submitting = true

  try {
    const source = createDialog.value.source
    const payload = {
      organization_name: source.organization_name.trim(),
      price_date: source.price_date || null,
      source_url: source.source_url.trim() || null,
      visibility: source.shared ? 'shared' : 'private',
      items: createDialog.value.rows.map((row) => ({
        name: row.name.trim(),
        value: Number.parseFloat(row.value.replace(',', '.')),
        unit: row.unit.trim(),
      })),
    }

    let created
    if (createDialog.value.mode === 'file') {
      const form = new FormData()
      form.append('file', selectedFile() as File)
      form.append('organization_name', payload.organization_name)
      if (payload.price_date) form.append('price_date', payload.price_date)
      if (payload.source_url) form.append('source_url', payload.source_url)
      form.append('visibility', payload.visibility)
      form.append('sheet_index', String(fileImport.value.sheetIndex))
      form.append('header_row_index', String(fileImport.value.headerRowIndex))
      for (const field of mappingFields) {
        const column = fileImport.value.mapping[field.key]
        if (column !== null) form.append(`mapping[${field.key}]`, String(column))
      }
      if (fileImport.value.mapping.unit === null) form.append('default_unit', fileImport.value.defaultUnit.trim())
      created = await createPriceImportFromFile(form)
    } else {
      created = (await api.post('/api/price-imports', payload)).data
    }
    const createdImportId = created?.import?.id

    await fetchImports()
    closeCreateDialog()

    const createdImport = imports.value.find((item) => item.id === createdImportId)
    if (createdImport) {
      await openImport(createdImport)
      return
    }

    if (typeof createdImportId === 'number') {
      const fallbackImport: ImportListRow = {
        id: createdImportId,
        type: created?.import?.type ?? 'manual',
        status: created?.import?.status ?? 'processed',
        created_at: created?.import?.created_at ?? null,
        items_count: Array.isArray(created?.import?.items) ? created.import.items.length : payload.items.length,
        linked_count: 0,
        pending_count: Array.isArray(created?.import?.items) ? created.import.items.length : payload.items.length,
      }
      await openImport(fallbackImport)
    }
  } catch (error) {
    createDialog.value.error = apiErrorText(error, 'Ошибка при создании импорта')
  } finally {
    createDialog.value.submitting = false
  }
}

function statusLabel(status: ImportStatus): string {
  if (status === 'failed') return 'Ошибка'
  if (status === 'pending') return 'В обработке'
  return 'Готово'
}

function statusColor(status: ImportStatus): string {
  if (status === 'failed') return 'error'
  if (status === 'pending') return 'warning'
  return 'success'
}

</script>

<style scoped>
.price-imports-view__drafts {
  display: grid;
  gap: var(--space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.price-imports-view__draft {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-3);
  padding-block: var(--space-2);
}

.price-imports-view__draft + .price-imports-view__draft {
  border-top: 1px solid var(--color-border);
}

.price-imports-view__draft-main {
  flex: 1 1 240px;
  min-width: 0;
}

.price-imports-view__draft-title {
  overflow-wrap: anywhere;
  font-size: var(--font-size-body);
  font-weight: 600;
}

.price-imports-view__mapping {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-3);
}

.price-imports-view__parsed {
  max-height: 260px;
  overflow: auto;
}

.price-imports-view__source {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  gap: 8px 12px;
}

.price-imports-view__source-wide {
  grid-column: 1 / -1;
}

@media (max-width: 600px) {
  .price-imports-view__source,
  .price-imports-view__mapping {
    grid-template-columns: 1fr;
  }

  /* Три режима в одну строку на телефоне не помещаются. */
  .price-imports-view__modes.v-btn-group {
    flex-direction: column;
    align-items: stretch;
    height: auto;
    border: 1px solid var(--color-border);
  }

  .price-imports-view__modes.v-btn-group .v-btn {
    min-height: 40px;
    border: 0;
  }

  .price-imports-view__modes.v-btn-group .v-btn:not(:last-child) {
    border-block-end: 1px solid var(--color-border);
  }
}

.price-imports-view {
  display: grid;
  gap: var(--ds-space-20);
}

.price-imports-view__card {
  background: color-mix(in srgb, var(--md-sys-color-surface-container-low) 94%, transparent);
}

.price-imports-view__list {
  display: grid;
}

.price-imports-view__item {
  border: 0;
  border-bottom: 1px solid var(--ds-divider);
  background: transparent;
  padding: var(--ds-space-16) var(--ds-space-20);
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: var(--ds-space-12);
  text-align: left;
  transition: background-color 0.18s ease, transform 0.18s ease;
}

.price-imports-view__item:last-child {
  border-bottom: 0;
}

.price-imports-view__item:hover {
  background: var(--ds-surface-hover);
}

.price-imports-view__item:focus-visible {
  outline: 2px solid var(--ds-border-focus);
  outline-offset: -2px;
}

.price-imports-view__item-title {
  font-size: 1rem;
  font-weight: 700;
  line-height: 1.35;
  color: var(--ds-text-primary);
}

.price-imports-view__item-meta {
  margin-top: var(--ds-space-6);
  color: var(--ds-text-secondary);
  font-size: 0.875rem;
  line-height: 1.45;
}

.price-imports-view__item-side {
  display: grid;
  justify-items: end;
  gap: var(--ds-space-10);
}

.price-imports-view__open-link {
  font-size: 14px;
  font-weight: 600;
  color: rgb(var(--v-theme-primary));
}

.price-imports-view__dialog-card {
  background: color-mix(in srgb, var(--md-sys-color-surface-container-high) 94%, white 6%);
}

.price-imports-view__dialog-title {
  padding: var(--ds-space-20) var(--ds-space-20) 0;
  font-size: 22px;
  font-weight: 800;
  color: var(--ds-text-primary);
}

.price-imports-view__dialog-body {
  padding-top: var(--ds-space-20);
  gap: var(--space-4);
}

/* Блоки прокручиваются вместе с окном, а не сжимаются под его высоту. */
.price-imports-view__dialog-body > * {
  flex-shrink: 0;
}

/* Общий отступ .md3-form-stack ссылается на несуществующий токен и равен нулю. */
.price-imports-view__dialog-body .md3-form-stack {
  gap: var(--space-3);
}

/* Расстояния задают только gap выше: свои поля уведомлений их бы удваивали. */
.price-imports-view__dialog-body :deep(.v-alert) {
  margin-block: 0;
}

.price-imports-view__row {
  display: grid;
  grid-template-columns: minmax(220px, 1.6fr) minmax(140px, 0.8fr) minmax(120px, 0.6fr) auto;
  gap: var(--ds-space-12);
  align-items: start;
}

.price-imports-view__row-actions {
  display: flex;
  align-items: center;
  min-height: 56px;
}

@media (max-width: 960px) {
  .price-imports-view__item {
    padding: 16px;
    flex-direction: column;
    align-items: flex-start;
  }

  .price-imports-view__item-side {
    justify-items: start;
  }

  .price-imports-view__row {
    grid-template-columns: 1fr;
  }

  .price-imports-view__row-actions {
    min-height: auto;
  }
}
</style>
