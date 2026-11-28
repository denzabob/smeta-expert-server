<template>
  <section class="expert-questions">
    <div class="expert-questions__header">
      <h2>Вопросы исследования</h2>
      <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" @click="beginCreate">Добавить вопрос</v-btn>
    </div>
    <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-3">{{ error }}</v-alert>
    <ol v-if="questions.length" class="expert-questions__list">
      <li v-for="question in questions" :key="question.id">
        <div class="expert-questions__body">
          <div class="expert-questions__title"><b>{{ question.number }}.</b> {{ question.textVerbatim }}</div>
          <p v-if="question.textWorking" class="expert-questions__working"><b>Внутреннее уточнение:</b> {{ question.textWorking }}</p>
          <small>{{ statusTitle(question.status) }}<span v-if="question.origin"> · {{ originTitle(question.origin) }}</span></small>
          <small v-if="sourceLabel(question)">
            <router-link v-if="sourceRoute(question)" :to="sourceRoute(question)!">{{ sourceLabel(question) }}</router-link>
            <template v-else>{{ sourceLabel(question) }}</template>
          </small>
          <small v-if="researchObjectNames(question)"><b>Объекты:</b> {{ researchObjectNames(question) }}</small>
          <small v-if="findingTitles(question)"><b>Результаты:</b> {{ findingTitles(question) }}</small>
          <p v-if="question.status === 'impossible_to_answer' && question.impossibleReason" class="expert-questions__reason">
            <b>Причина:</b> {{ question.impossibleReason }}
          </p>
        </div>
        <div class="expert-questions__actions">
          <v-btn icon="mdi-pencil-outline" size="small" variant="text" :aria-label="`Изменить вопрос ${question.number}`" :disabled="busy" @click="beginEdit(question)" />
          <v-btn icon="mdi-delete-outline" size="small" variant="text" color="error" :aria-label="`Удалить вопрос ${question.number}`" :disabled="busy" @click="remove(question)" />
        </div>
      </li>
    </ol>
    <p v-else class="expert-questions__empty">Вопросы пока не добавлены.</p>

    <v-dialog v-model="open" :persistent="busy" max-width="680" scrollable>
      <v-card>
        <v-card-title>{{ editingId ? 'Редактирование вопроса' : 'Новый вопрос' }}</v-card-title>
        <v-card-text>
          <v-text-field v-model.number="draft.number" type="number" min="1" step="1" label="Номер вопроса" variant="outlined" />
          <v-textarea v-model="draft.textVerbatim" label="Дословная формулировка" rows="3" auto-grow variant="outlined" />
          <v-textarea v-model="draft.textWorking" label="Внутреннее уточнение эксперта" hint="В заключение переносится дословная формулировка" persistent-hint rows="2" auto-grow variant="outlined" />
          <v-select v-model="draft.origin" :items="originOptions" item-title="title" item-value="value" label="Источник вопроса" variant="outlined" />
          <v-select
            v-model="draft.researchObjectIds"
            :items="researchObjects"
            item-title="name"
            item-value="id"
            label="Объекты исследования"
            multiple
            chips
            closable-chips
            variant="outlined"
          />
          <v-select
            v-model="draft.findingIds"
            :items="findings"
            item-title="title"
            item-value="id"
            label="Связанные результаты"
            multiple
            chips
            closable-chips
            variant="outlined"
          />
          <v-select
            v-model="draft.sourceMaterialId"
            :items="sourceMaterials"
            item-title="name"
            item-value="id"
            label="Документ с вопросом"
            clearable
            variant="outlined"
          />
          <v-text-field v-model="draft.sourcePageNumber" type="number" min="1" step="1" label="Страница документа" variant="outlined" />
          <v-select v-model="draft.status" :items="statusOptions" item-title="title" item-value="value" label="Статус" variant="outlined" />
          <v-textarea v-if="draft.status === 'impossible_to_answer'" v-model="draft.impossibleReason" label="Причина невозможности ответить" rows="2" auto-grow variant="outlined" />
          <v-alert v-if="formError" type="error" variant="tonal" density="compact">{{ formError }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="busy" @click="open = false">Отмена</v-btn>
          <v-btn color="primary" :loading="busy" @click="save">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </section>
</template>

<script setup lang="ts">
import { confirmAction } from '@/composables/useConfirm'
import { onMounted, reactive, ref } from 'vue'
import { expertApi, mapExpertApiError } from '../api'
import { expertSheetRoute, formatCaseSheet } from '../sheetReference'
import type { ExpertFinding, ExpertProjectMaterial, ExpertQuestion, ExpertQuestionOrigin, ExpertQuestionStatus, ExpertResearchObject } from '../types'

const props = defineProps<{
  projectId: string
  initialQuestions?: ExpertQuestion[]
  materials: ExpertProjectMaterial[]
  researchObjects: ExpertResearchObject[]
  findings: ExpertFinding[]
}>()
const emit = defineEmits<{ 'update:questions': [ExpertQuestion[]] }>()
const questions = ref<ExpertQuestion[]>(props.initialQuestions ? [...props.initialQuestions] : [])
const open = ref(false)
const busy = ref(false)
const editingId = ref('')
const error = ref('')
const formError = ref('')
const sourceMaterials = props.materials.filter((material) => material.kind === 'document' || material.kind === 'image')
const draft = reactive({
  number: 1,
  textVerbatim: '',
  textWorking: '',
  origin: 'ruling' as ExpertQuestionOrigin,
  sourceMaterialId: '',
  sourcePageNumber: '',
  researchObjectIds: [] as string[],
  findingIds: [] as string[],
  status: 'not_started' as ExpertQuestionStatus,
  impossibleReason: '',
})
const originOptions: { value: ExpertQuestionOrigin; title: string }[] = [
  { value: 'ruling', title: 'Определение или задание' },
  { value: 'additional', title: 'Дополнительный вопрос' },
  { value: 'court_session', title: 'Вопрос в судебном заседании' },
  { value: 'expert_initiative', title: 'Инициатива эксперта' },
]
const statusOptions: { value: ExpertQuestionStatus; title: string }[] = [
  { value: 'not_started', title: 'Не начат' },
  { value: 'in_progress', title: 'В работе' },
  { value: 'conclusion_formulated', title: 'Вывод сформулирован' },
  { value: 'conclusion_confirmed', title: 'Вывод подтверждён' },
  { value: 'impossible_to_answer', title: 'Невозможно ответить' },
]

function publish(next: ExpertQuestion[]) {
  questions.value = [...next].sort((a, b) => a.number - b.number)
  emit('update:questions', questions.value)
}

function statusTitle(status: ExpertQuestionStatus): string {
  return statusOptions.find((item) => item.value === status)?.title ?? status
}

function originTitle(origin: ExpertQuestionOrigin): string {
  return originOptions.find((item) => item.value === origin)?.title ?? origin
}

function sourceLabel(question: ExpertQuestion): string | undefined {
  const material = props.materials.find((item) => item.id === question.sourceMaterialId)
  if (!material) return undefined
  if (question.sourceCaseSheet) {
    const { volume, number, side } = question.sourceCaseSheet
    return `Источник: ${formatCaseSheet(volume, number, side)}`
  }
  return `Источник: ${material.name}${question.sourcePageNumber ? `, стр. ${question.sourcePageNumber}` : ''}`
}

function sourceRoute(question: ExpertQuestion) {
  const material = props.materials.find((item) => item.id === question.sourceMaterialId)
  if (!material || !question.sourcePageNumber || (material.mimeType !== 'application/pdf' && material.format.toLowerCase() !== 'pdf')) return null
  const sheet = question.sourceCaseSheet
  return expertSheetRoute(props.projectId, {
    materialId: material.id, page: question.sourcePageNumber,
    citation: sheet ? formatCaseSheet(sheet.volume, sheet.number, sheet.side) : undefined,
  })
}

function researchObjectNames(question: ExpertQuestion): string {
  return props.researchObjects.filter((item) => question.researchObjectIds.includes(item.id)).map((item) => item.name).join(', ')
}

function findingTitles(question: ExpertQuestion): string {
  return props.findings.filter((item) => question.findingIds.includes(item.id)).map((item) => item.title).join(', ')
}

function beginCreate() {
  editingId.value = ''
  Object.assign(draft, {
    number: Math.max(0, ...questions.value.map((question) => question.number)) + 1,
    textVerbatim: '', textWorking: '', origin: 'ruling', sourceMaterialId: '', sourcePageNumber: '',
    researchObjectIds: [], findingIds: [],
    status: 'not_started', impossibleReason: '',
  })
  formError.value = ''
  open.value = true
}

function beginEdit(question: ExpertQuestion) {
  editingId.value = question.id
  Object.assign(draft, {
    number: question.number,
    textVerbatim: question.textVerbatim,
    textWorking: question.textWorking ?? '',
    origin: question.origin ?? 'ruling',
    sourceMaterialId: question.sourceMaterialId ?? '',
    sourcePageNumber: question.sourcePageNumber?.toString() ?? '',
    researchObjectIds: [...question.researchObjectIds],
    findingIds: [...question.findingIds],
    status: question.status,
    impossibleReason: question.impossibleReason ?? '',
  })
  formError.value = ''
  open.value = true
}

async function loadQuestions() {
  try {
    publish(await expertApi.listQuestions(props.projectId))
  } catch (exception) {
    error.value = mapExpertApiError(exception).message
  }
}

async function save() {
  if (!Number.isInteger(draft.number) || draft.number < 1 || !draft.textVerbatim.trim()) {
    formError.value = 'Укажите номер и дословную формулировку вопроса.'
    return
  }
  if (Boolean(draft.sourceMaterialId) !== Boolean(draft.sourcePageNumber)) {
    formError.value = 'Выберите документ и укажите страницу либо очистите оба поля.'
    return
  }
  if (draft.sourcePageNumber && (!/^\d+$/.test(draft.sourcePageNumber) || Number(draft.sourcePageNumber) < 1)) {
    formError.value = 'Номер страницы должен быть положительным целым числом.'
    return
  }
  if (draft.status === 'impossible_to_answer' && !draft.impossibleReason.trim()) {
    formError.value = 'Укажите причину, по которой невозможно ответить.'
    return
  }

  busy.value = true
  formError.value = ''
  try {
    const input = {
      number: draft.number,
      textVerbatim: draft.textVerbatim,
      textWorking: draft.textWorking || null,
      origin: draft.origin,
      sourceMaterialId: draft.sourceMaterialId || null,
      sourcePageNumber: draft.sourcePageNumber ? Number(draft.sourcePageNumber) : null,
      researchObjectIds: draft.researchObjectIds,
      findingIds: draft.findingIds,
      status: draft.status,
      impossibleReason: draft.impossibleReason || null,
    }
    const saved = editingId.value
      ? await expertApi.updateQuestion(props.projectId, editingId.value, input)
      : await expertApi.createQuestion(props.projectId, input)
    publish(editingId.value
      ? questions.value.map((question) => question.id === saved.id ? saved : question)
      : [...questions.value, saved])
    open.value = false
  } catch (exception) {
    const failure = mapExpertApiError(exception)
    formError.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    busy.value = false
  }
}

async function remove(question: ExpertQuestion) {
  if (busy.value || !(await confirmAction({ title: `Удалить вопрос ${question.number}?`, text: 'Это действие нельзя отменить.', confirmText: 'Удалить вопрос', tone: 'danger' }))) return
  busy.value = true
  error.value = ''
  try {
    await expertApi.deleteQuestion(props.projectId, question.id)
    publish(questions.value.filter((item) => item.id !== question.id))
  } catch (exception) {
    error.value = mapExpertApiError(exception).message
  } finally {
    busy.value = false
  }
}

onMounted(loadQuestions)
</script>

<style scoped>
.expert-questions__header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
.expert-questions__header h2 { margin: 0; font-size: .95rem; }
.expert-questions__list { display: grid; gap: 12px; margin: 0; padding-left: 24px; }
.expert-questions__list li { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.expert-questions__body { min-width: 0; }
.expert-questions__title { white-space: pre-wrap; font-size: .84rem; }
.expert-questions__working,.expert-questions__reason { margin: 5px 0 0; font-size: .78rem; }
.expert-questions__working { color: rgba(var(--v-theme-on-surface-variant), .82); }
.expert-questions__reason { color: rgb(var(--v-theme-error)); }
.expert-questions__body small { display: block; margin-top: 4px; color: rgba(var(--v-theme-on-surface-variant), .72); font-size: .72rem; }
.expert-questions__actions { display: flex; flex-shrink: 0; }
.expert-questions__empty { color: rgba(var(--v-theme-on-surface-variant), .72); font-size: .8rem; }
@media (max-width: 600px) { .expert-questions__header { align-items: flex-start; flex-direction: column; } }
</style>
