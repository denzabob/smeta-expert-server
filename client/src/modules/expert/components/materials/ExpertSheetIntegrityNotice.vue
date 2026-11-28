<template>
  <v-alert v-if="hasWarnings" type="warning" variant="tonal" class="mb-4">
    <details>
      <summary>Проверка нумерации тома</summary>
      <ul class="pl-5 mt-2">
        <li v-if="report.unassignedPages">Страниц без отметки: {{ report.unassignedPages }}</li>
        <li v-if="report.missingRanges.length">Пропущенные листы: {{ missingLabels }}</li>
        <li v-for="duplicate in report.duplicates" :key="`duplicate-${duplicate.sheetNumber}-${duplicate.side}`">
          Повтор {{ label(duplicate.sheetNumber, duplicate.side) }}: {{ duplicate.pages.map(location).join('; ') }}
        </li>
        <li v-for="item in report.outOfRange" :key="`outside-${item.page.materialId}-${item.page.pageNumber}`">
          {{ label(item.sheetNumber, item.side) }} за границами тома: {{ location(item.page) }}
        </li>
      </ul>
    </details>
  </v-alert>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { ExpertSheetLocation, ExpertVolumeSheetIntegrity } from '../../types'

const props = defineProps<{ report: ExpertVolumeSheetIntegrity }>()
const hasWarnings = computed(() => props.report.unassignedPages > 0
  || props.report.missingRanges.length > 0 || props.report.outOfRange.length > 0 || props.report.duplicates.length > 0)
const missingLabels = computed(() => props.report.missingRanges.map(({ from, to }) => from === to ? String(from) : `${from}–${to}`).join(', '))

function label(number: number, side: 'front' | 'back') {
  return `л.д. ${number}${side === 'back' ? ' об.' : ''}`
}

function location(page: ExpertSheetLocation) {
  return `${page.materialName}, страница ${page.pageNumber}`
}
</script>
