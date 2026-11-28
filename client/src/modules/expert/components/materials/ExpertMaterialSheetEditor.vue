<template>
  <v-dialog :model-value="true" :persistent="saving" max-width="900" scrollable @update:model-value="closeIfDismissed">
    <v-card>
      <v-card-title>Листы дела</v-card-title>
      <v-card-subtitle v-if="state?.volume">{{ volumeLabel }}</v-card-subtitle>
      <v-card-text>
        <v-progress-linear v-if="loading" indeterminate aria-label="Загружаются листы дела" />
        <v-alert v-if="error" type="error" variant="tonal" class="mb-4">{{ error }}</v-alert>
        <p v-if="!loading && state && !state.volume">Назначьте PDF тому в карточке материала.</p>
        <p v-else-if="!loading && state && !state.pages.length">Страницы PDF ещё недоступны. Обновите список после обработки.</p>
        <ExpertSheetIntegrityNotice v-if="state?.integrity" :report="state.integrity" />

        <template v-if="state?.pages.length">
          <v-form class="mb-4" @submit.prevent="fillRange">
            <h3 class="text-subtitle-1 mb-2">Пронумеровать подряд</h3>
            <v-row dense>
              <v-col cols="12" sm="4"><v-text-field v-model="range.from" type="number" min="1" label="Со страницы PDF" :disabled="saving" /></v-col>
              <v-col cols="12" sm="4"><v-text-field v-model="range.to" type="number" min="1" label="По страницу PDF" :disabled="saving" /></v-col>
              <v-col cols="12" sm="4"><v-text-field v-model="range.start" type="number" min="1" label="Первый лист дела" :disabled="saving" /></v-col>
            </v-row>
            <div class="d-flex flex-wrap align-center ga-2">
              <v-checkbox v-model="range.overwrite" label="Заменить существующие отметки" hide-details density="compact" :disabled="saving" />
              <v-btn type="submit" color="primary" variant="tonal" :loading="saving && !editing" :disabled="loading">Заполнить диапазон</v-btn>
            </div>
          </v-form>

          <section class="mb-4" aria-label="Распознавание листов" aria-live="polite">
            <v-btn :disabled="saving || loading || recognitionPending || !hasFreePages" :loading="startingRecognition" variant="tonal" @click="startRecognition">Распознать номера листов</v-btn>
            <p v-if="recognition?.status === 'queued'" class="mt-2">Распознавание в очереди.</p>
            <p v-if="recognition?.status === 'running'" class="mt-2">Проверено страниц {{ recognition.processed }} из {{ recognition.total }}.</p>
            <p v-if="recognition?.status === 'completed'" class="mt-2">
              Предложений для проверки — {{ pendingProposals.size }}. Номер не подтверждён распознаванием на {{ unrecognizedPages }} стр.
            </p>
            <p v-if="recognition?.status === 'failed'" class="mt-2">Распознавание остановлено. Готовые предложения доступны в таблице.</p>
            <p v-if="recognition?.skipped || recognition?.errors" class="mt-2">
              Без готового изображения — {{ recognition.skipped }}. Ошибок обработки — {{ recognition.errors }}.
            </p>
            <v-alert v-if="recognitionError" type="warning" variant="tonal" class="mt-2">
              {{ recognitionError }}
              <v-btn size="small" variant="text" @click="loadRecognition">Обновить состояние</v-btn>
            </v-alert>
          </section>

          <v-table density="compact">
            <thead><tr><th scope="col">Страница PDF</th><th scope="col">Лист дела</th><th scope="col">Источник</th><th scope="col">Предложение OCR</th><th scope="col">Действие</th></tr></thead>
            <tbody>
              <tr v-for="page in visiblePages" :key="page.pageNumber">
                <td>
                  <div class="d-flex align-center ga-2">
                    <img v-if="thumbnails[page.pageNumber]" :src="thumbnails[page.pageNumber]" :alt="`Миниатюра страницы ${page.pageNumber}`" class="sheet-thumbnail" />
                    <router-link v-if="projectId" :to="pageRoute(page)" @click="$emit('close')">{{ page.pageNumber }}</router-link>
                    <span v-else>{{ page.pageNumber }}</span>
                  </div>
                </td>
                <td>
                  <router-link v-if="projectId && page.sheetNumber !== null" :to="pageRoute(page)" @click="$emit('close')">{{ sheetLabel(page) }}</router-link>
                  <span v-else>{{ sheetLabel(page) }}</span>
                </td>
                <td>{{ page.source ? sourceLabels[page.source] : '—' }}</td>
                <td>
                  <template v-if="pendingProposals.has(page.pageNumber)">
                    {{ proposalLabel(page.pageNumber) }}
                    <v-btn size="small" color="primary" variant="text" :disabled="saving || loading" :aria-label="`Принять номер листа для страницы ${page.pageNumber}`" @click="acceptProposal(page.pageNumber)">Принять</v-btn>
                  </template>
                  <template v-else>—</template>
                </td>
                <td><v-btn size="small" variant="text" :disabled="saving || loading" :aria-label="`Изменить лист для страницы ${page.pageNumber}`" @click="openEdit(page)">Изменить</v-btn></td>
              </tr>
            </tbody>
          </v-table>
          <v-pagination v-if="pageCount > 1" v-model="tablePage" :length="pageCount" :total-visible="4" density="compact" aria-label="Страницы таблицы листов" />
        </template>
      </v-card-text>
      <v-card-actions>
        <v-btn :disabled="saving || loading" prepend-icon="mdi-refresh" variant="text" @click="load">Обновить список</v-btn>
        <v-spacer />
        <v-btn :disabled="saving" @click="$emit('close')">Закрыть</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <v-dialog :model-value="editing !== null" :persistent="saving" max-width="460" @update:model-value="closeEditIfDismissed">
    <v-card v-if="editing">
      <v-card-title>Страница PDF {{ editing.pageNumber }}</v-card-title>
      <v-form @submit.prevent="savePage">
        <v-card-text>
          <v-alert v-if="editError" type="error" variant="tonal" class="mb-3">{{ editError }}</v-alert>
          <v-select v-model="draft.side" :items="sideOptions" label="Отметка" :disabled="saving" />
          <v-text-field v-if="draft.side !== 'unnumbered'" v-model="draft.number" type="number" min="1" label="Номер листа" :disabled="saving" />
        </v-card-text>
        <v-card-actions class="flex-wrap">
          <v-btn :disabled="saving" @click="editing = null">Отмена</v-btn>
          <v-btn v-if="editing.side" :disabled="saving" @click="save({ action: 'clear', pageNumber: editing.pageNumber })">Снять отметку</v-btn>
          <v-spacer />
          <v-btn type="submit" color="primary" variant="flat" :loading="saving">Сохранить</v-btn>
        </v-card-actions>
      </v-form>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { expertApi, mapExpertApiError } from '../../api'
import { expertSheetRoute, formatCaseSheet } from '../../sheetReference'
import ExpertSheetIntegrityNotice from './ExpertSheetIntegrityNotice.vue'
import type { ExpertMaterialSheet, ExpertMaterialSheetChange, ExpertMaterialSheets, ExpertMaterialSheetSide, ExpertMaterialSheetSource, ExpertSheetRecognition } from '../../types'

const props = defineProps<{ materialId: string }>()
const emit = defineEmits<{ close: [] }>()
const route = useRoute()
const projectId = computed(() => typeof route.params.projectId === 'string' ? route.params.projectId : '')

const state = ref<ExpertMaterialSheets | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const editError = ref('')
const editing = ref<ExpertMaterialSheet | null>(null)
const range = reactive({ from: '1', to: '', start: '', overwrite: false })
const draft = reactive<{ side: ExpertMaterialSheetSide; number: string }>({ side: 'front', number: '' })
const thumbnails = ref<Record<number, string>>({})
const pendingThumbnails = new Set<number>()
const recognition = ref<ExpertSheetRecognition | null>(null)
const recognitionError = ref('')
const startingRecognition = ref(false)
let recognitionTimer: ReturnType<typeof setTimeout> | undefined
let mounted = true

const sideOptions: { value: ExpertMaterialSheetSide; title: string }[] = [
  { value: 'front', title: 'Лист' },
  { value: 'back', title: 'Оборот листа' },
  { value: 'unnumbered', title: 'Лист без номера' },
]
const sourceLabels: Record<ExpertMaterialSheetSource, string> = {
  manual: 'Вручную',
  range: 'По диапазону',
  recognized: 'Распознан',
}

const pageSize = 12
const tablePage = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil((state.value?.pages.length ?? 0) / pageSize)))
const recognitionPending = computed(() => recognition.value?.status === 'queued' || recognition.value?.status === 'running')
const hasFreePages = computed(() => state.value?.pages.some((page) => page.side === null) ?? false)
const pendingProposals = computed(() => {
  const freePages = new Set(state.value?.pages.filter((page) => page.side === null).map((page) => page.pageNumber))
  return new Map(recognition.value?.proposals.filter((proposal) => freePages.has(proposal.pageNumber)).map((proposal) => [proposal.pageNumber, proposal]))
})
const unrecognizedPages = computed(() => {
  const result = recognition.value
  return result ? Math.max(0, result.processed - result.skipped - result.errors - result.proposals.length) : 0
})
const visiblePages = computed(() => {
  const offset = (Math.min(tablePage.value, pageCount.value) - 1) * pageSize
  return state.value?.pages.slice(offset, offset + pageSize) ?? []
})
const volumeLabel = computed(() => {
  const volume = state.value?.volume
  if (!volume) return ''
  const label = `Том ${volume.number} · ${volume.title}`
  if (volume.sheetFrom && volume.sheetTo) return `${label} · л.д. ${volume.sheetFrom}–${volume.sheetTo}`
  if (volume.sheetFrom) return `${label} · с л.д. ${volume.sheetFrom}`
  if (volume.sheetTo) return `${label} · по л.д. ${volume.sheetTo}`
  return label
})

function sheetLabel(page: ExpertMaterialSheet) {
  if (page.side === 'unnumbered') return 'Без номера'
  if (page.sheetNumber === null) return 'Не задан'
  return `л.д. ${page.sheetNumber}${page.side === 'back' ? ' об.' : ''}`
}

function pageRoute(page: ExpertMaterialSheet) {
  const volume = state.value?.volume
  const citation = volume && page.sheetNumber !== null && (page.side === 'front' || page.side === 'back')
    ? formatCaseSheet(volume.number, page.sheetNumber, page.side)
    : undefined
  return expertSheetRoute(projectId.value, { materialId: props.materialId, page: page.pageNumber, citation })
}

watch(pageCount, (count) => {
  if (tablePage.value > count) tablePage.value = count
})

watch(visiblePages, (pages) => {
  const visible = new Set(pages.filter((page) => page.thumbnailAvailable).map((page) => page.pageNumber))
  for (const [number, url] of Object.entries(thumbnails.value)) {
    if (visible.has(Number(number))) continue
    URL.revokeObjectURL(url)
    delete thumbnails.value[Number(number)]
  }
  for (const number of visible) {
    if (!thumbnails.value[number] && !pendingThumbnails.has(number)) void loadThumbnail(number)
  }
})

async function loadThumbnail(number: number) {
  pendingThumbnails.add(number)
  try {
    const blob = await expertApi.getMaterialPageThumbnail(props.materialId, number)
    if (mounted && visiblePages.value.some((page) => page.pageNumber === number && page.thumbnailAvailable)) {
      thumbnails.value[number] = URL.createObjectURL(blob)
    }
  } catch {
    // Page numbers remain editable when an optional thumbnail is unavailable.
  } finally {
    pendingThumbnails.delete(number)
  }
}

onMounted(load)
onBeforeUnmount(() => {
  mounted = false
  clearTimeout(recognitionTimer)
  for (const url of Object.values(thumbnails.value)) URL.revokeObjectURL(url)
})

function closeIfDismissed(isOpen: boolean) {
  if (!isOpen && !saving.value) emit('close')
}

function closeEditIfDismissed(isOpen: boolean) {
  if (!isOpen && !saving.value) editing.value = null
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const result = await expertApi.getMaterialSheets(props.materialId)
    state.value = result
    if (result.volume) void loadRecognition()
    const lastPage = result.pages[result.pages.length - 1]
    if (!range.to && lastPage) range.to = String(lastPage.pageNumber)
  } catch (exception) {
    error.value = mapExpertApiError(exception).message
  } finally {
    loading.value = false
  }
}

function displayRecognition(result: ExpertSheetRecognition | null) {
  if (!mounted) return
  clearTimeout(recognitionTimer)
  recognition.value = result
  if (recognitionPending.value) recognitionTimer = setTimeout(() => void loadRecognition(), 3000)
}

async function loadRecognition() {
  clearTimeout(recognitionTimer)
  if (startingRecognition.value) return
  recognitionError.value = ''
  try {
    displayRecognition(await expertApi.getMaterialSheetRecognition(props.materialId))
  } catch (exception) {
    if (mounted) recognitionError.value = mapExpertApiError(exception).message
  }
}

async function startRecognition() {
  const volume = state.value?.volume
  if (!volume || startingRecognition.value || recognitionPending.value) return
  startingRecognition.value = true
  recognitionError.value = ''
  try {
    displayRecognition(await expertApi.startMaterialSheetRecognition(props.materialId, volume.id))
  } catch (exception) {
    if (mounted) recognitionError.value = mapExpertApiError(exception).message
  } finally {
    startingRecognition.value = false
  }
}

function proposalLabel(pageNumber: number) {
  const proposal = pendingProposals.value.get(pageNumber)
  if (!proposal) return '—'
  return `л.д. ${proposal.sheetNumber}${proposal.side === 'back' ? ' об.' : ''}`
}

function acceptProposal(pageNumber: number) {
  if (recognition.value && pendingProposals.value.has(pageNumber)) {
    void save({ action: 'accept_recognized', pageNumber, recognitionId: recognition.value.id })
  }
}

function openEdit(page: ExpertMaterialSheet) {
  editing.value = page
  draft.side = page.side ?? 'front'
  draft.number = page.sheetNumber === null ? '' : String(page.sheetNumber)
  editError.value = ''
}

function positiveNumber(input: string): number | null {
  const number = Number(input)
  return Number.isInteger(number) && number >= 1 && number <= 4294967295 ? number : null
}

function savePage() {
  if (!editing.value) return
  const sheetNumber = draft.side === 'unnumbered' ? null : positiveNumber(draft.number)
  if (draft.side !== 'unnumbered' && sheetNumber === null) {
    editError.value = 'Введите целый номер листа больше нуля.'
    return
  }
  void save({ action: 'set', pageNumber: editing.value.pageNumber, side: draft.side, sheetNumber })
}

function fillRange() {
  const fromPage = positiveNumber(range.from)
  const toPage = positiveNumber(range.to)
  const startSheet = positiveNumber(range.start)
  if (fromPage === null || toPage === null || startSheet === null || toPage < fromPage) {
    error.value = 'Укажите первую и последнюю страницы PDF и номер первого листа.'
    return
  }
  void save({ action: 'fill_range', fromPage, toPage, startSheet, overwrite: range.overwrite })
}

async function save(change: ExpertMaterialSheetChange) {
  const current = state.value
  if (!current?.volume || !current.revision || saving.value || loading.value) return
  saving.value = true
  error.value = ''
  editError.value = ''
  try {
    state.value = await expertApi.saveMaterialSheets(props.materialId, current.volume.id, current.revision, change)
    editing.value = null
    range.overwrite = false
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    const message = failure.status === 409
      ? 'Том или нумерация изменились. Обновите список листов и повторите действие.'
      : Object.values(failure.validationErrors).flat()[0] ?? failure.message
    if (editing.value) editError.value = message
    else error.value = message
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.sheet-thumbnail {
  width: 32px;
  height: 44px;
  object-fit: contain;
}
</style>
