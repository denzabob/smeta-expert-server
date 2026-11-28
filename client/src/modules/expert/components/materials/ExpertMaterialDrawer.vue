<template>
  <v-navigation-drawer v-if="open" v-model="open" temporary location="right" width="460" class="expert-material-drawer">
    <template v-if="material">
      <div class="expert-drawer__header"><div><span class="expert-drawer__eyebrow">Материал проекта</span><h2>{{ material.name }}</h2></div><v-btn icon="mdi-close" variant="text" aria-label="Закрыть свойства материала" @click="open = false" /></div>
      <div class="expert-material-drawer__preview">
        <template v-if="material.kind === 'image'">
          <v-progress-circular v-if="imagePreview?.status === 'loading'" indeterminate color="primary" size="42" width="4" aria-label="Загружается предпросмотр изображения" />
          <img v-else-if="imagePreview?.status === 'ready'" :src="imagePreview.url" :alt="`Предпросмотр: ${material.name}`" class="expert-material-drawer__image" @error="$emit('image-error')" />
          <div v-else class="expert-material-drawer__image-error"><v-icon icon="mdi-image-broken-variant" size="38" /><small>{{ imagePreview?.status === 'error' ? 'Не удалось загрузить предпросмотр изображения' : 'Предпросмотр изображения недоступен' }}</small></div>
        </template>
        <template v-else><v-icon :icon="material.icon" size="58" /><span>{{ material.format }}</span><small>{{ projectMode === 'demo' ? 'Демонстрационный предпросмотр' : 'Предпросмотр содержимого пока недоступен' }}</small></template>
      </div>
      <div class="expert-drawer__content">
        <dl><template v-for="item in details" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></template></dl>
        <section v-if="isPdfMaterial && projectMode === 'real'" class="expert-material-drawer__pages" aria-live="polite">
          <v-divider class="my-4" />
          <div class="expert-material-drawer__receipt-heading"><h3>Обработка страниц</h3><v-progress-circular v-if="pageLoading" indeterminate size="18" width="2" aria-label="Обновляются статусы страниц" /></div>
          <p>{{ pageProcessingLabel }}</p>
          <v-alert v-if="pageStatusError" type="warning" variant="tonal" density="compact">{{ pageStatusError }}</v-alert>
          <div v-if="attentionPages.length || reviewedPages.length" class="d-flex flex-wrap ga-2 mb-3">
            <v-btn size="small" :variant="reviewQueue === 'attention' ? 'tonal' : 'text'" :aria-pressed="reviewQueue === 'attention'" @click="selectReviewQueue('attention')">Требуют внимания ({{ attentionPages.length }})</v-btn>
            <v-btn size="small" :variant="reviewQueue === 'reviewed' ? 'tonal' : 'text'" :aria-pressed="reviewQueue === 'reviewed'" @click="selectReviewQueue('reviewed')">Проверены ({{ reviewedPages.length }})</v-btn>
          </div>
          <p v-if="reviewQueue === 'attention' && !attentionPages.length && reviewedPages.length">Все страницы в очереди проверены.</p>
          <p v-if="reviewQueue === 'reviewed' && !reviewedPages.length">Пока нет проверенных страниц.</p>
          <ul v-if="visibleQueuePages.length" class="expert-material-drawer__page-list">
            <li v-for="page in visibleQueuePages" :key="page.pageNumber">
              <button v-if="pageThumbnailUrls[page.pageNumber]" type="button" class="expert-material-drawer__page-thumb-button" :aria-label="`Открыть страницу ${page.pageNumber}`" @click="openPagePreview(page.pageNumber)"><img :src="pageThumbnailUrls[page.pageNumber]" :alt="`Миниатюра страницы ${page.pageNumber}`" class="expert-material-drawer__page-thumb" loading="lazy" /></button>
              <span class="flex-grow-1">Страница {{ page.pageNumber }} · {{ pageReviewLabel(page) }}<span v-if="page.renderStatus === 'failed'"> · изображение недоступно</span></span>
              <v-btn size="small" variant="text" :aria-label="`Проверить страницу ${page.pageNumber}`" @click="pageReviewNumber = page.pageNumber">{{ page.reviewStatus ? 'Открыть' : 'Проверить' }}</v-btn>
            </li>
          </ul>
          <v-pagination v-if="queuePageCount > 1" v-model="queuePage" :length="queuePageCount" :total-visible="3" density="compact" aria-label="Очередь проверки страниц" />
        </section>
        <v-divider class="my-4" />
        <div class="expert-material-drawer__receipt">
          <div class="expert-material-drawer__receipt-heading"><h3>Учёт поступления</h3><v-btn v-if="projectMode === 'real'" size="small" variant="text" @click="openReceiptEditor">Изменить</v-btn></div>
          <dl>
            <dt>Источник</dt><dd>{{ sourceLabel(material.source) }}</dd>
            <dt>Дата получения</dt><dd>{{ dateLabel(material.receivedAt) }}</dd>
            <dt>Способ получения</dt><dd>{{ receivedViaLabel(material.receivedVia) }}</dd>
            <dt>Сопроводительный документ</dt><dd>{{ coverMaterial?.name ?? 'Не указан' }}</dd>
          </dl>
          <small v-if="projectMode === 'real' && !receiptComplete">Заполните реквизиты получения, чтобы зафиксировать поступление материала.</small>
        </div>
        <template v-if="projectMode === 'real'">
          <v-divider class="my-4" />
          <div class="expert-material-drawer__volume">
            <h3>Том дела</h3>
            <v-select
              :model-value="material.volumeId ?? null"
              :items="volumeOptions"
              item-title="title"
              item-value="value"
              label="Назначить том"
              hint="Том объединяет материалы в общем диапазоне листов"
              persistent-hint
              clearable
              variant="outlined"
              :loading="savingVolume"
              :disabled="savingVolume || !volumes.length"
              @update:model-value="updateVolume"
            />
            <small v-if="!volumes.length">Сначала создайте том в библиотеке материалов.</small>
            <v-btn v-if="isPdfMaterial && material.volumeId" class="mt-3" size="small" variant="tonal" :disabled="savingVolume" @click="sheetEditorOpen = true">Листы дела</v-btn>
            <v-alert v-if="volumeError" type="error" variant="tonal" density="compact">{{ volumeError }}</v-alert>
          </div>
        </template>
        <v-switch v-if="projectMode === 'demo'" :model-value="material.useInAi" label="Использовать в AI" color="primary" hide-details inset readonly />
      </div>
      <div v-if="projectMode === 'real'" class="expert-drawer__actions"><v-btn variant="tonal" prepend-icon="mdi-download-outline" :loading="downloading" :disabled="downloading" @click="$emit('action', 'download')">{{ downloadLabel }}</v-btn><v-btn color="error" variant="tonal" prepend-icon="mdi-delete-outline" @click="$emit('action', 'delete')">Удалить</v-btn></div>
      <div v-else class="expert-drawer__actions"><v-btn variant="tonal" prepend-icon="mdi-open-in-new" @click="$emit('action', 'Открыть')">Открыть</v-btn><v-btn variant="tonal" prepend-icon="mdi-message-plus-outline" @click="$emit('action', 'Добавить в чат')">В чат</v-btn><v-btn color="primary" variant="flat" prepend-icon="mdi-chat-question-outline" @click="$emit('action', 'Спросить по материалу')">Спросить</v-btn></div>
      <v-dialog v-model="receiptOpen" max-width="560" :persistent="savingReceipt">
        <v-card>
          <v-card-title>Учёт поступления материала</v-card-title>
          <v-card-text>
            <v-select v-model="receiptDraft.source" :items="sourceOptions" item-title="title" item-value="value" label="Источник" variant="outlined" />
            <v-text-field v-model="receiptDraft.receivedAt" type="date" label="Дата получения" variant="outlined" />
            <v-select v-model="receiptDraft.receivedVia" :items="receivedViaOptions" item-title="title" item-value="value" label="Способ получения" variant="outlined" />
            <v-select
              v-model="receiptDraft.coverMaterialId"
              :items="coverMaterials"
              item-title="name"
              item-value="id"
              label="Сопроводительный документ"
              hint="Выберите документ из этого же дела"
              persistent-hint
              clearable
              variant="outlined"
            />
            <v-alert v-if="receiptError" type="error" variant="tonal" density="compact">{{ receiptError }}</v-alert>
          </v-card-text>
          <v-card-actions><v-spacer /><v-btn :disabled="savingReceipt" @click="receiptOpen = false">Отмена</v-btn><v-btn color="primary" :loading="savingReceipt" @click="saveReceipt">Сохранить</v-btn></v-card-actions>
        </v-card>
      </v-dialog>
    </template>
  </v-navigation-drawer>
  <ExpertMaterialSheetEditor
    v-if="open && material?.volumeId && sheetEditorOpen"
    :key="`${material.id}:${material.volumeId}`"
    :material-id="material.id"
    @close="sheetEditorOpen = false"
  />
  <ExpertMaterialPageReviewDialog
    v-if="open && material && pageReviewNumber !== null"
    :key="`${material.id}:${pageReviewNumber}`"
    :material-id="material.id"
    :page-number="pageReviewNumber"
    :image-available="pageState?.pages.some((page) => page.pageNumber === pageReviewNumber && page.thumbnailAvailable)"
    @close="pageReviewNumber = null"
    @saved="refreshAfterReview"
  />
  <v-dialog v-model="pagePreviewOpen" max-width="980">
    <v-card>
      <v-card-title class="d-flex align-center justify-space-between">
        <span>Страница {{ pagePreviewNumber }}</span>
        <v-btn icon="mdi-close" variant="text" aria-label="Закрыть просмотр страницы" @click="pagePreviewOpen = false" />
      </v-card-title>
      <v-card-text class="expert-material-drawer__page-preview">
        <v-progress-circular v-if="pagePreviewLoading" indeterminate color="primary" aria-label="Загружается страница" />
        <v-alert v-else-if="pagePreviewError" type="warning" variant="tonal">{{ pagePreviewError }}</v-alert>
        <img v-else-if="pagePreviewUrl" :src="pagePreviewUrl" :alt="`Страница ${pagePreviewNumber}`" />
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { expertApi, mapExpertApiError, mapMaterialStatus } from '../../api'
import ExpertMaterialPageReviewDialog from './ExpertMaterialPageReviewDialog.vue'
import ExpertMaterialSheetEditor from './ExpertMaterialSheetEditor.vue'
import type { ExpertMaterialImagePreview } from '../../composables/useExpertMaterialTransfers'
import type { ExpertMaterialPage, ExpertMaterialPageReview, ExpertMaterialPageStatus, ExpertMaterialReceivedVia, ExpertMaterialSource, ExpertProjectMaterial, ExpertProjectMode, ExpertVolume } from '../../types'

const props = defineProps<{
  material: ExpertProjectMaterial | null
  projectMaterials: ExpertProjectMaterial[]
  volumes: ExpertVolume[]
  projectMode: ExpertProjectMode
  imagePreview?: ExpertMaterialImagePreview
  downloading?: boolean
  downloadProgress?: number | null
}>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{
  (event: 'action', action: string): void
  (event: 'image-error'): void
  (event: 'receipt-saved', material: ExpertProjectMaterial): void
  (event: 'volume-changed', material: ExpertProjectMaterial): void
  (event: 'processing-updated', material: ExpertProjectMaterial): void
}>()
const receiptOpen = ref(false)
const savingReceipt = ref(false)
const receiptError = ref('')
const savingVolume = ref(false)
const sheetEditorOpen = ref(false)
const volumeError = ref('')
const pageLoading = ref(false)
const pageStatusError = ref('')
const pageState = ref<Awaited<ReturnType<typeof expertApi.getMaterialPages>> | null>(null)
const pageReviewNumber = ref<number | null>(null)
const reviewQueue = ref<'attention' | 'reviewed'>('attention')
const queuePage = ref(1)
const queuePageSize = 20
const pageThumbnailUrls = ref<Record<number, string>>({})
const requestedPageThumbnails = new Set<number>()
const pagePreviewOpen = ref(false)
const pagePreviewLoading = ref(false)
const pagePreviewError = ref('')
const pagePreviewUrl = ref('')
const pagePreviewNumber = ref<number | null>(null)
let pagePollTimer: ReturnType<typeof setTimeout> | undefined
let pagePollAttempts = 0
let pageRequestGeneration = 0
let pagePreviewGeneration = 0
const receiptDraft = reactive({ source: '' as ExpertMaterialSource | '', receivedAt: '', receivedVia: '' as ExpertMaterialReceivedVia | '', coverMaterialId: '' })
const sourceOptions: { value: ExpertMaterialSource; title: string }[] = [
  { value: 'court', title: 'Суд' }, { value: 'party', title: 'Сторона' },
  { value: 'customer', title: 'Заказчик' }, { value: 'expert', title: 'Получен экспертом' },
]
const receivedViaOptions: { value: ExpertMaterialReceivedVia; title: string }[] = [
  { value: 'paper', title: 'На бумаге' }, { value: 'electronic', title: 'Электронно' },
  { value: 'court_review', title: 'Ознакомление в суде' },
]
const details = computed(() => props.material ? [
  { label: 'Тип', value: props.material.format }, { label: 'Размер', value: props.material.size }, { label: 'Количество страниц', value: pageState.value?.pageCount || props.material.pages || '—' },
  { label: 'Категория', value: props.material.category }, { label: isPdfMaterial.value && props.projectMode === 'real' ? 'Автоматическая обработка' : 'Статус обработки', value: pageState.value ? mapMaterialStatus(pageState.value.materialStatus) : props.material.status },
] : [])
const isPdfMaterial = computed(() => props.material?.mimeType === 'application/pdf' || props.material?.format.toLowerCase() === 'pdf')
const attentionPages = computed(() => pageState.value?.pages.filter((page) =>
  !page.reviewStatus && (page.status === 'needs_ocr' || page.status === 'failed' || page.renderStatus === 'failed'),
) ?? [])
const reviewedPages = computed(() => pageState.value?.pages.filter((page) => page.reviewStatus) ?? [])
const activeQueue = computed(() => reviewQueue.value === 'attention' ? attentionPages.value : reviewedPages.value)
const queuePageCount = computed(() => Math.max(1, Math.ceil(activeQueue.value.length / queuePageSize)))
const visibleQueuePages = computed(() => {
  const offset = (Math.min(queuePage.value, queuePageCount.value) - 1) * queuePageSize
  return activeQueue.value.slice(offset, offset + queuePageSize)
})
const pageProcessingLabel = computed(() => {
  const summary = pageState.value?.processingSummary
  if (!pageState.value || !summary) {
    return pageState.value?.materialStatus === 'failed'
      ? 'Не удалось обработать PDF.'
      : 'Ожидает постраничной обработки.'
  }
  const renderPending = pageState.value.pages.some((page) => page.renderStatus === 'pending' || page.renderStatus === 'processing')
  if (renderPending && summary.status !== 'processing') {
    return `Рендер страниц: ${summary.renderedPages ?? 0} из ${summary.pageCount} изображений готово.`
  }
  if (summary.status === 'failed') return 'Не удалось обработать PDF.'
  const textProgress = `Страниц с текстовым слоем — ${summary.textExtractedPages ?? 0} из ${summary.pageCount}. Распознано OCR — ${summary.ocrExtractedPages ?? 0}.`
  if (summary.status === 'processing') return `${textProgress} Изображений готово — ${summary.renderedPages ?? 0}.`
  if (summary.needsOcrPages || summary.failedPages || summary.renderFailedPages) {
    return `${textProgress} Ошибок извлечения — ${summary.failedPages ?? 0}. Ошибок рендера — ${summary.renderFailedPages ?? 0}.`
  }
  return textProgress
})
const coverMaterial = computed(() => props.projectMaterials.find((item) => item.id === props.material?.coverMaterialId))
const coverMaterials = computed(() => props.projectMaterials.filter((item) => item.kind === 'document' && item.id !== props.material?.id))
const volumeOptions = computed(() => [...props.volumes].sort((a, b) => a.number - b.number).map((volume) => ({ value: volume.id, title: `Том ${volume.number} · ${volume.title}` })))
const receiptComplete = computed(() => Boolean(props.material?.source && props.material.receivedAt && props.material.receivedVia))
const downloadLabel = computed(() => !props.downloading ? 'Скачать' : props.downloadProgress === null || props.downloadProgress === undefined ? 'Скачивание…' : `Скачивание ${props.downloadProgress}%`)

watch(() => [open.value, props.material?.id, props.projectMode, isPdfMaterial.value] as const, ([isOpen]) => {
  sheetEditorOpen.value = false
  clearPagePollTimer()
  pageRequestGeneration++
  pagePollAttempts = 0
  pageState.value = null
  pageReviewNumber.value = null
  selectReviewQueue('attention')
  releasePageThumbnails()
  requestedPageThumbnails.clear()
  pagePreviewOpen.value = false
  pageStatusError.value = ''
  if (isOpen && props.projectMode === 'real' && isPdfMaterial.value && props.material) {
    void loadPageStatus(props.material.id, pageRequestGeneration)
  }
}, { immediate: true })

onBeforeUnmount(() => {
  pageRequestGeneration++
  clearPagePollTimer()
  releasePageThumbnails()
  releasePagePreview()
})

watch(queuePageCount, (count) => {
  if (queuePage.value > count) queuePage.value = count
})

watch(visibleQueuePages, (pages) => {
  const visible = new Set(pages.map((page) => page.pageNumber))
  for (const [number, url] of Object.entries(pageThumbnailUrls.value)) {
    if (visible.has(Number(number))) continue
    URL.revokeObjectURL(url)
    delete pageThumbnailUrls.value[Number(number)]
  }
  if (open.value && props.material) {
    void loadPageThumbnails(props.material.id, pages, pageRequestGeneration)
  }
})

watch(pagePreviewOpen, (isOpen) => {
  if (!isOpen) {
    pagePreviewGeneration++
    pagePreviewLoading.value = false
    releasePagePreview()
  }
})

function clearPagePollTimer() {
  if (pagePollTimer) clearTimeout(pagePollTimer)
  pagePollTimer = undefined
}

function releasePageThumbnails() {
  for (const url of Object.values(pageThumbnailUrls.value)) URL.revokeObjectURL(url)
  pageThumbnailUrls.value = {}
}

function releasePagePreview() {
  if (pagePreviewUrl.value) URL.revokeObjectURL(pagePreviewUrl.value)
  pagePreviewUrl.value = ''
}

async function openPagePreview(pageNumber: number) {
  if (!props.material) return
  pagePreviewGeneration++
  const generation = pagePreviewGeneration
  const materialId = props.material.id
  releasePagePreview()
  pagePreviewNumber.value = pageNumber
  pagePreviewError.value = ''
  pagePreviewLoading.value = true
  pagePreviewOpen.value = true
  try {
    const blob = await expertApi.getMaterialPageImage(materialId, pageNumber)
    if (!pagePreviewOpen.value || generation !== pagePreviewGeneration || props.material?.id !== materialId) return
    pagePreviewUrl.value = URL.createObjectURL(blob)
  } catch {
    if (generation === pagePreviewGeneration) pagePreviewError.value = 'Не удалось загрузить изображение страницы.'
  } finally {
    if (generation === pagePreviewGeneration) pagePreviewLoading.value = false
  }
}

async function loadPageThumbnails(materialId: string, pages: ExpertMaterialPage[], generation: number) {
  const targets = pages.filter((page) => page.thumbnailAvailable)
  await Promise.all(targets.map(async (page) => {
    if (pageThumbnailUrls.value[page.pageNumber] || requestedPageThumbnails.has(page.pageNumber)) return
    requestedPageThumbnails.add(page.pageNumber)
    try {
      const blob = await expertApi.getMaterialPageThumbnail(materialId, page.pageNumber)
      const url = URL.createObjectURL(blob)
      if (!open.value || props.material?.id !== materialId || generation !== pageRequestGeneration
        || !visibleQueuePages.value.some((item) => item.pageNumber === page.pageNumber)) {
        URL.revokeObjectURL(url)
        return
      }
      pageThumbnailUrls.value = { ...pageThumbnailUrls.value, [page.pageNumber]: url }
    } catch {
      // Keep the page status visible if its optional thumbnail is unavailable.
    } finally {
      if (generation === pageRequestGeneration) requestedPageThumbnails.delete(page.pageNumber)
    }
  }))
}

function selectReviewQueue(queue: 'attention' | 'reviewed') {
  reviewQueue.value = queue
  queuePage.value = 1
}

function pageReviewLabel(page: ExpertMaterialPage): string {
  if (page.reviewStatus === 'corrected') return 'Текст исправлен'
  if (page.reviewStatus === 'uninformative') return 'Неинформативна'
  return pageStatusLabel(page.status, page.errorCode)
}

function refreshAfterReview(review: ExpertMaterialPageReview) {
  const number = pageReviewNumber.value
  pageReviewNumber.value = null
  if (!props.material || !pageState.value || number === null) return
  clearPagePollTimer()
  pageRequestGeneration++
  requestedPageThumbnails.clear()
  pageState.value.pages = pageState.value.pages.map((page) =>
    page.pageNumber === number ? { ...page, reviewStatus: review.status } : page,
  )
  void loadPageStatus(props.material.id, pageRequestGeneration)
}

function pageStatusLabel(status: ExpertMaterialPageStatus, errorCode?: string | null): string {
  if (status === 'text_extracted') return 'текст извлечён'
  if (status === 'ocr_extracted') return 'текст распознан'
  if (errorCode === 'page_ocr_low_quality') return 'низкое качество распознавания'
  if (errorCode === 'page_ocr_empty') return 'текст не найден'
  if (errorCode === 'page_ocr_unavailable') return 'распознавание недоступно'
  if (errorCode === 'page_ocr_failed') return 'ошибка распознавания'
  if (errorCode === 'page_ocr_text_limit') return 'превышен лимит текста'
  if (status === 'needs_ocr') return 'требуется OCR'
  if (status === 'failed') return 'ошибка обработки'
  return 'обрабатывается'
}

function shouldContinuePagePolling(status?: string): boolean {
  const materialStatus = status ?? props.material?.status
  return materialStatus === 'uploaded' || materialStatus === 'processing'
    || materialStatus === 'Загружен' || materialStatus === 'Обрабатывается'
    || Boolean(pageState.value?.pages.some((page) => page.status === 'processing' || page.renderStatus === 'pending' || page.renderStatus === 'processing'))
}

async function loadPageStatus(materialId: string, generation: number) {
  if (!open.value || props.material?.id !== materialId || generation !== pageRequestGeneration) return
  pageLoading.value = true
  pageStatusError.value = ''
  try {
    const next = await expertApi.getMaterialPages(materialId)
    if (!open.value || props.material?.id !== materialId || generation !== pageRequestGeneration) return
    pageState.value = next
    const updated: ExpertProjectMaterial = {
      ...props.material,
      pages: next.pageCount || props.material.pages,
      status: mapMaterialStatus(next.materialStatus),
    }
    if (updated.pages !== props.material.pages || updated.status !== props.material.status) emit('processing-updated', updated)
    if (shouldContinuePagePolling(next.materialStatus) && pagePollAttempts < 60) {
      pagePollAttempts++
      pagePollTimer = setTimeout(() => void loadPageStatus(materialId, generation), 2000)
    }
  } catch (exception) {
    if (!open.value || props.material?.id !== materialId || generation !== pageRequestGeneration) return
    const failure = mapExpertApiError(exception)
    pageStatusError.value = failure.message
    if (shouldContinuePagePolling() && pagePollAttempts < 60) {
      pagePollAttempts++
      pagePollTimer = setTimeout(() => void loadPageStatus(materialId, generation), 3000)
    }
  } finally {
    if (generation === pageRequestGeneration && props.material?.id === materialId) pageLoading.value = false
  }
}

function sourceLabel(source?: ExpertMaterialSource): string {
  return sourceOptions.find((item) => item.value === source)?.title ?? 'Не указан'
}

function receivedViaLabel(method?: ExpertMaterialReceivedVia): string {
  return receivedViaOptions.find((item) => item.value === method)?.title ?? 'Не указан'
}

function dateLabel(value?: string): string {
  if (!value) return 'Не указана'
  const match = value.match(/^(\d{4})-(\d{2})-(\d{2})/)
  return match ? `${match[3]}.${match[2]}.${match[1]}` : value
}

function openReceiptEditor() {
  if (!props.material) return
  receiptDraft.source = props.material.source ?? ''
  receiptDraft.receivedAt = props.material.receivedAt ?? ''
  receiptDraft.receivedVia = props.material.receivedVia ?? ''
  receiptDraft.coverMaterialId = props.material.coverMaterialId ?? ''
  receiptError.value = ''
  receiptOpen.value = true
}

async function saveReceipt() {
  if (!props.material) return
  if (!receiptDraft.source || !receiptDraft.receivedAt || !receiptDraft.receivedVia) {
    receiptError.value = 'Укажите источник, дату и способ получения материала.'
    return
  }
  savingReceipt.value = true
  receiptError.value = ''
  try {
    const material = await expertApi.updateMaterialReceipt(props.material.id, {
      source: receiptDraft.source || null,
      receivedAt: receiptDraft.receivedAt || null,
      receivedVia: receiptDraft.receivedVia || null,
      coverMaterialId: receiptDraft.coverMaterialId || null,
    })
    emit('receipt-saved', material)
    receiptOpen.value = false
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    receiptError.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    savingReceipt.value = false
  }
}

async function updateVolume(volumeId: string | null) {
  if (!props.material || volumeId === (props.material.volumeId ?? null) || savingVolume.value) return
  savingVolume.value = true
  volumeError.value = ''
  try {
    emit('volume-changed', await expertApi.updateMaterialVolume(props.material.id, volumeId))
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    volumeError.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    savingVolume.value = false
  }
}
</script>

<style scoped>
.expert-material-drawer :deep(.v-navigation-drawer__content) { display: flex; flex-direction: column; }
.expert-drawer__header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 20px; }
.expert-drawer__eyebrow { color: rgb(var(--v-theme-primary)); font-size: .67rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.expert-drawer__header h2 { margin: 5px 0 0; font-size: 1.05rem; }
.expert-material-drawer__preview { display: grid; justify-items: center; gap: 7px; min-height: 180px; margin: 0 20px; padding: 24px 16px; border-radius: var(--md-sys-shape-corner-large); color: rgba(var(--v-theme-on-surface-variant), .78); background: rgb(var(--v-theme-surface-container-low)); }
.expert-material-drawer__preview span { margin-top: 8px; color: rgb(var(--v-theme-on-surface)); font-size: .82rem; font-weight: 750; }
.expert-material-drawer__preview small { font-size: .69rem; text-align: center; }
.expert-material-drawer__image { display: block; width: 100%; max-width: 100%; max-height: 390px; object-fit: contain; border-radius: var(--md-sys-shape-corner-medium); }
.expert-material-drawer__image-error { display: grid; min-height: 132px; align-content: center; justify-items: center; gap: 9px; }
.expert-drawer__content { padding: 22px 20px; }
.expert-drawer__content dl { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 16px; }
.expert-drawer__content dt { color: rgba(var(--v-theme-on-surface-variant), .7); font-size: .72rem; }
.expert-drawer__content dd { margin: 0; font-size: .78rem; font-weight: 650; }
.expert-material-drawer__receipt-heading { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
.expert-material-drawer__receipt-heading h3 { margin: 0; font-size: .82rem; }
.expert-material-drawer__pages p { margin: 0 0 8px; color: rgba(var(--v-theme-on-surface-variant), .85); font-size: .75rem; }
.expert-material-drawer__page-list { display: grid; gap: 5px; max-height: 180px; overflow: auto; margin: 0; padding-left: 18px; font-size: .72rem; }
.expert-material-drawer__page-list li { display: flex; align-items: center; gap: 8px; }
.expert-material-drawer__page-thumb { width: 36px; height: 50px; flex: 0 0 auto; object-fit: contain; border: 1px solid rgba(var(--v-theme-outline-variant), .8); border-radius: 3px; background: white; }
.expert-material-drawer__page-thumb-button { display: block; flex: 0 0 auto; padding: 0; border: 0; background: transparent; cursor: zoom-in; }
.expert-material-drawer__page-preview { display: grid; min-height: 180px; place-items: center; }
.expert-material-drawer__page-preview img { display: block; max-width: 100%; max-height: 82vh; object-fit: contain; }
.expert-material-drawer__pages small { display: block; margin-top: 7px; color: rgba(var(--v-theme-on-surface-variant), .75); font-size: .68rem; }
.expert-material-drawer__receipt small { display: block; margin-top: 8px; color: rgba(var(--v-theme-on-surface-variant), .75); font-size: .72rem; }
.expert-material-drawer__volume h3 { margin: 0 0 10px; font-size: .82rem; }
.expert-drawer__actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; padding: 14px 20px; border-top: 1px solid rgba(var(--v-theme-outline-variant), .55); }
@media (max-width: 500px) { .expert-material-drawer { width: 100% !important; } .expert-material-drawer__image { max-height: 52dvh; } }
</style>
