<template>
  <v-dialog v-model="open" max-width="1160" scrollable aria-labelledby="admin-user-projects-title" @after-leave="emit('close')">
    <v-card>
      <v-card-title class="d-flex align-center flex-wrap ga-2">
        <span id="admin-user-projects-title">{{ selected ? projectTitle(selected.number) : 'Проекты пользователя' }}</span>
        <v-spacer />
        <v-chip size="small" variant="tonal" prepend-icon="mdi-eye-outline">Только просмотр</v-chip>
        <v-btn icon="mdi-close" variant="text" aria-label="Закрыть просмотр проектов" @click="open = false" />
      </v-card-title>
      <v-card-subtitle class="pb-3">{{ user.name || 'Пользователь' }} · ID {{ user.id }}</v-card-subtitle>
      <v-divider />

      <v-card-text>
        <div v-if="loading" class="d-flex align-center ga-3 py-6" role="status">
          <v-progress-circular indeterminate color="primary" size="22" />
          {{ selected ? 'Загружаем проект…' : 'Загружаем проекты…' }}
        </div>
        <v-alert v-else-if="error" type="error" variant="tonal">
          {{ selected ? 'Не удалось открыть проект.' : 'Не удалось загрузить проекты.' }}
          <template #append>
            <v-btn variant="text" @click="retry">Повторить</v-btn>
          </template>
        </v-alert>

        <template v-else-if="selected && detail">
          <dl class="project-details mb-4">
            <div v-for="field in projectFields" :key="field.label">
              <dt class="text-caption text-medium-emphasis">{{ field.label }}</dt>
              <dd>{{ field.value }}</dd>
            </div>
          </dl>
          <v-tabs v-model="section" density="compact" show-arrows aria-label="Разделы проекта">
            <v-tab v-for="item in sections" :key="item.id" :value="item.id">
              {{ item.title }} · {{ item.count }}
            </v-tab>
          </v-tabs>
          <v-divider />
          <v-table v-if="activeSection.rows.length" density="compact" :aria-label="activeSection.title">
            <thead>
              <tr><th v-for="column in activeSection.columns" :key="column" scope="col">{{ column }}</th></tr>
            </thead>
            <tbody>
              <tr v-for="row in activeSection.rows" :key="row.key">
                <td v-for="(cell, index) in row.cells" :key="index">{{ cell }}</td>
              </tr>
            </tbody>
          </v-table>
          <p v-else class="text-medium-emphasis py-4">В этом разделе пока нет записей.</p>
        </template>

        <template v-else-if="!selected">
          <v-table v-if="projects.length" density="compact" aria-label="Проекты пользователя">
            <thead>
              <tr>
                <th scope="col">Проект</th>
                <th scope="col">Адрес</th>
                <th scope="col">Статус</th>
                <th scope="col">Позиций</th>
                <th scope="col">Ревизия</th>
                <th scope="col">Изменён</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="project in projects" :key="project.public_id">
                <td>
                  <v-btn variant="text" color="primary" class="px-0" @click="openProject(project)">
                    {{ projectTitle(project.number) }}
                  </v-btn>
                </td>
                <td>{{ project.address || '—' }}</td>
                <td>
                  <v-chip size="x-small" variant="tonal" :color="project.archived_at ? undefined : 'success'">
                    {{ project.archived_at ? 'В архиве' : 'Активный' }}
                  </v-chip>
                </td>
                <td>{{ project.positions_count }}</td>
                <td>{{ project.latest_revision ? `№ ${project.latest_revision.number} · ${revisionStatus(project.latest_revision.status)}` : '—' }}</td>
                <td class="text-no-wrap">{{ formatDate(project.updated_at) }}</td>
              </tr>
            </tbody>
          </v-table>
          <p v-else class="text-medium-emphasis py-4">{{ total ? 'На этой странице нет проектов.' : 'У пользователя пока нет проектов.' }}</p>
          <v-pagination v-if="lastPage > 1" :model-value="page" :length="lastPage" :total-visible="5" density="comfortable" @update:model-value="loadProjects" />
        </template>
      </v-card-text>

      <v-divider />
      <v-card-actions>
        <v-btn v-if="selected" variant="text" prepend-icon="mdi-arrow-left" @click="returnToProjects">К проектам</v-btn>
        <span v-else-if="total" class="text-caption text-medium-emphasis px-2">Всего {{ total }}</span>
        <v-spacer />
        <v-btn variant="text" @click="open = false">Закрыть</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { getAdminUserProject, getAdminUserProjects, type AdminUserProjectDetails, type AdminUserProjectRow } from '@/api/adminUserProjects'
import { formatMoney, formatQty } from '@/utils/numberFormat'
import { edgeSchemeOptions } from '@/views/projectEditor/positionMath'

const props = defineProps<{ user: { id: number; name: string | null } }>()
const emit = defineEmits<{ close: [] }>()

const open = ref(true)
const projects = ref<AdminUserProjectRow[]>([])
const selected = ref<AdminUserProjectRow | null>(null)
const detail = ref<AdminUserProjectDetails | null>(null)
const loading = ref(false)
const error = ref(false)
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const section = ref('positions')
let request: AbortController | undefined

async function load(run: (signal: AbortSignal) => Promise<void>) {
  request?.abort()
  const pending = new AbortController()
  request = pending
  loading.value = true
  error.value = false
  try {
    await run(pending.signal)
  } catch {
    if (!pending.signal.aborted) error.value = true
  } finally {
    if (request === pending) loading.value = false
  }
}

function loadProjects(nextPage = page.value) {
  page.value = nextPage
  return load(async (signal) => {
    const result = await getAdminUserProjects(props.user.id, nextPage, signal)
    if (signal.aborted) return
    projects.value = result.projects
    lastPage.value = result.pagination.last_page
    total.value = result.pagination.total
  })
}

function openProject(project: AdminUserProjectRow) {
  selected.value = project
  detail.value = null
  section.value = 'positions'
  return load(async (signal) => {
    const result = await getAdminUserProject(props.user.id, project.public_id, signal)
    if (!signal.aborted) detail.value = result
  })
}

function returnToProjects() {
  request?.abort()
  loading.value = false
  error.value = false
  selected.value = null
  detail.value = null
}

function retry() {
  return selected.value ? openProject(selected.value) : loadProjects()
}

onMounted(() => { void loadProjects() })
onBeforeUnmount(() => request?.abort())

const projectTitle = (number: string | null) => number || 'Без номера'
const dateFormat = new Intl.DateTimeFormat('ru-RU', {
  day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
})
function formatDate(value: string | null) {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : dateFormat.format(date)
}

const revisionLabels: Record<string, string> = {
  draft: 'Черновик', locked: 'Зафиксирована', published: 'Опубликована', stale: 'Устарела',
}
const revisionStatus = (status: string) => revisionLabels[status] ?? status
const operationLabels: Record<string, string> = {
  auto: 'По правилу', detail_type: 'По типу детали', manual: 'Вручную',
}

const projectFields = computed(() => {
  const project = detail.value?.project
  if (!project) return []
  return [
    { label: 'Адрес', value: project.address || '—' },
    { label: 'Эксперт', value: project.expert_name || '—' },
    { label: 'Регион', value: project.region || '—' },
    { label: 'Создан', value: formatDate(project.created_at) },
    { label: 'Изменён', value: formatDate(project.updated_at) },
    { label: 'Статус', value: project.archived_at ? 'В архиве' : 'Активный' },
  ]
})

const sections = computed(() => [
  { id: 'positions', title: 'Позиции', count: detail.value?.positions.length ?? 0 },
  { id: 'operations', title: 'Операции', count: detail.value?.operations.length ?? 0 },
  { id: 'fittings', title: 'Фурнитура', count: detail.value?.fittings.length ?? 0 },
  { id: 'labor', title: 'Работы', count: detail.value?.labor_works.length ?? 0 },
  { id: 'expenses', title: 'Расходы', count: detail.value?.expenses.length ?? 0 },
  { id: 'revisions', title: 'Ревизии', count: detail.value?.revisions.length ?? 0 },
])

type TableRow = { key: number | string; cells: string[] }
const activeSection = computed<{ title: string; columns: string[]; rows: TableRow[] }>(() => {
  const data = detail.value
  const title = sections.value.find(item => item.id === section.value)?.title ?? 'Позиции'
  if (!data) return { title, columns: [], rows: [] }

  switch (section.value) {
    case 'operations':
      return {
        title, columns: ['Операция', 'Источник', 'Кол-во', 'Цена, ₽', 'Сумма, ₽', 'Примечание'],
        rows: data.operations.map((row, index) => ({
          key: index, cells: [row.name, operationLabels[row.source] ?? row.source, formatQty(row.quantity, { unit: row.unit ?? undefined }), formatMoney(row.effective_price), formatMoney(row.amount), row.note || '—'],
        })),
      }
    case 'fittings':
      return {
        title, columns: ['Наименование', 'Артикул', 'Кол-во', 'Цена, ₽'],
        rows: data.fittings.map(row => ({
          key: row.id, cells: [row.name || '—', row.article || '—', formatQty(row.quantity, { unit: row.unit ?? undefined }), formatMoney(row.unit_price)],
        })),
      }
    case 'labor':
      return {
        title, columns: ['Работа', 'Основание', 'Часов', 'Ставка, ₽/ч', 'Сумма, ₽'],
        rows: data.labor_works.map(row => ({
          key: row.id, cells: [row.title, row.basis || '—', formatQty(row.hours), formatMoney(row.rate_per_hour), formatMoney(row.cost)],
        })),
      }
    case 'expenses':
      return {
        title, columns: ['Расход', 'Описание', 'Сумма, ₽'],
        rows: data.expenses.map(row => ({ key: row.id, cells: [row.name, row.description || '—', formatMoney(row.amount)] })),
      }
    case 'revisions':
      return {
        title, columns: ['Номер', 'Статус', 'Создана'],
        rows: data.revisions.map(row => ({ key: row.id, cells: [String(row.number), revisionStatus(row.status), formatDate(row.created_at)] })),
      }
    default:
      return {
        title, columns: ['Позиция', 'Материал', 'Ширина × длина, мм', 'Кол-во', 'Кромка'],
        rows: data.positions.map(row => {
          const edgeLabel = edgeSchemeOptions.find(option => option.value === row.edge_scheme)?.label
          return {
            key: row.id,
            cells: [
              row.name || (row.kind === 'facade' ? 'Фасад' : 'Деталь'),
              row.material || '—',
              `${formatQty(row.width)} × ${formatQty(row.length)}`,
              formatQty(row.quantity),
              [edgeLabel, row.edge_material].filter(Boolean).join(' · ') || '—',
            ],
          }
        }),
      }
  }
})
</script>

<style scoped>
.project-details {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(155px, 100%), 1fr));
  gap: 12px 20px;
}
</style>
