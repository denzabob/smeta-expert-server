<template>
  <v-dialog :model-value="true" :persistent="saving || dirty" max-width="720" scrollable @update:model-value="closeIfDismissed">
    <v-card>
      <v-card-title>Проверка страницы {{ pageNumber }}</v-card-title>
      <v-card-text>
        <v-progress-linear v-if="loading" indeterminate aria-label="Загружается текст страницы" />
        <v-alert v-if="error" type="error" variant="tonal" class="mb-3">{{ error }}</v-alert>
        <template v-if="review">
          <p v-if="review.status === 'uninformative'" class="mb-3">Страница отмечена как неинформативная.</p>
          <v-textarea v-model="text" label="Текст страницы" :rows="6" auto-grow :max-rows="14" :disabled="saving" />
          <section v-if="alternate" class="mb-4" aria-label="Повторное распознавание" aria-live="polite">
            <v-btn v-if="alternate.status === 'idle' || alternate.status === 'failed'" variant="tonal" :loading="startingAlternate" @click="startAlternate">Распознать классическим движком</v-btn>
            <p v-if="alternate.status === 'queued'" class="mt-2">Страница в очереди на повторное распознавание.</p>
            <p v-if="alternate.status === 'running'" class="mt-2">Идёт повторное распознавание страницы.</p>
            <p v-if="alternate.status === 'failed'" class="mt-2">Не удалось повторно распознать страницу.</p>
            <template v-if="alternate.status === 'ready'">
              <template v-if="alternate.text">
                <v-textarea :model-value="alternate.text" label="Черновик классического OCR" :rows="3" :max-rows="8" auto-grow readonly />
                <v-btn variant="tonal" :disabled="saving || conflict || text === alternate.text" @click="text = alternate.text ?? ''">Подставить черновик</v-btn>
              </template>
              <p v-else>Классический движок не нашёл текст на странице.</p>
            </template>
          </section>
          <v-alert v-if="alternateError" type="warning" variant="tonal" class="mb-3">{{ alternateError }} <v-btn size="small" variant="text" @click="loadAlternate">Обновить</v-btn></v-alert>
          <v-btn v-if="imageAvailable && !imageUrl" variant="tonal" :loading="loadingImage" @click="loadImage">Показать изображение страницы</v-btn>
          <v-alert v-if="imageError" type="warning" variant="tonal" class="mt-3">{{ imageError }}</v-alert>
          <img v-if="imageUrl" :src="imageUrl" :alt="`Изображение страницы ${pageNumber}`" class="review-image mt-3" />
        </template>
      </v-card-text>
      <v-card-actions class="flex-wrap">
        <v-btn :disabled="saving" @click="$emit('close')">{{ dirty ? 'Отменить правку' : 'Закрыть' }}</v-btn>
        <v-btn v-if="review?.status" :disabled="saving || dirty || conflict" @click="save('reopen')">Отменить отметку</v-btn>
        <v-btn v-if="review && review.status !== 'uninformative'" :disabled="saving || dirty || conflict" @click="save('mark_uninformative')">Неинформативна</v-btn>
        <v-spacer />
        <v-btn v-if="review" color="primary" variant="flat" :loading="saving" :disabled="!text.trim() || conflict" @click="save('correct')">Сохранить текст</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { expertApi, mapExpertApiError } from '../../api'
import type { ExpertMaterialAlternateOcr, ExpertMaterialPageReview, ExpertMaterialPageReviewAction } from '../../types'

const props = defineProps<{ materialId: string; pageNumber: number; imageAvailable?: boolean }>()
const emit = defineEmits<{
  close: []
  saved: [review: ExpertMaterialPageReview]
}>()

const review = ref<ExpertMaterialPageReview | null>(null)
const text = ref('')
const error = ref('')
const conflict = ref(false)
const loading = ref(true)
const saving = ref(false)
const imageUrl = ref('')
const imageError = ref('')
const loadingImage = ref(false)
const alternate = ref<ExpertMaterialAlternateOcr | null>(null)
const alternateError = ref('')
const startingAlternate = ref(false)
const dirty = computed(() => review.value !== null && text.value !== review.value.text)
let mounted = true
let alternateTimer: ReturnType<typeof setTimeout> | undefined

onBeforeUnmount(() => {
  mounted = false
  clearTimeout(alternateTimer)
  if (imageUrl.value) URL.revokeObjectURL(imageUrl.value)
})

onMounted(async () => {
  try {
    review.value = await expertApi.getMaterialPageReview(props.materialId, props.pageNumber)
    text.value = review.value.text
    if (mounted) void loadAlternate()
  } catch (exception) {
    error.value = mapExpertApiError(exception).message
  } finally {
    loading.value = false
  }
})

function closeIfDismissed(isOpen: boolean) {
  if (!isOpen) emit('close')
}

function setAlternate(result: ExpertMaterialAlternateOcr | null) {
  if (!mounted) return
  clearTimeout(alternateTimer)
  alternate.value = result
  if (result?.status === 'queued' || result?.status === 'running') {
    alternateTimer = setTimeout(() => void loadAlternate(), 3000)
  }
}

async function loadAlternate() {
  clearTimeout(alternateTimer)
  alternateError.value = ''
  try {
    setAlternate(await expertApi.getMaterialPageAlternateOcr(props.materialId, props.pageNumber))
  } catch (exception) {
    if (mounted) alternateError.value = mapExpertApiError(exception).message
  }
}

async function startAlternate() {
  if (startingAlternate.value) return
  startingAlternate.value = true
  alternateError.value = ''
  try {
    setAlternate(await expertApi.startMaterialPageAlternateOcr(props.materialId, props.pageNumber))
  } catch (exception) {
    if (mounted) alternateError.value = mapExpertApiError(exception).message
  } finally {
    if (mounted) startingAlternate.value = false
  }
}

async function loadImage() {
  if (loadingImage.value || imageUrl.value) return
  loadingImage.value = true
  imageError.value = ''
  try {
    const image = await expertApi.getMaterialPageImage(props.materialId, props.pageNumber)
    if (mounted) imageUrl.value = URL.createObjectURL(image)
  } catch {
    if (mounted) imageError.value = 'Не удалось загрузить изображение страницы.'
  } finally {
    if (mounted) loadingImage.value = false
  }
}

async function save(action: ExpertMaterialPageReviewAction) {
  if (!review.value || saving.value || conflict.value) return
  saving.value = true
  error.value = ''
  try {
    const updated = await expertApi.saveMaterialPageReview(props.materialId, props.pageNumber, {
      action,
      revision: review.value.revision,
      ...(action === 'correct' ? { text: text.value } : {}),
    })
    emit('saved', updated)
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    conflict.value = failure.status === 409
    error.value = conflict.value
      ? 'Страница уже изменена. Скопируйте свою правку при необходимости и откройте страницу снова.'
      : Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.review-image { display: block; max-width: 100%; height: auto; }
</style>
