<template>
  <div ref="root" class="recognition-start">
    <p class="recognition-start__intro">
      Модель прочитает прайс и предложит строки. В цены ничего не попадёт, пока вы не проверите их и не создадите импорт.
      Источник сохраняется как подтверждение цены: файл виден только вам, снимок веб-страницы — вместе с ценой.
    </p>

    <div v-if="balance" class="recognition-start__balance">
      <v-icon icon="mdi-counter" size="16" />
      <span>{{ balanceText(balance) }}</span>
    </div>
    <v-alert v-else-if="balanceError" type="warning" variant="tonal" density="compact">
      {{ balanceError }}
    </v-alert>

    <v-file-input
      :model-value="files"
      label="Таблица или скриншоты прайса"
      :accept="accept"
      multiple
      chips
      show-size
      variant="outlined"
      density="comfortable"
      prepend-icon=""
      prepend-inner-icon="mdi-paperclip"
      hint="Excel, ODS или CSV — один файл до 300 строк. Скриншоты PNG, JPG, WebP — до 5, их можно вставить из буфера (Ctrl+V). Каждый файл до 10 МБ."
      persistent-hint
      :loading="sheetsLoading"
      :error-messages="fileError ? [fileError] : []"
      @update:model-value="onFiles"
    />

    <v-btn
      v-if="canReadClipboard"
      class="recognition-start__paste"
      variant="tonal"
      size="small"
      prepend-icon="mdi-content-paste"
      :loading="clipboardLoading"
      :disabled="submitting"
      @click="pasteFromClipboard"
    >
      Вставить из буфера
    </v-btn>

    <v-select
      v-if="sheets.length > 1"
      v-model="sheetIndex"
      :items="sheets.map((title, value) => ({ title, value }))"
      label="Лист"
      variant="outlined"
      density="comfortable"
    />

    <v-text-field
      v-model="url"
      label="Или ссылка на страницу с ценами"
      placeholder="https://"
      variant="outlined"
      density="comfortable"
      prepend-inner-icon="mdi-link-variant"
      inputmode="url"
      hint="Снимем до пяти экранов страницы и прочитаем текст на них. Страницы за входом по паролю и с капчей загружайте скриншотом."
      persistent-hint
      :error-messages="urlError ? [urlError] : []"
      @update:model-value="urlError = null; submitError = null"
    />

    <v-alert v-if="submitError" type="error" variant="tonal" density="compact">
      {{ submitError }}
    </v-alert>
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'

import {
  createExtraction,
  createExtractionFromUrl,
  getAiTokenBalance,
  listSheetNames,
  type AiTokenBalance,
  type Extraction,
} from '@/api/priceExtractions'
import {
  IMAGE_EXTENSIONS,
  TABLE_EXTENSIONS,
  apiErrorText,
  balanceText,
  extensionOf,
  filesProblem,
  pageUrlProblem,
  withPasted,
} from './recognition'

const accept = [...TABLE_EXTENSIONS, ...IMAGE_EXTENSIONS].map((ext) => `.${ext}`).join(',')
// Кнопка нужна там, где нет Ctrl+V; читать буфер по нажатию умеют не все браузеры.
const canReadClipboard = typeof navigator.clipboard?.read === 'function'

const root = ref<HTMLElement | null>(null)
const clipboardLoading = ref(false)
const files = ref<File[]>([])
const url = ref('')
const urlError = ref<string | null>(null)
const sheets = ref<string[]>([])
const sheetIndex = ref(0)
const sheetsLoading = ref(false)
const fileError = ref<string | null>(null)
const submitError = ref<string | null>(null)
const submitting = ref(false)
const balance = ref<AiTokenBalance | null>(null)
const balanceError = ref<string | null>(null)
let selection = 0

// Фокус после открытия окна может быть где угодно, поэтому вставка слушается на документе.
onMounted(() => document.addEventListener('paste', onPaste))
onBeforeUnmount(() => document.removeEventListener('paste', onPaste))

onMounted(async () => {
  try {
    balance.value = await getAiTokenBalance()
  } catch (error) {
    balanceError.value = apiErrorText(error, 'Не удалось узнать остаток AI-токенов.')
  }
})

async function onFiles(value: File | File[] | null | undefined): Promise<void> {
  files.value = Array.isArray(value) ? value : value ? [value] : []
  sheets.value = []
  sheetIndex.value = 0
  submitError.value = null
  fileError.value = files.value.length ? filesProblem(files.value) : null
  const current = ++selection

  const only = files.value.length === 1 ? files.value[0]! : null
  if (!only || fileError.value || !['xlsx', 'xls', 'ods'].includes(extensionOf(only.name))) return

  sheetsLoading.value = true
  try {
    const names = await listSheetNames(only)
    if (current === selection) sheets.value = names
  } catch (error) {
    // Без списка листов распознаётся первый; настоящую причину сообщит запуск.
    if (current === selection) fileError.value = apiErrorText(error, 'Не удалось прочитать файл.')
  } finally {
    if (current === selection) sheetsLoading.value = false
  }
}

/** Картинка из буфера становится скриншотом прайса; обычный текст вставляется как всегда. */
function onPaste(event: ClipboardEvent): void {
  const overlay = root.value?.closest('.v-overlay')
  if (overlay && !overlay.classList.contains('v-overlay--active')) return

  const images = Array.from(event.clipboardData?.items ?? [])
    .filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
    .map((item) => item.getAsFile())
    .filter((file): file is File => file !== null)
  if (images.length === 0) return

  event.preventDefault()
  addPasted(images)
}

async function pasteFromClipboard(): Promise<void> {
  if (clipboardLoading.value) return
  clipboardLoading.value = true
  try {
    const images: Blob[] = []
    for (const item of await navigator.clipboard.read()) {
      const type = item.types.find((value) => value.startsWith('image/'))
      if (type) images.push(await item.getType(type))
    }
    if (images.length === 0) fileError.value = 'В буфере обмена нет изображения. Сделайте снимок экрана и повторите.'
    else addPasted(images)
  } catch {
    fileError.value = 'Браузер не дал прочитать буфер обмена. Нажмите Ctrl+V или выберите файл.'
  } finally {
    clipboardLoading.value = false
  }
}

function addPasted(images: Blob[]): void {
  if (submitting.value) return
  const result = withPasted(files.value, images)
  if (result.problem) fileError.value = result.problem
  else void onFiles(result.files)
}

/** Запускает распознавание; null — не запущено, причина показана в форме. */
async function submit(): Promise<Extraction | null> {
  if (submitting.value) return null
  submitError.value = null
  const page = url.value.trim()
  if (page && files.value.length > 0) {
    submitError.value = 'Укажите что-то одно: файлы или ссылку на страницу.'
    return null
  }
  urlError.value = page ? pageUrlProblem(page) : null
  fileError.value = page ? null : filesProblem(files.value)
  if (urlError.value || fileError.value) return null

  submitting.value = true
  try {
    return page ? await createExtractionFromUrl(page) : await createExtraction(files.value, sheetIndex.value)
  } catch (error) {
    submitError.value = apiErrorText(error, 'Не удалось запустить распознавание.')
    return null
  } finally {
    submitting.value = false
  }
}

defineExpose({ submit, submitting })
</script>

<style scoped>
.recognition-start {
  display: grid;
  gap: var(--space-3);
}

.recognition-start__paste {
  justify-self: start;
}

.recognition-start__intro {
  margin: 0;
  color: var(--color-text-secondary);
  font-size: var(--font-size-body);
}

.recognition-start__balance {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--color-text-secondary);
  font-size: var(--font-size-small);
  font-variant-numeric: tabular-nums;
}
</style>
