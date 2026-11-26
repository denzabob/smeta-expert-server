<template>
  <section>
    <div class="d-flex align-center justify-space-between">
      <h2>Реквизиты дела</h2>
      <v-btn size="small" variant="tonal" @click="beginEdit">Редактировать</v-btn>
    </div>
    <dl class="mt-3">
      <template v-for="row in rows" :key="row[0]"><dt>{{ row[0] }}</dt><dd>{{ row[1] }}</dd></template>
      <template v-if="ruling"><dt>Определение</dt><dd>
        <v-btn size="small" variant="text" prepend-icon="mdi-download" :loading="transfers.isDownloading(ruling.id)" @click="download">{{ ruling.name }}</v-btn>
      </dd></template>
    </dl>
    <p v-if="!rows.length && !ruling" class="text-body-2">Реквизиты пока не заполнены.</p>
    <v-alert v-if="downloadError" type="error" density="compact">{{ downloadError }}</v-alert>
    <v-dialog v-model="open" :persistent="busy" max-width="640" scrollable>
      <v-card>
        <v-card-title>Реквизиты дела</v-card-title>
        <v-card-text>
          <ExpertCaseFields v-model="draft" :judicial="judicial" :materials="project.materials" />
          <v-alert v-if="error" type="error">{{ error }}</v-alert>
        </v-card-text>
        <v-card-actions><v-spacer/><v-btn :disabled="busy" @click="open = false">Отмена</v-btn>
          <v-btn color="primary" :loading="busy" @click="save">Сохранить</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
  </section>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import ExpertCaseFields from './ExpertCaseFields.vue'
import { expertApi, mapExpertApiError } from '../api'
import { caseDetailsPayload, expertiseCompositions, expertiseKinds, type ExpertCaseDetails } from '../caseDetails'
import { useExpertMaterialTransfers } from '../composables/useExpertMaterialTransfers'
import { expertWorkTypeValues } from '../options'
import type { ExpertProject } from '../types'

const props = defineProps<{ project: ExpertProject }>()
const emit = defineEmits<{ saved: [ExpertCaseDetails] }>()
const transfers = useExpertMaterialTransfers()
const open = ref(false)
const busy = ref(false)
const error = ref('')
const downloadError = ref('')
const draft = ref<ExpertCaseDetails>({})
let original: ExpertCaseDetails = {}
const judicial = computed(() => expertWorkTypeValues[props.project.workType] === 'court_expertise')
const details = computed(() => props.project.caseDetails ?? {})
const ruling = computed(() => props.project.materials.find(m => m.id === details.value.ruling_material_public_id))
const rows = computed(() => {
  const v = details.value
  return [
    ['Процессуальное основание', v.procedure_basis],
    ['Номер дела', v.case_number], ['Суд', v.court_name], ['Судья', v.judge],
    ['Дата определения', v.ruling_date],
    ['Вид экспертизы', expertiseKinds.find(item => item.value === v.expertise_kind)?.title],
    ['Состав экспертизы', expertiseCompositions.find(item => item.value === v.expertise_composition)?.title],
    ['Экспертная организация', v.expert_organization], ['Назначенные эксперты', v.appointed_experts?.join(', ')],
  ].filter(row => row[1])
})

function beginEdit() {
  original = caseDetailsPayload(details.value, judicial.value)
  draft.value = caseDetailsPayload(original, judicial.value)
  error.value = ''
  open.value = true
}

async function save() {
  if (busy.value) return
  const next = caseDetailsPayload(draft.value, judicial.value)
  const changed = Object.fromEntries(Object.entries(next).filter(([key, value]) =>
    JSON.stringify(value) !== JSON.stringify(original[key as keyof ExpertCaseDetails])))
  if (!Object.keys(changed).length) { open.value = false; return }
  busy.value = true
  error.value = ''
  try {
    emit('saved', await expertApi.updateCaseDetails(props.project.id, changed))
    open.value = false
  } catch (e) {
    const failure = mapExpertApiError(e)
    error.value = Object.values(failure.validationErrors).flat()[0] ?? failure.message
  } finally {
    busy.value = false
  }
}

async function download() {
  if (!ruling.value) return
  downloadError.value = ''
  const result = await transfers.downloadMaterial(ruling.value)
  if (!result.ok && !result.ignored) downloadError.value = mapExpertApiError(result.error).message
}
</script>
