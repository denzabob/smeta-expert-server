<template>
  <v-combobox v-model="details.procedure_basis" label="Процессуальное основание" :items="bases" maxlength="255" clearable />
  <template v-if="judicial">
    <v-text-field v-model="details.case_number" label="Номер дела" maxlength="255" />
    <v-text-field v-model="details.court_name" label="Суд" maxlength="255" />
    <v-text-field v-model="details.judge" label="Судья" maxlength="255" />
    <v-text-field v-model="details.ruling_date" type="date" label="Дата определения" />
    <v-select v-model="details.expertise_kind" label="Вид экспертизы" :items="expertiseKinds" clearable />
    <v-select v-model="details.expertise_composition" label="Состав экспертизы" :items="expertiseCompositions" clearable />
    <v-text-field v-model="details.expert_organization" label="Экспертная организация" maxlength="255" />
    <v-textarea v-model="expertNames" label="Назначенные эксперты (по одному ФИО на строку)" rows="2" auto-grow />
    <v-select v-if="materials" v-model="details.ruling_material_public_id" label="Файл определения" :items="materials"
      item-title="name" item-value="id" clearable no-data-text="Сначала загрузите файл в материалы дела" />
  </template>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { expertiseCompositions, expertiseKinds, type ExpertCaseDetails } from '../caseDetails'
import type { ExpertProjectMaterial } from '../types'

const props = defineProps<{ judicial: boolean; materials?: ExpertProjectMaterial[] }>()
const details = defineModel<ExpertCaseDetails>({ required: true })
const bases = computed(() => props.judicial ? ['АПК РФ', 'ГПК РФ', '73-ФЗ'] : ['Договор'])
const expertNames = computed({
  get: () => details.value.appointed_experts?.join('\n') ?? '',
  set: (value: string) => { details.value.appointed_experts = (value ?? '').split('\n') },
})
</script>
