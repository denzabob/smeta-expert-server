<template>
  <v-card class="expert-volumes" variant="outlined">
    <div class="expert-volumes__header">
      <div>
        <h2>Тома дела</h2>
        <p>Объединяйте файлы и задавайте диапазон листов дела.</p>
      </div>
      <v-btn color="primary" variant="tonal" prepend-icon="mdi-plus" @click="openCreate">Добавить том</v-btn>
    </div>

    <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-3">{{ error }}</v-alert>
    <div v-if="volumes.length" class="expert-volumes__list">
      <article v-for="volume in volumes" :key="volume.id" class="expert-volumes__item">
        <div class="expert-volumes__item-main">
          <strong>Том {{ volume.number }} · {{ volume.title }}</strong>
          <span>{{ sheetRange(volume) }} · {{ volume.materialsCount ?? 0 }} файлов</span>
          <details class="expert-volumes__contents">
            <summary>Состав тома</summary>
            <ul v-if="volumeMaterials(volume.id).length">
              <li v-for="material in volumeMaterials(volume.id)" :key="material.id">{{ material.name }}</li>
            </ul>
            <span v-else>Файлы ещё не назначены.</span>
          </details>
        </div>
        <div class="expert-volumes__actions">
          <v-btn
            size="small"
            variant="text"
            prepend-icon="mdi-format-list-bulleted"
            :aria-label="`Опись тома ${volume.number}`"
            :to="{ name: 'expert-volume-inventory', params: { projectId, volumeId: volume.id } }"
          >Опись</v-btn>
          <v-btn icon="mdi-pencil-outline" size="small" variant="text" :aria-label="`Изменить том ${volume.number}`" :disabled="saving" @click="openEdit(volume)" />
          <v-btn icon="mdi-delete-outline" size="small" variant="text" color="error" :aria-label="`Удалить том ${volume.number}`" :disabled="saving" @click="removeVolume(volume)" />
        </div>
      </article>
    </div>
    <p v-else class="expert-volumes__empty">Тома пока не созданы. Загруженные файлы останутся без тома, пока вы их не распределите.</p>
    <details v-if="unassignedMaterials.length" class="expert-volumes__unassigned">
      <summary>Без тома · {{ unassignedMaterials.length }} файлов</summary>
      <ul><li v-for="material in unassignedMaterials" :key="material.id">{{ material.name }}</li></ul>
      <span>Откройте свойства файла в библиотеке, чтобы назначить том.</span>
    </details>

    <v-dialog v-model="dialogOpen" max-width="520" :persistent="saving">
      <v-card>
        <v-card-title>{{ editingVolume ? 'Изменить том' : 'Новый том' }}</v-card-title>
        <v-card-text>
          <v-text-field v-model="draft.number" label="Номер тома" type="number" min="1" variant="outlined" />
          <v-text-field v-model="draft.title" label="Название тома" maxlength="255" variant="outlined" />
          <div class="expert-volumes__range">
            <v-text-field v-model="draft.sheetFrom" label="Листы с" type="number" min="1" variant="outlined" />
            <v-text-field v-model="draft.sheetTo" label="Листы по" type="number" min="1" variant="outlined" />
          </div>
          <v-alert v-if="formError" type="error" variant="tonal" density="compact">{{ formError }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="saving" @click="dialogOpen = false">Отмена</v-btn>
          <v-btn color="primary" :loading="saving" :disabled="saving" @click="saveVolume">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-card>
</template>

<script setup lang="ts">
import { confirmAction } from '@/composables/useConfirm'
import { computed, reactive, ref } from 'vue'
import { expertApi, mapExpertApiError, type ExpertVolumeInput } from '../../api'
import type { ExpertProjectMaterial, ExpertVolume } from '../../types'

const props = defineProps<{ projectId: string; volumes: ExpertVolume[]; materials: ExpertProjectMaterial[] }>()
const emit = defineEmits<{
  (event: 'update:volumes', volumes: ExpertVolume[]): void
  (event: 'volume-deleted', id: string): void
}>()

const dialogOpen = ref(false)
const saving = ref(false)
const error = ref('')
const formError = ref('')
const editingVolume = ref<ExpertVolume | null>(null)
const draft = reactive({ number: '', title: '', sheetFrom: '', sheetTo: '' })
const unassignedMaterials = computed(() => props.materials.filter((material) => !material.volumeId))

function volumeMaterials(volumeId: string): ExpertProjectMaterial[] {
  return props.materials.filter((material) => material.volumeId === volumeId)
}

function sheetRange(volume: ExpertVolume): string {
  if (volume.sheetFrom && volume.sheetTo) return `Листы ${volume.sheetFrom}–${volume.sheetTo}`
  if (volume.sheetFrom) return `С листа ${volume.sheetFrom}`
  if (volume.sheetTo) return `По лист ${volume.sheetTo}`
  return 'Диапазон листов не задан'
}

function openCreate() {
  editingVolume.value = null
  draft.number = ''
  draft.title = ''
  draft.sheetFrom = ''
  draft.sheetTo = ''
  formError.value = ''
  error.value = ''
  dialogOpen.value = true
}

function openEdit(volume: ExpertVolume) {
  editingVolume.value = volume
  draft.number = String(volume.number)
  draft.title = volume.title
  draft.sheetFrom = volume.sheetFrom === undefined ? '' : String(volume.sheetFrom)
  draft.sheetTo = volume.sheetTo === undefined ? '' : String(volume.sheetTo)
  formError.value = ''
  error.value = ''
  dialogOpen.value = true
}

function createInput(): ExpertVolumeInput | null {
  const number = Number(draft.number)
  const title = draft.title.trim()
  const sheetFrom = draft.sheetFrom.trim() ? Number(draft.sheetFrom) : null
  const sheetTo = draft.sheetTo.trim() ? Number(draft.sheetTo) : null

  if (!Number.isInteger(number) || number < 1) {
    formError.value = 'Введите целый номер тома больше нуля.'
    return null
  }
  if (!title) {
    formError.value = 'Укажите название тома.'
    return null
  }
  if ((sheetFrom !== null && (!Number.isInteger(sheetFrom) || sheetFrom < 1)) || (sheetTo !== null && (!Number.isInteger(sheetTo) || sheetTo < 1))) {
    formError.value = 'Номера листов должны быть целыми числами больше нуля.'
    return null
  }
  if (sheetFrom !== null && sheetTo !== null && sheetTo < sheetFrom) {
    formError.value = 'Последний лист не может быть меньше первого.'
    return null
  }

  formError.value = ''
  return { number, title, sheetFrom, sheetTo }
}

async function saveVolume() {
  const input = createInput()
  if (!input || saving.value) return
  saving.value = true
  error.value = ''
  try {
    const saved = editingVolume.value
      ? await expertApi.updateVolume(props.projectId, editingVolume.value.id, input)
      : await expertApi.createVolume(props.projectId, input)
    const next = props.volumes.filter((volume) => volume.id !== saved.id).concat(saved).sort((a, b) => a.number - b.number)
    emit('update:volumes', next)
    dialogOpen.value = false
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    error.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    saving.value = false
  }
}

async function removeVolume(volume: ExpertVolume) {
  const materialCount = props.materials.filter((material) => material.volumeId === volume.id).length
  if (saving.value) return
  const confirmed = await confirmAction({
    title: `Удалить том «${volume.title}»?`,
    text: materialCount
      ? `В томе ${materialCount} файлов. После удаления они останутся в библиотеке без тома.`
      : undefined,
    confirmText: 'Удалить том',
    tone: 'danger',
  })
  if (!confirmed || saving.value) return

  saving.value = true
  error.value = ''
  try {
    await expertApi.deleteVolume(props.projectId, volume.id)
    emit('update:volumes', props.volumes.filter((item) => item.id !== volume.id))
    emit('volume-deleted', volume.id)
  } catch (exception) {
    error.value = mapExpertApiError(exception).message
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.expert-volumes { margin-bottom: 16px; padding: 16px; }
.expert-volumes__header, .expert-volumes__item { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.expert-volumes__header { margin-bottom: 14px; }
.expert-volumes__header h2 { margin: 0; font-size: .95rem; }
.expert-volumes__header p, .expert-volumes__empty { margin: 4px 0 0; color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .76rem; }
.expert-volumes__list { display: grid; gap: 8px; }
.expert-volumes__item { min-width: 0; padding: 10px 12px; border-radius: var(--md-sys-shape-corner-medium); background: rgb(var(--v-theme-surface-container-low)); }
.expert-volumes__item-main { display: grid; min-width: 0; gap: 4px; }
.expert-volumes__item-main strong { overflow: hidden; font-size: .8rem; text-overflow: ellipsis; white-space: nowrap; }
.expert-volumes__item-main span { color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .72rem; }
.expert-volumes__contents, .expert-volumes__unassigned { color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .72rem; }
.expert-volumes__contents summary, .expert-volumes__unassigned summary { margin-top: 3px; color: rgb(var(--v-theme-primary)); cursor: pointer; font-weight: 700; }
.expert-volumes__contents ul, .expert-volumes__unassigned ul { max-height: 150px; margin: 7px 0; overflow: auto; padding-left: 20px; }
.expert-volumes__contents li, .expert-volumes__unassigned li { padding: 2px 0; overflow-wrap: anywhere; }
.expert-volumes__unassigned { margin-top: 12px; padding: 10px 12px; border-radius: var(--md-sys-shape-corner-medium); background: rgb(var(--v-theme-surface-container-low)); }
.expert-volumes__actions { display: flex; flex: 0 0 auto; flex-wrap: wrap; }
.expert-volumes__range { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media (max-width: 600px) { .expert-volumes__header { align-items: flex-start; flex-direction: column; } }
@media (max-width: 420px) { .expert-volumes__item { align-items: flex-start; flex-direction: column; } }
</style>
