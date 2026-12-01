<template>
  <section class="file-field" :aria-labelledby="headingId">
    <h2 :id="headingId" class="file-field__title">{{ label }}</h2>
    <div
      class="file-field__zone"
      :class="{
        'file-field__zone--dragover': dragover,
        'file-field__zone--disabled': disabled,
      }"
      @dragenter.prevent="onDragEnter"
      @dragover.prevent="onDragOver"
      @dragleave="onDragLeave"
      @drop.prevent="onDrop"
    >
      <input
        :id="inputId"
        ref="input"
        class="file-field__input"
        type="file"
        :disabled="disabled"
        :aria-label="label"
        :aria-describedby="hintId"
        @change="onChange"
      />

      <div v-if="model" class="file-field__selected">
        <span class="file-field__badge" aria-hidden="true">
          <v-icon v-if="kind === 'signature'" icon="mdi-certificate-outline" size="22" />
          <template v-else>{{ fileExtension(model.name) }}</template>
        </span>
        <span class="file-field__info">
          <span class="file-field__name" :title="model.name">{{ model.name }}</span>
          <span :id="hintId" class="file-field__meta">{{ formatFileSize(model.size) }}</span>
        </span>
        <label class="file-field__action" :for="inputId">Заменить</label>
        <button
          type="button"
          class="file-field__remove"
          :disabled="disabled"
          :aria-label="`Убрать файл: ${label}`"
          @click="remove"
        >
          <v-icon icon="mdi-close" size="20" />
        </button>
      </div>

      <label v-else class="file-field__empty" :for="inputId">
        <span class="file-field__icon" aria-hidden="true">
          <v-icon
            :icon="kind === 'signature' ? 'mdi-certificate-outline' : 'mdi-file-document-outline'"
            size="24"
          />
        </span>
        <span class="file-field__text">
          <strong>{{ dragover ? 'Отпустите файл' : 'Перетащите файл сюда' }}</strong>
          <span :id="hintId">или выберите на компьютере · до {{ maxLabel }}</span>
        </span>
        <span class="file-field__button" aria-hidden="true">
          <v-icon icon="mdi-tray-arrow-up" size="18" />
          Выбрать файл
        </span>
      </label>
    </div>
    <small v-if="problem" class="file-field__problem" role="status">{{ problem }}</small>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { fileExtension, formatFileSize } from '../protocol/signer'

const props = withDefaults(
  defineProps<{
    label: string
    maxBytes: number
    disabled: boolean
    kind?: 'document' | 'signature'
  }>(),
  { kind: 'document' },
)
const model = defineModel<File>()
const problem = ref('')
const dragover = ref(false)
const input = ref<HTMLInputElement>()
let depth = 0

const id = useId()
const inputId = `crypto-file-${id}`
const headingId = `crypto-file-title-${id}`
const hintId = `crypto-file-hint-${id}`
const maxLabel = computed(() => `${Math.round(props.maxBytes / (1024 * 1024))} МиБ`)

function remove() {
  model.value = undefined
  problem.value = ''
  input.value?.focus()
}

function select(file: File | undefined) {
  if (!file || props.disabled) return
  if (file.size > props.maxBytes) {
    model.value = undefined
    problem.value = `Максимальный размер — ${props.maxBytes / (1024 * 1024)} МиБ.`
    return
  }
  problem.value = ''
  model.value = file
}

function onChange(event: Event) {
  const target = event.target as HTMLInputElement
  select(target.files?.[0])
  target.value = ''
}

function hasFiles(event: DragEvent): boolean {
  return Array.from(event.dataTransfer?.types ?? []).includes('Files')
}

function onDragEnter(event: DragEvent) {
  if (props.disabled || !hasFiles(event)) return
  depth += 1
  dragover.value = true
}

function onDragOver(event: DragEvent) {
  if (event.dataTransfer) event.dataTransfer.dropEffect = props.disabled ? 'none' : 'copy'
}

function onDragLeave() {
  depth = Math.max(0, depth - 1)
  if (depth === 0) dragover.value = false
}

function onDrop(event: DragEvent) {
  depth = 0
  dragover.value = false
  if (props.disabled) return
  const files = event.dataTransfer?.files
  if (files && files.length > 1) {
    model.value = undefined
    problem.value = 'Выберите один файл.'
    return
  }
  select(files?.[0])
}
</script>

<style scoped>
.file-field {
  display: grid;
  gap: 10px;
}

.file-field__title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 700;
  line-height: 1.35;
}

.file-field__zone {
  position: relative;
}

.file-field__input {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
  border: 0;
}

.file-field__empty {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 16px;
  min-height: 112px;
  padding: 20px;
  border: 1.5px dashed rgb(var(--v-theme-outline));
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-surface-container-low));
  cursor: pointer;
  transition:
    border-color 180ms cubic-bezier(0.2, 0, 0, 1),
    background-color 180ms cubic-bezier(0.2, 0, 0, 1);
}

.file-field__empty:hover {
  border-color: rgba(var(--v-theme-primary), 0.6);
  background: rgba(var(--v-theme-primary), 0.04);
}

.file-field__zone:has(.file-field__input:focus-visible) .file-field__empty,
.file-field__zone:has(.file-field__input:focus-visible) .file-field__selected {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.file-field__zone--dragover .file-field__empty {
  border-style: solid;
  border-color: rgb(var(--v-theme-primary));
  background: rgba(var(--v-theme-primary), 0.08);
}

.file-field__zone--dragover .file-field__icon {
  transform: translateY(-2px) scale(1.04);
}

.file-field__icon {
  display: grid;
  place-items: center;
  width: 48px;
  height: 48px;
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-primary));
  transition: transform 180ms cubic-bezier(0.2, 0, 0, 1);
}

.file-field__text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.file-field__text strong {
  font-weight: 600;
}

.file-field__text span,
.file-field__meta {
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
}

.file-field__button {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  min-height: 36px;
  padding: 0 12px;
  border: 1px solid rgb(var(--v-theme-outline));
  border-radius: var(--radius-md, 6px);
  background: rgb(var(--v-theme-surface));
  font-size: 0.875rem;
  font-weight: 600;
  white-space: nowrap;
}

.file-field__selected {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  align-items: center;
  gap: 12px;
  padding: 12px 12px 12px 14px;
  border: 1px solid rgb(var(--v-theme-outline-variant));
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-surface-container-low));
  animation: file-field-in 180ms cubic-bezier(0.2, 0, 0, 1);
}

.file-field__badge {
  display: grid;
  place-items: center;
  width: 40px;
  height: 44px;
  border: 1.5px solid rgba(var(--v-theme-primary), 0.35);
  border-radius: var(--radius-md, 6px) 12px var(--radius-md, 6px) var(--radius-md, 6px);
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-primary));
  font-size: 0.66rem;
  font-weight: 800;
  letter-spacing: 0.02em;
}

.file-field__info {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.file-field__name {
  overflow: hidden;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-field__action {
  display: inline-flex;
  align-items: center;
  min-height: 36px;
  padding: 0 12px;
  border-radius: var(--radius-md, 6px);
  color: rgb(var(--v-theme-primary));
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
}

.file-field__action:hover {
  background: rgba(var(--v-theme-primary), 0.08);
}

.file-field__remove {
  display: inline-grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 999px;
  color: var(--ds-text-secondary);
  cursor: pointer;
}

.file-field__remove:hover:enabled {
  background: var(--ds-surface-hover);
}

.file-field__remove:focus-visible,
.file-field__action:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.file-field__zone--disabled .file-field__empty,
.file-field__zone--disabled .file-field__selected {
  opacity: 0.6;
  cursor: default;
}

.file-field__zone--disabled label {
  pointer-events: none;
}

.file-field__problem {
  color: rgb(var(--v-theme-error));
}

@keyframes file-field-in {
  from {
    opacity: 0;
    transform: translateY(4px);
  }
}

@media (max-width: 600px) {
  .file-field__empty {
    grid-template-columns: auto minmax(0, 1fr);
    padding: 16px;
  }

  .file-field__button {
    grid-column: 1 / -1;
    justify-content: center;
  }

  .file-field__selected {
    grid-template-columns: auto minmax(0, 1fr) auto;
  }

  .file-field__action {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .file-field__selected,
  .file-field__icon,
  .file-field__empty {
    animation: none;
    transition: none;
  }
}
</style>
