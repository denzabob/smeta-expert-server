<template>
  <div class="file-field" @dragover.prevent @drop.prevent="onDrop">
    <strong>{{ label }}</strong>
    <div v-if="model" class="selected-file">
      <v-icon icon="mdi-file-document-outline" color="primary" />
      <span class="filename">{{ model.name }}</span>
      <button type="button" class="field-link" :disabled="disabled" @click="remove">Убрать</button>
    </div>
    <label class="picker" :class="{ 'picker--disabled': disabled }">
      <input type="file" :disabled="disabled" :aria-label="label" @change="onChange" />
      <v-icon icon="mdi-tray-arrow-up" size="24" color="primary" />
      <span>{{ model ? 'Заменить файл' : 'Выберите файл или перетащите его сюда' }}</span>
    </label>
    <small v-if="problem" role="status">{{ problem }}</small>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'

const props = defineProps<{ label: string; maxBytes: number; disabled: boolean }>()
const model = defineModel<File>()
const problem = ref('')

function remove() {
  model.value = undefined
  problem.value = ''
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
  const input = event.target as HTMLInputElement
  select(input.files?.[0])
  input.value = ''
}

function onDrop(event: DragEvent) {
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
  gap: 7px;
}
.selected-file,
.picker {
  display: flex;
  align-items: center;
  gap: 10px;
}
.selected-file {
  padding: 8px;
  background: rgba(var(--v-theme-primary), 0.06);
  border-radius: 10px;
}
.filename {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
.field-link {
  color: rgb(var(--v-theme-primary));
  padding: 6px;
}
.picker {
  position: relative;
  min-height: 62px;
  padding: 10px 12px;
  border: 1px dashed rgba(var(--v-theme-primary), 0.45);
  border-radius: 12px;
  cursor: pointer;
}
.picker:hover,
.picker:focus-within {
  background: rgba(var(--v-theme-primary), 0.08);
}
.picker--disabled {
  opacity: 0.6;
  cursor: default;
}
.picker input {
  position: absolute;
  inset: 0;
  opacity: 0;
  width: 100%;
  height: 100%;
  cursor: inherit;
}
small {
  color: rgb(var(--v-theme-error));
}
</style>
