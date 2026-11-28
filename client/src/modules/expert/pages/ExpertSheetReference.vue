<template>
  <div class="expert-section-page">
    <div class="expert-section-page__header">
      <div><span>Материалы</span><h1>Переход к листу дела</h1></div>
      <v-btn variant="text" prepend-icon="mdi-arrow-left" :to="{ name: 'expert-project-materials', params: { projectId: project.id } }">К материалам</v-btn>
    </div>
    <v-form v-if="projectMode === 'real'" class="d-flex flex-wrap align-start ga-2 mb-4" @submit.prevent="findReference">
      <v-text-field v-model="input" label="Ссылка на лист" placeholder="т. 4, л.д. 120 об." maxlength="100" hide-details />
      <v-btn type="submit" variant="flat" color="primary" :loading="loading" :disabled="!input.trim()">Открыть</v-btn>
    </v-form>
    <v-alert v-if="projectMode === 'demo'" type="info" variant="tonal">Переход по листам доступен в рабочем деле.</v-alert>
    <v-alert v-if="error" type="warning" variant="tonal" class="mb-4">{{ error }}</v-alert>
    <v-alert v-if="result?.numberingChanged" type="warning" variant="tonal" class="mb-4">
      Нумерация изменилась. Открыта та же страница PDF, которая была указана в ссылке.
    </v-alert>

    <v-card v-if="result && current" variant="flat">
      <v-card-title>{{ result.label }}</v-card-title>
      <v-card-subtitle>{{ current.materialName }} · стр. {{ current.pageNumber }} PDF</v-card-subtitle>
      <v-card-text>
        <v-pagination v-if="result.pages.length > 1" v-model="position" :length="result.pages.length" :total-visible="5" density="compact" aria-label="Страницы диапазона" />
        <p v-if="result.pages.length > 1" class="mb-3">{{ current.label }}</p>
        <v-progress-linear v-if="loadingImage" indeterminate aria-label="Загружается изображение страницы" />
        <v-alert v-else-if="imageError" type="info" variant="tonal">
          {{ imageError }}
          <v-btn size="small" variant="text" @click="loadReference">Обновить</v-btn>
        </v-alert>
        <img v-if="imageUrl" :src="imageUrl" :alt="current.label" class="expert-sheet-reference__image" />
        <v-text-field
          v-if="copyFallback"
          :model-value="copyFallback"
          label="Ссылка для копирования"
          readonly
          class="mt-3"
          @focus="selectCopyFallback"
        />
      </v-card-text>
      <v-card-actions class="flex-wrap">
        <v-btn variant="tonal" prepend-icon="mdi-link-variant" @click="copyLink(false)">Копировать ссылку на страницу</v-btn>
        <v-btn v-if="result.pages.length > 1" variant="text" @click="copyLink(true)">Копировать ссылку на диапазон</v-btn>
      </v-card-actions>
    </v-card>
    <v-snackbar v-model="copied" :timeout="1800">Ссылка скопирована</v-snackbar>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { expertApi, mapExpertApiError } from '../api'
import { expertSheetRoute, readExpertSheetTarget, type ExpertSheetTarget } from '../sheetReference'
import type { ExpertProject, ExpertProjectMode, ExpertSheetReference } from '../types'

const props = defineProps<{ project: ExpertProject; projectMode: ExpertProjectMode }>()
const route = useRoute()
const router = useRouter()
const target = computed(() => readExpertSheetTarget(route.query))
const input = ref('')
const result = ref<ExpertSheetReference | null>(null)
const position = ref(1)
const current = computed(() => result.value?.pages[position.value - 1] ?? null)
const loading = ref(false)
const error = ref('')
const loadingImage = ref(false)
const imageError = ref('')
const imageUrl = ref('')
const copyFallback = ref('')
const copied = ref(false)
let referenceSequence = 0
let imageSequence = 0

watch(() => [props.project.id, target.value] as const, () => {
  const value = target.value
  if (value && 'reference' in value) input.value = value.reference
  void loadReference()
}, { immediate: true })
watch(current, (page) => {
  copyFallback.value = ''
  void loadImage(page)
})
onBeforeUnmount(() => {
  referenceSequence++
  imageSequence++
  releaseImage()
})

function findReference() {
  const reference = input.value.trim()
  if (!reference) return
  const existing = target.value
  if (existing && 'reference' in existing && existing.reference === reference) {
    void loadReference()
  } else {
    void router.push(expertSheetRoute(props.project.id, { reference }))
  }
}

async function loadReference() {
  const sequence = ++referenceSequence
  const value = target.value
  loading.value = false
  error.value = ''
  imageSequence++
  releaseImage()
  copyFallback.value = ''
  result.value = null
  position.value = 1
  if (props.projectMode !== 'real') return
  if (!value) {
    if (['reference', 'material', 'page', 'last', 'citation'].some((key) => key in route.query)) error.value = 'Некорректная ссылка на страницу PDF.'
    return
  }
  loading.value = true
  try {
    const resolved = await expertApi.resolveSheetReference(props.project.id, value)
    if (sequence === referenceSequence) result.value = resolved
  } catch (exception) {
    if (sequence !== referenceSequence) return
    const failure = mapExpertApiError(exception)
    error.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    if (sequence === referenceSequence) loading.value = false
  }
}

function releaseImage() {
  if (imageUrl.value) URL.revokeObjectURL(imageUrl.value)
  imageUrl.value = ''
}

async function loadImage(page: ExpertSheetReference['pages'][number] | null) {
  const sequence = ++imageSequence
  releaseImage()
  imageError.value = ''
  loadingImage.value = false
  if (!page) return
  if (!page.rendered) {
    imageError.value = 'Изображение страницы пока недоступно.'
    return
  }
  loadingImage.value = true
  try {
    const blob = await expertApi.getMaterialPageImage(page.materialId, page.pageNumber)
    if (sequence === imageSequence) imageUrl.value = URL.createObjectURL(blob)
  } catch {
    if (sequence === imageSequence) imageError.value = 'Не удалось открыть изображение страницы.'
  } finally {
    if (sequence === imageSequence) loadingImage.value = false
  }
}

async function copyLink(range: boolean) {
  const page = current.value
  if (!page || !result.value) return
  let destination: ExpertSheetTarget = { materialId: page.materialId, page: page.pageNumber, citation: page.label }
  if (range) {
    const pages = result.value.pages
    const first = pages[0]
    if (!first) return
    destination = pages.length <= 1000 && pages.every((entry, index) => entry.materialId === first.materialId && entry.pageNumber === first.pageNumber + index)
      ? { materialId: first.materialId, page: first.pageNumber, lastPage: first.pageNumber + pages.length - 1, citation: result.value.label }
      : { reference: result.value.label }
  }
  const url = new URL(router.resolve(expertSheetRoute(props.project.id, destination)).href, window.location.origin).href
  copyFallback.value = ''
  try {
    await navigator.clipboard.writeText(url)
    copied.value = true
  } catch {
    copyFallback.value = url
  }
}

function selectCopyFallback(event: FocusEvent) {
  if (event.target instanceof HTMLInputElement) event.target.select()
}
</script>

<style scoped>
.expert-sheet-reference__image { display: block; max-width: 100%; height: auto; margin-inline: auto; }
</style>
