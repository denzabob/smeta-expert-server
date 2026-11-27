<template>
  <component
    :is="server ? VDataTableServer : VDataTable"
    v-bind="{ ...$attrs, ...pagingProps }"
    :density="density"
    :no-data-text="noDataText"
    loading-text="Загрузка…"
    hover
    class="app-data-table"
    :class="{ 'app-data-table--compact': density === 'compact' }"
  >
    <template v-for="(_, name) in $slots" #[name]="slotProps">
      <slot :name="name" v-bind="slotProps || {}" />
    </template>
  </component>
</template>

<script setup lang="ts">
import { computed, ref, useAttrs, watch } from 'vue'
import { VDataTable, VDataTableServer } from 'vuetify/components/VDataTable'

/**
 * Единая таблица реестров (UI_UX_ROADMAP.md, блок 2.5; концепция §6.3).
 * Обёртка над v-data-table: все атрибуты и слоты передаются как есть, поверх задаются
 * общие умолчания — плотные строки, 50 строк на странице с запоминанием выбора,
 * понятный текст пустой таблицы, заголовки без капса, ровные колонки чисел
 * (для колонок с `align: 'end'`).
 */
defineOptions({ inheritAttrs: false })

const props = withDefaults(
  defineProps<{
    /** Ключ для запоминания числа строк на странице (например, 'projects'). */
    storageKey?: string
    density?: 'default' | 'comfortable' | 'compact'
    noDataText?: string
    defaultItemsPerPage?: number
    /**
     * Серверная пагинация: строки приходят страницами с API, таблица их не режет.
     * Страница передаёт `items-length`, `page`, `items-per-page` и слушает их изменения.
     */
    server?: boolean
  }>(),
  {
    storageKey: undefined,
    density: 'compact',
    noDataText: 'Ничего не найдено',
    defaultItemsPerPage: 50,
    server: false,
  },
)

const itemsPerPageOptions = [
  { value: 25, title: '25' },
  { value: 50, title: '50' },
  { value: 100, title: '100' },
  { value: -1, title: 'Все' },
]

const storageName = props.storageKey ? `app-table:${props.storageKey}:per-page` : null

function readStoredPerPage(): number {
  if (!storageName) return props.defaultItemsPerPage
  try {
    const stored = Number(window.localStorage.getItem(storageName))
    return itemsPerPageOptions.some((option) => option.value === stored) ? stored : props.defaultItemsPerPage
  } catch {
    return props.defaultItemsPerPage
  }
}

const itemsPerPage = ref(readStoredPerPage())

// Если число строк задаёт сама страница (серверная пагинация), не перехватываем его
const attrs = useAttrs()
const controlledPaging = computed(() => 'itemsPerPage' in attrs || 'items-per-page' in attrs)
// «Все» для серверной таблицы не предлагаем: это выгрузка всего справочника одним запросом
const serverItemsPerPageOptions = itemsPerPageOptions.filter((option) => option.value !== -1)

const pagingProps = computed(() => (controlledPaging.value
  ? { itemsPerPageOptions: props.server ? serverItemsPerPageOptions : itemsPerPageOptions }
  : {
      itemsPerPage: itemsPerPage.value,
      itemsPerPageOptions,
      'onUpdate:itemsPerPage': (value: number) => { itemsPerPage.value = value },
    }))

watch(itemsPerPage, (value) => {
  if (!storageName) return
  try {
    window.localStorage.setItem(storageName, String(value))
  } catch {
    // хранилище недоступно (приватный режим) — просто не запоминаем
  }
})
</script>

<style scoped>
/* stylelint-disable declaration-no-important -- глобальные правила таблиц (design-system.scss) заданы с !important */

/* Заголовки колонок: 12px, без капса (концепция §4.2) */
.app-data-table :deep(thead th) {
  font-size: var(--font-size-caption) !important;
  font-weight: 600 !important;
  letter-spacing: 0 !important;
  text-transform: none !important;
}

/* Плотные строки — 36px (глобальное правило задаёт всем таблицам 44px) */
.app-data-table--compact :deep(tbody tr),
.app-data-table--compact :deep(tbody td) {
  height: var(--ds-table-row-height-compact) !important;
}

/* stylelint-enable declaration-no-important */

/* Числа в колонках, выровненных вправо, — табличными цифрами, чтобы разряды стояли ровно */
.app-data-table :deep(td.v-data-table-column--align-end),
.app-data-table :deep(th.v-data-table-column--align-end) {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
</style>
