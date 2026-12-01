<template>
  <section class="recognition-source" aria-label="Источник цен">
    <div v-if="sources.length > 1" class="recognition-source__tabs" role="tablist" aria-label="Файлы источника">
      <v-btn
        v-for="source in sources"
        :key="source.id"
        size="small"
        role="tab"
        :variant="source.id === current?.id ? 'tonal' : 'text'"
        :color="source.id === current?.id ? 'primary' : undefined"
        :aria-selected="source.id === current?.id"
        @click="emit('select', source.id)"
      >
        {{ tabLabel(source) }}
      </v-btn>
    </div>

    <template v-if="current">
      <div class="recognition-source__head">
        <span class="recognition-source__name" :title="current.name">{{ current.name }}</span>
        <v-btn
          v-if="isImage && imageUrl"
          variant="text"
          size="small"
          :prepend-icon="zoomed ? 'mdi-magnify-minus-outline' : 'mdi-magnify-plus-outline'"
          :aria-pressed="zoomed"
          @click="zoomed = !zoomed"
        >
          {{ zoomed ? 'По ширине' : 'Крупнее' }}
        </v-btn>
        <v-btn variant="text" size="small" prepend-icon="mdi-download-outline" :loading="downloading" @click="download">
          Скачать
        </v-btn>
      </div>

      <v-alert v-if="error" type="error" variant="tonal" density="compact">{{ error }}</v-alert>

      <div v-if="isImage" class="recognition-source__frame">
        <v-progress-circular v-if="!imageUrl && !error" indeterminate color="primary" />
        <img
          v-else-if="imageUrl"
          :src="imageUrl"
          :alt="`Снимок прайса: ${current.name}`"
          :class="['recognition-source__image', { 'recognition-source__image--zoomed': zoomed }]"
        />
      </div>
      <p v-else class="recognition-source__hint">
        {{ page
          ? 'Это текст страницы, по нему проверялись цены. Под каждой строкой показано, из какой строки он взят.'
          : 'Под каждой строкой показано, из какой строки таблицы взята цена. Весь файл можно скачать.' }}
      </p>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'

import { loadExtractionSource, type ExtractionSource } from '@/api/priceExtractions'
import { apiErrorText } from './recognition'

const props = defineProps<{
  sources: ExtractionSource[]
  selectedId: number | null
  /** Источники — снимки экранов веб-страницы и её текст. */
  page?: boolean
}>()

function tabLabel(source: ExtractionSource): string {
  if (!props.page) return `Файл ${source.position}`
  return source.mime_type.startsWith('image/') ? `Экран ${source.position}` : 'Текст'
}

const emit = defineEmits<{ (event: 'select', sourceId: number): void }>()

const current = computed(() => props.sources.find((source) => source.id === props.selectedId) ?? props.sources[0] ?? null)
const isImage = computed(() => current.value?.mime_type.startsWith('image/') ?? false)
const imageUrl = ref<string | null>(null)
const error = ref<string | null>(null)
const zoomed = ref(false)
const downloading = ref(false)

// Снимки загружаются по одному разу и освобождаются при закрытии.
const cache = new Map<number, string>()
let mounted = true

watch(
  () => current.value?.id,
  async () => {
    const source = current.value
    imageUrl.value = null
    error.value = null
    zoomed.value = false
    if (!source || !isImage.value) return

    const cached = cache.get(source.id)
    if (cached) {
      imageUrl.value = cached
      return
    }
    try {
      const url = URL.createObjectURL(await loadExtractionSource(source.url))
      if (!mounted) {
        URL.revokeObjectURL(url)
        return
      }
      cache.set(source.id, url)
      if (current.value?.id === source.id) imageUrl.value = url
    } catch (cause) {
      if (current.value?.id === source.id) error.value = apiErrorText(cause, 'Не удалось загрузить снимок.')
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  mounted = false
  cache.forEach((url) => URL.revokeObjectURL(url))
  cache.clear()
})

async function download(): Promise<void> {
  const source = current.value
  if (!source || downloading.value) return
  downloading.value = true
  try {
    const url = URL.createObjectURL(await loadExtractionSource(source.url))
    const link = document.createElement('a')
    link.href = url
    link.download = source.name
    link.click()
    URL.revokeObjectURL(url)
  } catch (cause) {
    error.value = apiErrorText(cause, 'Не удалось скачать файл.')
  } finally {
    downloading.value = false
  }
}
</script>

<style scoped>
.recognition-source {
  display: grid;
  /* Без явной колонки её ширину задаёт сам снимок, и панель вылезает за экран. */
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-2);
  align-content: start;
  min-width: 0;
}

.recognition-source__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
}

.recognition-source__head {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.recognition-source__name {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--font-size-body);
  font-weight: 600;
}

.recognition-source__frame {
  min-height: 160px;
  text-align: center;
  max-height: 64vh;
  overflow: auto;
  padding: var(--space-2);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface-subtle);
}

.recognition-source__image {
  display: block;
  max-width: 100%;
  margin-inline: auto;
}

.recognition-source__image--zoomed {
  max-width: none;
}

.recognition-source__hint {
  margin: 0;
  color: var(--color-text-secondary);
  font-size: var(--font-size-small);
}
</style>
