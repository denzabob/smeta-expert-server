<template>
  <div class="recognition-start">
    <p class="recognition-start__intro">
      Модель прочитает прайс и предложит строки. В цены ничего не попадёт, пока вы не проверите их и не создадите импорт.
      Файл сохраняется как подтверждение цены и виден только вам.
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
      hint="Excel, ODS или CSV — один файл до 300 строк. Скриншоты PNG, JPG, WebP — до 5. Каждый файл до 10 МБ."
      persistent-hint
      :loading="sheetsLoading"
      :error-messages="fileError ? [fileError] : []"
      @update:model-value="onFiles"
    />

    <v-select
      v-if="sheets.length > 1"
      v-model="sheetIndex"
      :items="sheets.map((title, value) => ({ title, value }))"
      label="Лист"
      variant="outlined"
      density="comfortable"
    />

    <v-alert v-if="submitError" type="error" variant="tonal" density="compact">
      {{ submitError }}
    </v-alert>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'

import {
  createExtraction,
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
} from './recognition'

const accept = [...TABLE_EXTENSIONS, ...IMAGE_EXTENSIONS].map((ext) => `.${ext}`).join(',')

const files = ref<File[]>([])
const sheets = ref<string[]>([])
const sheetIndex = ref(0)
const sheetsLoading = ref(false)
const fileError = ref<string | null>(null)
const submitError = ref<string | null>(null)
const submitting = ref(false)
const balance = ref<AiTokenBalance | null>(null)
const balanceError = ref<string | null>(null)
let selection = 0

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

/** Запускает распознавание; null — не запущено, причина показана в форме. */
async function submit(): Promise<Extraction | null> {
  if (submitting.value) return null
  submitError.value = null
  fileError.value = filesProblem(files.value)
  if (fileError.value) return null

  submitting.value = true
  try {
    return await createExtraction(files.value, sheetIndex.value)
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
  margin-top: var(--space-4);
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
