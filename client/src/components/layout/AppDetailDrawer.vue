<template>
  <!--
    Панель переносится в корень приложения: внутри страницы её перекрывают шапка и сайдбар
    (контент страницы — отдельный слой с z-index). Так же поступают диалоги Vuetify.
  -->
  <Teleport v-if="modelValue" to=".v-application" :disabled="!hasAppRoot">
  <v-navigation-drawer
    :model-value="modelValue"
    location="right"
    temporary
    :scrim="scrim"
    :width="drawerWidth"
    :style="fixedStyle"
    class="app-detail-drawer"
    :class="{ 'app-detail-drawer--fullscreen': isFullscreen }"
    @update:model-value="onDrawerToggle"
  >
    <!-- Фокус ставится на панель при открытии: Esc и ←/→ работают, пока фокус внутри -->
    <div
      ref="shellRef"
      class="app-detail-drawer__shell"
      tabindex="-1"
      role="dialog"
      :aria-label="ariaLabel || title"
      @keydown="onKeydown"
    >
      <header class="app-detail-drawer__header">
        <div class="app-detail-drawer__heading">
          <div class="app-detail-drawer__title">
            <slot name="title">{{ title }}</slot>
          </div>
          <div v-if="subtitle || $slots.subtitle" class="app-detail-drawer__subtitle">
            <slot name="subtitle">{{ subtitle }}</slot>
          </div>
        </div>
        <div class="app-detail-drawer__actions">
          <slot name="header-actions" />
          <!-- Переход между записями списка: кнопки и ←/→ (блок 4.3) -->
          <div v-if="navigable" class="app-detail-drawer__nav">
            <v-btn
              icon="mdi-chevron-left"
              variant="text"
              size="small"
              :disabled="!hasPrev"
              aria-label="Предыдущая запись (←)"
              @click="requestNavigate('prev')"
            />
            <span v-if="positionLabel" class="app-detail-drawer__position">{{ positionLabel }}</span>
            <v-btn
              icon="mdi-chevron-right"
              variant="text"
              size="small"
              :disabled="!hasNext"
              aria-label="Следующая запись (→)"
              @click="requestNavigate('next')"
            />
          </div>
          <v-btn
            icon="mdi-close"
            variant="text"
            size="small"
            aria-label="Закрыть (Esc)"
            @click="requestClose"
          />
        </div>
      </header>

      <v-divider />

      <div class="app-detail-drawer__body">
        <slot />
      </div>

      <footer v-if="$slots.actions" class="app-detail-drawer__footer">
        <!-- close — закрыть с той же проверкой несохранённого, что у «×» и Esc -->
        <slot name="actions" :close="requestClose" />
      </footer>
    </div>
  </v-navigation-drawer>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useDisplay } from 'vuetify'
import { confirmAction } from '@/composables/useConfirm'
import { resolveDrawerKey, resolveDrawerWidth, type DrawerSize } from './detailDrawer'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    title?: string
    subtitle?: string
    /** Стандартная ширина: sm 400, md 560, lg 760 */
    size?: DrawerSize
    /** Точная ширина в px — важнее size (для старых вызовов) */
    width?: number
    fullscreenOnMobile?: boolean
    scrim?: boolean
    /** Есть несохранённые изменения: закрытие и переход к другой записи спросят подтверждение */
    dirty?: boolean
    /** Можно перейти к предыдущей / следующей записи списка */
    hasPrev?: boolean
    hasNext?: boolean
    /** Подпись позиции в списке: «3 из 25» */
    positionLabel?: string
    ariaLabel?: string
  }>(),
  {
    title: undefined,
    subtitle: undefined,
    size: undefined,
    width: undefined,
    fullscreenOnMobile: true,
    scrim: true,
    dirty: false,
    hasPrev: false,
    hasNext: false,
    positionLabel: undefined,
    ariaLabel: undefined,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  prev: []
  next: []
}>()

const { smAndDown } = useDisplay()
const shellRef = ref<HTMLElement | null>(null)
// В тестах и вне v-app переносить некуда — панель остаётся на месте
const hasAppRoot = typeof document !== 'undefined' && Boolean(document.querySelector('.v-application'))

const isFullscreen = computed(() => props.fullscreenOnMobile && smAndDown.value)
const drawerWidth = computed(() => (isFullscreen.value ? '100%' : resolveDrawerWidth(props.size, props.width)))
// Панель живёт внутри страницы, где Vuetify ставит ей position: absolute и высоту контента.
// Как и сайдбар приложения, привязываем её к окну — иначе на длинной странице она уезжает вверх.
const fixedStyle = { position: 'fixed', top: '0', height: '100dvh', maxHeight: '100dvh' } as const

const navigable = computed(() => props.hasPrev || props.hasNext || Boolean(props.positionLabel))

watch(
  () => props.modelValue,
  async (open) => {
    if (!open) return
    await nextTick()
    // Не перехватываем фокус, если его уже поставил автофокус поля внутри панели
    if (!shellRef.value?.contains(document.activeElement)) shellRef.value?.focus({ preventScroll: true })
  },
  { immediate: true },
)

const confirmLeave = (title: string) =>
  !props.dirty ||
  confirmAction({
    title,
    text: 'Несохранённые изменения будут потеряны.',
    confirmText: 'Продолжить без сохранения',
    cancelText: 'Остаться',
    tone: 'danger',
  })

async function requestClose() {
  if (await confirmLeave('Закрыть без сохранения?')) emit('update:modelValue', false)
}

async function requestNavigate(direction: 'prev' | 'next') {
  if (direction === 'prev' ? !props.hasPrev : !props.hasNext) return
  if (!(await confirmLeave('Перейти без сохранения?'))) return
  if (direction === 'prev') emit('prev')
  else emit('next')
}

// Клик мимо панели приходит как update:modelValue=false — пропускаем через ту же проверку
function onDrawerToggle(value: boolean) {
  if (value) emit('update:modelValue', true)
  else void requestClose()
}

function onKeydown(event: KeyboardEvent) {
  const action = resolveDrawerKey(event)
  if (!action) return
  event.preventDefault()
  event.stopPropagation()
  if (action === 'close') void requestClose()
  else void requestNavigate(action)
}
</script>

<style scoped>
.app-detail-drawer {
  /* stylelint-disable-next-line declaration-no-important -- перебивает глобальную рамку v-navigation-drawer */
  border-left: 1px solid var(--ds-border-color) !important;
}

/* Затемнение фона тоже привязываем к окну (см. fixedStyle) */
.app-detail-drawer + :global(.v-navigation-drawer__scrim) {
  /* stylelint-disable-next-line declaration-no-important -- перебивает inline-позицию Vuetify внутри страницы */
  position: fixed !important;
  inset: 0;
  /* stylelint-disable-next-line declaration-no-important -- то же: высоту Vuetify задаёт по контейнеру */
  height: 100dvh !important;
}

.app-detail-drawer--fullscreen {
  /* stylelint-disable-next-line declaration-no-important -- на весь экран рамка слева не нужна */
  border-left: 0 !important;
  /* Строковую ширину временной панели Vuetify не применяет, а left берёт из раскладки —
     на телефоне растягиваем панель на всё окно явно */
  /* stylelint-disable-next-line declaration-no-important -- перебивает расчёт раскладки Vuetify */
  left: 0 !important;
  /* stylelint-disable-next-line declaration-no-important -- то же */
  width: 100% !important;
}

.app-detail-drawer__shell {
  outline: none;
  display: flex;
  flex-direction: column;
  height: 100%;
  background: color-mix(in srgb, var(--md-sys-color-surface-container-low) 94%, transparent);
}

.app-detail-drawer__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--ds-space-12);
  padding: var(--ds-space-16);
}

.app-detail-drawer__heading {
  min-width: 0;
}

.app-detail-drawer__title {
  color: var(--ds-text-primary);
  font-size: var(--font-size-title);
  font-weight: 700;
  line-height: 1.35;
}

.app-detail-drawer__subtitle {
  margin-top: var(--ds-space-4);
  color: var(--ds-text-secondary);
  font-size: var(--font-size-small);
  line-height: 1.45;
}

.app-detail-drawer__actions {
  display: inline-flex;
  align-items: center;
  gap: var(--ds-space-4);
  flex-shrink: 0;
}

.app-detail-drawer__nav {
  display: inline-flex;
  align-items: center;
}

.app-detail-drawer__position {
  min-width: 44px;
  color: var(--ds-text-secondary);
  font-size: var(--font-size-caption);
  font-variant-numeric: tabular-nums;
  text-align: center;
  white-space: nowrap;
}

.app-detail-drawer__body {
  flex: 1 1 0;
  overflow-y: auto;
  padding: var(--ds-space-16);
}

.app-detail-drawer__footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--ds-space-8);
  padding: var(--ds-space-12) var(--ds-space-16);
  border-top: 1px solid var(--ds-border-color);
  background: rgba(var(--v-theme-surface-container-low), 0.72);
}
</style>
