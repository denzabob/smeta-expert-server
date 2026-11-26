<template>
  <section class="expert-panel expert-schedule">
    <div class="expert-schedule__header">
      <div class="expert-panel__title"><v-icon icon="mdi-calendar-clock-outline" size="20" /> Сроки исследования</div>
      <div class="expert-schedule__actions">
        <v-btn size="small" variant="text" @click="openDates">Даты</v-btn>
        <v-btn size="small" variant="tonal" prepend-icon="mdi-calendar-plus" @click="openExtension">
          {{ project.deadlineAt ? 'Продлить срок' : 'Установить срок' }}
        </v-btn>
      </div>
    </div>

    <dl class="expert-schedule__dates">
      <dt>Материалы поступили</dt><dd>{{ dateLabel(project.receivedAt) }}</dd>
      <dt>Срок по определению</dt><dd>{{ dateLabel(project.deadlineAt) }}</dd>
      <dt>Заключение выпущено</dt><dd>{{ dateLabel(project.issuedAt) }}</dd>
    </dl>

    <div v-if="project.deadlineHistory?.length" class="expert-schedule__history">
      <h3>История срока</h3>
      <ol>
        <li v-for="entry in project.deadlineHistory" :key="entry.id">
          <strong>{{ entry.oldDeadline ? `Продлён с ${dateLabel(entry.oldDeadline)}` : 'Срок установлен' }} до {{ dateLabel(entry.newDeadline) }}</strong>
          <small v-if="basisMaterialName(entry)">Основание: {{ basisMaterialName(entry) }}</small>
          <small v-if="entry.createdAt">Запись от {{ dateLabel(entry.createdAt.slice(0, 10)) }}</small>
        </li>
      </ol>
    </div>
    <p v-else class="expert-schedule__empty">История продления срока пока пуста.</p>

    <v-dialog v-model="datesDialog" max-width="520">
      <v-card>
        <v-card-title>Даты дела</v-card-title>
        <v-card-text>
          <v-text-field v-model="datesDraft.receivedAt" type="date" label="Дата поступления материалов" variant="outlined" />
          <v-text-field v-model="datesDraft.issuedAt" type="date" label="Дата выпуска заключения" variant="outlined" />
          <v-alert v-if="datesError" type="error" variant="tonal" density="compact">{{ datesError }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="datesSaving" @click="datesDialog = false">Отмена</v-btn>
          <v-btn color="primary" :loading="datesSaving" @click="saveDates">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="extensionDialog" max-width="560">
      <v-card>
        <v-card-title>{{ project.deadlineAt ? 'Продление срока' : 'Установить срок' }}</v-card-title>
        <v-card-text>
          <v-text-field v-model="extensionDraft.newDeadline" type="date" :min="project.deadlineAt || undefined" label="Новый срок" variant="outlined" />
          <v-select
            v-model="extensionDraft.basisMaterialPublicId"
            :items="basisMaterials"
            item-title="name"
            item-value="id"
            label="Документ-основание"
            hint="Можно выбрать определение или другой документ из материалов дела"
            persistent-hint
            clearable
            variant="outlined"
          />
          <v-alert v-if="extensionError" type="error" variant="tonal" density="compact">{{ extensionError }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="extensionSaving" @click="extensionDialog = false">Отмена</v-btn>
          <v-btn color="primary" :loading="extensionSaving" :disabled="!extensionDraft.newDeadline" @click="saveExtension">Сохранить срок</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </section>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { expertApi, mapExpertApiError } from '../api'
import type { ExpertDeadlineHistory, ExpertProject } from '../types'

const props = defineProps<{ project: ExpertProject }>()
const emit = defineEmits<{
  (event: 'dates-saved', dates: { receivedAt?: string; issuedAt?: string }): void
  (event: 'deadline-extended', entry: ExpertDeadlineHistory): void
}>()

const basisMaterials = computed(() => props.project.materials.filter((material) => material.kind === 'document' || material.kind === 'image'))
const datesDialog = ref(false)
const datesSaving = ref(false)
const datesError = ref('')
const datesDraft = reactive({ receivedAt: '', issuedAt: '' })
const extensionDialog = ref(false)
const extensionSaving = ref(false)
const extensionError = ref('')
const extensionDraft = reactive({ newDeadline: '', basisMaterialPublicId: '' })

function dateLabel(value?: string): string {
  if (!value) return 'Не указана'
  const match = value.match(/^(\d{4})-(\d{2})-(\d{2})/)
  return match ? `${match[3]}.${match[2]}.${match[1]}` : value
}

function basisMaterialName(entry: ExpertDeadlineHistory): string | undefined {
  return props.project.materials.find((material) => material.id === entry.basisMaterialId)?.name
}

function openDates() {
  datesDraft.receivedAt = props.project.receivedAt ?? ''
  datesDraft.issuedAt = props.project.issuedAt ?? ''
  datesError.value = ''
  datesDialog.value = true
}

async function saveDates() {
  datesSaving.value = true
  datesError.value = ''
  try {
    const dates = await expertApi.updateProjectDates(props.project.id, {
      receivedAt: datesDraft.receivedAt || null,
      issuedAt: datesDraft.issuedAt || null,
    })
    emit('dates-saved', dates)
    datesDialog.value = false
  } catch (error) {
    datesError.value = mapExpertApiError(error).message
  } finally {
    datesSaving.value = false
  }
}

function openExtension() {
  extensionDraft.newDeadline = ''
  extensionDraft.basisMaterialPublicId = ''
  extensionError.value = ''
  extensionDialog.value = true
}

async function saveExtension() {
  extensionSaving.value = true
  extensionError.value = ''
  try {
    const entry = await expertApi.extendDeadline(props.project.id, {
      newDeadline: extensionDraft.newDeadline,
      basisMaterialPublicId: extensionDraft.basisMaterialPublicId || null,
    })
    emit('deadline-extended', entry)
    extensionDialog.value = false
  } catch (error) {
    extensionError.value = mapExpertApiError(error).message
  } finally {
    extensionSaving.value = false
  }
}
</script>

<style scoped>
.expert-schedule__header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.expert-schedule__header .expert-panel__title { margin-bottom: 14px; }
.expert-schedule__actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 4px; }
.expert-schedule__dates { display: grid; grid-template-columns: minmax(160px, 1fr) 1fr; gap: 9px 14px; }
.expert-schedule__dates dt { color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .78rem; }
.expert-schedule__dates dd { margin: 0; font-size: .8rem; font-weight: 600; }
.expert-schedule__history { margin-top: 16px; }
.expert-schedule__history h3 { margin-bottom: 8px; font-size: .82rem; }
.expert-schedule__history ol { display: grid; gap: 8px; margin: 0; padding-left: 20px; }
.expert-schedule__history strong,.expert-schedule__history small { display: block; font-size: .75rem; }
.expert-schedule__history small,.expert-schedule__empty { margin-top: 3px; color: rgba(var(--v-theme-on-surface-variant), .72); }
.expert-schedule__empty { margin-bottom: 0; font-size: .75rem; }
@media (max-width: 600px) { .expert-schedule__header { flex-direction: column; } .expert-schedule__actions { justify-content: flex-start; } }
</style>
