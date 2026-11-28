<template>
  <!--
    Выбор кромки нажатием на стороны детали. Верх и низ — стороны по длине, левая и правая — по ширине.
    Сохраняется существующая схема (edge_scheme): расчёт и сервер не меняются.
  -->
  <div class="edge-picker" :class="{ 'edge-picker--disabled': disabled }">
    <div class="edge-picker__canvas">
      <span class="edge-picker__dim edge-picker__dim--top">{{ dimLabel('Длина', length) }}</span>
      <div class="edge-picker__row">
        <span class="edge-picker__dim edge-picker__dim--left">{{ dimLabel('Ширина', width) }}</span>
        <div class="edge-picker__box" :style="boxStyle">
          <button
            v-for="side in EDGE_SIDES"
            :key="side"
            type="button"
            class="edge-picker__side"
            :class="[`edge-picker__side--${side}`, { 'edge-picker__side--active': activeSides.has(side) }]"
            :aria-pressed="activeSides.has(side)"
            :aria-label="sideLabel(side)"
            :title="sideLabel(side)"
            :disabled="disabled"
            @click="toggle(side)"
          />
          <span class="edge-picker__hint">{{ disabled ? 'Задано типом детали' : 'Нажмите на сторону' }}</span>
        </div>
      </div>
    </div>
    <p v-if="unsupportedMessage" class="edge-picker__message" role="alert">{{ unsupportedMessage }}</p>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { EDGE_SIDES, getEdgeSchemeForSides, getEdgeSidesForScheme, type EdgeSide } from './positionMath'

const props = withDefaults(
  defineProps<{
    scheme: string | null | undefined
    width?: number | string | null
    length?: number | string | null
    disabled?: boolean
  }>(),
  { width: null, length: null, disabled: false },
)

const emit = defineEmits<{ (e: 'update:scheme', scheme: string): void }>()

// Какие именно стороны выбрал человек. Схема хранит только их число по длине и ширине,
// поэтому пока окно открыто, показываем выбор человека, а не «каноническую» раскладку схемы.
const localSides = ref<EdgeSide[]>(getEdgeSidesForScheme(props.scheme))
const unsupportedMessage = ref('')

watch(
  () => props.scheme,
  (scheme) => {
    if (getEdgeSchemeForSides(localSides.value) !== (scheme || 'none')) {
      localSides.value = getEdgeSidesForScheme(scheme)
    }
    unsupportedMessage.value = ''
  },
)

const activeSides = computed(() => new Set(localSides.value))

function toggle(side: EdgeSide) {
  const next = activeSides.value.has(side)
    ? localSides.value.filter((item) => item !== side)
    : [...localSides.value, side]
  const scheme = getEdgeSchemeForSides(next)
  if (!scheme) {
    unsupportedMessage.value = 'Две длинные и одна короткая сторона в расчёте не поддерживаются. Выберите все четыре стороны или «П».'
    return
  }
  unsupportedMessage.value = ''
  localSides.value = next
  emit('update:scheme', scheme)
}

const toMm = (value: number | string | null | undefined) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) && numeric > 0 ? Math.round(numeric) : null
}

const dimLabel = (title: string, value: number | string | null | undefined) => {
  const mm = toMm(value)
  return mm ? `${title} ${mm}` : title
}

const SIDE_NAMES: Record<EdgeSide, string> = {
  top: 'верхняя сторона по длине',
  bottom: 'нижняя сторона по длине',
  left: 'левая сторона по ширине',
  right: 'правая сторона по ширине',
}

const sideLabel = (side: EdgeSide) => {
  const mm = toMm(side === 'top' || side === 'bottom' ? props.length : props.width)
  const action = activeSides.value.has(side) ? 'Убрать кромку' : 'Добавить кромку'
  return `${action}: ${SIDE_NAMES[side]}${mm ? `, ${mm} мм` : ''}`
}

// Пропорции детали: длина по горизонтали, ширина по вертикали
const boxStyle = computed(() => {
  const length = toMm(props.length) ?? 800
  const width = toMm(props.width) ?? 500
  const aspect = Math.min(3, Math.max(0.5, length / width))
  const maxW = 200
  const maxH = 120
  let w = maxW
  let h = w / aspect
  if (h > maxH) {
    h = maxH
    w = h * aspect
  }
  return { width: `${Math.max(80, Math.round(w))}px`, height: `${Math.max(56, Math.round(h))}px` }
})
</script>

<style scoped>
.edge-picker {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.edge-picker__canvas {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 8px 8px 12px;
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.03);
}

.edge-picker__row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.edge-picker__dim {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: var(--font-size-caption);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.edge-picker__dim--left {
  writing-mode: vertical-rl;
  transform: rotate(180deg);
}

.edge-picker__box {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 2px;
  background: rgb(var(--v-theme-surface));
  box-shadow: inset 0 0 0 1px rgba(var(--v-theme-on-surface), 0.12);
}

.edge-picker__hint {
  padding: 0 18px;
  color: rgba(var(--v-theme-on-surface), 0.5);
  font-size: var(--font-size-caption);
  text-align: center;
  pointer-events: none;
}

/* Сторона: широкая зона нажатия, видимая полоса по краю */
.edge-picker__side {
  position: absolute;
  padding: 0;
  border: 0;
  background: transparent;
  cursor: pointer;
}

.edge-picker__side::after {
  content: "";
  position: absolute;
  border-radius: 2px;
  background: rgba(var(--v-theme-on-surface), 0.16);
  transition: background-color var(--motion-fast) var(--motion-easing);
}

.edge-picker__side--top,
.edge-picker__side--bottom {
  left: 10px;
  right: 10px;
  height: 16px;
}

.edge-picker__side--top { top: -8px; }
.edge-picker__side--bottom { bottom: -8px; }

.edge-picker__side--left,
.edge-picker__side--right {
  top: 10px;
  bottom: 10px;
  width: 16px;
}

.edge-picker__side--left { left: -8px; }
.edge-picker__side--right { right: -8px; }

.edge-picker__side--top::after,
.edge-picker__side--bottom::after {
  left: 0;
  right: 0;
  top: 6px;
  height: 4px;
}

.edge-picker__side--left::after,
.edge-picker__side--right::after {
  top: 0;
  bottom: 0;
  left: 6px;
  width: 4px;
}

.edge-picker__side:hover::after {
  background: rgba(var(--v-theme-primary), 0.45);
}

.edge-picker__side--active::after,
.edge-picker__side--active:hover::after {
  background: rgb(var(--v-theme-primary));
}

.edge-picker__side:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 1px;
  border-radius: 4px;
}

.edge-picker--disabled .edge-picker__side {
  cursor: not-allowed;
}

.edge-picker--disabled .edge-picker__side:hover::after {
  background: rgba(var(--v-theme-on-surface), 0.16);
}

.edge-picker--disabled .edge-picker__side--active::after {
  background: rgba(var(--v-theme-primary), 0.55);
}

.edge-picker__message {
  margin: 0;
  color: rgb(var(--v-theme-warning));
  font-size: var(--font-size-small);
  line-height: 1.4;
}
</style>
