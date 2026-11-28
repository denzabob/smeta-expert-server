<template>
  <div class="pa-4 pa-md-6">
    <PageHeader
      title="Опись тома"
      :subtitle="volume ? `Том ${volume.number} · ${volume.title}` : undefined"
      :breadcrumbs="[{ title: 'Материалы', to: { name: 'expert-project-materials', params: { projectId: project.id } } }]"
    >
      <template #actions>
        <v-btn v-if="volume" color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="pending || !materials.length" @click="openEntry()">Добавить документ</v-btn>
      </template>
    </PageHeader>
    <AppStateBlock v-if="projectMode === 'demo'" title="Опись доступна в рабочем деле" />
    <AppStateBlock v-else-if="contextLoading" loading title="Загружаем том…" />
    <AppStateBlock v-else-if="contextError" title="Не удалось открыть том" tone="error" :description="contextError">
      <template #actions><v-btn variant="text" @click="loadContext">Повторить</v-btn></template>
    </AppStateBlock>
    <template v-else-if="volume">
      <v-alert v-if="!materials.length" type="info" variant="tonal" density="compact" class="mb-3">
        Назначьте PDF этому тому в разделе «Материалы», чтобы добавить документ в опись.
      </v-alert>
      <v-alert v-if="actionError" type="error" variant="tonal" density="compact" class="mb-3">{{ actionError }}</v-alert>
      <AppDataTable
        server
        :headers="headers"
        :items="entries"
        :items-length="total"
        :loading="listLoading"
        :page="page"
        :items-per-page="perPage"
        :disable-sort="true"
        @update:page="page = $event"
        @update:items-per-page="changePerPage"
      >
        <template #item.title="{ item }">
          <v-btn class="text-wrap text-left" variant="text" size="small" :disabled="pending" @click="openEntry(item)">{{ item.title }}</v-btn>
        </template>
        <template #item.documentDate="{ item }">{{ displayDate(item.documentDate) }}</template>
        <template #item.documentNumber="{ item }">{{ item.documentNumber || '—' }}</template>
        <template #item.author="{ item }">{{ item.author || '—' }}</template>
        <template #item.sourceName="{ item }">
          <div class="text-break">{{ item.sourceName }}</div>
          <router-link v-if="item.materialId" :to="rangeRoute(item, item.materialId)">
            {{ item.lastPage - item.firstPage >= previewPageLimit ? `Открыть стр. ${item.firstPage} PDF` : rangeLabel(item) }}
          </router-link>
          <div v-else class="text-warning">{{ rangeLabel(item) }} · PDF отсутствует в томе</div>
        </template>
        <template #item.actions="{ item }">
          <AppRowActions :actions="rowActions" @action="key => key === 'edit' ? openEntry(item) : removeEntry(item)" />
        </template>
        <template #no-data>
          <AppStateBlock v-if="listError" title="Не удалось загрузить опись" tone="error" :description="listError">
            <template #actions><v-btn variant="text" @click="loadEntries">Повторить</v-btn></template>
          </AppStateBlock>
          <AppStateBlock v-else title="Опись пока пуста" icon="mdi-format-list-bulleted" />
        </template>
      </AppDataTable>
    </template>

    <AppDetailDrawer
      :model-value="editorOpen"
      :title="editingId ? 'Изменить документ' : 'Добавить документ'"
      :dirty="dirty"
      size="md"
      @update:model-value="toggleEditor"
    >
      <v-form id="expert-inventory-form" :disabled="pending" :validate-on="submitted ? 'input' : 'submit'" @submit.prevent="saveEntry">
        <AppFormSection title="Реквизиты документа" class="mb-3">
          <v-text-field v-model="draft.title" label="Наименование" maxlength="255" :rules="requiredText" :error-messages="fieldErrors.title" />
          <v-combobox v-model="draft.documentType" label="Тип документа" :items="documentTypes" :rules="requiredText" :error-messages="fieldErrors.document_type" />
          <v-text-field v-model="draft.documentDate" label="Дата документа" type="date" min="1000-01-01" max="9999-12-31" :error-messages="fieldErrors.document_date" />
          <v-text-field v-model="draft.documentNumber" label="Номер документа" maxlength="100" :error-messages="fieldErrors.document_number" />
          <v-text-field v-model="draft.author" label="Автор или отправитель" maxlength="255" :error-messages="fieldErrors.author" />
        </AppFormSection>
        <AppFormSection title="Страницы PDF">
          <v-select v-model="draft.materialId" label="Файл в томе" :items="materials" item-title="name" item-value="id" :rules="requiredText" :error-messages="fieldErrors.material_id" />
          <v-row dense>
            <v-col cols="12" sm="6"><AppNumberField v-model="draft.firstPage" label="Первая страница" integer required :min="1" :max="maxPage" :error-messages="fieldErrors.first_page" /></v-col>
            <v-col cols="12" sm="6"><AppNumberField v-model="draft.lastPage" label="Последняя страница" integer required :min="1" :max="maxPage" :error-messages="fieldErrors.last_page" /></v-col>
          </v-row>
        </AppFormSection>
        <v-alert v-if="formError" type="error" variant="tonal" density="compact" class="mt-3">{{ formError }}</v-alert>
      </v-form>
      <template #actions="{ close }">
        <AppActionFooter>
          <v-btn variant="text" :disabled="pending" @click="close">Отмена</v-btn>
          <v-btn form="expert-inventory-form" type="submit" color="primary" variant="flat" :loading="pending" :disabled="pending">Сохранить</v-btn>
        </AppActionFooter>
      </template>
    </AppDetailDrawer>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import AppActionFooter from '@/components/layout/AppActionFooter.vue'
import AppDataTable from '@/components/layout/AppDataTable.vue'
import AppDetailDrawer from '@/components/layout/AppDetailDrawer.vue'
import AppFormSection from '@/components/layout/AppFormSection.vue'
import AppNumberField from '@/components/layout/AppNumberField.vue'
import AppRowActions from '@/components/layout/AppRowActions.vue'
import AppStateBlock from '@/components/layout/AppStateBlock.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { confirmAction } from '@/composables/useConfirm'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import { expertApi, mapExpertApiError } from '../api'
import { expertSheetRoute } from '../sheetReference'
import type { ExpertProject, ExpertProjectMaterial, ExpertProjectMode, ExpertVolume, ExpertVolumeInventoryEntry, ExpertVolumeInventoryInput } from '../types'

const props = defineProps<{ project: ExpertProject; projectMode: ExpertProjectMode }>()
const route = useRoute()
const volumeId = computed(() => String(route.params.volumeId ?? ''))
const context = computed(() => `${props.project.id}/${volumeId.value}`)
const volume = ref<ExpertVolume>()
const materials = ref<ExpertProjectMaterial[]>([])
const entries = ref<ExpertVolumeInventoryEntry[]>([])
const page = ref(1)
const perPage = ref(50)
const total = ref(0)
const contextLoading = ref(false)
const listLoading = ref(false)
const pending = ref(false)
const contextError = ref('')
const listError = ref('')
const actionError = ref('')
const editorOpen = ref(false)
const editingId = ref<string>()
const submitted = ref(false)
const formError = ref('')
const fieldErrors = ref<Record<string, string[]>>({})
const draft = ref<ExpertVolumeInventoryInput>(emptyDraft())
const baseline = ref('')
const dirty = computed(() => editorOpen.value && JSON.stringify(draft.value) !== baseline.value)
useUnsavedGuard(dirty)
let contextSequence = 0
let listSequence = 0

const headers = [
  { title: 'Документ', key: 'title', minWidth: 180 },
  { title: 'Тип', key: 'documentType' },
  { title: 'Дата', key: 'documentDate' },
  { title: 'Номер', key: 'documentNumber' },
  { title: 'Автор или отправитель', key: 'author' },
  { title: 'Источник', key: 'sourceName', minWidth: 170 },
  { title: 'Действия', key: 'actions', align: 'end' },
] as const
const rowActions = computed(() => [
  { key: 'edit', label: 'Изменить запись', icon: 'mdi-pencil-outline', disabled: pending.value },
  { key: 'delete', label: 'Удалить запись', icon: 'mdi-delete-outline', color: 'error', disabled: pending.value },
])
const documentTypes = ['Определение', 'Договор', 'Акт', 'Письмо', 'Техпаспорт', 'Чертёж', 'Фото', 'Протокол']
const requiredText = [(value: string | null) => Boolean(value?.trim()) || 'Заполните поле.']
const maxPage = 4294967295
const previewPageLimit = 1000

watch(context, loadContext, { immediate: true })
watch([page, perPage], () => { if (volume.value) void loadEntries() })

async function loadContext() {
  const sequence = ++contextSequence
  listSequence++
  volume.value = undefined
  materials.value = []
  entries.value = []
  total.value = 0
  page.value = 1
  contextLoading.value = false
  listLoading.value = false
  contextError.value = ''
  actionError.value = ''
  editorOpen.value = false
  pending.value = false
  if (props.projectMode !== 'real') return
  contextLoading.value = true
  try {
    const [volumes, files] = await Promise.all([expertApi.listVolumes(props.project.id), expertApi.listMaterials(props.project.id)])
    if (sequence !== contextSequence) return
    volume.value = volumes.find(item => item.id === volumeId.value)
    if (!volume.value) {
      contextError.value = 'Том не найден в этом деле.'
      return
    }
    materials.value = files.filter(file => file.volumeId === volumeId.value && file.format.toLowerCase() === 'pdf')
    await loadEntries()
  } catch (error) {
    if (sequence === contextSequence) contextError.value = mapExpertApiError(error).message
  } finally {
    if (sequence === contextSequence) contextLoading.value = false
  }
}

async function loadEntries() {
  const sequence = ++listSequence
  listLoading.value = true
  listError.value = ''
  try {
    const result = await expertApi.listVolumeInventory(props.project.id, volumeId.value, page.value, perPage.value)
    if (sequence !== listSequence) return
    total.value = result.total
    if (page.value > result.lastPage) page.value = result.lastPage
    else entries.value = result.entries
  } catch (error) {
    if (sequence !== listSequence) return
    entries.value = []
    total.value = 0
    listError.value = mapExpertApiError(error).message
  } finally {
    if (sequence === listSequence) listLoading.value = false
  }
}

function changePerPage(value: number) {
  perPage.value = value
  page.value = 1
}

function emptyDraft(): ExpertVolumeInventoryInput {
  return { materialId: null, firstPage: null, lastPage: null, title: '', documentType: '', documentDate: null, documentNumber: null, author: null }
}

function openEntry(entry?: ExpertVolumeInventoryEntry) {
  editingId.value = entry?.id
  draft.value = entry ? { ...entry } : { ...emptyDraft(), materialId: materials.value.length === 1 ? materials.value[0]?.id ?? null : null }
  baseline.value = JSON.stringify(draft.value)
  submitted.value = false
  fieldErrors.value = {}
  formError.value = ''
  editorOpen.value = true
}

function toggleEditor(value: boolean) {
  if (!pending.value) editorOpen.value = value
}

async function saveEntry(event: PromiseLike<{ valid: boolean }>) {
  if (pending.value) return
  submitted.value = true
  fieldErrors.value = {}
  formError.value = ''
  const sequence = contextSequence
  pending.value = true
  try {
    if (!(await event).valid || sequence !== contextSequence) return
    await expertApi.saveVolumeInventoryEntry(props.project.id, volumeId.value, draft.value, editingId.value)
    if (sequence !== contextSequence) return
    editorOpen.value = false
    await loadEntries()
  } catch (error) {
    if (sequence !== contextSequence) return
    const failure = mapExpertApiError(error)
    fieldErrors.value = failure.validationErrors
    if (!Object.keys(fieldErrors.value).length) formError.value = failure.message
  } finally {
    if (sequence === contextSequence) pending.value = false
  }
}

async function removeEntry(entry: ExpertVolumeInventoryEntry) {
  const sequence = contextSequence
  if (pending.value || !await confirmAction({
    title: `Удалить из описи «${entry.title}»?`, confirmText: 'Удалить запись', tone: 'danger',
  }) || sequence !== contextSequence || pending.value) return
  pending.value = true
  actionError.value = ''
  try {
    await expertApi.deleteVolumeInventoryEntry(props.project.id, volumeId.value, entry.id)
    if (sequence === contextSequence) await loadEntries()
  } catch (error) {
    if (sequence === contextSequence) actionError.value = mapExpertApiError(error).message
  } finally {
    if (sequence === contextSequence) pending.value = false
  }
}

function rangeRoute(entry: ExpertVolumeInventoryEntry, materialId: string) {
  const lastPage = entry.lastPage > entry.firstPage && entry.lastPage - entry.firstPage < previewPageLimit ? entry.lastPage : undefined
  return expertSheetRoute(props.project.id, { materialId, page: entry.firstPage, lastPage })
}

function rangeLabel(entry: ExpertVolumeInventoryEntry) {
  const pages = entry.firstPage === entry.lastPage ? entry.firstPage : `${entry.firstPage}–${entry.lastPage}`
  return `Стр. ${pages} PDF`
}

function displayDate(date: string | null) {
  return date ? date.split('-').reverse().join('.') : '—'
}
</script>
