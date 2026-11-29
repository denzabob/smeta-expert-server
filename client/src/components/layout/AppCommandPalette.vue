<template>
  <v-dialog
    :model-value="modelValue"
    max-width="640"
    content-class="cmdk-dialog"
    scrim="rgba(0,0,0,0.32)"
    @update:model-value="emit('update:modelValue', $event)"
    @after-leave="query = ''"
  >
    <div class="cmdk" @keydown="onKeydown">
      <div class="cmdk__search">
        <v-icon icon="mdi-magnify" size="20" class="cmdk__search-icon" />
        <input
          ref="inputRef"
          v-model="query"
          class="cmdk__input"
          type="text"
          role="combobox"
          aria-label="Поиск проектов и разделов"
          aria-autocomplete="list"
          :aria-expanded="flatItems.length > 0"
          aria-controls="cmdk-list"
          :aria-activedescendant="activeItem ? optionId(activeItem) : undefined"
          placeholder="Номер дела, адрес или раздел…"
          autocomplete="off"
          spellcheck="false"
        />
        <kbd class="cmdk__kbd">Esc</kbd>
      </div>

      <div id="cmdk-list" ref="listRef" class="cmdk__list" role="listbox" aria-label="Результаты">
        <!-- Статус проектов — на месте их группы, первой в списке -->
        <div v-if="projectsLoading" class="cmdk__status" role="status">
          <v-progress-circular indeterminate size="14" width="2" class="mr-2" />
          Загружаем проекты…
        </div>
        <div v-else-if="projectsError" class="cmdk__status" role="status">
          Не удалось загрузить проекты.
          <button type="button" class="cmdk__retry" @click="loadProjects(true)">Повторить</button>
        </div>

        <template v-for="group in groups" :key="group.group">
          <div class="cmdk__group" role="presentation">{{ group.label }}</div>
          <div
            v-for="item in group.items"
            :id="optionId(item)"
            :key="item.id"
            class="cmdk__item"
            :class="{ 'cmdk__item--active': activeItem?.id === item.id }"
            role="option"
            :aria-selected="activeItem?.id === item.id"
            @mousemove="setActive(item)"
            @click="open(item, $event.ctrlKey || $event.metaKey)"
            @auxclick.prevent="$event.button === 1 && open(item, true)"
          >
            <v-icon :icon="item.icon" size="18" class="cmdk__item-icon" />
            <span class="cmdk__item-text">
              <span class="cmdk__item-title">{{ item.title }}</span>
              <span v-if="item.subtitle" class="cmdk__item-subtitle">{{ item.subtitle }}</span>
            </span>
            <v-icon v-if="item.external" icon="mdi-open-in-new" size="14" class="cmdk__item-hint" />
          </div>
        </template>

        <div v-if="!flatItems.length && !projectsLoading" class="cmdk__empty">
          Ничего не найдено по запросу «{{ query.trim() }}»
        </div>
      </div>

      <div class="cmdk__footer">
        <span aria-hidden="true"><kbd class="cmdk__kbd">↑</kbd><kbd class="cmdk__kbd">↓</kbd> выбор</span>
        <span aria-hidden="true"><kbd class="cmdk__kbd">Enter</kbd> открыть</span>
        <span aria-hidden="true"><kbd class="cmdk__kbd">Ctrl</kbd>+<kbd class="cmdk__kbd">Enter</kbd> в новой вкладке</span>
        <button type="button" class="cmdk__help" @click="emit('show-shortcuts')">
          Все сочетания <kbd class="cmdk__kbd">?</kbd>
        </button>
      </div>
    </div>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import api from '@/api/axios'
import { useAuthStore } from '@/stores/auth'
import { canAccessServiceConsole } from '@/utils/serviceAccess'
import { sidebarSections, accountMenuItems } from '@/layouts/shell/sidebarConfig'
import { buildApplicationMenu } from '@/modules/price-indices/application'
import { usePriceIndicesCapabilitiesStore } from '@/modules/price-indices/stores/priceIndicesCapabilities'
import {
  projectToCommand,
  searchCommands,
  type CommandItem,
  type ProjectLike,
} from './commandPalette'

const props = defineProps<{ modelValue: boolean }>()
const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'show-shortcuts'): void
}>()

const router = useRouter()
const authStore = useAuthStore()
const priceIndicesCapabilities = usePriceIndicesCapabilitiesStore()

const query = ref('')
const activeId = ref<string | null>(null)
const inputRef = ref<HTMLInputElement | null>(null)
const listRef = ref<HTMLElement | null>(null)

// ── Проекты: грузим при первом открытии, обновляем не чаще раза в минуту ──
const PROJECTS_TTL_MS = 60_000
const projects = ref<ProjectLike[]>([])
const projectsLoading = ref(false)
const projectsError = ref(false)
let projectsLoadedAt = 0

async function loadProjects(force = false) {
  if (projectsLoading.value) return
  if (!force && projectsLoadedAt && Date.now() - projectsLoadedAt < PROJECTS_TTL_MS) return
  projectsLoading.value = true
  projectsError.value = false
  try {
    const { data } = await api.get('/api/projects')
    projects.value = Array.isArray(data) ? data : []
    projectsLoadedAt = Date.now()
  } catch {
    projectsError.value = true
  } finally {
    projectsLoading.value = false
  }
}

// ── Разделы, приложения, аккаунт: из тех же конфигураций, что и меню ──
function routeHref(name: string): string | null {
  if (!router.hasRoute(name)) return null

  const route = router.resolve({ name })
  if (route.meta.requiresAdmin && !canAccessServiceConsole(authStore.user)) return null

  return route.href
}

const staticItems = computed<CommandItem[]>(() => {
  const me = authStore.user as ({ id: number } & Record<string, unknown>) | null
  const items: CommandItem[] = []

  for (const section of sidebarSections) {
    if (section.visibleIf && !section.visibleIf(me)) continue
    for (const item of section.items) {
      if (item.visibleIf && !item.visibleIf(me)) continue
      const to = routeHref(item.routeName)
      if (!to) continue
      items.push({ id: `section:${item.routeName}`, group: 'sections', title: item.title, subtitle: section.title, icon: item.icon, to })
    }
  }

  for (const app of buildApplicationMenu(me, priceIndicesCapabilities.status)) {
    const to = routeHref(app.routeName)
    if (!to) continue
    items.push({ id: `app:${app.id}`, group: 'apps', title: app.label, icon: app.icon, to })
  }

  for (const item of accountMenuItems) {
    if (item.visibleIf && !item.visibleIf(me)) continue
    if (item.route) {
      items.push({ id: `account:${item.id}`, group: 'account', title: item.title, icon: item.icon, to: item.route })
    } else if (item.href) {
      items.push({ id: `account:${item.id}`, group: 'account', title: item.title, icon: item.icon, to: item.href, external: true })
    }
  }

  return items
})

const allItems = computed(() => [...projects.value.map(projectToCommand), ...staticItems.value])
const groups = computed(() => searchCommands(allItems.value, query.value))
const flatItems = computed(() => groups.value.flatMap((group) => group.items))
const activeItem = computed(() => flatItems.value.find((item) => item.id === activeId.value) ?? flatItems.value[0] ?? null)

const optionId = (item: CommandItem) => `cmdk-option-${item.id.replace(/[^\w-]/g, '_')}`

function setActive(item: CommandItem) {
  activeId.value = item.id
}

// Новый запрос — выделение снова на первом результате
watch(query, () => {
  activeId.value = null
  listRef.value?.scrollTo?.({ top: 0 })
})

watch(
  () => props.modelValue,
  async (isOpen) => {
    if (!isOpen) return
    activeId.value = null
    void loadProjects()
    await nextTick()
    inputRef.value?.focus()
  },
)

function moveActive(step: number) {
  const list = flatItems.value
  if (!list.length) return
  const current = activeItem.value ? list.findIndex((item) => item.id === activeItem.value?.id) : -1
  const next = list[(current + step + list.length) % list.length]
  if (!next) return
  activeId.value = next.id
  nextTick(() => document.getElementById(optionId(next))?.scrollIntoView({ block: 'nearest' }))
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    moveActive(1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    moveActive(-1)
  } else if (event.key === 'Enter' && activeItem.value) {
    event.preventDefault()
    open(activeItem.value, event.ctrlKey || event.metaKey)
  }
}

function open(item: CommandItem, newTab = false) {
  if (newTab || item.external) {
    window.open(item.to, '_blank', 'noopener')
    if (newTab) return
  } else {
    void router.push(item.to)
  }
  emit('update:modelValue', false)
}
</script>

<style scoped>
/* Палитра открывается в верхней трети экрана, как в привычных приложениях */
:global(.cmdk-dialog) {
  align-self: flex-start;
  /* stylelint-disable-next-line declaration-no-important -- v-dialog центрирует окно своим отступом */
  margin-top: 12vh !important;
}

.cmdk {
  display: flex;
  flex-direction: column;
  max-height: min(560px, 76vh);
  overflow: hidden;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 24px 64px -16px rgba(var(--v-theme-on-surface), 0.35);
}

.cmdk__search {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 14px 16px;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}

.cmdk__search-icon {
  color: rgba(var(--v-theme-on-surface), 0.55);
}

.cmdk__input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: rgb(var(--v-theme-on-surface));
  font: inherit;
  font-size: var(--font-size-subtitle);
}

.cmdk__input::placeholder {
  color: rgba(var(--v-theme-on-surface), 0.45);
}

.cmdk__list {
  flex: 1;
  overflow-y: auto;
  padding: 6px;
}

.cmdk__group {
  padding: 10px 10px 4px;
  color: rgba(var(--v-theme-on-surface), 0.55);
  font-size: var(--font-size-caption);
  font-weight: 600;
  letter-spacing: 0.03em;
  text-transform: uppercase;
}

.cmdk__item {
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 44px;
  padding: 6px 10px;
  border-radius: 10px;
  color: rgb(var(--v-theme-on-surface));
  cursor: pointer;
}

.cmdk__item--active {
  background: rgba(var(--v-theme-primary), 0.1);
}

.cmdk__item--active .cmdk__item-icon {
  color: rgb(var(--v-theme-primary));
}

.cmdk__item-icon {
  flex: none;
  color: rgba(var(--v-theme-on-surface), 0.6);
}

.cmdk__item-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.cmdk__item-title,
.cmdk__item-subtitle {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cmdk__item-title {
  font-size: var(--font-size-body);
  font-weight: 500;
}

.cmdk__item-subtitle {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: var(--font-size-small);
}

.cmdk__item-hint {
  margin-left: auto;
  color: rgba(var(--v-theme-on-surface), 0.45);
}

.cmdk__status,
.cmdk__empty {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 14px;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: var(--font-size-small);
}

.cmdk__empty {
  padding: 28px 14px;
}

.cmdk__retry {
  color: rgb(var(--v-theme-primary));
  font-weight: 600;
}

.cmdk__footer {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  padding: 10px 16px;
  border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), 0.55);
  font-size: var(--font-size-caption);
}

.cmdk__help {
  margin-left: auto;
  color: rgb(var(--v-theme-primary));
  font-size: var(--font-size-caption);
  font-weight: 600;
}

.cmdk__help:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
  border-radius: 4px;
}

.cmdk__kbd {
  display: inline-flex;
  align-items: center;
  min-width: 20px;
  height: 20px;
  margin-right: 4px;
  padding: 0 5px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.16);
  border-radius: 5px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  font-family: inherit;
  font-size: var(--font-size-caption);
  line-height: 1;
}

@media (max-width: 600px) {
  :global(.cmdk-dialog) {
    /* stylelint-disable-next-line declaration-no-important -- v-dialog центрирует окно своим отступом */
    margin-top: 8px !important;
  }

  .cmdk__footer {
    display: none;
  }
}
</style>
